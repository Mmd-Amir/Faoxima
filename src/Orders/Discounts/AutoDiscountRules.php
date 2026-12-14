<?php

namespace Faoxima\Orders\Discounts;

use PDO;
use Throwable;

final class AutoDiscountRules
{
    public const SECTIONS = [
        'buy' => 'خرید سرویس',
        'extend' => 'تمدید سرویس',
        'volume' => 'حجم اضافه',
        'time' => 'زمان اضافه',
    ];

    public const PLAN_SCOPES = [
        'both' => 'پلن‌های کاتالوگ و سرویس دلخواه',
        'catalog' => 'فقط پلن‌های کاتالوگ',
        'custom' => 'فقط سرویس دلخواه',
    ];

    public const BASES = [
        'total' => 'کل مبلغ سفارش',
        'data' => 'فقط هزینهٔ حجم (سرویس دلخواه و حجم اضافه)',
    ];

    public const MAX_MIN_VOLUME = 1000000;

    private static ?array $activeMemo = null;

    public static function ensureSchema(PDO $pdo): bool
    {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS auto_discount_rule (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(190) NOT NULL DEFAULT '',
                percent TINYINT UNSIGNED NOT NULL,
                sections VARCHAR(64) NOT NULL DEFAULT 'all',
                plan_scope VARCHAR(16) NOT NULL DEFAULT 'both',
                product_scope VARCHAR(16) NOT NULL DEFAULT 'all',
                products TEXT NULL,
                panel_scope VARCHAR(16) NOT NULL DEFAULT 'all',
                panels TEXT NULL,
                status TINYINT(1) NOT NULL DEFAULT 1,
                min_volume INT UNSIGNED NOT NULL DEFAULT 0,
                basis VARCHAR(8) NOT NULL DEFAULT 'total',
                created_at INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at INT UNSIGNED NOT NULL DEFAULT 0,
                KEY idx_auto_discount_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('[auto_discount] schema: ' . $e->getMessage());
            return false;
        }
        foreach ([['min_volume', 'INT UNSIGNED NOT NULL DEFAULT 0'], ['basis', "VARCHAR(8) NOT NULL DEFAULT 'total'"]] as [$column, $definition]) {
            if (ProductDiscount::columnExists($pdo, 'auto_discount_rule', $column)) {
                continue;
            }
            try {
                $pdo->exec("ALTER TABLE auto_discount_rule ADD COLUMN `{$column}` {$definition}");
            } catch (Throwable $e) {
                if (stripos($e->getMessage(), 'Duplicate column') === false) {
                    error_log('[auto_discount] schema: ' . $e->getMessage());
                    return false;
                }
            }
        }
        return true;
    }

    public static function parseVolume($raw): ?int
    {
        if (is_int($raw)) {
            $text = (string) $raw;
        } elseif (is_string($raw)) {
            $text = trim(strtr($raw, [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                ',' => '', '٬' => '', ' ' => '',
            ]));
            if ($text === '') {
                return 0;
            }
        } elseif ($raw === null) {
            return 0;
        } else {
            return null;
        }
        if (!preg_match('/^\d{1,7}$/', $text)) {
            return null;
        }
        $volume = (int) $text;
        return $volume <= self::MAX_MIN_VOLUME ? $volume : null;
    }

    public static function decode(array $row): array
    {
        $sections = array_values(array_filter(array_map('trim', explode(',', (string) ($row['sections'] ?? 'all')))));
        $products = json_decode((string) ($row['products'] ?? ''), true);
        $panels = json_decode((string) ($row['panels'] ?? ''), true);
        return [
            'id' => (int) ($row['id'] ?? 0),
            'title' => (string) ($row['title'] ?? ''),
            'percent' => (int) ($row['percent'] ?? 0),
            'sections' => $sections ?: ['all'],
            'plan_scope' => array_key_exists((string) ($row['plan_scope'] ?? ''), self::PLAN_SCOPES) ? (string) $row['plan_scope'] : 'both',
            'product_scope' => ($row['product_scope'] ?? 'all') === 'selected' ? 'selected' : 'all',
            'products' => is_array($products) ? array_values(array_unique(array_map('intval', $products))) : [],
            'panel_scope' => ($row['panel_scope'] ?? 'all') === 'selected' ? 'selected' : 'all',
            'panels' => is_array($panels) ? array_values(array_unique(array_map('strval', $panels))) : [],
            'status' => (int) ($row['status'] ?? 0) === 1,
            'min_volume' => max(0, (int) ($row['min_volume'] ?? 0)),
            'basis' => ($row['basis'] ?? '') === 'data' ? 'data' : 'total',
            'created_at' => (int) ($row['created_at'] ?? 0),
            'updated_at' => (int) ($row['updated_at'] ?? 0),
        ];
    }

