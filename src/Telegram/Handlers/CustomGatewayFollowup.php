<?php

namespace Faoxima\Telegram\Handlers;

use Faoxima\Payments\Gateways\CustomGateway\BotRuntime;
use Faoxima\Payments\Gateways\CustomGateway\Store;
use Faoxima\Payments\Gateways\CustomGateway\Verification;
use PDO;

final class CustomGatewayFollowup
{
    public static function handle($callback_query_id, $datain, $from_id, $message_id, $pdo, $setting)
    {
        if (!preg_match('/^cgw_(view|chk|can|cny)_([A-Za-z0-9_\-]{1,64})$/D', (string) $datain, $match) || !($pdo instanceof PDO)) {
            return true;
        }
        [, $action, $orderId] = $match;
        $userId = (string) $from_id;
        $report = Store::report($pdo, $orderId);
        if ($report === null || (string) $report['id_user'] !== $userId || Store::attempt($pdo, $orderId) === null) {
            self::answer($callback_query_id, 'این پرداخت پیدا نشد.', true);
            return;
        }
        if ($action === 'chk' || $action === 'view') {
            Verification::pollThrottled($pdo, $setting, $orderId, $userId);
            self::render($pdo, $from_id, $message_id, $orderId);
            self::answer($callback_query_id, $action === 'chk' ? 'وضعیت پرداخت به‌روزرسانی شد.' : '');
            return;
        }
        if ($action === 'can') {
            $keyboard = json_encode(['inline_keyboard' => [
                [rx_payment_button('customgw', 'cancel_confirm_approve', ['text' => '✅ بله، انصراف می‌دهم', 'callback_data' => 'cgw_cny_' . $orderId])],
                [rx_payment_button('customgw', 'cancel_confirm_back', ['text' => '◀️ بازگشت', 'callback_data' => 'cgw_view_' . $orderId])],
            ]], JSON_UNESCAPED_UNICODE);
            Editmessagetext($from_id, $message_id, "❓ از این پرداخت انصراف می‌دهید؟\n\nاگر در صفحهٔ درگاه پرداخت کرده‌اید، انصراف ندهید؛ وضعیت را بررسی کنید.", $keyboard, 'HTML');
            self::answer($callback_query_id, '');
            return;
        }
        $result = \Faoxima\Payments\Settlement\InvoiceActions::cancel($pdo, $setting, $userId, $orderId);
        self::render($pdo, $from_id, $message_id, $orderId);
        self::answer($callback_query_id, (string) ($result['message'] ?? ''), $result['kind'] !== 'cancelled');
        return;
    }

    private static function render($pdo, $from_id, $message_id, string $orderId): void
    {
        $view = BotRuntime::view($pdo, $orderId);
        if ($view === null) {
            return;
        }
        Editmessagetext($from_id, $message_id, $view['text'], $view['keyboard'], 'HTML');
        \Faoxima\Payments\Settlement\PendingInvoices::updatePaymentMessageId(['ok' => true, 'result' => ['message_id' => $message_id]], $orderId);
    }

    private static function answer($callbackQueryId, string $text, bool $alert = false): void
    {
        if (empty($callbackQueryId) || !function_exists('telegram')) {
            return;
        }
        $payload = ['callback_query_id' => $callbackQueryId];
        if ($text !== '') {
            $payload['text'] = mb_substr($text, 0, 190);
            $payload['show_alert'] = $alert;
        }
        telegram('answerCallbackQuery', $payload);
    }
}
