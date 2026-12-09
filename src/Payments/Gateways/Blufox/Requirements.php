<?php

namespace Faoxima\Payments\Gateways\Blufox;

final class Requirements
{
    public static function check(): array
    {
        $items = [];
        $curl = extension_loaded('curl') && function_exists('curl_init');
        $version = $curl && function_exists('curl_version') ? curl_version() : [];
        $features = is_array($version) ? (int) ($version['features'] ?? 0) : 0;
        $curlHttp2 = $curl && defined('CURL_VERSION_HTTP2') && ($features & CURL_VERSION_HTTP2) !== 0 && defined('CURL_HTTP_VERSION_2TLS');
        $curlSsl = $curl && defined('CURL_VERSION_SSL') && ($features & CURL_VERSION_SSL) !== 0;
        $socks = $curl && defined('CURLPROXY_SOCKS5_HOSTNAME');
        $openssl = extension_loaded('openssl') && function_exists('openssl_encrypt');
        $ecdh = $openssl && function_exists('openssl_pkey_derive') && defined('OPENSSL_KEYTYPE_EC')
            && function_exists('openssl_get_curve_names') && in_array('prime256v1', (array) openssl_get_curve_names(), true);
        $gcm = $openssl && in_array('aes-256-gcm', array_map('strtolower', (array) openssl_get_cipher_methods()), true);
        $mb = function_exists('mb_check_encoding');
        $items[] = ['key' => 'curl', 'ok' => $curl, 'label' => 'افزونه cURL در PHP'];
        $items[] = ['key' => 'curl_ssl', 'ok' => $curlSsl, 'label' => 'پشتیبانی TLS در cURL' . (is_array($version) && isset($version['ssl_version']) ? ' (' . $version['ssl_version'] . ')' : '')];
        $items[] = ['key' => 'curl_http2', 'ok' => $curlHttp2, 'label' => 'پشتیبانی HTTP/2 در cURL' . (is_array($version) && isset($version['version']) ? ' (libcurl ' . $version['version'] . ')' : '')];
        $items[] = ['key' => 'curl_socks5h', 'ok' => $socks, 'label' => 'پشتیبانی SOCKS5 با DNS سمت پراکسی'];
        $items[] = ['key' => 'openssl', 'ok' => $openssl, 'label' => 'افزونه OpenSSL در PHP'];
        $items[] = ['key' => 'ecdh', 'ok' => $ecdh, 'label' => 'تبادل کلید ECDH روی منحنی P-256 (openssl_pkey_derive)'];
        $items[] = ['key' => 'aes_gcm', 'ok' => $gcm, 'label' => 'رمزنگاری AES-256-GCM'];
        $items[] = ['key' => 'mbstring', 'ok' => $mb, 'label' => 'افزونه mbstring در PHP'];
        $items[] = ['key' => 'secret_store', 'ok' => Settings::secretStoreAvailable(), 'label' => 'ذخیره رمزنگاری‌شده اسرار روی سرور'];
        $missing = array_values(array_filter($items, static function (array $item): bool {
            return !$item['ok'];
        }));
        return ['ok' => $missing === [], 'items' => $items, 'missing' => array_column($missing, 'label')];
    }

    public static function transportOk(bool $viaProxy): bool
    {
        static $cache = [];
        $key = $viaProxy ? 'proxy' : 'direct';
        if (!isset($cache[$key])) {
            $required = $viaProxy ? ['curl', 'curl_ssl', 'curl_http2', 'curl_socks5h'] : ['curl', 'curl_ssl', 'curl_http2'];
            $cache[$key] = true;
            foreach (self::check()['items'] as $item) {
                if (in_array($item['key'], $required, true) && !$item['ok']) {
                    $cache[$key] = false;
                }
            }
        }
        return $cache[$key];
    }

    public static function ok(): bool
    {
        static $ok = null;
        if ($ok === null) {
            $ok = self::check()['ok'];
        }
        return $ok;
    }
}
