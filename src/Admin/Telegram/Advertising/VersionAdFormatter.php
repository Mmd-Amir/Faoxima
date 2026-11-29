<?php

namespace Faoxima\Admin\Telegram\Advertising;

final class VersionAdFormatter
{
    private const LABEL = 'تبلیغات';

    private const MAX_MESSAGE_LENGTH = 4000;

    public static function block(array $ad): string
    {
        $lines = ['<b>' . self::escape(self::LABEL . ' | ' . $ad['advertiser']) . '</b>'];
        $lines[] = self::escape($ad['headline']);
        if ($ad['body'] !== '') {
            $lines[] = self::escape($ad['body']);
        }
        if ($ad['link_url'] !== '') {
            $label = $ad['link_label'] !== '' ? $ad['link_label'] : (string) parse_url($ad['link_url'], PHP_URL_HOST);
            $lines[] = '<a href="' . self::escape($ad['link_url']) . '">' . self::escape($label) . '</a>';
        }
        return implode("\n", $lines);
    }

    public static function append(string $message, string $block): string
    {
        if ($block === '') {
            return $message;
        }
        $combined = $message . "\n\n" . $block;
        $length = function_exists('mb_strlen') ? mb_strlen($combined, 'UTF-8') : strlen($combined);
        return $length > self::MAX_MESSAGE_LENGTH ? $message : $combined;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
