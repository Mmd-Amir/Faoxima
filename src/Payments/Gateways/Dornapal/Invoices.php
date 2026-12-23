<?php

namespace Faoxima\Payments\Gateways\Dornapal;

use Faoxima\Core\Database\Db;
use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Payments\Settlement\Confirmation;
use Faoxima\Payments\Settlement\PendingInvoices;
use PDO;
use Throwable;

final class Invoices
{
    public static function find(PDO $pdo, string $order, ?string $owner = null): ?array
    {
        $sql = "SELECT * FROM Payment_report WHERE id_order = ? AND Payment_Method = 'dornapal'";
        $params = [$order];
        if ($owner !== null) {
            $sql .= ' AND id_user = ?';
            $params[] = $owner;
        }
        $stmt = $pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function authority(array $report): string
    {
        return (string) ($report['dornapal_authority'] ?? $report['dec_not_confirmed'] ?? '');
    }

    public static function attachCheckout(PDO $pdo, string $checkoutId, string $order, string $owner, string $invoice, int $amount): bool
    {
        $checkout = Checkout::lock($pdo, $checkoutId, $owner);
        return $checkout !== null
            && (string) $checkout['op_key'] === $invoice
            && (int) $checkout['external_amount'] === $amount
            && empty($checkout['settle_order_id'])
            && Checkout::attachPayment($pdo, $checkoutId, $order, 'dornapal');
    }

    public static function metadata(array $payment): array
    {
        return [
            'dec_not_confirmed' => $payment['authority'],
            'dornapal_authority' => $payment['authority'],
            'checkout_payment_url' => $payment['paymentUrl'],
            'dornapal_tracking_code' => $payment['trackingCode'],
            'dornapal_deadline' => time() + Client::LINK_SECONDS,
        ];
    }

    public static function cancel(PDO $pdo, string $order, string $owner): array
    {
        $stmt = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'cancelled', dornapal_abandoned_at = ?
            WHERE id_order = ? AND id_user = ? AND Payment_Method = 'dornapal' AND payment_Status = 'Unpaid'
              AND COALESCE(direct_payment_done, 0) = 0");
        $stmt->execute([time(), $order, $owner]);
        return $stmt->rowCount() === 1
            ? ['ok' => true, 'message' => 'انصراف ثبت شد. اگر پرداخت قبلی تأیید شود، مبلغ سفارش به کیف پول شما اضافه می‌شود.']
            : ['ok' => false];
    }

    public static function settle(PDO $pdo, array $row, string $source): string
    {
        $order = (string) $row['id_order'];
        $lock = 'dornapal_verify_' . substr(hash('sha256', $order), 0, 32);
        if (!PendingInvoices::acquireCreationLock($pdo, $lock, 0)) {
            return 'busy';
        }
        try {
            $row = self::find($pdo, $order);
            if ($row === null || !Client::identifier(self::authority($row))) {
                return 'unknown';
            }
            $status = strtolower((string) $row['payment_Status']);
            if (!empty($row['direct_payment_done'])) {
                return 'paid';
            }
            if (in_array($status, ['paid', 'processing', 'reconciling'], true)) {
                return 'delivery_pending';
            }
            if (!Client::canVerify() || Client::isBackingOff()) {
                return 'unavailable';
            }
            if (!in_array($status, ['unpaid', 'expire', 'cancelled'], true)) {
                return 'unknown';
            }
            if ($source !== 'webhook' && (int) $row['dornapal_next_check'] > time()) {
                return 'pending';
            }

            $response = Client::verify(self::authority($row));
            $data = $response['body']['data'] ?? [];
            if ($response['status'] === 200 && is_array($data) && Client::matches($data, $row)) {
                if ((!isset($GLOBALS['ManagePanel']) || !is_object($GLOBALS['ManagePanel'])) && class_exists('ManagePanel')) {
                    $GLOBALS['ManagePanel'] = new \ManagePanel();
                }
                $topic = Db::select('topicid', 'idreport', 'report', 'paymentreport', 'select');
                $confirmed = Confirmation::confirmPaid($pdo, Db::select('setting', '*', null, null, 'select'), $order, 'chashbackdornapal', [
                    'method' => 'درناپال',
                    'thread_id' => $topic['idreport'] ?? null,
                    'extra_lines' => [
                        '🧾 شماره فاکتور: ' . self::escape($order),
                        '🔗 کد پیگیری درناپال: ' . self::escape($row['dornapal_tracking_code']),
                    ],
                    'verified_dornapal' => true,
                ]);
                return empty($confirmed['verified']) ? 'unavailable' : (empty($confirmed['delivered']) ? 'delivery_pending' : 'paid');
            }

            $transient = $response['status'] === 0 || $response['status'] === 429 || $response['status'] >= 500;
            if ($transient) {
                Client::backoff($response);
                return 'unavailable';
            }
            $pdo->prepare('UPDATE Payment_report SET dornapal_next_check = ? WHERE id_order = ?')
                ->execute([time() + ($source === 'cron' ? 240 : 25), $order]);
            if (in_array($data['code'] ?? null, [100, 201], true)) {
                $claim = $pdo->prepare('UPDATE Payment_report SET dornapal_mismatch_reported = 1 WHERE id_order = ? AND dornapal_mismatch_reported = 0');
                $claim->execute([$order]);
                if ($claim->rowCount() === 1) {
                    self::reportError('مغایرت نتیجهٔ Verify', $order, $row['dornapal_tracking_code']);
                }
                return 'mismatch';
            }
            return $response['status'] === 200 && ($data['code'] ?? null) === 202 ? 'pending' : 'unavailable';
        } catch (Throwable $e) {
            error_log('[dornapal] verify flow failed for order ' . $order . ' (' . get_class($e) . ')');
            return 'unavailable';
        } finally {
            PendingInvoices::releaseCreationLock($pdo, $lock);
        }
    }

    public static function reportError(string $message, string $order, string $tracking = ''): void
    {
        $settings = Db::select('setting', '*', null, null, 'select');
        if (empty($settings['Channel_Report'])) {
            return;
        }
        $topic = Db::select('topicid', 'idreport', 'report', 'errorreport', 'select');
        try {
            \Faoxima\Telegram\Support\Transport::rx_sendTopicReport(array_filter([
                'chat_id' => $settings['Channel_Report'],
                'message_thread_id' => $topic['idreport'] ?? null,
                'text' => "❌ درناپال | " . self::escape($message) . "\nفاکتور: <code>" . self::escape($order)
                    . "</code>\nکد پیگیری: <code>" . self::escape($tracking) . '</code>',
                'parse_mode' => 'HTML',
            ]), ['flow' => 'dornapal', 'order_id' => $order]);
        } catch (Throwable $e) {
            error_log('[dornapal] error report delivery failed for order ' . $order);
        }
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
