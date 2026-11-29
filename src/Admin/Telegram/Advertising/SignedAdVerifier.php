<?php

namespace Faoxima\Admin\Telegram\Advertising;

final class SignedAdVerifier
{
    public const PLACEMENT = 'telegram_version_message';

    private const ALGORITHM = 'Ed25519';

    private const SIGNATURE_BYTES = 64;

    private const MAX_PAYLOAD_BYTES = 16384;

    public static function verify($document, int $now): ?array
    {
        if (!is_array($document) || ($document['schema'] ?? null) !== 1 || ($document['ads_enabled'] ?? null) !== true) {
            return null;
        }
        $block = $document[self::PLACEMENT] ?? null;
        if (!is_array($block) || ($block['enabled'] ?? null) !== true) {
            return null;
        }
        $signed = $block['signed'] ?? null;
        if (!is_array($signed) || ($signed['alg'] ?? null) !== self::ALGORITHM) {
            return null;
        }
        $keyId = $signed['key_id'] ?? null;
        $publicKey = TrustedKeys::find($keyId);
        if ($publicKey === null) {
            return null;
        }
        $payload = self::decodeBase64($signed['payload'] ?? null);
        $signature = self::decodeBase64($signed['signature'] ?? null);
        if ($payload === null || $payload === '' || strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            return null;
        }
        if ($signature === null || strlen($signature) !== self::SIGNATURE_BYTES) {
            return null;
        }
        if (!self::signatureIsValid($signature, $payload, $publicKey)) {
            return null;
        }
        $decoded = json_decode($payload, true, 8);
        if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        return self::normalize($decoded, $keyId, $now);
    }

    private static function decodeBase64($value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $binary = base64_decode($value, true);
        if ($binary === false || base64_encode($binary) !== $value) {
            return null;
        }
        return $binary;
    }

    private static function signatureIsValid(string $signature, string $payload, string $publicKey): bool
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($signature, $payload, $publicKey) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function normalize(array $payload, string $envelopeKeyId, int $now): ?array
    {
        foreach (['schema', 'placement', 'version', 'key_id', 'advertiser', 'headline', 'body', 'link_url', 'link_label', 'starts_at', 'ends_at'] as $field) {
            if (!array_key_exists($field, $payload)) {
                return null;
            }
        }
        if ($payload['schema'] !== 1 || $payload['placement'] !== self::PLACEMENT) {
            return null;
        }
        if (!is_int($payload['version']) || $payload['version'] < 1) {
            return null;
        }
        if (!is_string($payload['key_id']) || $payload['key_id'] !== $envelopeKeyId) {
            return null;
        }

        $advertiser = self::text($payload['advertiser'], 60, false);
        $headline = self::text($payload['headline'], 120, false);
        $body = self::text($payload['body'], 400, true);
        $linkLabel = self::text($payload['link_label'], 40, false);
        if ($advertiser === null || $advertiser === '' || $headline === null || $headline === '' || $body === null || $linkLabel === null) {
            return null;
        }

        $linkUrl = $payload['link_url'];
        if (!is_string($linkUrl)) {
            return null;
        }
        if ($linkUrl !== '') {
            if (\Faoxima\Admin\Web\Support\AdClient::fx_ad_clean_url($linkUrl) !== $linkUrl) {
                return null;
            }
        } else {
            $linkLabel = '';
        }

        $startsAt = self::bound($payload['starts_at']);
        $endsAt = self::bound($payload['ends_at']);
        if ($startsAt === false || $endsAt === false) {
            return null;
        }
        if ($startsAt !== null && $endsAt !== null && $endsAt <= $startsAt) {
            return null;
        }
        if ($startsAt !== null && $now < $startsAt) {
            return null;
        }
        if ($endsAt !== null && $now >= $endsAt) {
            return null;
        }

        return [
            'version' => $payload['version'],
            'advertiser' => $advertiser,
            'headline' => $headline,
            'body' => $body,
            'link_url' => $linkUrl,
            'link_label' => $linkLabel,
        ];
    }

    private static function text($value, int $max, bool $multiline): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        if ($multiline) {
            $value = str_replace(["\r\n", "\r"], "\n", $value);
        } elseif (preg_match('/[\r\n\t]/', $value) === 1) {
            return null;
        }
        $clean = \Faoxima\Admin\Web\Support\AdClient::fx_ad_clean_text($value, $max + 1);
        $length = function_exists('mb_strlen') ? mb_strlen($clean, 'UTF-8') : strlen($clean);
        return $length > $max ? null : $clean;
    }

    private static function bound($value)
    {
        if (!is_string($value)) {
            return false;
        }
        if ($value === '') {
            return null;
        }
        if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value) !== 1) {
            return false;
        }
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));
        if ($moment === false || $moment->format('Y-m-d\TH:i:s\Z') !== $value) {
            return false;
        }
        return $moment->getTimestamp();
    }
}
