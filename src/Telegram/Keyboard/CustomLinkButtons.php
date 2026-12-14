<?php

namespace Faoxima\Telegram\Keyboard;

final class CustomLinkButtons
{
    public const ID_PATTERN = '/^lnk_[a-f0-9]{8,16}$/';
    public const STYLES = ['none', 'primary', 'success', 'danger'];
    public const MAX_LABEL = 64;
    public const MAX_URL = 512;
    public const MAX_ROW_BUTTONS = 8;
    public const MAX_BUTTONS = 100;

    public static function newId(): string
    {
        return 'lnk_' . bin2hex(random_bytes(5));
    }

    public static function isLink($button): bool
    {
        return is_array($button)
            && ($button['type'] ?? '') === 'link'
            && is_string($button['text'] ?? null)
            && preg_match(self::ID_PATTERN, $button['text']) === 1;
    }

    public static function labelError($label): ?string
    {
        if (!is_string($label) || $label === '' || preg_match('/[\x00-\x1F\x7F]/', $label)) {
            return 'label_invalid';
        }
        if (mb_strlen($label, 'UTF-8') > self::MAX_LABEL || !preg_match('//u', $label)) {
            return 'label_invalid';
        }
        if (preg_match('/^(lnk_|text_)/i', $label)) {
            return 'label_reserved';
        }
        return null;
    }

    public static function urlError($url): ?string
    {
        if (!is_string($url) || $url === '' || strlen($url) > self::MAX_URL || preg_match('/[\s\x00-\x1F\x7F]/', $url)) {
            return 'url_invalid';
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return 'url_invalid';
        }
        if (!in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return 'url_scheme';
        }
        $host = (string) ($parts['host'] ?? '');
        if ($host === '' || strpos($host, '.') === false || isset($parts['user']) || isset($parts['pass'])) {
            return 'url_invalid';
        }
        return filter_var($url, FILTER_VALIDATE_URL) === false ? 'url_invalid' : null;
    }

    public static function clean($button): array
    {
        if (!is_array($button)) {
            return ['error' => 'link_invalid'];
        }
        $id = $button['text'] ?? '';
        if (!is_string($id) || !preg_match(self::ID_PATTERN, $id)) {
            $id = self::newId();
        }
        $label = is_string($button['label'] ?? null) ? trim($button['label']) : '';
        $url = is_string($button['url'] ?? null) ? trim($button['url']) : '';
        $error = self::labelError($label) ?? self::urlError($url);
        if ($error !== null) {
            return ['error' => $error];
        }
        $clean = ['text' => $id, 'type' => 'link', 'label' => $label, 'url' => $url];
        if (isset($button['style']) && in_array($button['style'], self::STYLES, true)) {
            $clean['style'] = $button['style'];
        }
        return ['button' => $clean];
    }

    public const ERRORS = [
        'label_invalid' => 'نام دکمه معتبر نیست (حداکثر ۶۴ نویسه و بدون خط جدید).',
        'label_reserved' => 'نام دکمه نمی‌تواند با text_ یا lnk_ شروع شود.',
        'label_duplicate' => 'نام دکمه با دکمه دیگری در کیبورد یکسان است؛ نام متفاوتی انتخاب کنید.',
        'url_invalid' => 'آدرس لینک معتبر نیست.',
        'url_scheme' => 'فقط آدرس‌های http و https مجاز هستند.',
        'link_invalid' => 'اطلاعات دکمه لینک نامعتبر است.',
        'link_unknown' => 'دکمه لینک با این شناسه در چیدمان ذخیره‌شده وجود ندارد.',
        'limit_exceeded' => 'تعداد دکمه‌ها از حد مجاز تلگرام بیشتر است.',
        'layout_invalid' => 'ساختار چیدمان نامعتبر است.',
    ];

    public static function message(string $code): string
    {
        if ($code === 'custom_menu_disabled') {
            return CustomMenuSettings::PLACEMENT_ERROR;
        }
        return self::ERRORS[$code] ?? self::ERRORS['link_invalid'];
    }

    public static function normalizeLabel($label): string
    {
        $label = preg_replace('/\s+/u', ' ', trim((string) $label));
        return mb_strtolower((string) $label, 'UTF-8');
    }

    public static function savedLinks($layoutJson): array
    {
        $layout = json_decode((string) $layoutJson, true);
        $links = [];
        foreach (is_array($layout['keyboard'] ?? null) ? $layout['keyboard'] : [] as $row) {
            foreach (is_array($row) ? $row : [] as $button) {
                if (self::isLink($button)) {
                    $links[$button['text']] = $button;
                }
            }
        }
        return $links;
    }

    public static function builtinLabels(): array
    {
        $keys = [
            'text_usertest', 'text_Purchased_services', 'text_support', 'text_help', 'accountwallet',
            'text_sell', 'text_Tariff_list', 'text_affiliates', 'text_wheel_luck', 'text_extend',
            'text_miniapp_button', 'textpanelagent', 'textrequestagent', CustomMenuSettings::ENTRY_KEY,
        ];
        $labels = [];
        foreach ($keys as $key) {
            try {
                $labels[$key] = (string) \Faoxima\Telegram\Support\Texts::faoxima_textbot_get($key, '');
            } catch (\Throwable $e) {
                $labels[$key] = '';
            }
        }
        if ($labels['text_miniapp_button'] === '') {
            $labels['text_miniapp_button'] = '🚀 Open Mini App';
        }
        if ($labels[CustomMenuSettings::ENTRY_KEY] === '') {
            $labels[CustomMenuSettings::ENTRY_KEY] = CustomMenuSettings::ENTRY_DEFAULT;
        }
        $admin = $GLOBALS['textbotlang']['Admin']['textpaneladmin'] ?? '';
        if (is_string($admin) && trim($admin) !== '') {
            $labels['textpaneladmin'] = $admin;
        }
        return $labels;
    }

