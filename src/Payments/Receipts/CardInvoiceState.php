<?php

namespace Faoxima\Payments\Receipts;

use PDO;
use Throwable;

final class CardInvoiceState
{
    public const OPEN = 'open';
    public const SUBMITTED = 'submitted';
    public const UPLOADING = 'uploading';
    public const DETECTED = 'detected';
    public const PROCESSING = 'processing';
    public const DISABLED = 'disabled';

    public static function find($runtimePdo, $userId, ?string $orderId = null): ?array
    {
        $userId = trim((string) $userId);
        if (!($runtimePdo instanceof PDO) || $userId === '') {
            return null;
        }
        try {
            return self::collect($runtimePdo, $userId, $orderId, 1)[0] ?? null;
        } catch (Throwable $e) {
            Settings::log('CARD_INVOICE_LOOKUP_FAILED', $e->getMessage(), ['id_user' => $userId]);
        }
        return null;
    }

    public static function blocking(PDO $pdo, $userId): ?array
    {
        return self::collect($pdo, trim((string) $userId), null, 1)[0] ?? null;
    }

    public static function listActive(PDO $pdo, $userId, int $limit = 5): array
    {
        return self::collect($pdo, trim((string) $userId), null, $limit);
    }

    private static function collect(PDO $pdo, string $userId, ?string $orderId, int $limit): array
    {
        $methods = Cancellation::cardPaymentMethods();
        $sql = "SELECT * FROM Payment_report
                 WHERE id_user = ?
                   AND Payment_Method IN (" . implode(',', array_fill(0, count($methods), '?')) . ")
                   AND payment_Status IN ('Unpaid', 'pending', 'waiting', 'processing', 'reconciling', 'manual_review')
                   AND COALESCE(direct_payment_done, 0) = 0";
        $params = array_merge([$userId], $methods);
        if ($orderId !== null) {
            $sql .= ' AND id_order = ?';
            $params[] = $orderId;
        }
        $stmt = $pdo->prepare($sql . ' ORDER BY id DESC LIMIT 20');
        $stmt->execute($params);
        $invoices = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $invoice = self::describe($pdo, $row);
            if ($invoice !== null && ($orderId !== null || $invoice['state'] !== self::DISABLED)) {
                $invoices[] = $invoice;
                if (count($invoices) >= $limit) {
                    break;
                }
            }
        }
        return $invoices;
    }

    private static function describe(PDO $pdo, array $report): ?array
    {
        $orderId = (string) $report['id_order'];
        $status = strtolower((string) ($report['payment_Status'] ?? ''));
        $marker = trim((string) ($report['dec_not_confirmed'] ?? ''));
        $delivered = (int) ($report['report_message_id'] ?? 0) > 0
            || trim((string) ($report['private_receipt_targets'] ?? '')) !== '';
        $csp = ReceiptOrders::get($pdo, $orderId);
        $cspState = $csp !== null ? (string) $csp['state'] : '';
        $cancellable = false;

        if (($csp['resolution_note'] ?? null) === ReceiptOrders::GATEWAY_DISABLED) {
            $state = self::DISABLED;
        } elseif ($cspState === 'matched') {
            $state = self::DETECTED;
        } elseif ($status === 'processing' || $status === 'reconciling') {
            $state = $csp !== null ? self::DETECTED : self::PROCESSING;
        } elseif ($marker === 'receipt-uploading') {
            $state = self::UPLOADING;
        } elseif (($status === 'waiting' && ($delivered || $marker === 'receipt-submitted')) || ($status === 'pending' && $delivered)) {
            $state = self::SUBMITTED;
        } elseif ($csp !== null && ($csp['deposit_id'] !== null || $cspState === 'review')) {
            $state = self::DETECTED;
        } elseif (($status === 'unpaid' || $status === 'pending') && $marker === '' && !$delivered && ($csp === null || $cspState === 'open')) {
            if ($csp !== null && time() >= (int) $csp['expires_at']) {
                if (time() >= (int) $csp['expires_at'] + RX_SBV_EXPIRE_GRACE) {
                    return null;
                }
                $state = self::PROCESSING;
            } else {
                $state = $status === 'unpaid' ? self::OPEN : self::PROCESSING;
                $cancellable = true;
            }
        } else {
            $state = self::PROCESSING;
        }

        return [
            'order_id' => $orderId,
            'state' => $state,
            'resumable' => $state === self::OPEN,
            'cancellable' => $cancellable,
            'receipt' => $state !== self::DISABLED && ($csp === null || Settings::receiptEnabled($pdo)),
            'amount' => $csp !== null ? (int) $csp['payable_toman'] : (int) ($report['price'] ?? 0),
            'invoice_key' => (string) ($report['id_invoice'] ?? ''),
            'csp' => $csp,
            'report' => $report,
        ];
    }

    public static function releaseExpired($runtimePdo, $userId, ?string $preserveKey = null): void
    {
        $userId = trim((string) $userId);
        if (!($runtimePdo instanceof PDO) || $userId === '' || !Settings::hasSchema($runtimePdo)) {
            return;
        }
        try {
            $stmt = $runtimePdo->prepare(
                "SELECT pr.id_order, pr.time FROM card_sms_payment csp
                   JOIN Payment_report pr ON pr.id_order = csp.id_order
                  WHERE csp.id_user = ? AND csp.state = 'open' AND csp.deposit_id IS NULL AND csp.expires_at <= ?
                    AND pr.id_user = ? AND pr.payment_Status IN ('Unpaid', 'pending')
                  ORDER BY csp.id ASC LIMIT 20"
            );
            $stmt->execute([$userId, time() - RX_SBV_EXPIRE_GRACE, $userId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            Settings::log('CARD_INVOICE_EXPIRE_LOOKUP_FAILED', $e->getMessage(), ['id_user' => $userId]);
            return;
        }
        $options = ['status' => 'expire'];
        if ($preserveKey !== null) {
            $options['preserve_invoice_key'] = $preserveKey;
        }
        foreach ($rows as $row) {
            $result = Cancellation::cancelAbandonedCardPayment($runtimePdo, (string) $row['id_order'], $userId, 'timeout', $options);
            if (!empty($result['ok']) && method_exists(\Faoxima\Payments\Settlement\SettlementRuntime::class, 'rx_release_unpaid_discount')) {
                $reference = \Faoxima\Core\Support\Formatting::isValidDate($row['time'] ?? '') ? strtotime(str_replace('/', '-', (string) $row['time'])) : null;
                \Faoxima\Payments\Settlement\SettlementRuntime::rx_release_unpaid_discount($userId, null, $reference ?: null);
            }
        }
    }

    public static function cancel($runtimePdo, $userId, string $orderId): array
    {
        $invoice = self::find($runtimePdo, $userId, $orderId);
        if ($invoice === null) {
            return ['ok' => false, 'code' => 'not_active', 'invoice' => null];
        }
        if (!$invoice['cancellable']) {
            return ['ok' => false, 'code' => 'not_cancellable', 'invoice' => $invoice];
        }
        $options = [];
        if ($invoice['invoice_key'] !== '') {
            $options['preserve_invoice_key'] = $invoice['invoice_key'];
        }
        $result = Cancellation::cancelAbandonedCardPayment($runtimePdo, $orderId, $userId, 'user_cancel', $options);
        if (empty($result['ok'])) {
            return ['ok' => false, 'code' => (string) ($result['reason'] ?? 'error'), 'invoice' => self::find($runtimePdo, $userId, $orderId)];
        }
        return ['ok' => true, 'code' => 'cancelled', 'invoice' => $invoice];
    }

    public static function message(array $invoice): string
    {
        switch ($invoice['state']) {
            case self::DISABLED:
                return ReceiptOrders::GATEWAY_DISABLED_MESSAGE;
            case self::SUBMITTED:
                return \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cardinvoice_submitted', 'رسید شما برای ادمین ارسال شد. لطفاً منتظر بررسی بمانید.');
            case self::UPLOADING:
                return \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cardinvoice_uploading', 'رسید شما در حال ارسال است. لطفاً چند لحظه دیگر دوباره بررسی کنید.');
            case self::DETECTED:
                return \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cardinvoice_detected', 'واریز شما شناسایی شده و در حال تأیید است.');
            case self::PROCESSING:
                return \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cardinvoice_processing', 'پرداخت قبلی شما در حال پردازش است. لطفاً منتظر بمانید.');
        }
        if (!$invoice['receipt']) {
            return \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cardinvoice_open_auto', 'یک فاکتور کارت‌به‌کارت باز دارید که در انتظار واریز است.');
        }
        return \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cardinvoice_open', 'یک فاکتور کارت‌به‌کارت باز دارید که هنوز رسید آن را ارسال نکرده‌اید.');
    }

    public static function payload(array $invoice): array
    {
        return [
            'order_id' => $invoice['order_id'],
            'state' => $invoice['state'],
            'resumable' => $invoice['resumable'],
            'cancellable' => $invoice['cancellable'],
            'receipt' => $invoice['receipt'],
            'amount' => $invoice['amount'],
        ];
    }
}
