<?php

namespace Faoxima\Telegram\Handlers\Gateways;

use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Orders\Checkout\CheckoutRuntime;
use Faoxima\Payments\Gateways\Dornapal\Client;
use Faoxima\Payments\Gateways\Dornapal\Invoices;
use Faoxima\Payments\Gateways\Dornapal\Presentation;
use Faoxima\Payments\Settlement\PendingInvoices;
use Faoxima\Telegram\Support\OpenInvoiceNotice;
use PDO;
use Throwable;

final class Dornapal
{
    public static function handle(PDO $pdo, string $owner, $messageId, array $user, int $chargeBonus): void
    {
        if (!Client::isReady()) {
            sendmessage($owner, 'درگاه درناپال در دسترس نیست.', null, 'HTML');
            return;
        }
        [$min, $max] = Client::limits();
        $amount = filter_var($user['Processing_value'] ?? null, FILTER_VALIDATE_INT);
        if ($amount === false || $amount < $min || $amount > $max) {
            sendmessage($owner, 'مبلغ پرداخت درناپال باید بین ' . number_format($min) . ' و ' . number_format($max) . ' تومان باشد.', null, 'HTML');
            return;
        }
        $pending = PendingInvoices::findPendingGatewayInvoice($owner, 'dornapal');
        if ($pending !== null) {
            OpenInvoiceNotice::show($pdo, $owner, $messageId, $pending, 'dornapal', OpenInvoiceNotice::context($user));
            return;
        }

        $invoice = ($user['Processing_value_tow'] ?? '') . '|' . ($user['Processing_value_one'] ?? '');
        [$operation] = Checkout::keyParts($invoice);
        $checkout = null;
        if (in_array($operation, Checkout::operations(), true)) {
            $checkout = CheckoutRuntime::rx_ck_find_for_key($owner, $invoice);
            if ($checkout === null || (int) $checkout['external_amount'] !== $amount || !empty($checkout['settle_order_id'])) {
                sendmessage($owner, 'سفارش دیگر آمادهٔ پرداخت نیست. لطفاً از همان سرویس دوباره وارد مرحلهٔ پرداخت شوید.', null, 'HTML');
                return;
            }
        }

        $order = bin2hex(random_bytes(10));
        try {
            $payment = Client::create($order, $amount);
            if ($payment === null) {
                throw new \RuntimeException('create_failed');
            }
            $details = Presentation::details($payment['authority'], $amount);
            $metadata = Invoices::metadata($payment);
            $deadline = Presentation::deadline($details, $metadata['dornapal_deadline']);
            [$bonusKind, , $discount, $before] = array_pad(explode('|', (string) ($user['Processing_value_four'] ?? '')), 4, '');
            $discount = $bonusKind === 'chg' ? trim($discount) : '';
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO Payment_report (id_user, id_order, time, price, payment_Status, Payment_Method, id_invoice,
                dec_not_confirmed, checkout_payment_url, dornapal_tracking_code, dornapal_deadline, dornapal_authority, dornapal_checkout_id, charge_bonus,
                discount_code, discount_amount, price_before_discount)
                VALUES (?, ?, ?, ?, 'Unpaid', 'dornapal', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$owner, $order, date('Y/m/d H:i:s'), $amount, $invoice, $metadata['dec_not_confirmed'],
                    $metadata['checkout_payment_url'], $metadata['dornapal_tracking_code'], $deadline, $metadata['dornapal_authority'], $checkout['checkout_id'] ?? null, $chargeBonus,
                    $discount, $discount !== '' ? $chargeBonus : 0, $discount !== '' ? (float) $before : 0]);
            if ($checkout !== null && !Invoices::attachCheckout($pdo, (string) $checkout['checkout_id'], $order, $owner, $invoice, $amount)) {
                throw new \RuntimeException('checkout_attachment_failed');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Invoices::reportError('ساخت یا ثبت فاکتور ناموفق بود', $order);
            sendmessage($owner, 'ساخت فاکتور درناپال ناموفق بود. دوباره تلاش کنید.', null, 'HTML');
            return;
        }
        if (Presentation::send($owner, $order, $payment, $details, $amount, OpenInvoiceNotice::context($user)) && $messageId) {
            deletemessage($owner, $messageId);
        }
    }
}
