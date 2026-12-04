<?php

namespace Faoxima\Telegram\Feedback;

use Faoxima\Core\Database\Db;

final class ReactionSettings
{
    private const ENABLED_KEY = 'reaction_enabled';
    private const SECTION_PREFIX = 'reaction_section_';

    private const REGULAR_EMOJIS = [
        "\u{1F44D}", "\u{1F44E}", "\u{2764}", "\u{1F525}", "\u{1F970}", "\u{1F44F}", "\u{1F601}", "\u{1F914}",
        "\u{1F92F}", "\u{1F631}", "\u{1F92C}", "\u{1F622}", "\u{1F389}", "\u{1F929}", "\u{1F92E}", "\u{1F4A9}",
        "\u{1F64F}", "\u{1F44C}", "\u{1F54A}", "\u{1F921}", "\u{1F971}", "\u{1F974}", "\u{1F60D}", "\u{1F433}",
        "\u{2764}\u{200D}\u{1F525}", "\u{1F31A}", "\u{1F32D}", "\u{1F4AF}", "\u{1F923}", "\u{26A1}", "\u{1F34C}", "\u{1F3C6}",
        "\u{1F494}", "\u{1F928}", "\u{1F610}", "\u{1F353}", "\u{1F37E}", "\u{1F48B}", "\u{1F595}", "\u{1F608}",
        "\u{1F634}", "\u{1F62D}", "\u{1F913}", "\u{1F47B}", "\u{1F468}\u{200D}\u{1F4BB}", "\u{1F440}", "\u{1F383}", "\u{1F648}",
        "\u{1F607}", "\u{1F628}", "\u{1F91D}", "\u{270D}", "\u{1F917}", "\u{1FAE1}", "\u{1F385}", "\u{1F384}",
        "\u{2603}", "\u{1F485}", "\u{1F92A}", "\u{1F5FF}", "\u{1F192}", "\u{1F498}", "\u{1F649}", "\u{1F984}",
        "\u{1F618}", "\u{1F48A}", "\u{1F64A}", "\u{1F60E}", "\u{1F47E}", "\u{1F937}\u{200D}\u{2642}", "\u{1F937}", "\u{1F937}\u{200D}\u{2640}",
        "\u{1F621}",
    ];

    public static function enabled(): bool
    {
        return self::read(self::ENABLED_KEY) === '1';
    }

    public static function saveEnabled(bool $enabled): void
    {
        self::write(self::ENABLED_KEY, $enabled ? '1' : '0');
    }

    public static function sectionEnabled(string $section): bool
    {
        return ReactionSections::exists($section) && self::read(self::key($section, 'enabled')) === '1';
    }

    public static function saveSectionEnabled(string $section, bool $enabled): void
    {
        if (ReactionSections::exists($section)) {
            self::write(self::key($section, 'enabled'), $enabled ? '1' : '0');
        }
    }

    public static function regularEmojis(): array
    {
        return self::REGULAR_EMOJIS;
    }

    public static function regularEmoji(string $section): string
    {
        if (!ReactionSections::exists($section)) {
            return '';
        }
        $emoji = self::read(self::key($section, 'emoji'));
        return in_array($emoji, self::REGULAR_EMOJIS, true) ? $emoji : '';
    }

    public static function saveRegularEmoji(string $section, string $emoji): void
    {
        if (ReactionSections::exists($section) && ($emoji === '' || in_array($emoji, self::REGULAR_EMOJIS, true))) {
            self::write(self::key($section, 'emoji'), $emoji);
        }
    }

    private static function key(string $section, string $field): string
    {
        return self::SECTION_PREFIX . $section . '_' . $field;
    }

    private static function read(string $key): string
    {
        $row = Db::select('shopSetting', 'value', 'Namevalue', $key, 'select');
        return is_array($row) ? (string) ($row['value'] ?? '') : '';
    }

    private static function write(string $key, string $value): void
    {
        Db::update('shopSetting', 'value', $value, 'Namevalue', $key);
    }
}
