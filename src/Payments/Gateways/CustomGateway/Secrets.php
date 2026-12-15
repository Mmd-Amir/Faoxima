<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

use Throwable;

final class Secrets
{
    private const PREFIX = 'cgw1:';
    private const AAD = 'faoxima-custom-gateway';

    public static function available(): bool
    {
        return function_exists('openssl_encrypt') && self::key() !== null;
    }

    public static function seal(array $values): ?string
    {
        $key = self::key();
        if ($key === null || !function_exists('openssl_encrypt')) {
            return null;
        }
        $plain = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($plain)) {
            return null;
        }
        try {
            $iv = random_bytes(12);
        } catch (Throwable $e) {
            return null;
        }
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::AAD, 16);
        if (!is_string($cipher) || strlen($tag) !== 16) {
            return null;
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public static function open(?string $sealed): array
    {
        $sealed = (string) $sealed;
        if ($sealed === '' || strpos($sealed, self::PREFIX) !== 0) {
            return [];
        }
        $key = self::key();
        if ($key === null || !function_exists('openssl_decrypt')) {
            return [];
        }
        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if (!is_string($raw) || strlen($raw) < 29) {
            return [];
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), self::AAD);
        if (!is_string($plain)) {
            return [];
        }
        $values = json_decode($plain, true);
        return is_array($values) ? array_map(static fn ($v) => is_string($v) ? $v : '', $values) : [];
    }

    public static function validCredential(string $value): bool
    {
        return $value !== '' && strlen($value) <= 500 && preg_match('/^[\x21-\x7e]+$/D', $value) === 1;
    }

    public static function validSigningSecret(string $value): bool
    {
        return strlen($value) >= 8 && strlen($value) <= 500 && preg_match('/^[\x20-\x7e]+$/D', $value) === 1;
    }

    public static function mask(string $value): string
    {
        if ($value === '') {
            return 'ثبت نشده';
        }
        return 'ذخیره شده (••••' . (strlen($value) >= 12 ? substr($value, -4) : '') . ')';
    }

    private static function key(): ?string
    {
        $env = getenv('FAOXIMA_SECRET_KEY');
        if (is_string($env) && strlen(trim($env)) >= 16) {
            $material = trim($env);
        } else {
            $material = (string) ($GLOBALS['APIKEY'] ?? '') . '|' . (string) ($GLOBALS['passworddb'] ?? '') . '|' . (string) ($GLOBALS['dbname'] ?? '');
            if (strlen(str_replace('|', '', $material)) < 16) {
                return null;
            }
        }
        return hash_hmac('sha256', 'faoxima-custom-gateway-secret-v1', $material, true);
    }
}
