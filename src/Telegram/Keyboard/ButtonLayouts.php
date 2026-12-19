<?php

namespace Faoxima\Telegram\Keyboard;

use Throwable;

final class ButtonLayouts
{
    public const SETTING = 'keyboard_button_layouts';
    public const LEGACY_COLUMN = 'keyboard_button_layouts';
    public const FORMAT = 1;
    private const MAX_ROWS = 40;

    private const KEYBOARDS = [
        'service' => [
            'items' => ['updateinfo', 'linksub', 'config', 'extend', 'changelink', 'removeservice', 'changenameconfig', 'Extra_volume', 'Extra_time', 'changestatus', 'transfor', 'change-location', 'ekhtelal', 'remna_usage', 'remna_picker', 'backorder'],
            'max' => 3,
        ],
        'config_columns' => ['items' => ['download', 'protocol', 'name'], 'max' => 3, 'single_row' => true, 'complete' => true],
        'config_footer' => ['items' => ['download_all', 'back'], 'max' => 2],
        'tx_ranges' => ['items' => ['tx_24h', 'tx_3d', 'tx_7d', 'tx_30d', 'tx_back'], 'max' => 3],
        'wallet_amounts' => ['items' => ['rw_custom', 'account_back'], 'pattern' => '/^rw_pick_[1-9][0-9]{0,11}$/', 'max' => 3],
        'wallet_transfer' => ['items' => ['transferbal_confirm', 'transferbal_cancel'], 'max' => 2],
        'checkout_choice' => ['items' => ['ck_use_wallet', 'ck_pay_external', 'ck_cancel'], 'max' => 3],
        'checkout_summary' => ['items' => ['ck_confirm', 'ck_change', 'ck_cancel'], 'max' => 3],
        'purchase_confirm' => ['items' => ['confirm_pay', 'confirm_discount', 'confirm_back'], 'max' => 3],
        'crypto_currency' => ['items' => ['TRX', 'TON', 'USDT_TRC20', 'USDT_TON'], 'pattern' => '/\A[A-Z][A-Z0-9_]{1,24}\z/', 'max' => 2],
        'crypto_invoice' => ['items' => ['copy_wallet', 'copy_amount', 'copy_memo', 'paid_submit', 'invoice_back'], 'max' => 3],
        'wallet_discount_choice' => ['items' => ['has_discount', 'no_discount'], 'max' => 2],
        'purchase_discounted' => ['items' => ['pay', 'back'], 'max' => 2],
        'phone_request' => ['items' => ['send_phone', 'back'], 'max' => 2],
        'username_prompt' => ['items' => ['random', 'back'], 'max' => 2],
        'renewal_confirm' => ['items' => ['confirm', 'discount', 'back'], 'max' => 3],
        'channel_join' => ['items' => ['channels', 'confirm'], 'blocks' => ['channels'], 'max' => 1],
        'help_topics' => ['items' => ['topics', 'back'], 'blocks' => ['topics'], 'max' => 1],
        'service_dispute_confirm' => ['items' => ['confirm', 'back'], 'max' => 2],
        'service_location_confirm' => ['items' => ['confirm', 'back'], 'max' => 2],
        'service_status_confirm' => ['items' => ['confirm', 'back'], 'max' => 2],
        'service_link_confirm' => ['items' => ['confirm', 'back'], 'max' => 2],
        'extra_volume_confirm' => ['items' => ['confirm', 'discount'], 'max' => 2],
        'extra_time_confirm' => ['items' => ['confirm', 'discount'], 'max' => 2],
        'subscription_info' => [
            'items' => ['field_username', 'field_Status', 'field_expirationDate', 'field_daysleft', 'field_LastTraffic', 'field_usedtraffic', 'field_RemainingVolume', 'extend', 'volume'],
            'blocks' => ['field_username', 'field_Status', 'field_expirationDate', 'field_daysleft', 'field_LastTraffic', 'field_usedtraffic', 'field_RemainingVolume'],
            'max' => 2,
        ],
        'services_home' => ['items' => ['panels', 'lookup', 'search', 'back_main'], 'blocks' => ['panels'], 'max' => 2],
        'services_products' => ['items' => ['products', 'back', 'back_main'], 'blocks' => ['products'], 'max' => 2],
        'services_results' => ['items' => ['services', 'pagination', 'search', 'lookup', 'back', 'back_main'], 'blocks' => ['services', 'pagination'], 'max' => 2],
        'ticket_media_choice' => ['items' => ['yes', 'no', 'cancel'], 'max' => 3],
        'ticket_media_count' => ['items' => ['count_1', 'count_2', 'count_3', 'count_4', 'count_5', 'cancel'], 'max' => 5],
        'ticket_list' => ['items' => ['tickets', 'new', 'back'], 'blocks' => ['tickets'], 'max' => 2],
        'ticket_detail' => ['items' => ['media', 'message', 'close', 'back'], 'max' => 3],
        'crypto_receipt_photo' => ['items' => ['skip_photo', 'cancel'], 'max' => 2],
        'crypto_manual_detail' => ['items' => ['resubmit', 'back'], 'max' => 2],
        'verified_card_choice' => ['items' => ['cards', 'new', 'cancel'], 'blocks' => ['cards'], 'max' => 2],
        'card_payment' => ['items' => ['copy_card', 'copy_amount', 'copy_card_2', 'send_receipt', 'cancel'], 'max' => 3],
        'card_invoice_notice' => ['items' => ['resume', 'cancel'], 'max' => 2],
        'tonpay_page' => ['items' => ['copy_card', 'copy_amount', 'change_card', 'refund_card', 'check_status', 'send_receipt', 'cancel_transaction', 'back_main'], 'max' => 3],
        'tonpay_page_remaining' => ['items' => ['copy_card', 'copy_amount', 'refund_card', 'check_status', 'send_receipt', 'cancel_transaction', 'back_main'], 'max' => 3],
        'tonpay_cancel_confirm' => ['items' => ['approve', 'back'], 'max' => 2],
        'tonpay_followup' => ['items' => ['view_details', 'support', 'pending_list'], 'max' => 2, 'retired' => 'follow_link'],
        'atlaspay_page' => ['items' => ['pay_link', 'copy_card', 'copy_amount', 'check_status', 'send_receipt', 'cancel_transaction', 'back_main'], 'max' => 3],
        'atlaspay_cancel_confirm' => ['items' => ['approve', 'back'], 'max' => 2],
        'atlaspay_followup' => ['items' => ['view_details', 'support', 'pending_list'], 'max' => 2, 'retired' => 'follow_link'],
        'cron_renewal_notice' => ['items' => ['extend'], 'max' => 2, 'retired' => 'link'],
        'blufox_page' => ['items' => ['copy_card', 'copy_amount', 'check_status', 'send_receipt', 'cancel_transaction'], 'max' => 3, 'retired' => 'follow_link'],
        'blufox_cancel_confirm' => ['items' => ['cancel_confirm_approve', 'cancel_confirm_back'], 'max' => 2],
        'rialit_followup' => ['items' => ['continue_link', 'check_status', 'cancel_transaction', 'pending_list'], 'max' => 3, 'retired' => 'follow_link'],
        'tetraminator_followup' => ['items' => ['continue_link', 'check_status', 'cancel_transaction', 'pending_list'], 'max' => 3, 'retired' => 'follow_link'],
        'rialit_cancel_confirm' => ['items' => ['cancel_confirm_approve', 'cancel_confirm_back'], 'max' => 2],
        'tetraminator_cancel_confirm' => ['items' => ['cancel_confirm_approve', 'cancel_confirm_back'], 'max' => 2],
        'rialit_retry' => ['items' => ['retry', 'back_account'], 'max' => 2],
        'tetraminator_retry' => ['items' => ['retry', 'back_account'], 'max' => 2],
        'gateway_pending_notice' => ['items' => ['pending_cancel', 'back_main'], 'max' => 2],
        'gateway_retry_notice' => ['items' => ['retry', 'back_main'], 'max' => 2],
        'gateway_pending_list' => ['items' => ['invoices', 'back_account'], 'blocks' => ['invoices'], 'max' => 1],
        'tonpay_pending_actions' => ['items' => ['list_view', 'list_receipt', 'list_refund', 'list_cancel'], 'max' => 4],
        'atlaspay_pending_actions' => ['items' => ['list_view', 'list_receipt', 'list_cancel'], 'max' => 3],
    ];