    public static function all(PDO $pdo): array
    {
        if (!self::ensureSchema($pdo)) {
            return [];
        }
        $rows = $pdo->query('SELECT * FROM auto_discount_rule ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
        return array_map([self::class, 'decode'], $rows ?: []);
    }

    public static function active(): array
    {
        if (self::$activeMemo !== null) {
            return self::$activeMemo;
        }
        $pdo = \Faoxima\Orders\Pricing\ExchangePricing::fxPdo();
        $rules = [];
        if ($pdo instanceof PDO) {
            try {
                $stmt = $pdo->query('SELECT * FROM auto_discount_rule WHERE status = 1');
                foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                    $rule = self::decode($row);
                    if ($rule['percent'] >= ProductDiscount::MIN_PERCENT && $rule['percent'] <= ProductDiscount::MAX_PERCENT) {
                        $rules[] = $rule;
                    }
                }
            } catch (Throwable $e) {
                $rules = [];
            }
        }
        self::$activeMemo = $rules;
        return $rules;
    }

    public static function forget(): void
    {
        self::$activeMemo = null;
    }

    public static function matches(array $rule, string $section, string $kind, int $productId, string $panelCode, ?int $volume = null): bool
    {
        if (!in_array('all', $rule['sections'], true) && !in_array($section, $rule['sections'], true)) {
            return false;
        }
        $minVolume = (int) ($rule['min_volume'] ?? 0);
        if ($minVolume > 0 && ($volume === null || $volume < $minVolume)) {
            return false;
        }
        $panelMatch = $rule['panel_scope'] === 'all' || ($panelCode !== '' && in_array($panelCode, $rule['panels'], true));
        if ($section === 'volume' || $section === 'time') {
            return $panelMatch;
        }
        if ($kind === 'catalog') {
            if ($rule['plan_scope'] === 'custom') {
                return false;
            }
            return $rule['product_scope'] === 'all' || ($productId > 0 && in_array($productId, $rule['products'], true));
        }
        if ($rule['plan_scope'] === 'catalog') {
            return false;
        }
        return $panelMatch;
    }

    public static function bestPercent(string $section, string $kind, int $productId, string $panelCode): int
    {
        $best = 0;
        foreach (self::active() as $rule) {
            if (($rule['basis'] ?? 'total') !== 'total') {
                continue;
            }
            if ($rule['percent'] > $best && self::matches($rule, $section, $kind, $productId, $panelCode)) {
                $best = $rule['percent'];
            }
        }
        return $best;
    }

    public static function bestOffer(string $section, string $kind, int $productId, string $panelCode, ?int $volume, float $total, ?float $data): array
    {
        $best = ['percent' => 0, 'basis' => 'total', 'base' => 0.0, 'amount' => 0.0];
        foreach (self::active() as $rule) {
            if (!self::matches($rule, $section, $kind, $productId, $panelCode, $volume)) {
                continue;
            }
            $isData = ($rule['basis'] ?? 'total') === 'data';
            if ($isData && ($data === null || $data <= 0)) {
                continue;
            }
            $base = $isData ? min($data, $total) : $total;
            $amount = $base * $rule['percent'] / 100;
            if ($amount > $best['amount']) {
                $best = ['percent' => (int) $rule['percent'], 'basis' => $isData ? 'data' : 'total', 'base' => (float) $base, 'amount' => (float) $amount];
            }
        }
        return $best;
    }

