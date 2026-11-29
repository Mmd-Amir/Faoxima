<?php

namespace Faoxima\Admin\Telegram\Advertising;

final class TrustedKeys
{
    public const CONFIG_NAME = 'FAOXIMA_TELEGRAM_AD_PUBLIC_KEYS';

    private const KEY_ID_PATTERN = '/\A[A-Za-z0-9._-]{1,32}\z/';

    private const PUBLIC_KEY_BYTES = 32;

    public static function isValidKeyId($keyId): bool
    {
        return is_string($keyId) && preg_match(self::KEY_ID_PATTERN, $keyId) === 1;
    }

    public static function hasAny(): bool
    {
        return self::load() !== [];
    }

    public static function find($keyId): ?string
    {
        if (!self::isValidKeyId($keyId)) {
            return null;
        }
        $keys = self::load();
        return $keys[$keyId] ?? null;
    }

    private static function load(): array
    {
        $raw = defined(self::CONFIG_NAME) ? constant(self::CONFIG_NAME) : getenv(self::CONFIG_NAME);
        if (is_string($raw)) {
            $raw = json_decode(trim($raw), true, 4);
        }
        if (!is_array($raw)) {
            return [];
        }
        $keys = [];
        foreach ($raw as $id => $encoded) {
            $id = (string) $id;
            if (!self::isValidKeyId($id) || !is_string($encoded)) {
                continue;
            }
            $encoded = trim($encoded);
            $binary = base64_decode($encoded, true);
            if ($binary === false || strlen($binary) !== self::PUBLIC_KEY_BYTES || base64_encode($binary) !== $encoded) {
                continue;
            }
            $keys[$id] = $binary;
        }
        return $keys;
    }
}
