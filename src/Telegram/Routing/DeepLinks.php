<?php

namespace Faoxima\Telegram\Routing;

final class DeepLinks
{
    public const MAX_PAYLOAD = 64;
    public const PREFIX = 'route_';
    public const PAYLOAD_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';
    public const TRANSACTION_RANGES = ['24h', '3d', '7d', '30d'];
    private const PANEL_ROUTES = ['categories', 'products', 'category', 'product'];

    public static function areas(): array
    {
        return [
            'navigation' => 'ناوبری',
            'store' => 'فروشگاه',
            'services' => 'سرویس‌ها',
            'wallet' => 'کیف پول',
            'support' => 'پشتیبانی',
            'help' => 'آموزش و راهنما',
            'other' => 'سایر',
        ];
    }

    public static function fixed(): array
    {
        return [
            'start' => ['area' => 'navigation', 'label' => 'منوی اصلی و دکمه‌های آن', 'command' => '/start', 'payload' => ''],
            'buy' => ['area' => 'store', 'label' => 'شروع خرید سرویس', 'command' => '/buy', 'payload' => 'buy', 'text' => 'buy', 'feature' => 'kb:text_sell'],
            'categories' => ['area' => 'store', 'label' => 'مرور دسته‌بندی‌ها', 'command' => '/categories', 'payload' => 'route_categories', 'feature' => 'kb:text_sell', 'entry' => 'catalog'],
            'products' => ['area' => 'store', 'label' => 'مرور محصولات', 'command' => '/products', 'payload' => 'route_products', 'feature' => 'kb:text_sell', 'entry' => 'catalog'],
            'tariffs' => ['area' => 'store', 'label' => 'تعرفه اشتراک‌ها', 'command' => '/tariffs', 'payload' => 'route_tariffs', 'datain' => 'Tariff_list'],
            'services' => ['area' => 'services', 'label' => 'سرویس‌های من', 'command' => '/services', 'payload' => 'route_services', 'text' => '/services'],
            'renew' => ['area' => 'services', 'label' => 'انتخاب سرویس برای تمدید', 'command' => '/renew', 'payload' => 'route_renew', 'datain' => 'extendbtn'],
            'test' => ['area' => 'services', 'label' => 'اکانت تست', 'command' => '/test', 'payload' => 'usertest', 'text' => 'usertest', 'feature' => 'kb:text_usertest'],
            'wallet' => ['area' => 'wallet', 'label' => 'کیف پول و موجودی', 'command' => '/wallet', 'payload' => 'route_wallet', 'text' => '/wallet'],
            'topup' => ['area' => 'wallet', 'label' => 'افزایش موجودی کیف پول', 'command' => '/topup', 'payload' => 'route_topup', 'datain' => 'Add_Balance'],
            'gift_code' => ['area' => 'wallet', 'label' => 'ورود کد هدیه', 'command' => '/gift_code', 'payload' => 'route_gift_code', 'datain' => 'Discount'],
            'transactions' => ['area' => 'wallet', 'label' => 'تراکنش‌های من', 'command' => '/transactions', 'payload' => 'route_transactions', 'datain' => 'MyTransactions'],
            'pending_payments' => ['area' => 'wallet', 'label' => 'پرداخت‌های در انتظار', 'command' => '/pending_payments', 'payload' => 'route_pending_payments', 'datain' => 'tpc_list'],
            'transfer_balance' => ['area' => 'wallet', 'label' => 'انتقال موجودی', 'command' => '/transfer_balance', 'payload' => 'route_transfer_balance', 'datain' => 'TransferBalance'],
            'pending_receipts' => ['area' => 'wallet', 'label' => 'رسیدهای در انتظار مینی‌اپ', 'command' => '/pending_receipts', 'payload' => 'route_pending_receipts', 'datain' => 'my_miniapp_pending'],
            'recheck_crypto' => ['area' => 'wallet', 'label' => 'بررسی مجدد هش کریپتو', 'command' => '/recheck_crypto', 'payload' => 'route_recheck_crypto', 'datain' => 'recheckcrypto', 'feature' => 'crypto'],
            'support' => ['area' => 'support', 'label' => 'منوی پشتیبانی', 'command' => '/support', 'payload' => 'route_support', 'text' => '/support', 'feature' => 'kb:text_support'],
            'tickets' => ['area' => 'support', 'label' => 'تیکت‌های من', 'command' => '/tickets', 'payload' => 'route_tickets', 'datain' => 'supporttickets'],
            'new_ticket' => ['area' => 'support', 'label' => 'ثبت تیکت جدید', 'command' => '/new_ticket', 'payload' => 'route_new_ticket', 'datain' => 'ticketnew'],
            'help' => ['area' => 'help', 'label' => 'منوی آموزش', 'command' => '/help', 'payload' => 'help', 'text' => '/help', 'feature' => 'kb:text_help'],
            'referral' => ['area' => 'other', 'label' => 'زیرمجموعه‌گیری', 'command' => '/referral', 'payload' => 'route_referral', 'datain' => 'affiliatesbtn', 'feature' => 'affiliates'],
            'wheel' => ['area' => 'other', 'label' => 'گردونه شانس', 'command' => '/wheel', 'aliases' => ['/gift'], 'payload' => 'route_wheel', 'datain' => 'wheel_luck', 'feature' => 'kb:text_wheel_luck'],
            'agent' => ['area' => 'other', 'label' => 'درخواست نمایندگی', 'command' => '/agent', 'payload' => 'route_agent', 'datain' => 'requestagent', 'feature' => 'agent'],
        ];
    }