    public static function normalizeInput(array $input, array $validProducts, array $validPanels): array
    {
        $errors = [];
        $percent = ProductDiscount::parsePercent($input['percent'] ?? null);
        if ($percent === null) {
            $errors[] = 'درصد تخفیف باید یک عدد صحیح بین ۱ تا ۹۹ باشد.';
        }
        $sections = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($input['sections'] ?? ''))))));
        if (in_array('all', $sections, true) || !$sections) {
            $sections = ['all'];
        } else {
            $sections = array_values(array_intersect($sections, array_keys(self::SECTIONS)));
            if (!$sections) {
                $errors[] = 'حداقل یک بخش را انتخاب کنید.';
            }
        }
        $planScope = (string) ($input['plan_scope'] ?? 'both');
        if (!array_key_exists($planScope, self::PLAN_SCOPES)) {
            $planScope = 'both';
        }
        $productScope = ($input['product_scope'] ?? 'all') === 'selected' ? 'selected' : 'all';
        $products = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($input['products'] ?? ''))))));
        $products = array_values(array_intersect($products, array_map('intval', $validProducts)));
        $panelScope = ($input['panel_scope'] ?? 'all') === 'selected' ? 'selected' : 'all';
        $panels = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($input['panels'] ?? ''))))));
        $panels = array_values(array_intersect($panels, array_map('strval', $validPanels)));
        $usesPlans = in_array('all', $sections, true) || in_array('buy', $sections, true) || in_array('extend', $sections, true);
        $usesCatalog = $usesPlans && $planScope !== 'custom';
        $usesPanels = in_array('all', $sections, true) || in_array('volume', $sections, true) || in_array('time', $sections, true) || ($usesPlans && $planScope !== 'catalog');
        if ($usesCatalog && $productScope === 'selected' && !$products) {
            $errors[] = 'حداقل یک محصول را برای پلن‌های کاتالوگ انتخاب کنید.';
        }
        if ($usesPanels && $panelScope === 'selected' && !$panels) {
            $errors[] = 'حداقل یک پنل را انتخاب کنید.';
        }
        $minVolume = self::parseVolume($input['min_volume'] ?? '');
        if ($minVolume === null) {
            $errors[] = 'حداقل حجم باید یک عدد صحیح بین ۰ تا ' . self::MAX_MIN_VOLUME . ' گیگ باشد.';
            $minVolume = 0;
        }
        $basis = ($input['basis'] ?? 'total') === 'data' ? 'data' : 'total';
        $targetSections = in_array('all', $sections, true) ? array_keys(self::SECTIONS) : $sections;
        $dataSections = $planScope === 'custom' ? ['buy', 'volume'] : ['volume'];
        if ($basis === 'data' && array_diff($targetSections, $dataSections)) {
            $errors[] = 'برای مبنای «فقط هزینهٔ حجم»، فقط خرید با دامنهٔ «فقط سرویس دلخواه» یا بخش «حجم اضافه» را انتخاب کنید.';
        }
        if ($minVolume > 0 && (in_array('time', $targetSections, true)
                || ($planScope !== 'catalog' && in_array('extend', $targetSections, true)))) {
            $errors[] = 'شرط حداقل حجم برای «زمان اضافه» و تمدید سرویس دلخواه پشتیبانی نمی‌شود.';
        }
        $title = trim((string) ($input['title'] ?? ''));
        return [
            'errors' => $errors,
            'rule' => [
                'title' => mb_substr($title, 0, 190, 'UTF-8'),
                'percent' => (int) $percent,
                'sections' => implode(',', $sections),
                'plan_scope' => $planScope,
                'product_scope' => $productScope,
                'products' => json_encode($productScope === 'selected' ? $products : []),
                'panel_scope' => $panelScope,
                'panels' => json_encode($panelScope === 'selected' ? $panels : [], JSON_UNESCAPED_UNICODE),
                'status' => !empty($input['status']) ? 1 : 0,
                'min_volume' => $minVolume,
                'basis' => $basis,
            ],
        ];
    }

    public static function save(PDO $pdo, array $rule, int $id = 0): bool
    {
        if (!self::ensureSchema($pdo)) {
            return false;
        }
        $now = time();
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE auto_discount_rule SET title = ?, percent = ?, sections = ?, plan_scope = ?, product_scope = ?, products = ?, panel_scope = ?, panels = ?, status = ?, min_volume = ?, basis = ?, updated_at = ? WHERE id = ?');
            $ok = $stmt->execute([$rule['title'], $rule['percent'], $rule['sections'], $rule['plan_scope'], $rule['product_scope'], $rule['products'], $rule['panel_scope'], $rule['panels'], $rule['status'], (int) ($rule['min_volume'] ?? 0), (string) ($rule['basis'] ?? 'total'), $now, $id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO auto_discount_rule (title, percent, sections, plan_scope, product_scope, products, panel_scope, panels, status, min_volume, basis, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $ok = $stmt->execute([$rule['title'], $rule['percent'], $rule['sections'], $rule['plan_scope'], $rule['product_scope'], $rule['products'], $rule['panel_scope'], $rule['panels'], $rule['status'], (int) ($rule['min_volume'] ?? 0), (string) ($rule['basis'] ?? 'total'), $now, $now]);
        }
        self::forget();
        return (bool) $ok;
    }

    public static function setStatus(PDO $pdo, int $id, bool $active): bool
    {
        if ($id <= 0 || !self::ensureSchema($pdo)) {
            return false;
        }
        $ok = $pdo->prepare('UPDATE auto_discount_rule SET status = ?, updated_at = ? WHERE id = ?')->execute([$active ? 1 : 0, time(), $id]);
        self::forget();
        return (bool) $ok;
    }

    public static function delete(PDO $pdo, int $id): bool
    {
        if ($id <= 0 || !self::ensureSchema($pdo)) {
            return false;
        }
        $ok = $pdo->prepare('DELETE FROM auto_discount_rule WHERE id = ?')->execute([$id]);
        self::forget();
        return (bool) $ok;
    }
}
