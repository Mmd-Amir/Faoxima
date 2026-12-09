<?php

namespace Faoxima\Payments\Gateways\Blufox;

use Faoxima\Telegram\Support\MessageTemplates;

final class Messages
{
    public const PREFIX = 'payment_blufox_';

    public static function html(string $key, array $vars = [], array $raw = []): string
    {
        return MessageTemplates::get(self::PREFIX . $key, self::withTitle($key, $vars), $raw);
    }

    public static function plain(string $key, array $vars = []): string
    {
        return self::strip(MessageTemplates::plain(self::PREFIX . $key, self::withTitle($key, $vars)));
    }

    public static function strip(string $text): string
    {
        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function layout(string $key, array $vars, array $raw = []): string
    {
        $full = self::PREFIX . $key;
        $template = str_replace("\r\n", "\n", MessageTemplates::template($full));
        $vars = self::withTitle($key, $vars);
        $replacements = [];
        foreach (array_keys(MessageTemplates::variables($full)) as $name) {
            if (array_key_exists($name, $raw)) {
                $value = (string) $raw[$name];
            } else {
                $value = htmlspecialchars((string) ($vars[$name] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            if ($value === '') {
                $template = (string) preg_replace('/^[^\n]*\{' . preg_quote($name, '/') . '\}[^\n]*(\n|$)/mu', '', $template);
            }
            $replacements['{' . $name . '}'] = $value;
        }
        return trim((string) preg_replace("/\n{3,}/", "\n\n", strtr($template, $replacements)));
    }

    private static function withTitle(string $key, array $vars): array
    {
        if (!array_key_exists('title', $vars) && array_key_exists('title', MessageTemplates::variables(self::PREFIX . $key))) {
            $vars['title'] = Settings::displayName();
        }
        return $vars;
    }
}
