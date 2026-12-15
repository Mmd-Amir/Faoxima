<?php

namespace Faoxima\Telegram\Handlers\Gateways;

use Faoxima\Payments\Gateways\CustomGateway\BotRuntime;
use Faoxima\Payments\Gateways\CustomGateway\Checkout;
use Faoxima\Payments\Gateways\CustomGateway\Store;
use PDO;
use Throwable;

final class CustomGateway
{
    public static function handle(
        $__chargeBonus,
        $from_id,
        $gatewayKey,
        $keyboard,
        &$message_id,
        $pdo,
        &$randomString,
        $textbotlang,
        $user
    ) {
        if (!($pdo instanceof PDO)) {
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            return;
        }
        $userId = (string) $from_id;
        $amount = (int) ($user['Processing_value'] ?? 0);
        $invoice = (string) ($user['Processing_value_tow'] ?? '') . '|' . (string) ($user['Processing_value_one'] ?? '');
        $gateway = Checkout::enabledGateway($pdo, (string) $gatewayKey, $userId);
        if ($gateway === null) {
            sendmessage($from_id, '❌ این روش پرداخت در حال حاضر فعال نیست. روش دیگری انتخاب کنید.', $keyboard, 'HTML');
            return;
        }
        $refusal = Checkout::admissible($gateway, $amount, $invoice);
        if ($refusal === 'amount') {
            [$min, $max] = Checkout::range($gateway['def']);
            sendmessage($from_id, sprintf('❌ حداقل مبلغ این روش پرداخت %s و حداکثر %s تومان است.', number_format($min), number_format($max)), null, 'HTML');
            return;
        }
        if ($refusal === 'purpose') {
            sendmessage($from_id, '❌ این روش پرداخت برای این نوع سفارش فعال نیست. روش دیگری انتخاب کنید.', null, 'HTML');
            return;
        }
        if ($refusal !== '') {
            sendmessage($from_id, '❌ تنظیمات این روش پرداخت کامل نیست؛ با پشتیبانی تماس بگیرید.', $keyboard, 'HTML');
            return;
        }
        $lockName = Checkout::userLockName($userId);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            sendmessage($from_id, '⏳ درخواست پرداخت قبلی شما در حال ساخت است. چند لحظه بعد دوباره تلاش کنید.', null, 'HTML');
            return;
        }
        try {
            $chargeParts = explode('|', (string) ($user['Processing_value_four'] ?? ''));
            $chargeCode = ($chargeParts[0] ?? '') === 'chg' ? (string) ($chargeParts[2] ?? '') : '';
            $beforeDiscount = $chargeCode !== '' ? (float) ($chargeParts[3] ?? 0) : 0.0;
            $checkout = method_exists(\Faoxima\Orders\Checkout\CheckoutRuntime::class, 'rx_ck_find_for_key')
                ? \Faoxima\Orders\Checkout\Checkout::findForKey($pdo, $from_id, $invoice) : null;
            $context = [
                'checkout_id' => (string) ($checkout['checkout_id'] ?? ''),
                'charge_bonus' => (int) $__chargeBonus,
                'discount_code' => $chargeCode,
            ];
            $existing = Checkout::findReusable($pdo, $userId, (int) $gateway['id'], $invoice, $amount, $context);
            if ($existing === null) {
                $other = Store::openForUser($pdo, $userId);
                if ($other !== null) {
                    $view = BotRuntime::view($pdo, (string) $other['id_order']);
                    if ($view !== null) {
                        $message_id = sendmessage($from_id, "⚠️ یک پرداخت باز دیگر دارید. ابتدا آن را کامل کنید یا از آن انصراف دهید.\n\n" . $view['text'], $view['keyboard'], 'HTML');
                        \Faoxima\Payments\Settlement\PendingInvoices::updatePaymentMessageId($message_id, (string) $other['id_order']);
                        return;
                    }
                }
            }
            if ($existing !== null) {
                \Faoxima\Payments\Gateways\CustomGateway\Verification::pollThrottled($pdo, $GLOBALS['setting'] ?? null, (string) $existing['id_order'], $userId);
                $view = BotRuntime::view($pdo, (string) $existing['id_order']);
                if ($view !== null) {
                    $message_id = sendmessage($from_id, $view['text'], $view['keyboard'], 'HTML');
                    \Faoxima\Payments\Settlement\PendingInvoices::updatePaymentMessageId($message_id, (string) $existing['id_order']);
                    return;
                }
            }
            if (!Store::ensureSchema($pdo)) {
                sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
                return;
            }
            deletemessage($from_id, $message_id);
            $randomString = bin2hex(random_bytes(5));
            $discountAmount = $chargeCode !== '' ? (float) $__chargeBonus : 0.0;
            $insert = $pdo->prepare('INSERT INTO Payment_report (id_user, id_order, time, price, payment_Status, Payment_Method, id_invoice, charge_bonus, discount_code, discount_amount, price_before_discount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $inserted = $insert->execute([$userId, $randomString, date('Y/m/d H:i:s'), $amount, 'Unpaid', Store::METHOD, $invoice, (int) $__chargeBonus, $chargeCode, $discountAmount, $beforeDiscount]);
            if (!$inserted) {
                sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
                return;
            }
            if ($context['checkout_id'] !== '') {
                \Faoxima\Orders\Checkout\Checkout::attachPayment($pdo, $context['checkout_id'], $randomString, Store::METHOD);
            }
            $result = Checkout::open($pdo, $gateway, $randomString, $userId, $amount);
            if (empty($result['ok']) && ($result['code'] ?? '') !== 'uncertain') {
                sendmessage($from_id, '❌ ' . (string) ($result['message'] ?? 'ساخت لینک پرداخت ناموفق بود.'), $keyboard, 'HTML');
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                return;
            }
            $view = BotRuntime::view($pdo, $randomString);
            if ($view === null) {
                sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
                return;
            }
            $message_id = sendmessage($from_id, $view['text'], $view['keyboard'], 'HTML');
            \Faoxima\Payments\Settlement\PendingInvoices::updatePaymentMessageId($message_id, $randomString);
        } catch (Throwable $e) {
            \Faoxima\Payments\Gateways\CustomGateway\Http::log('CUSTOM_GATEWAY_BOT_CREATE_FAILED', $e->getMessage(), ['user_id' => $userId]);
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'], $keyboard, 'HTML');
            return;
        } finally {
            try {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            } catch (Throwable $e) {
            }
        }

        return true;
    }
}
