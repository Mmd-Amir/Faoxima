<?php

namespace Faoxima\Payments\Gateways\Blufox;

use Faoxima\Core\Http\Socks5Endpoint;

final class BluTransport
{
    public const HOST = 'openapi.sdb247.com';
    public const BASE = 'https://openapi.sdb247.com/openapi/v0/';
    public const ORIGIN = 'https://app.blubank.com';
    public const NS = 'solutions.saman.bluebank.services.';
    public const USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
    private const MAX_RESPONSE_BYTES = 8388608;

    private ?Socks5Endpoint $proxy;
    private ?int $timeoutCap = null;

    public function __construct(?Socks5Endpoint $proxy)
    {
        $this->proxy = $proxy;
    }

    public function capTimeout(int $seconds): void
    {
        $this->timeoutCap = max(5, $seconds);
    }

    public function viaProxy(): bool
    {
        return $this->proxy !== null;
    }

    public function post(string $path, string $body, ?string $reqMsg, ?string $respMsg, array $extraHeaders, string $requestId, int $timeout = 30): array
    {
        $contentType = $reqMsg !== null && $respMsg !== null
            ? 'content-type: application/x-protobuf;reqMsg="' . self::NS . $reqMsg . '"; respMsg="' . self::NS . $respMsg . '";'
            : 'content-type: application/x-protobuf';
        $headers = array_merge([
            'accept-language: fa-IR',
            'origin: ' . self::ORIGIN,
            'referer: ' . self::ORIGIN . '/',
            'x-request-id: ' . $requestId,
            $contentType,
            'Expect:',
        ], $extraHeaders);
        return $this->exec(self::BASE . $path, 'POST', $body, $headers, $timeout);
    }

    public function probe(int $timeout = 15): array
    {
        $res = $this->exec(self::BASE, 'GET', null, [
            'accept-language: fa-IR',
            'origin: ' . self::ORIGIN,
            'referer: ' . self::ORIGIN . '/',
            'x-request-id: ' . BluCrypto::uuid4(),
        ], $timeout);
        $timings = $res['timings'];
        if (!empty($res['transport_ok'])) {
            return [
                'ok' => true,
                'stage' => 'http',
                'error' => null,
                'message' => '',
                'timings' => $timings,
                'http_status' => $res['status'],
                'http2' => $res['http2'],
            ];
        }
        return [
            'ok' => false,
            'stage' => $res['stage'],
            'error' => $res['error'],
            'message' => $res['message'],
            'timings' => $timings,
            'http_status' => $res['status'] > 0 ? $res['status'] : null,
            'http2' => $res['http2'],
        ];
    }

