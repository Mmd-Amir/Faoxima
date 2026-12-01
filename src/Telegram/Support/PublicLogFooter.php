<?php

namespace Faoxima\Telegram\Support;

final class PublicLogFooter
{
    public const MAX_MESSAGE_LENGTH = 4096;
    public const MAX_FOOTER_LENGTH = 1000;
    public const MAX_LINK_LENGTH = 2000;

    private const ALLOWED_TAGS = ['b', 'code', 'tg-spoiler', 'a', 'tg-emoji'];

    public static function validate(string $source): array
    {
        $source = str_replace(["\r\n", "\r"], "\n", $source);
        $source = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $source);
        $source = trim($source);

        if ($source === '') {
            return self::fail('متن پیام پایانی نمی‌تواند خالی باشد.');
        }
        if (!mb_check_encoding($source, 'UTF-8')) {
            return self::fail('متن پیام پایانی نامعتبر است.');
        }

        $parts = preg_split('/(<[^<>]*>)/u', $source, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return self::fail('متن پیام پایانی نامعتبر است.');
        }

        $html = '';
        $plain = '';
        $stack = [];
        $emojiMark = 0;

        foreach ($parts as $index => $part) {
            if ($part === '') {
                continue;
            }
            $isTag = $index % 2 === 1;
            if ($isTag && !preg_match('/^<(\/)?\s*([A-Za-z][A-Za-z0-9-]*)(\s[^<>]*)?>$/', $part, $m)) {
                $isTag = false;
            }

            if (!$isTag) {
                $decoded = html_entity_decode($part, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
                $plain .= $decoded;
                $html .= htmlspecialchars($decoded, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
                continue;
            }

            $closing = $m[1] === '/';
            $name = strtolower($m[2]);
            $attrs = $m[3] ?? '';

            if (!in_array($name, self::ALLOWED_TAGS, true)) {
                return self::fail('تگ «' . $name . '» پشتیبانی نمی‌شود؛ فقط ضخیم، کد، اسپویلر، پیوند و ایموجی اختصاصی مجاز است.');
            }

            if ($closing) {
                if (trim($attrs) !== '') {
                    return self::fail('تگ بستن نباید ویژگی داشته باشد.');
                }
                if (!$stack || end($stack) !== $name) {
                    return self::fail('تگ‌های قالب‌بندی درست بسته نشده‌اند.');
                }
                array_pop($stack);
                if ($name === 'tg-emoji' && strlen($plain) === $emojiMark) {
                    return self::fail('داخل تگ ایموجی اختصاصی باید یک ایموجی قرار بگیرد.');
                }
                $html .= '</' . $name . '>';
                continue;
            }

            if (in_array('code', $stack, true)) {
                return self::fail('داخل بخش کد نمی‌توان قالب‌بندی دیگری استفاده کرد.');
            }
            if (in_array('tg-emoji', $stack, true)) {
                return self::fail('داخل ایموجی اختصاصی نمی‌توان تگ دیگری قرار داد.');
            }

            if ($name === 'a') {
                if (in_array('a', $stack, true)) {
                    return self::fail('پیوند نمی‌تواند داخل پیوند دیگر قرار بگیرد.');
                }
                if (!preg_match('/^\s+href\s*=\s*(?:"([^"]*)"|\'([^\']*)\')\s*$/', $attrs, $am)) {
                    return self::fail('پیوند باید فقط شامل نشانی href باشد.');
                }
                $url = self::normalizeUrl($am[1] !== '' ? $am[1] : ($am[2] ?? ''));
                if ($url === null) {
                    return self::fail('نشانی پیوند معتبر نیست؛ باید با http:// یا https:// شروع شود و دامنهٔ معتبر داشته باشد.');
                }
                $html .= '<a href="' . htmlspecialchars($url, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8') . '">';
            } elseif ($name === 'tg-emoji') {
                if (!preg_match('/^\s+emoji-id\s*=\s*(?:"([0-9]{1,19})"|\'([0-9]{1,19})\')\s*$/', $attrs, $em)) {
                    return self::fail('تگ ایموجی اختصاصی باید فقط شامل emoji-id عددی باشد.');
                }
                $html .= '<tg-emoji emoji-id="' . ($em[1] !== '' ? $em[1] : ($em[2] ?? '')) . '">';
                $emojiMark = strlen($plain);
            } else {
                if (trim($attrs) !== '') {
                    return self::fail('تگ «' . $name . '» نباید ویژگی داشته باشد.');
                }
                $html .= '<' . $name . '>';
            }
            $stack[] = $name;
        }

        if ($stack) {
            return self::fail('تگ‌های قالب‌بندی درست بسته نشده‌اند.');
        }
        if (trim($plain) === '') {
            return self::fail('متن پیام پایانی نمی‌تواند خالی باشد.');
        }

        $length = self::utf16Length($plain);
        if ($length > self::MAX_FOOTER_LENGTH) {
            return self::fail('متن پیام پایانی حداکثر ' . self::MAX_FOOTER_LENGTH . ' نویسه می‌تواند باشد.');
        }

        return ['ok' => true, 'html' => $html, 'error' => '', 'length' => $length];
    }

    public static function append(string $report, ?array $setting): string
    {
        if (!is_array($setting) || (string) ($setting['PublicLog_Footer_Status'] ?? '0') !== '1') {
            return $report;
        }
        $footer = self::validate((string) ($setting['PublicLog_Footer_Text'] ?? ''));
        if (!$footer['ok']) {
            return $report;
        }
        $combined = rtrim($report) . "\n\n" . $footer['html'];
        if (self::reportLength($combined) > self::MAX_MESSAGE_LENGTH) {
            return $report;
        }
        return $combined;
    }

    public static function reportLength(string $html): int
    {
        $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
        return self::utf16Length($plain);
    }

    private static function utf16Length(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    private static function normalizeUrl(string $raw): ?string
    {
        $url = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'));
        if ($url === '' || strlen($url) > self::MAX_LINK_LENGTH) {
            return null;
        }
        if (preg_match('~[\x00-\x20\x7F"<>\\\\]~', $url)) {
            return null;
        }
        if (!preg_match('~^https?://~i', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return null;
        }
        $host = $parts['host'];
        $validHost = preg_match('~^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z][A-Za-z0-9-]{1,62}$~', $host)
            || preg_match('~^\d{1,3}(?:\.\d{1,3}){3}$~', $host);
        return $validHost ? $url : null;
    }

    private static function fail(string $error): array
    {
        return ['ok' => false, 'html' => '', 'error' => $error, 'length' => 0];
    }
}
