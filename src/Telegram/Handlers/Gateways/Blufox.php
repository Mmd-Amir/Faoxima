<?php

namespace Faoxima\Telegram\Handlers\Gateways;

use PDO;

final class Blufox
{
    public static function handle(
        $__chargeBonus,
        $from_id,
        $keyboard,
        &$message_id,
        $pdo,
        &$randomString,
        $textbotlang,
        $user
    ) {
        if (!($pdo instanceof PDO)) {
            sendmessage($from_id, $textbotlang['users']['Balance']['errorLinkPayment'] ?? '❌ خطا در ساخت پرداخت', $keyboard, 'HTML');
            return;
        }
        if (\Faoxima\Payments\Gateways\Blufox\PaymentOrders::unavailableReason($pdo) === 'disabled') {
            sendmessage($from_id, \Faoxima\Payments\Gateways\Blufox\BotRuntime::createReason('disabled', []), $keyboard, 'HTML');
            return;
        }
        deletemessage($from_id, $message_id);
        $orderId = \Faoxima\Payments\Gateways\Blufox\BotRuntime::startInvoice($pdo, $from_id, is_array($user) ? $user : [], (int) $__chargeBonus, $keyboard);
        if ($orderId === null) {
            return;
        }
        $randomString = $orderId;
        return true;
    }
}