    public static function normalizeLayout($rows, array $saved, array $labels): array
    {
        if (!is_array($rows)) {
            return ['error' => 'layout_invalid'];
        }
        $clean = [];
        $usedIds = [];
        $total = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cleanRow = [];
            foreach ($row as $button) {
                $key = is_string($button) ? $button : (is_array($button) ? ($button['text'] ?? null) : null);
                if (!is_string($key)) {
                    continue;
                }
                $isLink = is_array($button) && ($button['type'] ?? '') === 'link';
                if (!$isLink && preg_match(self::ID_PATTERN, $key) === 1 && isset($saved[$key])) {
                    $isLink = true;
                }
                if ($isLink) {
                    $submitted = is_array($button) ? $button : ['text' => $key];
                    $known = preg_match(self::ID_PATTERN, $key) === 1 && isset($saved[$key]) ? $saved[$key] : null;
                    foreach (['label', 'url', 'style'] as $field) {
                        if (!isset($submitted[$field]) && $known !== null && isset($known[$field])) {
                            $submitted[$field] = $known[$field];
                        }
                    }
                    if ($known === null && (!isset($submitted['label']) || !isset($submitted['url']))) {
                        return ['error' => 'link_unknown'];
                    }
                    $result = self::clean($submitted);
                    if (isset($result['error'])) {
                        return ['error' => $result['error']];
                    }
                    $link = $result['button'];
                    if (isset($usedIds[$link['text']])) {
                        $link['text'] = self::newId();
                    }
                    $usedIds[$link['text']] = true;
                    $cleanRow[] = $link;
                    continue;
                }
                if (preg_match(self::ID_PATTERN, $key) === 1) {
                    return ['error' => 'link_unknown'];
                }
                $built = ['text' => $key];
                if (is_array($button) && isset($button['style']) && in_array($button['style'], self::STYLES, true)) {
                    $built['style'] = $button['style'];
                }
                $cleanRow[] = $built;
            }
            if (count($cleanRow) > self::MAX_ROW_BUTTONS) {
                return ['error' => 'limit_exceeded'];
            }
            $total += count($cleanRow);
            $clean[] = $cleanRow;
        }
        if ($total > self::MAX_BUTTONS) {
            return ['error' => 'limit_exceeded'];
        }
        $taken = [];
        foreach ($clean as $cleanRow) {
            foreach ($cleanRow as $button) {
                if (!self::isLink($button)) {
                    $label = self::normalizeLabel($labels[$button['text']] ?? $button['text']);
                    if ($label !== '') {
                        $taken[$label] = true;
                    }
                }
            }
        }
        foreach (['text_miniapp_button', 'textpanelagent', 'textrequestagent', 'textpaneladmin'] as $extra) {
            $label = self::normalizeLabel($labels[$extra] ?? '');
            if ($label !== '') {
                $taken[$label] = true;
            }
        }
        foreach ($clean as $cleanRow) {
            foreach ($cleanRow as $button) {
                if (self::isLink($button)) {
                    $label = self::normalizeLabel($button['label']);
                    if (isset($taken[$label])) {
                        return ['error' => 'label_duplicate'];
                    }
                    $taken[$label] = true;
                }
            }
        }
        return ['rows' => $clean];
    }

    public static function detach(array $rows): array
    {
        $links = [];
        $stripped = [];
        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                $stripped[$key] = $row;
                continue;
            }
            $newRow = [];
            foreach ($row as $buttonKey => $button) {
                if (self::isLink($button)) {
                    $links[$button['text']] = $button;
                    $slim = ['text' => $button['text']];
                    if (isset($button['style'])) {
                        $slim['style'] = $button['style'];
                    }
                    $newRow[$buttonKey] = $slim;
                    continue;
                }
                $newRow[$buttonKey] = $button;
            }
            $stripped[$key] = $newRow;
        }
        return [$stripped, $links];
    }

    public static function attach(array $rows, array $links, bool $inline): array
    {
        if (empty($links)) {
            return $rows;
        }
        $result = [];
        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                $result[$key] = $row;
                continue;
            }
            $newRow = [];
            foreach ($row as $button) {
                $id = is_array($button) ? ($button['text'] ?? null) : null;
                if (is_string($id) && isset($links[$id])) {
                    $link = $links[$id];
                    $final = ['text' => (string) ($link['label'] ?? '')];
                    if ($inline) {
                        $final['url'] = (string) ($link['url'] ?? '');
                    }
                    if (isset($button['style'])) {
                        $final['style'] = $button['style'];
                    }
                    if ($final['text'] === '' || ($inline && $final['url'] === '')) {
                        continue;
                    }
                    $newRow[] = $final;
                    continue;
                }
                $newRow[] = $button;
            }
            if (!empty($newRow) || empty($row)) {
                $result[$key] = $newRow;
            }
        }
        return array_values($result);
    }

    public static function findByLabel($layoutJson, $text): ?array
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        $layout = json_decode((string) $layoutJson, true);
        foreach (is_array($layout['keyboard'] ?? null) ? $layout['keyboard'] : [] as $row) {
            foreach (is_array($row) ? $row : [] as $button) {
                if (self::isLink($button) && trim((string) ($button['label'] ?? '')) === $text && self::urlError($button['url'] ?? '') === null) {
                    return $button;
                }
            }
        }
        return null;
    }
}
