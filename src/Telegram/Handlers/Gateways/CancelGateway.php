<?php

namespace Faoxima\Telegram\Handlers\Gateways;

/**
 * Handler stage. Inherited by value: $callback_query_id, $from_id, $message_id, $rxPgwMatch.
 * Inherited or exported by reference: none.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class CancelGateway
{
    public static function handle(
        $callback_query_id,
        $from_id,
        $message_id,
        $rxPgwMatch
    ) {
        global $pdo, $setting, $user;
        $method = (string) $rxPgwMatch[1];
        \Faoxima\Telegram\Support\OpenInvoiceNotice::handle(
            $pdo, $setting, $from_id, $message_id, $callback_query_id, (array) $user,
            'ask', (string) $rxPgwMatch[2], $method, \Faoxima\Telegram\Support\OpenInvoiceNotice::context((array) $user)
        );

    }
}
