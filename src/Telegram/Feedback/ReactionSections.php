<?php

namespace Faoxima\Telegram\Feedback;

final class ReactionSections
{
    public const MAIN_MENU = 'main_menu';
    public const PURCHASE = 'purchase';
    public const SERVICES = 'services';
    public const DELIVERY = 'delivery';
    public const EXTEND = 'extend';
    public const TEST = 'test';
    public const WALLET = 'wallet';
    public const PAYMENT = 'payment';
    public const SUPPORT = 'support';
    public const HELP = 'help';
    public const REFERRAL = 'referral';
    public const WHEEL = 'wheel';

    private const LABELS = [
        self::MAIN_MENU => 'استارت و منوی اصلی',
        self::PURCHASE => 'خرید سرویس',
        self::SERVICES => 'سرویس‌های من',
        self::DELIVERY => 'تحویل کانفیگ',
        self::EXTEND => 'تمدید و بستهٔ اضافه',
        self::TEST => 'سرویس تست',
        self::WALLET => 'کیف پول و تراکنش‌ها',
        self::PAYMENT => 'پرداخت و رسید',
        self::SUPPORT => 'پشتیبانی و تیکت',
        self::HELP => 'راهنما و تعرفه‌ها',
        self::REFERRAL => 'معرفی دوستان و نمایندگی',
        self::WHEEL => 'گردونه و قرعه‌کشی',
    ];

    private const SCREEN_ROUTES = [
        self::MAIN_MENU => ['back', 'phone'],
        self::PURCHASE => [
            'purchase_note', 'purchase_start', 'purchase_panel', 'purchase_category', 'purchase_month', 'purchase_custom',
            'purchase_duration', 'purchase_username', 'purchase_product', 'purchase_discount_prompt', 'purchase_discount',
            'bulk_start', 'bulk_count', 'bulk_panel', 'bulk_custom', 'bulk_duration', 'bulk_username', 'bulk_product',
        ],
        self::SERVICES => [
            'services', 'services_page', 'lookup_prompt', 'lookup_name', 'lookup_panel', 'service_detail', 'remove_auto',
            'remna_usage', 'remna_picker', 'service_status', 'rotate_link', 'location_start', 'location_select',
            'dispute_start', 'dispute_description', 'delete_prompt', 'delete_start', 'delete_description',
            'transfer_start', 'transfer_recipient', 'service_search', 'note_start', 'note_save',
        ],
        self::DELIVERY => ['info_qr', 'subscription', 'config_page', 'config_send', 'config_item'],
        self::EXTEND => [
            'renewal_list', 'renewal_next', 'renewal_previous', 'renewal_page', 'renewal_start', 'renewal_duration',
            'renewal_month', 'renewal_product', 'renewal_reservation', 'renewal_date', 'renewal_discount_prompt',
            'renewal_discount', 'traffic_start', 'traffic_amount', 'traffic_discount_prompt', 'traffic_discount',
            'time_start', 'time_amount', 'time_discount_prompt', 'time_discount', 'legacy_traffic_start',
            'legacy_traffic_amount',
        ],
        self::TEST => ['trial_menu'],
        self::WALLET => ['wallet', 'transactions', 'transaction_range', 'recharge_start', 'recharge_preset', 'recharge_custom', 'discount_prompt', 'discount_code'],
        self::PAYMENT => [
            'miniapp_pending', 'tonpay_list', 'rialit_action', 'rialit_view', 'tetraminator_action',
            'tetraminator_check_active', 'tetraminator_view', 'atlaspay_action', 'tonpay_action', 'tonpay_receipt',
            'tonpay_refund', 'checkout_wallet', 'recharge_amount', 'recharge_no_discount', 'recharge_discount_prompt',
            'recharge_discount', 'recharge_payment', 'crypto_status', 'crypto_cancel', 'crypto_recheck', 'crypto_view',
            'crypto_resubmit', 'crypto_pick', 'crypto_amount', 'crypto_hash', 'crypto_photo', 'crypto_start',
            'crypto_receipt', 'card_start', 'card_select', 'card_photo', 'card_last_four', 'legacy_card',
        ],
        self::SUPPORT => [
            'support_menu', 'ticket_list', 'ticket_new', 'ticket_department', 'ticket_cancel', 'ticket_subject',
            'ticket_subject_invalid', 'ticket_text_only', 'ticket_media_choice', 'ticket_media_count',
            'ticket_media_invalid', 'ticket_collect', 'ticket_submit', 'ticket_body_invalid', 'ticket_open',
            'ticket_reply', 'ticket_album', 'ticket_close', 'user_response', 'user_message',
        ],
        self::HELP => ['help_menu', 'help_category', 'help_topic', 'faq', 'tariffs', 'close_list'],
        self::REFERRAL => ['referral', 'agent_panel', 'agent_name_prompt', 'agent_name', 'agent_start', 'agent_request'],
    ];

    private const OPERATION_ROUTES = [
        self::PURCHASE => ['purchase_confirm', 'bulk_confirm'],
        self::SERVICES => ['disable_service', 'remna_squad', 'rotate_confirm', 'location_confirm', 'dispute_confirm', 'delete_confirm', 'transfer_confirm'],
        self::EXTEND => ['renewal_confirm', 'traffic_confirm', 'time_confirm', 'legacy_traffic_confirm'],
        self::TEST => ['trial'],
        self::REFERRAL => ['referral_gift'],
        self::WHEEL => ['prize_wheel'],
    ];

    private const HANDLER_SECTIONS = [
        'WalletTransfer' => ['section' => self::WALLET, 'operations' => ['transfer_confirm']],
    ];

    public static function all(): array
    {
        return array_keys(self::LABELS);
    }

    public static function label(string $section): string
    {
        return self::LABELS[$section] ?? '';
    }

    public static function exists(string $section): bool
    {
        return isset(self::LABELS[$section]);
    }

    public static function forRoute(string $route, ?string $handler = null): ?array
    {
        $override = self::HANDLER_SECTIONS[(string) $handler] ?? null;
        if ($override !== null) {
            return ['section' => $override['section'], 'screen' => !in_array($route, $override['operations'], true)];
        }
        foreach ([true => self::SCREEN_ROUTES, false => self::OPERATION_ROUTES] as $screen => $table) {
            foreach ($table as $section => $routes) {
                if (in_array($route, $routes, true)) {
                    return ['section' => $section, 'screen' => (bool) $screen];
                }
            }
        }
        return null;
    }
}