    public static function parametric(): array
    {
        return [
            'category' => ['area' => 'store', 'label' => 'یک دسته‌بندی مشخص', 'pattern' => '/^route_category_([0-9]{1,10})$/', 'format' => 'route_category_%s', 'picker' => 'category', 'feature' => 'kb:text_sell'],
            'product' => ['area' => 'store', 'label' => 'یک محصول مشخص', 'pattern' => '/^route_product_([0-9]{1,10})$/', 'format' => 'route_product_%s', 'picker' => 'product', 'feature' => 'kb:text_sell'],
            'help_topic' => ['area' => 'help', 'label' => 'یک آموزش مشخص', 'pattern' => '/^route_help_topic_([0-9]{1,10})$/', 'format' => 'route_help_topic_%s', 'picker' => 'help_topic', 'feature' => 'kb:text_help'],
            'ticket_department' => ['area' => 'support', 'label' => 'ثبت تیکت برای یک دپارتمان', 'pattern' => '/^route_ticket_department_([0-9]{1,10})$/', 'format' => 'route_ticket_department_%s', 'picker' => 'department'],
            'transactions_range' => ['area' => 'wallet', 'label' => 'تراکنش‌ها در یک بازه زمانی', 'pattern' => '/^route_transactions_(24h|3d|7d|30d)$/', 'format' => 'route_transactions_%s', 'picker' => 'range'],
            'renew_service' => ['area' => 'services', 'label' => 'تمدید یک سرویس', 'pattern' => '/^route_renew_([A-Za-z0-9]{1,48})$/', 'format' => 'route_renew_%s', 'picker' => null],
            'payment' => ['area' => 'wallet', 'label' => 'پیگیری یک پرداخت', 'pattern' => '/^route_payment_([A-Za-z0-9]{1,48})$/', 'format' => 'route_payment_%s', 'picker' => null],
            'ticket' => ['area' => 'support', 'label' => 'مشاهده یک تیکت', 'pattern' => '/^route_ticket_([A-Za-z0-9]{1,48})$/', 'format' => 'route_ticket_%s', 'picker' => null],
        ];
    }

    public static function fromPayload($payload): ?array
    {
        $payload = trim((string) $payload);
        if ($payload === '' || !preg_match(self::PAYLOAD_PATTERN, $payload)) {
            return null;
        }
        if (preg_match('/^(route_(?:categories|products|category_[0-9]{1,10}|product_[0-9]{1,10}))_panel_([1-9][0-9]{0,9})(?:_days_(0|[1-9][0-9]{0,9}))?$/D', $payload, $scope)) {
            $route = self::fromPayload($scope[1]);
            if ($route === null || (isset($scope[3]) && $route['id'] !== 'products')) {
                return null;
            }
            return $route + ['panel' => $scope[2], 'days' => $scope[3] ?? null];
        }
        foreach (self::fixed() as $id => $definition) {
            if ($definition['payload'] !== '' && $definition['payload'] === $payload) {
                return ['id' => $id, 'params' => []];
            }
        }
        if (strpos($payload, self::PREFIX) !== 0) {
            return null;
        }
        foreach (self::parametric() as $id => $definition) {
            if (preg_match($definition['pattern'], $payload, $matches)) {
                return ['id' => $id, 'params' => array_slice($matches, 1)];
            }
        }
        return null;
    }

