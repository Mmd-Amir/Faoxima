<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

use Throwable;

final class Http
{
    public const MAX_RESPONSE_BYTES = 524288;

    private const UNSENT_ERRNOS = [1, 3, 5, 6, 7, 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 83, 90, 91];

    public static function origin(string $url): ?string
    {
        $url = trim($url);
        if (!preg_match('~^https://([A-Za-z0-9.-]{1,253})(?::([0-9]{1,5}))?/?$~D', $url, $parts)) {
            return null;
        }
        $host = strtolower($parts[1]);
        if (!self::validHost($host)) {
            return null;
        }
        if (isset($parts[2]) && ((int) $parts[2] < 1 || (int) $parts[2] > 65535)) {
            return null;
        }
        return 'https://' . $host . (isset($parts[2]) && (int) $parts[2] !== 443 ? ':' . (int) $parts[2] : '');
    }

    public static function validHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return self::publicAddress($host);
        }
        if (strlen($host) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/D', $host)) {
            return false;
        }
        return !preg_match('/(?:^|\.)(?:localhost|local|internal|intranet|lan|home|corp|localdomain)$/D', $host);
    }

    public static function publicAddress(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        $flags = FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
            $flags |= FILTER_FLAG_GLOBAL_RANGE;
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, $flags)) {
            return false;
        }
        $long = ip2long($ip);
        foreach ([['100.64.0.0', 10], ['0.0.0.0', 8], ['127.0.0.0', 8], ['169.254.0.0', 16], ['192.0.0.0', 24], ['198.18.0.0', 15], ['224.0.0.0', 4], ['240.0.0.0', 4]] as [$net, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($long & $mask) === (ip2long($net) & $mask)) {
                return false;
            }
        }
        return true;
    }

    public static function checkoutUrl($url, array $allowedHosts): string
    {
        if (!is_string($url)) {
            return '';
        }
        $url = trim($url);
        if ($url === '' || strlen($url) > 1000 || preg_match('/[\x00-\x20\x7f"\'<>\\\\]/', $url)) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || !isset($parts['host'])) {
            return '';
        }
        $host = strtolower((string) $parts['host']);
        if (!self::validHost($host) || !in_array($host, array_map('strtolower', $allowedHosts), true)) {
            return '';
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return '';
        }
        return $url;
    }

    public static function request(string $origin, string $method, string $pathAndQuery, array $headers, ?string $body, int $timeoutMs, bool $idempotent): array
    {
        $result = ['ok' => false, 'status' => 0, 'json' => null, 'retry_after' => 0, 'error' => '', 'uncertain' => false];
        $origin = self::origin($origin);
        if ($origin === null || $pathAndQuery === '' || $pathAndQuery[0] !== '/') {
            return ['error' => 'invalid_destination'] + $result;
        }
        if (!function_exists('curl_init')) {
            return ['error' => 'curl_unavailable'] + $result;
        }
        $host = (string) parse_url($origin, PHP_URL_HOST);
        $port = (int) (parse_url($origin, PHP_URL_PORT) ?: 443);
        $addresses = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$host] : @gethostbynamel($host);
        if (!is_array($addresses) || $addresses === []) {
            return ['error' => 'dns_failed'] + $result;
        }
        foreach ($addresses as $address) {
            if (!self::publicAddress((string) $address)) {
                return ['error' => 'blocked_destination'] + $result;
            }
        }
        $timeoutMs = max(2000, min(20000, $timeoutMs));
        $raw = '';
        $overflow = false;
        $retryAfter = 0;
        $headerLines = ['Accept: application/json'];
        foreach ($headers as $line) {
            $line = (string) $line;
            if ($line !== '' && !preg_match('/[\r\n]/', $line)) {
                $headerLines[] = $line;
            }
        }
        $options = [
            CURLOPT_URL => $origin . $pathAndQuery,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeoutMs),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $addresses[0]],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_USERAGENT => 'Faoxima-CustomGateway/1',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw, &$overflow): int {
                if (strlen($raw) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $overflow = true;
                    return 0;
                }
                $raw .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                if (preg_match('/^Retry-After:\s*(\d{1,6})\s*$/iD', trim($line), $match)) {
                    $retryAfter = min(3600, (int) $match[1]);
                }
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        try {
            $curl = curl_init();
            curl_setopt_array($curl, $options);
            $executed = curl_exec($curl);
            $errno = curl_errno($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        } catch (Throwable $e) {
            return ['error' => 'transport_exception', 'uncertain' => !$idempotent] + $result;
        }
        $result['status'] = $status;
        $result['retry_after'] = $retryAfter;
        if ($executed === false || $errno !== 0) {
            $timedOut = $errno === CURLE_OPERATION_TIMEDOUT;
            $sent = $timedOut || $overflow || !in_array($errno, self::UNSENT_ERRNOS, true);
            $result['error'] = $overflow ? 'response_too_large' : ($timedOut ? 'timeout' : 'transport_failed');
            $result['uncertain'] = !$idempotent && ($sent || $status >= 200);
            return $result;
        }
        $result['ok'] = true;
        $decoded = json_decode($raw, true, 32);
        $result['json'] = is_array($decoded) ? $decoded : null;
        if (!$idempotent && ($status >= 500 || $status === 0)) {
            $result['uncertain'] = true;
        }
        return $result;
    }

    public static function log(string $event, string $message, array $context = []): void
    {
        if (function_exists('rx_log_event')) {
            try {
                rx_log_event($event, $message, $context);
                return;
            } catch (Throwable $e) {
            }
        }
        error_log('[custom-gateway] ' . $event . ': ' . $message . ($context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)));
    }
}
