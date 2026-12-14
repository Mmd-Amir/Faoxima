<?php

namespace Faoxima\Telegram\Keyboard;

use PDO;
use RuntimeException;
use Throwable;

final class CustomMenuSettings
{
    public const SETTING = 'custom_menu_config';
    public const ENTRY_KEY = 'text_custom_menu';
    public const ENTRY_DEFAULT = '🧩 منوی سفارشی';
    public const PLACEMENT_ERROR = 'اول «منوی سفارشی» را در تنظیمات فعال و ذخیره کنید، سپس دکمه را به چیدمان اضافه کنید.';
    public const BUY_OPTION = 'custom_buy';
    public const STYLES = ['none', 'primary', 'success', 'danger'];
    public const MAX_LABEL = 64;
    public const MAX_PRESETS = 12;
    public const MAX_PRESET_VALUE = 100000;
    public const DAY_PRESETS = [1, 7, 15, 30, 60, 90, 180];
    public const GB_PRESETS = [1, 5, 10, 20, 30, 40, 100, 1000, 3000];

    private const MEMO_TTL = 30;

    private static ?array $memo = null;
    private static int $memoAt = 0;
    private static array $visibleMemo = [];

    public static function optionCatalog(): array
    {
        return [self::BUY_OPTION => ['title' => 'خرید سرویس دلخواه', 'label' => '🛒 خرید سرویس دلخواه']];
    }

    public static function defaults(): array
    {
        $options = [];
        foreach (self::optionCatalog() as $id => $definition) {
            $options[] = ['id' => $id, 'enabled' => $id === self::BUY_OPTION, 'label' => $definition['label'], 'style' => 'none'];
        }
        return [
            'enabled' => false,
            'entry_style' => 'none',
            'show_panels' => true,
            'auto_panel_colors' => false,
            'show_advanced' => true,
            'show_savings' => true,
            'day_presets' => self::DAY_PRESETS,
            'gb_presets' => self::GB_PRESETS,
            'buy_styles' => [],
            'options' => $options,
        ];
    }

    public static function labelError($label): ?string
    {
        if (!is_string($label) || trim($label) === '' || preg_match('/[\x00-\x1F\x7F"\\\\]/', $label) || !preg_match('//u', $label)) {
            return 'نام وارد‌شده معتبر نیست؛ نام نباید خالی باشد یا شامل خط جدید، " یا \\ باشد.';
        }
        if (mb_strlen($label, 'UTF-8') > self::MAX_LABEL) {
            return 'نام حداکثر می‌تواند ' . self::MAX_LABEL . ' نویسه باشد.';
        }
        if (preg_match('/(text_|lnk_|cmn_)/i', $label)) {
            return 'نام نمی‌تواند شامل text_ ، lnk_ یا cmn_ باشد.';
        }
        if ($label !== trim($label)) {
            return 'نام نباید با فاصله شروع یا تمام شود.';
        }
        return null;
    }