    public static function keyboards(): array
    {
        return array_keys(self::KEYBOARDS);
    }

    public static function has(string $keyboard): bool
    {
        return isset(self::KEYBOARDS[$keyboard]);
    }

    public static function maxPerRow(string $keyboard): int
    {
        return (int) (self::KEYBOARDS[$keyboard]['max'] ?? 1);
    }

    public static function singleRow(string $keyboard): bool
    {
        return !empty(self::KEYBOARDS[$keyboard]['single_row']);
    }

    public static function isBlock(string $keyboard, string $id): bool
    {
        return in_array($id, self::KEYBOARDS[$keyboard]['blocks'] ?? [], true);
    }

    public static function allows(string $keyboard, string $id): bool
    {
        $definition = self::KEYBOARDS[$keyboard] ?? null;
        if ($definition === null) {
            return false;
        }
        if (in_array($id, $definition['items'], true)) {
            return true;
        }
        return isset($definition['pattern']) && preg_match($definition['pattern'], $id) === 1;
    }

    public static function normalize(string $keyboard, $rows): ?array
    {
        return self::normalizeRows($keyboard, $rows, null);
    }

    private static function normalizeRows(string $keyboard, $rows, ?string $retired): ?array
    {
        $definition = self::KEYBOARDS[$keyboard] ?? null;
        if ($definition === null || !is_array($rows) || !array_is_list($rows) || $rows === [] || count($rows) > self::MAX_ROWS) {
            return null;
        }
        if (!empty($definition['single_row']) && count($rows) !== 1) {
            return null;
        }
        $seen = [];
        $normalized = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || $row === [] || count($row) > (int) $definition['max']) {
                return null;
            }
            $clean = [];
            foreach ($row as $id) {
                if (!is_string($id) || isset($seen[$id]) || ($id !== $retired && !self::allows($keyboard, $id)) || (count($row) > 1 && self::isBlock($keyboard, $id))) {
                    return null;
                }
                $seen[$id] = true;
                if ($id !== $retired) {
                    $clean[] = $id;
                }
            }
            if ($clean !== []) {
                $normalized[] = $clean;
            }
        }
        if (!empty($definition['complete'])) {
            foreach ($definition['items'] as $id) {
                if (!isset($seen[$id])) {
                    return null;
                }
            }
        }
        return $normalized === [] ? null : $normalized;
    }

    public static function decode($raw): array
    {
        $state = ['epoch' => 0, 'layouts' => []];
        if (!is_string($raw) || trim($raw) === '') {
            return $state;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || ($decoded['format'] ?? null) !== self::FORMAT) {
            return $state;
        }
        if (is_int($decoded['epoch'] ?? null) && $decoded['epoch'] >= 0) {
            $state['epoch'] = $decoded['epoch'];
        }
        if (isset($decoded['layouts']) && is_array($decoded['layouts'])) {
            foreach ($decoded['layouts'] as $keyboard => $rows) {
                $normalized = is_string($keyboard) ? self::normalizeRows($keyboard, $rows, self::KEYBOARDS[$keyboard]['retired'] ?? null) : null;
                if ($normalized !== null) {
                    $state['layouts'][$keyboard] = $normalized;
                }
            }
        }
        return $state;
    }

    public static function encode(array $state): string
    {
        $layouts = [];
        foreach (($state['layouts'] ?? []) as $keyboard => $rows) {
            $normalized = is_string($keyboard) ? self::normalize($keyboard, $rows) : null;
            if ($normalized !== null) {
                $layouts[$keyboard] = $normalized;
            }
        }
        return (string) json_encode([
            'format' => self::FORMAT,
            'epoch' => max(0, (int) ($state['epoch'] ?? 0)),
            'layouts' => $layouts === [] ? new \stdClass() : $layouts,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function saved(string $keyboard): ?array
    {
        if (!isset(self::KEYBOARDS[$keyboard])) {
            return null;
        }
        try {
            if (!\Faoxima\Core\Database\Db::runtimeReady()) {
                return null;
            }
            $raw = \Faoxima\Core\Database\Db::getPaySettingValue(self::SETTING);
            if ($raw === null) {
                $row = \Faoxima\Core\Database\Db::select('setting', '*', null, null, 'select');
                $raw = is_array($row) ? ($row[self::LEGACY_COLUMN] ?? null) : null;
            }
        } catch (Throwable $e) {
            error_log('[ButtonLayouts] ' . $e->getMessage());
            return null;
        }
        return self::decode($raw)['layouts'][$keyboard] ?? null;
    }

    public static function arrangeIds(array $available, array $defaultRows, ?array $saved): array
    {
        $availableSet = [];
        foreach ($available as $id) {
            $availableSet[(string) $id] = true;
        }
        $rank = [];
        $default = [];
        foreach ($defaultRows as $row) {
            $clean = [];
            foreach ((array) $row as $id) {
                $id = (string) $id;
                if (isset($availableSet[$id]) && !isset($rank[$id])) {
                    $rank[$id] = count($rank);
                    $clean[] = $id;
                }
            }
            if ($clean !== []) {
                $default[] = $clean;
            }
        }
        foreach (array_keys($availableSet) as $id) {
            $id = (string) $id;
            if (!isset($rank[$id])) {
                $rank[$id] = count($rank);
                $default[] = [$id];
            }
        }
        if ($saved === null) {
            return $default;
        }
        $rows = [];
        $placed = [];
        foreach ($saved as $row) {
            $clean = [];
            foreach ((array) $row as $id) {
                $id = (string) $id;
                if (isset($availableSet[$id]) && !isset($placed[$id])) {
                    $placed[$id] = true;
                    $clean[] = $id;
                }
            }
            if ($clean !== []) {
                $rows[] = $clean;
            }
        }
        foreach ($default as $row) {
            $missing = [];
            foreach ($row as $id) {
                if (!isset($placed[$id])) {
                    $missing[] = $id;
                }
            }
            if ($missing === []) {
                continue;
            }
            array_splice($rows, self::insertionIndex($rows, $rank, $rank[$missing[0]]), 0, [$missing]);
            foreach ($missing as $id) {
                $placed[$id] = true;
            }
        }
        return $rows;
    }

    public static function arrange(string $keyboard, array $buttons, array $defaultRows): array
    {
        $ids = [];
        foreach (array_keys($buttons) as $id) {
            $ids[] = (string) $id;
        }
        $rows = [];
        foreach (self::arrangeIds($ids, $defaultRows, self::saved($keyboard)) as $row) {
            if (count($row) === 1 && self::isBlock($keyboard, $row[0])) {
                foreach ((array) $buttons[$row[0]] as $blockRow) {
                    if (is_array($blockRow) && $blockRow !== []) {
                        $rows[] = array_values($blockRow);
                    }
                }
                continue;
            }
            $line = [];
            foreach ($row as $id) {
                $line[] = $buttons[$id];
            }
            $rows[] = $line;
        }
        return $rows;
    }

    public static function columnOrder(): array
    {
        $saved = self::saved('config_columns');
        return $saved[0] ?? ['download', 'protocol', 'name'];
    }

    private static function insertionIndex(array $rows, array $rank, int $target): int
    {
        $before = null;
        $beforeRank = -1;
        $after = null;
        $afterRank = PHP_INT_MAX;
        foreach ($rows as $index => $row) {
            foreach ($row as $id) {
                $position = $rank[$id] ?? null;
                if ($position === null) {
                    continue;
                }
                if ($position < $target && $position > $beforeRank) {
                    $beforeRank = $position;
                    $before = $index;
                }
                if ($position > $target && $position < $afterRank) {
                    $afterRank = $position;
                    $after = $index;
                }
            }
        }
        if ($before !== null) {
            return $before + 1;
        }
        return $after ?? count($rows);
    }
}
