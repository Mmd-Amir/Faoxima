<?php

namespace Faoxima\Payments\Gateways\Blufox;

use Throwable;

final class BluCrypto
{
    public static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64Decode(string $value): ?string
    {
        $value = strtr(trim($value), '-_', '+/');
        $pad = strlen($value) % 4;
        if ($pad > 0) {
            $value .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode($value, true);
        return is_string($out) ? $out : null;
    }

    public static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    public static function uuidBytes(string $uuid): ?string
    {
        $hex = str_replace('-', '', strtolower($uuid));
        if (!preg_match('/^[0-9a-f]{32}$/', $hex)) {
            return null;
        }
        return hex2bin($hex);
    }

    public static function newKeyPair(): ?array
    {
        if (!function_exists('openssl_pkey_new')) {
            return null;
        }
        try {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            if ($key === false || !openssl_pkey_export($key, $privatePem) || !is_string($privatePem)) {
                return null;
            }
            $details = openssl_pkey_get_details($key);
            $spki = is_array($details) ? self::pemToDer((string) ($details['key'] ?? '')) : null;
            if ($spki === null) {
                return null;
            }
            return ['private_pem' => $privatePem, 'spki_der' => $spki];
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function pemToDer(string $pem): ?string
    {
        if (!preg_match('/-----BEGIN [A-Z ]+-----(.+?)-----END [A-Z ]+-----/s', $pem, $m)) {
            return null;
        }
        $der = base64_decode(preg_replace('/\s+/', '', $m[1]), true);
        return is_string($der) && $der !== '' ? $der : null;
    }

    public static function derToPublicPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public static function derive(string $privatePem, string $serverSpkiDer): ?string
    {
        if (!function_exists('openssl_pkey_derive')) {
            return null;
        }
        try {
            $public = openssl_pkey_get_public(self::derToPublicPem($serverSpkiDer));
            $private = openssl_pkey_get_private($privatePem);
            if ($public === false || $private === false) {
                return null;
            }
            $secret = openssl_pkey_derive($public, $private, 32);
            return is_string($secret) && strlen($secret) === 32 ? $secret : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function seal(string $secret, string $plain): ?string
    {
        if (strlen($secret) !== 32) {
            return null;
        }
        try {
            $nonce = random_bytes(12);
        } catch (Throwable $e) {
            return null;
        }
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $secret, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if (!is_string($cipher) || strlen($tag) !== 16) {
            return null;
        }
        return $nonce . $cipher . $tag;
    }

    public static function signature(string $secret, string $kid, string $requestId, string $body): string
    {
        $header = json_encode([
            'alg' => 'HS256',
            'kid' => $kid,
            'crit' => ['b64'],
            'b64' => false,
            'requestId' => $requestId,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $encodedHeader = self::b64url((string) $header);
        $sig = hash_hmac('sha256', $encodedHeader . '.' . $body, $secret, true);
        return $encodedHeader . '..' . self::b64url($sig);
    }

    public static function isJwt(string $value): bool
    {
        return strncmp($value, 'eyJ', 3) === 0 && substr_count($value, '.') === 2 && preg_match('/^[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]*$/', $value) === 1;
    }

    public static function jwtExpiryMs(string $token): int
    {
        $parts = explode('.', $token);
        $payload = isset($parts[1]) ? self::b64Decode($parts[1]) : null;
        $data = is_string($payload) ? json_decode($payload, true) : null;
        $exp = is_array($data) && isset($data['exp']) && is_numeric($data['exp']) ? (int) $data['exp'] : 0;
        if ($exp > 0) {
            return $exp * 1000;
        }
        return (int) floor(microtime(true) * 1000) + 900000;
    }
}
