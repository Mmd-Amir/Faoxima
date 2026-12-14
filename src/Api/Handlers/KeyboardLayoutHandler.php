<?php

namespace Faoxima\Api\Handlers;

final class KeyboardLayoutHandler
{
    private const STANDARD_KEYS = [
        'text_sell', 'text_extend', 'text_usertest', 'text_wheel_luck', 'text_Purchased_services',
        'accountwallet', 'text_affiliates', 'text_Tariff_list', 'text_support', 'text_help',
        'text_custom_menu',
    ];

    public static function describe(array $textRows, ?string $encodedLayout, bool $includeUrls = false): array
    {
        $labels = array_fill_keys([
            'text_usertest', 'text_Purchased_services', 'text_support', 'text_help', 'accountwallet',
            'text_sell', 'text_Tariff_list', 'text_affiliates', 'text_wheel_luck', 'text_extend',
            'text_custom_menu',
        ], '');
        foreach ($textRows as $row) {
            if (array_key_exists($row['id_text'], $labels) || (is_string($row['text']) && trim($row['text']) !== '')) {
                $labels[$row['id_text']] = $row['text'];
            }
        }
        if (trim((string) $labels['text_custom_menu']) === '') {
            $labels['text_custom_menu'] = \Faoxima\Telegram\Keyboard\CustomMenuSettings::ENTRY_DEFAULT;
        }

        $layout = json_decode($encodedLayout ?? '', true)['keyboard'] ?? null;
        if (!$includeUrls && is_array($layout)) {
            foreach ($layout as $rowKey => $row) {
                foreach (is_array($row) ? $row : [] as $buttonKey => $button) {
                    if (\Faoxima\Telegram\Keyboard\CustomLinkButtons::isLink($button)) {
                        unset($layout[$rowKey][$buttonKey]['url']);
                    }
                }
            }
        }
        $available = self::STANDARD_KEYS;
        foreach ($layout ?? [] as $row) {
            foreach ($row as $button) {
                if (\Faoxima\Telegram\Keyboard\CustomLinkButtons::isLink($button)) {
                    $labels[$button['text']] = (string) ($button['label'] ?? '');
                }
                $position = array_search($button['text'], $available);
                if ($position !== false) {
                    unset($available[$position]);
                }
            }
        }

        return [
            'keylist' => array_map(static fn ($key) => [['text' => $key]], array_values($available)),
            'userlist' => $layout,
            'text' => $labels,
        ];
    }
}