    public static function parsePresets($raw, array $fallback, bool $allowZero = false): ?array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } else {
            $text = strtr((string) $raw, [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                '،' => ',', '٬' => ',', ' ' => ',',
            ]);
            if (trim($text) === '') {
                return $fallback;
            }
            $parts = explode(',', $text);
        }
        $values = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            if ((!$allowZero || $part !== '0') && (!preg_match('/^[1-9][0-9]{0,5}$/', $part) || (int) $part > self::MAX_PRESET_VALUE)) {
                return null;
            }
            $values[(int) $part] = true;
        }
        $values = array_keys($values);
        sort($values, SORT_NUMERIC);
        if ($values === [] || count($values) > self::MAX_PRESETS) {
            return null;
        }
        return $values;
    }

    public static function normalize($raw): array
    {
        $defaults = self::defaults();
        $data = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($data)) {
            return $defaults;
        }
        $config = $defaults;
        foreach (['enabled', 'show_panels', 'auto_panel_colors', 'show_advanced', 'show_savings'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $config[$flag] = !empty($data[$flag]);
            }
        }
        if (in_array($data['entry_style'] ?? null, self::STYLES, true)) {
            $config['entry_style'] = $data['entry_style'];
        }
        foreach (['day_presets' => self::DAY_PRESETS, 'gb_presets' => self::GB_PRESETS] as $key => $fallback) {
            $config[$key] = self::parsePresets($data[$key] ?? $fallback, $fallback, $key === 'day_presets') ?? $fallback;
        }
        foreach (is_array($data['buy_styles'] ?? null) ? $data['buy_styles'] : [] as $key => $style) {
            if (preg_match('/^(?:panel(?:_title|_[0-9]{1,10})|(?:day|gb)_(?:title|selected|label|[0-9]{1,7}|step_-?(?:1|10))|advanced|savings|pay|retry|back)$/D', (string) $key)
                && in_array($style, self::STYLES, true)) {
                $config['buy_styles'][$key] = $style;
            }
        }
        $catalog = self::optionCatalog();
        $options = [];
        $seen = [];
        foreach (is_array($data['options'] ?? null) ? $data['options'] : [] as $option) {
            $id = is_array($option) ? (string) ($option['id'] ?? '') : '';
            if (!isset($catalog[$id]) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $label = is_string($option['label'] ?? null) ? trim($option['label']) : '';
            $options[] = [
                'id' => $id,
                'enabled' => !empty($option['enabled']),
                'label' => $label !== '' && self::labelError($label) === null ? $label : $catalog[$id]['label'],
                'style' => in_array($option['style'] ?? null, self::STYLES, true) ? $option['style'] : 'none',
            ];
        }
        foreach ($defaults['options'] as $option) {
            if (!isset($seen[$option['id']])) {
                $options[] = $seen === [] ? $option : ['enabled' => false] + $option;
            }
        }
        $config['options'] = $options;
        return $config;
    }

    public static function load(bool $fresh = false): array
    {
        if (self::$memo !== null && !$fresh && time() - self::$memoAt <= self::MEMO_TTL) {
            return self::$memo;
        }
        self::$memoAt = time();
        self::$visibleMemo = [];
        $raw = null;
        try {
            if (\Faoxima\Core\Database\Db::runtimeReady()) {
                $raw = \Faoxima\Core\Database\Db::getPaySettingValue(self::SETTING);
            }
        } catch (Throwable $e) {
            error_log('[custom_menu] load: ' . $e->getMessage());
        }
        return self::$memo = self::normalize($raw);
    }

    public static function loadFrom(PDO $pdo): array
    {
        $stmt = $pdo->prepare('SELECT ValuePay FROM PaySetting WHERE NamePay = ? LIMIT 1');
        $stmt->execute([self::SETTING]);
        $raw = $stmt->fetchColumn();
        return self::normalize(is_string($raw) ? $raw : null);
    }

    public static function store(PDO $pdo, array $config): void
    {
        $json = json_encode(self::normalize($config), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('custom_menu_encode_failed');
        }
        $stmt = $pdo->prepare('INSERT INTO PaySetting (NamePay, ValuePay) VALUES (?, ?) ON DUPLICATE KEY UPDATE ValuePay = VALUES(ValuePay)');
        if (!$stmt->execute([self::SETTING, $json])) {
            throw new RuntimeException('custom_menu_write_failed');
        }
        self::$memo = null;
        self::$visibleMemo = [];
    }

    public static function entryLabel(?array $texts = null): string
    {
        $label = is_array($texts) && isset($texts[self::ENTRY_KEY]) ? (string) $texts[self::ENTRY_KEY] : '';
        if (trim($label) === '') {
            try {
                $label = (string) \Faoxima\Telegram\Support\Texts::faoxima_textbot_get(self::ENTRY_KEY, '');
            } catch (Throwable $e) {
                $label = '';
            }
        }
        return trim($label) === '' ? self::ENTRY_DEFAULT : $label;
    }

    public static function option(array $config, string $id): ?array
    {
        foreach ($config['options'] as $option) {
            if ($option['id'] === $id) {
                return $option;
            }
        }
        return null;
    }

    public static function optionAvailable(array $option, array $user): bool
    {
        if ($option['id'] !== self::BUY_OPTION || empty($option['enabled'])) {
            return false;
        }
        $pdo = $GLOBALS['pdo'] ?? null;
        return $pdo instanceof PDO && \Faoxima\Orders\Pricing\CustomServiceQuote::eligiblePanels($pdo, $user) !== [];
    }

    public static function availableOptions(array $setting, array $user): array
    {
        $config = self::load();
        if (empty($config['enabled'])) {
            return [];
        }
        $available = [];
        foreach ($config['options'] as $option) {
            if (self::optionAvailable($option, $user)) {
                $available[] = $option;
            }
        }
        return $available;
    }

    public static function entryVisible(array $setting, array $user): bool
    {
        $key = (string) ($user['id'] ?? '') . '|' . (string) ($user['agent'] ?? '');
        self::load();
        if (count(self::$visibleMemo) > 100) {
            self::$visibleMemo = [];
        }
        if (!array_key_exists($key, self::$visibleMemo)) {
            try {
                self::$visibleMemo[$key] = self::availableOptions($setting, $user) !== [];
            } catch (Throwable $e) {
                error_log('[custom_menu] visibility: ' . $e->getMessage());
                self::$visibleMemo[$key] = false;
            }
        }
        return self::$visibleMemo[$key];
    }

    public static function prepareEntry(array $rows, $setting, $user, ?array $texts, bool $inline): array
    {
        $present = false;
        foreach ($rows as $row) {
            foreach (is_array($row) ? $row : [] as $button) {
                if (is_array($button) && ($button['text'] ?? null) === self::ENTRY_KEY) {
                    $present = true;
                    break 2;
                }
            }
        }
        if (!$present) {
            return $rows;
        }
        $visible = is_array($setting) && is_array($user) && self::entryVisible($setting, $user);
        $label = self::entryLabel($texts);
        $style = self::load()['entry_style'];
        $result = [];
        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                $result[$key] = $row;
                continue;
            }
            $newRow = [];
            foreach ($row as $button) {
                if (!is_array($button) || ($button['text'] ?? null) !== self::ENTRY_KEY) {
                    $newRow[] = $button;
                    continue;
                }
                if (!$visible) {
                    continue;
                }
                $entry = ['text' => $label];
                $buttonStyle = in_array($button['style'] ?? null, self::STYLES, true) ? $button['style'] : $style;
                if ($buttonStyle !== 'none') {
                    $entry['style'] = $buttonStyle;
                }
                if ($inline) {
                    $entry['callback_data'] = 'cmn_home';
                }
                $newRow[] = $entry;
            }
            if ($newRow !== [] || $row === []) {
                $result[$key] = $newRow;
            }
        }
        return array_values($result);
    }

    public static function layoutHasEntry($layoutJson): bool
    {
        return \Faoxima\Telegram\Support\Transport::check_active_btn((string) $layoutJson, self::ENTRY_KEY);
    }

    public static function placementAllowed(PDO $pdo, string $storedLayout, array $rows): bool
    {
        $stored = json_decode($storedLayout, true);
        $oldRows = is_array($stored['keyboard'] ?? null) ? $stored['keyboard'] : [];
        return self::layoutEntryCount($rows) <= self::layoutEntryCount($oldRows) || !empty(self::loadFrom($pdo)['enabled']);
    }

    private static function layoutEntryCount(array $rows): int
    {
        $count = 0;
        foreach ($rows as $row) {
            foreach (is_array($row) ? $row : [] as $button) {
                if ((is_string($button) ? $button : ($button['text'] ?? null)) === self::ENTRY_KEY) {
                    $count++;
                }
            }
        }
        return $count;
    }

    public static function layoutEntryStyle($layoutJson): ?string
    {
        $layout = json_decode((string) $layoutJson, true);
        foreach (is_array($layout['keyboard'] ?? null) ? $layout['keyboard'] : [] as $row) {
            foreach (is_array($row) ? $row : [] as $button) {
                if (is_array($button) && ($button['text'] ?? null) === self::ENTRY_KEY) {
                    return in_array($button['style'] ?? null, self::STYLES, true) ? $button['style'] : 'none';
                }
            }
        }
        return null;
    }

    public static function syncLayout($layoutJson, string $style): ?string
    {
        $layout = json_decode((string) $layoutJson, true);
        if (!is_array($layout) || !is_array($layout['keyboard'] ?? null) || $layout['keyboard'] === []) {
            return null;
        }
        $found = false;
        foreach ($layout['keyboard'] as $rowIndex => $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $buttonIndex => $button) {
                if (is_array($button) && ($button['text'] ?? null) === self::ENTRY_KEY) {
                    $found = true;
                    if ($style === 'none') {
                        unset($layout['keyboard'][$rowIndex][$buttonIndex]['style']);
                    } else {
                        $layout['keyboard'][$rowIndex][$buttonIndex]['style'] = $style;
                    }
                }
            }
        }
        if (!$found) {
            return null;
        }
        $json = json_encode(['keyboard' => array_values($layout['keyboard'])] + $layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? null : $json;
    }
}
