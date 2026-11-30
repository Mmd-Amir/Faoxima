<?php

namespace Faoxima\Payments\Crypto;

final class CryptoHashNormalizer
{
    public static function normalize($input, string $network): ?string
    {
        if (!is_string($input)) {
            return null;
        }
        $text = str_replace(["\xE2\x80\x8B", "\xE2\x80\x8C", "\xE2\x80\x8D", "\xEF\xBB\xBF"], '', $input);
        $text = trim(rawurldecode(trim($text)));
        $text = trim($text, " \t\r\n<>()[]\"'`");
        if ($text === '' || strlen($text) > 600) {
            return null;
        }

        if (preg_match('/(?<![0-9a-fA-F])(?:0[xX])?([0-9a-fA-F]{64})(?![0-9a-fA-F])/', $text, $m)) {
            return strtolower($m[1]);
        }

        if ($network !== 'TON') {
            return null;
        }

        $candidates = [];
        if (preg_match('~^[A-Za-z0-9_\-+/]{43}={0,1}$~', $text)) {
            $candidates[] = $text;
        }
        if (preg_match('~/(?:tx|transaction|transactions|events|event)/([A-Za-z0-9_\-+%]{43,48}={0,1})(?:[/?#&]|$)~i', $text, $m)) {
            $candidates[] = rawurldecode($m[1]);
        }
        foreach ($candidates as $candidate) {
            $hex = self::base64ToHex($candidate);
            if ($hex !== null) {
                return $hex;
            }
        }
        return null;
    }

    private static function base64ToHex(string $value): ?string
    {
        $b64 = strtr(rtrim($value, '='), '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad === 1) {
            return null;
        }
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || strlen($bytes) !== 32) {
            return null;
        }
        return strtolower(bin2hex($bytes));
    }
}
