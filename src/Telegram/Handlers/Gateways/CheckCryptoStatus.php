<?php

namespace Faoxima\Telegram\Handlers\Gateways;

use Faoxima\Payments\Crypto\CryptoClaims;
use Faoxima\Payments\Crypto\CryptoVerification;
use Faoxima\Telegram\Support\MessageTemplates;

final class CheckCryptoStatus
{
    public static function handle(
        $callback_query_id,
        $datain,
        $from_id,
        $keyboard
    ) {
        if (!preg_match('/^cryptochk_([A-Za-z0-9_\-]+)$/', (string) $datain, $ccm)) {
            return true;
        }
        $orderId = (string) $ccm[1];
        $result = CryptoVerification::checkStatus($orderId, (string) $from_id, 'bot');
        $answer = static function (string $text, bool $alert) use ($callback_query_id) {
            if (!empty($callback_query_id) && function_exists('telegram')) {
                telegram('answerCallbackQuery', [
                    'callback_query_id' => $callback_query_id,
                    'text' => mb_substr($text, 0, 190),
                    'show_alert' => $alert,
                    'cache_time' => 0,
                ]);
            }
        };

        if (empty($result['ok'])) {
            $answer(CryptoVerification::reasonText((string) ($result['reason'] ?? 'order-not-found')), true);
            return;
        }
        if (!empty($result['throttled'])) {
            $answer(strip_tags(MessageTemplates::plain('payment_crypto_status_throttled', ['seconds' => (string) ($result['retry_after'] ?? 1)])), false);
            return;
        }

        $state = (string) ($result['state'] ?? '');
        $order = CryptoClaims::orderRow($orderId);
        $vars = ['order_id' => $orderId, 'hash' => (string) ($order['crypto_tx_hash'] ?? '')];
        if ($state === 'paid') {
            $answer(strip_tags(MessageTemplates::plain('payment_crypto_hash_paid', $vars)), false);
            sendmessage($from_id, MessageTemplates::get('payment_crypto_hash_paid', $vars), $keyboard, 'HTML');
        } elseif ($state === 'under_admin_review') {
            $answer('🕵️ ' . CryptoVerification::reasonText('review'), true);
            sendmessage($from_id, MessageTemplates::get('payment_crypto_hash_review', $vars), $keyboard, 'HTML');
        } elseif ($state === 'checking') {
            $answer(CryptoVerification::reasonText('pending'), false);
        } elseif ($state === 'expired' || $state === 'cancelled') {
            $answer(CryptoVerification::reasonText('order-not-pending'), true);
        } else {
            $answer(strip_tags(MessageTemplates::plain('payment_crypto_status_waiting', ['order_id' => $orderId])), false);
        }

        return true;
    }
}