    public static function fromCommand($text): ?array
    {
        $text = trim((string) $text);
        if ($text === '' || $text[0] !== '/' || preg_match('/\s/', $text)) {
            return null;
        }
        $command = strtolower((string) preg_replace('/@[A-Za-z0-9_]+$/', '', $text));
        if ($command === '/start') {
            return null;
        }
        foreach (self::fixed() as $id => $definition) {
            if (($definition['command'] ?? null) === $command || in_array($command, $definition['aliases'] ?? [], true)) {
                return ['id' => $id, 'params' => []];
            }
        }
        return null;
    }

    public static function payloadFor(string $id, array $params = []): ?string
    {
        $fixed = self::fixed();
        if (isset($fixed[$id])) {
            return $fixed[$id]['payload'];
        }
        $parametric = self::parametric();
        if (!isset($parametric[$id])) {
            return null;
        }
        $payload = vsprintf($parametric[$id]['format'], array_map('strval', $params));
        $route = self::fromPayload($payload);
        return $route !== null && $route['id'] === $id ? $payload : null;
    }

    public static function link($botUsername, ?string $payload): string
    {
        $url = 'https://t.me/' . ltrim(trim((string) $botUsername), '@');
        return ($payload === null || $payload === '') ? $url : $url . '?start=' . $payload;
    }

    public static function payloadForRoute(array $route): ?string
    {
        $payload = self::payloadFor($route['id'], $route['params'] ?? []);
        if ($payload === null || !isset($route['panel'])) {
            return $payload;
        }
        $payload .= '_panel_' . $route['panel'];
        if (isset($route['days'])) {
            $payload .= '_days_' . $route['days'];
        }
        return self::fromPayload($payload) !== null ? $payload : null;
    }

    public static function personalLink(string $id, $ref): ?string
    {
        $bot = trim((string) ($GLOBALS['usernamebot'] ?? ''));
        $payload = in_array($id, ['renew_service', 'payment', 'ticket'], true) ? self::payloadFor($id, [(string) $ref]) : null;
        return $bot === '' || $payload === null ? null : self::link($bot, $payload);
    }

    public static function personalRow(string $id, $ref, string $textKey, string $fallback): array
    {
        $link = self::personalLink($id, $ref);
        if ($link === null) {
            return [];
        }
        return [['text' => (string) \Faoxima\Telegram\Support\Texts::faoxima_textbot_get($textKey, $fallback), 'url' => $link]];
    }

    public static function fromUrl($url, $botUsername): ?array
    {
        $parts = parse_url(trim((string) $url));
        $name = strtolower(ltrim(trim((string) $botUsername), '@'));
        if (!is_array($parts) || $name === '' || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }
        if (!in_array(strtolower((string) ($parts['host'] ?? '')), ['t.me', 'telegram.me'], true)) {
            return null;
        }
        if (strtolower(trim((string) ($parts['path'] ?? ''), '/')) !== $name) {
            return null;
        }
        parse_str((string) ($parts['query'] ?? ''), $query);
        $start = $query['start'] ?? '';
        return is_string($start) && $start !== '' ? self::fromPayload($start) : null;
    }

    public static function catalog(): array
    {
        $areas = self::areas();
        $items = [];
        foreach (self::fixed() as $id => $definition) {
            $items[] = [
                'id' => $id,
                'kind' => 'fixed',
                'area' => $definition['area'],
                'area_label' => $areas[$definition['area']],
                'label' => $definition['label'],
                'command' => $definition['command'],
                'aliases' => $definition['aliases'] ?? [],
                'payload' => $definition['payload'],
                'picker' => null,
                'panel' => in_array($id, self::PANEL_ROUTES, true),
                'duration' => $id === 'products',
            ];
        }
        foreach (self::parametric() as $id => $definition) {
            if ($definition['picker'] === null) {
                continue;
            }
            $items[] = [
                'id' => $id,
                'kind' => 'param',
                'area' => $definition['area'],
                'area_label' => $areas[$definition['area']],
                'label' => $definition['label'],
                'command' => null,
                'aliases' => [],
                'payload' => null,
                'picker' => $definition['picker'],
                'format' => $definition['format'],
                'panel' => in_array($id, self::PANEL_ROUTES, true),
            ];
        }
        return $items;
    }
}
