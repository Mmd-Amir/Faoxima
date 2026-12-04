<?php

declare(strict_types=1);

namespace Faoxima\Services\Panels\Proxy;

use CurlHandle;
use Faoxima\Core\Http\Socks5Endpoint;
use PDO;
use Throwable;

final class PanelProxyRoute
{
    private const CACHE_TTL = 30.0;

    private static ?array $cache = null;
    private static ?array $override = null;

    public static function apply(mixed $handle, ?string $url = null): bool
    {
        if (!($handle instanceof CurlHandle)) {
            return false;
        }
        if ($url === null || $url === '') {
            $effective = curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
            $url = is_string($effective) ? $effective : '';
        }
        $endpoint = self::endpointFor($url);
        if ($endpoint === null) {
            return false;
        }
        return curl_setopt_array($handle, $endpoint->curlOptions());
    }

    public static function endpointFor(string $url): ?Socks5Endpoint
    {
        $target = self::parse($url);
        if ($target === null) {
            return null;
        }
        if (self::$override !== null && self::matches(self::$override['base'], $target)) {
            return self::$override['endpoint'];
        }
        $best = -1;
        $owners = [];
        foreach (self::routes() as $route) {
            if (!self::matches($route['base'], $target)) {
                continue;
            }
            $length = strlen($route['base']['path']);
            if ($length > $best) {
                $best = $length;
                $owners = [];
            }
            if ($length === $best) {
                $owners[] = $route;
            }
        }
        if (!$owners) {
            return null;
        }
        $profileIds = array_values(array_unique(array_map(static fn (array $route): int => $route['profile_id'], $owners)));
        if (count($profileIds) > 1) {
            if (class_exists(\Faoxima\Services\Panels\PanelHttp::class)) {
                \Faoxima\Services\Panels\PanelHttp::faoxima_dedup_error_log(
                    'panel_proxy_ambiguous|' . $target['scheme'] . '://' . $target['host'] . ':' . $target['port'],
                    '[panel_proxy] panels ' . implode(',', array_map(static fn (array $route): int => $route['panel_id'], $owners)) . ' share an API address but have different proxy assignments; connecting directly.'
                );
            }
            return null;
        }
        return $owners[0]['endpoint'];
    }

    public static function withOverride(array $panel, Socks5Endpoint $endpoint, callable $action)
    {
        $base = self::parse(self::apiBase((string) ($panel['type'] ?? ''), (string) ($panel['url_panel'] ?? '')));
        $previous = self::$override;
        self::$override = $base === null ? null : ['base' => $base, 'endpoint' => $endpoint];
        try {
            return $action();
        } finally {
            self::$override = $previous;
        }
    }

    public static function apiBase(string $type, string $url): string
    {
        $url = trim($url);
        if ($type === 'guard' && ($url === '' || $url === '/') && defined('GUARD_CORE_BASE_URL')) {
            $url = (string) GUARD_CORE_BASE_URL;
        }
        return rtrim($url, '/');
    }

    public static function baseKey(string $type, string $url): ?string
    {
        $base = self::parse(self::apiBase($type, $url));
        return $base === null ? null : $base['scheme'] . '://' . $base['host'] . ':' . $base['port'] . $base['path'];
    }

    public static function forget(): void
    {
        self::$cache = null;
    }

    private static function routes(): array
    {
        $now = microtime(true);
        if (self::$cache !== null && $now - self::$cache['at'] < self::CACHE_TTL) {
            return self::$cache['routes'];
        }
        $routes = self::$cache['routes'] ?? [];
        $pdo = $GLOBALS['pdo'] ?? null;
        if ($pdo instanceof PDO) {
            try {
                $routes = [];
                foreach (ProxyProfileStore::routes($pdo) as $row) {
                    $base = self::parse(self::apiBase((string) ($row['type'] ?? ''), (string) ($row['url_panel'] ?? '')));
                    if ($base === null) {
                        continue;
                    }
                    $endpoint = null;
                    $profileId = $row['profile_id'] !== null && $row['host'] !== null ? (int) $row['profile_id'] : 0;
                    if ($profileId > 0) {
                        $parsed = Socks5Endpoint::parse([
                            'host' => (string) $row['host'],
                            'port' => (string) $row['port'],
                            'username' => (string) $row['username'],
                            'password' => (string) $row['password'],
                        ]);
                        $endpoint = $parsed['endpoint'];
                        if ($endpoint === null) {
                            $profileId = 0;
                        }
                    }
                    $routes[] = ['panel_id' => (int) $row['id'], 'profile_id' => $profileId, 'base' => $base, 'endpoint' => $endpoint];
                }
            } catch (Throwable $e) {
                $routes = self::$cache['routes'] ?? [];
            }
        }
        self::$cache = ['at' => $now, 'routes' => $routes];
        return $routes;
    }

    private static function matches(array $base, array $target): bool
    {
        if ($base['scheme'] !== $target['scheme'] || $base['host'] !== $target['host'] || $base['port'] !== $target['port']) {
            return false;
        }
        if ($base['path'] === '' || $target['path'] === $base['path']) {
            return true;
        }
        return str_starts_with($target['path'], $base['path'] . '/');
    }

    private static function parse(string $url): ?array
    {
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        return ['scheme' => $scheme, 'host' => rtrim($host, '.'), 'port' => $port, 'path' => $path];
    }
}
