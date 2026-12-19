<?php

namespace Faoxima\Telegram\Handlers\Gateways;

/**
 * Handler stage. Inherited by value: $dcm, $from_id, $keyboard, $message_id.
 * Inherited or exported by reference: $pdo, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class CancelCrypto
{
    public static function handle(
        $dcm,
        $from_id,
        $keyboard,
        $message_id,
        &$pdo,
        &$stmt
    ) {
        global $callback_query_id, $setting, $user;
        \Faoxima\Telegram\Support\OpenInvoiceNotice::handle(
            $pdo, $setting, $from_id, $message_id, $callback_query_id, (array) $user, 'ask', (string) $dcm[1], separatePrompt: true
        );

    }
}
