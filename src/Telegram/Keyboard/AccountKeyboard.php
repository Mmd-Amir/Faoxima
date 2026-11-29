<?php

namespace Faoxima\Telegram\Keyboard;

use Throwable;

final class AccountKeyboard
{
    public static function label(string $id, array $registry, $datatextbot, $textbotlang): string
    {
        if ($id === 'backuser' && !empty($textbotlang['users']['backbtn'])) {
            return (string) $textbotlang['users']['backbtn'];
        }
        $key = $registry[$id]['textbot'] ?? null;
        if ($key !== null && isset($datatextbot[$key]) && trim((string) $datatextbot[$key]) !== '') {
            return (string) $datatextbot[$key];
        }
        return (string) ($registry[$id]['label'] ?? $id);
    }

    private static function button(string $id, string $text, array $styles, callable $style): array
    {
        $btn = $style(['text' => $text, 'callback_data' => $id], $id, $styles);
        if ($id === 'backuser' && !empty($styles['__rxexp__']['backuser']) && isset($btn['style'])) {
            $btn['_rxpref'] = 1;
        }
        return $btn;
    }

    public static function rows($userId, array $registry, array $layout, array $styles, callable $conditionMet, callable $label, callable $style): array
    {
        $rows = [];
        foreach ($layout as $layoutRow) {
            $row = [];
            foreach ($layoutRow as $id) {
                if (!isset($registry[$id])) {
                    continue;
                }
                try {
                    if (!$conditionMet($registry[$id]['condition'], $userId)) {
                        continue;
                    }
                } catch (Throwable $e) {
                    continue;
                }
                $row[] = self::button($id, $label($id), $styles, $style);
            }
            if ($row) {
                $rows[] = $row;
            }
        }
        $hasBack = false;
        foreach ($rows as $row) {
            foreach ($row as $btn) {
                if (($btn['callback_data'] ?? '') === 'backuser') {
                    $hasBack = true;
                }
            }
        }
        if (!$hasBack) {
            $rows[] = [self::button('backuser', $label('backuser'), $styles, $style)];
        }
        return $rows;
    }

    public static function json(array $rows): string
    {
        return json_encode([
            'inline_keyboard' => $rows,
            'resize_keyboard' => true,
        ], JSON_UNESCAPED_UNICODE);
    }
}
