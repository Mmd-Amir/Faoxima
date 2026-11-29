<?php

namespace Faoxima\Admin\Telegram\Advertising;

final class VersionMessageAd
{
    public static function append(string $message): string
    {
        try {
            $document = self::fetch();
            if ($document === null) {
                return $message;
            }
            $ad = SignedAdVerifier::verify($document, time());
            if ($ad === null) {
                return $message;
            }
            return VersionAdFormatter::append($message, VersionAdFormatter::block($ad));
        } catch (\Throwable $e) {
            return $message;
        }
    }

    private static function fetch(): ?array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached') || !TrustedKeys::hasAny()) {
            return null;
        }
        $domain = \Faoxima\Admin\Web\Support\AdBoot::fx_ad_gate_optional();
        if ($domain === null) {
            return null;
        }
        $query = http_build_query([
            'placement' => SignedAdVerifier::PLACEMENT,
            '_' => bin2hex(random_bytes(8)),
        ], '', '&', PHP_QUERY_RFC3986);
        $body = \Faoxima\Admin\Web\Support\AdClient::fx_ad_fetch_raw('https://' . $domain . \Faoxima\Admin\Web\Support\AdClient::fx_ad_endpoint_path() . '?' . $query);
        if ($body === null) {
            return null;
        }
        $document = json_decode($body, true, 12);
        return is_array($document) ? $document : null;
    }
}