    private function exec(string $url, string $method, ?string $body, array $headers, int $timeout): array
    {
        $out = ['transport_ok' => false, 'ok' => false, 'status' => 0, 'body' => '', 'error' => null, 'stage' => null, 'message' => '', 'http2' => false, 'timings' => []];
        if ($this->timeoutCap !== null) {
            $timeout = min($timeout, $this->timeoutCap);
        }
        if (!Requirements::transportOk($this->proxy !== null)) {
            $out['error'] = 'capability_missing';
            $out['stage'] = 'service';
            return $out;
        }
        $buffer = '';
        $overflow = false;
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(15, max(3, $timeout)),
            CURLOPT_TIMEOUT => max(5, $timeout),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$buffer, &$overflow): int {
                if (strlen($buffer) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $overflow = true;
                    return 0;
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if ($this->proxy !== null) {
            $opts += $this->proxy->curlOptions();
            $opts[CURLOPT_NOPROXY] = '';
        } else {
            $opts[CURLOPT_PROXY] = '';
            $opts[CURLOPT_NOPROXY] = '*';
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = (string) curl_error($ch);
        $info = curl_getinfo($ch);
        $proxyError = defined('CURLINFO_PROXY_ERROR') ? (int) curl_getinfo($ch, CURLINFO_PROXY_ERROR) : 0;
        $httpVersion = defined('CURLINFO_HTTP_VERSION') ? (int) curl_getinfo($ch, CURLINFO_HTTP_VERSION) : 0;
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        unset($ch);
        $out['status'] = (int) ($info['http_code'] ?? 0);
        $out['http2'] = defined('CURL_HTTP_VERSION_2_0') && $httpVersion === CURL_HTTP_VERSION_2_0;
        $out['timings'] = self::timings(is_array($info) ? $info : []);
        if ($overflow) {
            $out['error'] = 'gateway_error';
            $out['stage'] = 'http';
            $out['message'] = 'response too large';
            return $out;
        }
        if ($ok === false || $errno !== 0) {
            [$code, $stage] = $this->classify($errno, $error, is_array($info) ? $info : [], $proxyError);
            $out['error'] = $code;
            $out['stage'] = $stage;
            $out['message'] = $this->scrub($error);
            return $out;
        }
        $out['transport_ok'] = $out['status'] > 0;
        $out['body'] = $buffer;
        $out['ok'] = $out['status'] >= 200 && $out['status'] < 300;
        if (!$out['transport_ok']) {
            $out['error'] = 'gateway_error';
            $out['stage'] = 'http';
        }
        return $out;
    }

    private static function timings(array $info): array
    {
        $ms = static function ($value): int {
            return (int) round(((float) $value) * 1000);
        };
        return [
            'dns' => $ms($info['namelookup_time'] ?? 0),
            'connect' => $ms($info['connect_time'] ?? 0),
            'tls' => $ms($info['appconnect_time'] ?? 0),
            'total' => $ms($info['total_time'] ?? 0),
        ];
    }

    private function scrub(string $text): string
    {
        if ($this->proxy !== null) {
            foreach ([$this->proxy->password, $this->proxy->username] as $secret) {
                if (strlen($secret) >= 3) {
                    $text = str_replace($secret, '***', $text);
                }
            }
        }
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
        return function_exists('mb_substr') ? mb_substr($text, 0, 200, 'UTF-8') : substr($text, 0, 200);
    }

    private static function proxyCode(int $proxyError): ?array
    {
        $groups = [
            'proxy_auth_failed' => ['CURLPX_NO_AUTH', 'CURLPX_SEND_AUTH', 'CURLPX_RECV_AUTH', 'CURLPX_USER_REJECTED', 'CURLPX_LONG_USER', 'CURLPX_LONG_PASSWD'],
            'proxy_dns_failure' => ['CURLPX_RESOLVE_HOST', 'CURLPX_REPLY_HOST_UNREACHABLE', 'CURLPX_LONG_HOSTNAME'],
            'proxy_rejected' => ['CURLPX_REPLY_CONNECTION_REFUSED', 'CURLPX_REPLY_NETWORK_UNREACHABLE', 'CURLPX_REPLY_NOT_ALLOWED', 'CURLPX_REPLY_TTL_EXPIRED', 'CURLPX_REPLY_GENERAL_SERVER_FAILURE', 'CURLPX_REPLY_COMMAND_NOT_SUPPORTED', 'CURLPX_REPLY_ADDRESS_TYPE_NOT_SUPPORTED', 'CURLPX_REPLY_UNASSIGNED'],
            'proxy_failure' => ['CURLPX_BAD_VERSION', 'CURLPX_BAD_ADDRESS_TYPE', 'CURLPX_CLOSED', 'CURLPX_RECV_CONNECT', 'CURLPX_SEND_CONNECT', 'CURLPX_RECV_REQACK', 'CURLPX_RECV_ADDRESS', 'CURLPX_SEND_REQUEST', 'CURLPX_REQUEST_FAILED', 'CURLPX_UNKNOWN_FAIL', 'CURLPX_UNKNOWN_MODE'],
        ];
        $stages = ['proxy_auth_failed' => 'proxy_auth', 'proxy_dns_failure' => 'proxy_connect', 'proxy_rejected' => 'proxy_connect', 'proxy_failure' => 'proxy_greeting'];
        foreach ($groups as $code => $names) {
            foreach ($names as $name) {
                if (defined($name) && (int) constant($name) === $proxyError) {
                    return [$code, $stages[$code]];
                }
            }
        }
        return null;
    }

    private function classify(int $errno, string $message, array $info, int $proxyError): array
    {
        $connected = (float) ($info['connect_time'] ?? 0) > 0;
        $tlsDone = (float) ($info['appconnect_time'] ?? 0) > 0;
        if ($this->proxy !== null) {
            if ($proxyError > 0) {
                $mapped = self::proxyCode($proxyError);
                if ($mapped !== null) {
                    return $mapped;
                }
            }
            if ($errno === 5) {
                return ['proxy_unreachable', 'proxy_tcp'];
            }
            if (preg_match('/authentication|rejected|password|credentials/i', $message)) {
                return ['proxy_auth_failed', 'proxy_auth'];
            }
            if (preg_match('/resolve|host unreachable|\(4\)/i', $message) && stripos($message, 'SOCKS') !== false) {
                return ['proxy_dns_failure', 'proxy_connect'];
            }
            if (stripos($message, 'SOCKS') !== false || $errno === 97) {
                return [$connected ? 'proxy_rejected' : 'proxy_unreachable', $connected ? 'proxy_connect' : 'proxy_tcp'];
            }
            if (($errno === 7 || $errno === 28) && !$connected) {
                return ['proxy_unreachable', 'proxy_tcp'];
            }
        }
        if ($errno === 6) {
            return ['dns_failure', 'dns'];
        }
        if ($errno === 7) {
            return ['gateway_unreachable', 'tcp'];
        }
        if ($errno === 28) {
            if (!$connected) {
                return ['gateway_timeout', 'tcp'];
            }
            return ['gateway_timeout', $tlsDone ? 'http' : 'tls'];
        }
        if (in_array($errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 83, 90, 91], true)) {
            return ['tls_failure', 'tls'];
        }
        if (in_array($errno, [1, 4], true)) {
            return ['http2_unavailable', 'tls'];
        }
        if (in_array($errno, [16, 92], true)) {
            return ['gateway_error', 'http'];
        }
        if (in_array($errno, [52, 55, 56], true)) {
            return [$tlsDone ? 'gateway_error' : 'gateway_unreachable', $tlsDone ? 'http' : 'tls'];
        }
        return ['network_error', $connected ? ($tlsDone ? 'http' : 'tls') : 'tcp'];
    }
}
