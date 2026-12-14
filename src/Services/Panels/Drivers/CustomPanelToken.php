<?php

namespace Faoxima\Services\Panels\Drivers;

final class CustomPanelToken
{
    private static array $tokens = [];

    public static function validCredential(string $value): bool
    {
        return $value !== '' && strlen($value) <= 500 && !preg_match('/[\x00-\x1f\x7f]/', $value);
    }

    /**
     * Cache tokens only in memory. The transport must return the same response shape as panel requests.
     */
    public static function access(array $panel, array $login, callable $send, ?string $rejectedToken = null): array
    {
        $password = (string) ($panel['api_key'] ?? '');
        if (!self::validCredential($password)) {
            return ['status' => 401, 'retry' => 0, 'token' => null];
        }
        $cacheKey = 'faoxima:custom-api:auth:' . hash('sha256', serialize([
            $panel['code_panel'] ?? '', $panel['url_panel'] ?? '', $login, $password,
        ]));
        $shared = function_exists('apcu_enabled') && apcu_enabled();
        $cached = $shared ? (apcu_fetch($cacheKey) ?: []) : (self::$tokens[$cacheKey] ?? []);
        $now = time();
        if (($cached['expires'] ?? 0) > $now && ($cached['token'] ?? null) !== $rejectedToken) {
            return ['status' => 200, 'retry' => 0, 'token' => $cached['token']];
        }
        $lock = $cacheKey . ':refresh';
        if ($shared && !apcu_add($lock, 1, 25)) {
            return ['status' => 503, 'retry' => 2, 'token' => null];
        }
        try {
            $fresh = null;
            if ($shared) {
                $cached = apcu_fetch($cacheKey) ?: [];
                if (($cached['expires'] ?? 0) > time() && ($cached['token'] ?? null) !== $rejectedToken) {
                    return ['status' => 200, 'retry' => 0, 'token' => $cached['token']];
                }
            }
            if ($login['refresh_path'] !== '' && isset($cached['refresh'])) {
                $body = CustomPanelPayload::compose([$login['refresh_input'] => $cached['refresh']], $login['refresh_constants']);
                $result = $send($login['refresh_path'], $body, $login['encoding']);
                $fresh = self::parse($login, $result, $cached['refresh']);
                if ($fresh === null && !in_array($result['status'], [400, 401, 403], true)) {
                    return ['status' => $result['status'], 'retry' => $result['retry'], 'token' => null];
                }
            }
            if ($fresh === null) {
                $body = CustomPanelPayload::compose([
                    $login['user_field'] => $login['username'],
                    $login['password_field'] => $password,
                ], $login['constants']);
                $result = $send($login['path'], $body, $login['encoding']);
                $fresh = self::parse($login, $result);
                if ($fresh === null) {
                    return ['status' => $result['status'], 'retry' => $result['retry'], 'token' => null];
                }
            }
            if ($shared) {
                apcu_store($cacheKey, $fresh, max(3600, $fresh['expires'] - time()));
            } else {
                self::$tokens[$cacheKey] = $fresh;
            }
            return ['status' => 200, 'retry' => 0, 'token' => $fresh['token']];
        } finally {
            if ($shared) {
                apcu_delete($lock);
            }
        }
    }

    private static function parse(array $login, array $response, ?string $previousRefresh = null): ?array
    {
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return null;
        }
        $token = CustomPanelPayload::value($response['json'], $login['token_field']);
        if (!is_string($token) || strlen($token) > 8192 || !preg_match('/^[\x21-\x7e]+$/D', $token)) {
            return null;
        }
        $seconds = $login['expires_field'] === '' ? null : CustomPanelPayload::value($response['json'], $login['expires_field']);
        $ttl = filter_var($seconds, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $ttl = $ttl === false ? ($seconds === null ? 300 : 1) : min(86400, $ttl);
        $refresh = $login['refresh_path'] === '' ? null : CustomPanelPayload::value($response['json'], $login['refresh_token_field']);
        if (!is_string($refresh) || strlen($refresh) > 8192 || !self::validRefresh($refresh)) {
            $refresh = $previousRefresh;
        }
        return ['token' => $token, 'refresh' => $refresh, 'expires' => time() + max(1, $ttl - min(30, intdiv($ttl, 10)))];
    }

    private static function validRefresh(string $value): bool
    {
        return $value !== '' && !preg_match('/[\x00-\x1f\x7f]/', $value);
    }
}
