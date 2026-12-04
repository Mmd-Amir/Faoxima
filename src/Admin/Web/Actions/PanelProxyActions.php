<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Actions;

use Faoxima\Core\Http\Socks5Endpoint;
use Faoxima\Cron\Monitoring\PanelHealthCheck;
use Faoxima\Cron\Monitoring\PanelHealthStore;
use Faoxima\Services\Panels\Proxy\PanelProxyRoute;
use Faoxima\Services\Panels\Proxy\ProxyProfileStore;
use PDO;
use Throwable;

final class PanelProxyActions
{
    public const READ_ACTIONS = ['list', 'get'];
    public const WRITE_ACTIONS = ['save', 'delete', 'test'];
    public const ADMIN_ACTIONS = ['get', 'save', 'delete', 'test'];
    private const TEST_DEADLINE_SECONDS = 15;
    private const TEST_WINDOW_SECONDS = 60;
    private const TEST_WINDOW_LIMIT = 40;
    private const SESSION_TEST_KEY = 'fx_panel_proxy_tests';

    public static function handle(PDO $pdo, string $action): never
    {
        if (!ProxyProfileStore::ensureTables($pdo)) {
            self::fail('migration_required', 409);
        }
        try {
            match ($action) {
                'list' => self::list($pdo),
                'get' => self::get($pdo),
                'save' => self::save($pdo),
                'delete' => self::delete($pdo),
                'test' => self::test($pdo),
                default => self::fail('unknown_action', 400),
            };
        } catch (Throwable $e) {
            error_log('[panel_proxy] ' . $action . ' failed: ' . get_class($e) . ': ' . $e->getMessage());
            self::fail('server', 500);
        }
        self::fail('server', 500);
    }

    private static function list(PDO $pdo): never
    {
        $catalog = self::catalog($pdo);
        $assignments = ProxyProfileStore::assignments($pdo);
        $names = ProxyProfileStore::names($pdo);
        $page = ProxyProfileStore::page($pdo, self::intParam($_GET['page'] ?? null) ?? 1);

        $panelsByProfile = [];
        foreach ($assignments as $panelId => $profileId) {
            if (isset($catalog[$panelId])) {
                $panelsByProfile[$profileId][] = ['id' => $panelId, 'name' => $catalog[$panelId]['name']];
            }
        }

        $profiles = [];
        foreach ($page['profiles'] as $row) {
            $id = (int) $row['id'];
            $profiles[] = [
                'id' => $id,
                'name' => (string) $row['name'],
                'endpoint' => self::displayEndpoint((string) $row['host'], (int) $row['port']),
                'has_auth' => (string) $row['username'] !== '',
                'panels' => $panelsByProfile[$id] ?? [],
                'updated_at' => (int) $row['updated_at'],
            ];
        }

        $panels = [];
        foreach ($catalog as $panelId => $panel) {
            $ownerId = $assignments[$panelId] ?? null;
            $panels[] = [
                'id' => $panelId,
                'name' => $panel['name'],
                'type_label' => $panel['type_label'],
                'profile_id' => $ownerId,
                'profile_name' => $ownerId !== null ? ($names[$ownerId] ?? '') : '',
            ];
        }

        self::respond([
            'ok' => true,
            'profiles' => $profiles,
            'page' => $page['page'],
            'pages' => $page['pages'],
            'total' => $page['total'],
            'page_size' => ProxyProfileStore::PAGE_SIZE,
            'panels' => $panels,
        ]);
    }

    private static function get(PDO $pdo): never
    {
        $id = self::intParam($_GET['id'] ?? null);
        $row = $id === null ? null : ProxyProfileStore::find($pdo, $id);
        if ($row === null) {
            self::fail('not_found', 404);
        }
        $panelIds = [];
        foreach (ProxyProfileStore::assignments($pdo) as $panelId => $profileId) {
            if ($profileId === $id) {
                $panelIds[] = $panelId;
            }
        }
        self::respond([
            'ok' => true,
            'profile' => [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'host' => (string) $row['host'],
                'port' => (int) $row['port'],
                'username' => (string) $row['username'],
                'has_password' => (string) $row['password'] !== '',
                'panel_ids' => $panelIds,
            ],
        ]);
    }

    private static function save(PDO $pdo): never
    {
        $profileId = self::intParam($_POST['id'] ?? null);
        $stored = null;
        if ($profileId !== null) {
            $stored = ProxyProfileStore::find($pdo, $profileId);
            if ($stored === null) {
                self::fail('not_found', 404);
            }
        }

        $errors = [];
        $name = self::profileName($_POST['name'] ?? null, $errors);
        $parsed = Socks5Endpoint::parse(self::endpointInput($stored));
        $errors += $parsed['errors'];
        $catalog = self::catalog($pdo);
        $panelIds = self::panelIds($_POST['panel_ids'] ?? null, $catalog, $errors);
        if ($errors || $parsed['endpoint'] === null) {
            self::fail('invalid', 422, ['errors' => $errors]);
        }

        $assignments = ProxyProfileStore::assignments($pdo);
        $shared = self::sharedAddressConflicts($catalog, $assignments, $profileId, $panelIds);
        if ($shared) {
            self::fail('shared_address', 422, ['groups' => $shared]);
        }

        $reassignIds = self::panelIds($_POST['reassign_ids'] ?? null, $catalog, $ignored);
        $result = ProxyProfileStore::save($pdo, $profileId, $name, $parsed['endpoint'], $panelIds, $reassignIds);
        if (!$result['ok']) {
            if ($result['error'] === 'conflict') {
                $names = ProxyProfileStore::names($pdo);
                $conflicts = [];
                foreach ($result['conflicts'] as $panelId => $ownerId) {
                    $conflicts[] = [
                        'panel_id' => $panelId,
                        'panel_name' => $catalog[$panelId]['name'] ?? ('#' . $panelId),
                        'profile_id' => $ownerId,
                        'profile_name' => $names[$ownerId] ?? ('#' . $ownerId),
                    ];
                }
                self::fail('conflict', 409, ['conflicts' => $conflicts]);
            }
            self::fail($result['error'], $result['error'] === 'not_found' ? 404 : 422);
        }
        PanelProxyRoute::forget();
        self::respond([
            'ok' => true,
            'id' => $result['id'],
            'created' => $profileId === null,
            'reassigned' => array_values(array_map(static fn (int $id): string => $catalog[$id]['name'] ?? ('#' . $id), $result['reassigned'])),
        ]);
    }

    private static function delete(PDO $pdo): never
    {
        $id = self::intParam($_POST['id'] ?? null);
        if ($id === null) {
            self::fail('not_found', 404);
        }
        if (($_POST['confirm'] ?? '') !== '1') {
            self::fail('confirm_required', 422);
        }
        $result = ProxyProfileStore::delete($pdo, $id);
        if (!$result['ok']) {
            self::fail('not_found', 404);
        }
        PanelProxyRoute::forget();
        $catalog = self::catalog($pdo);
        $released = [];
        foreach ($result['released'] as $panelId) {
            if (isset($catalog[$panelId])) {
                $released[] = $catalog[$panelId]['name'];
            }
        }
        self::respond(['ok' => true, 'released' => $released]);
    }

    private static function test(PDO $pdo): never
    {
        $now = time();
        $recent = array_values(array_filter(
            is_array($_SESSION[self::SESSION_TEST_KEY] ?? null) ? $_SESSION[self::SESSION_TEST_KEY] : [],
            static fn ($at): bool => is_int($at) && $now - $at < self::TEST_WINDOW_SECONDS
        ));
        if (count($recent) >= self::TEST_WINDOW_LIMIT) {
            self::fail('throttled', 429);
        }
        $recent[] = $now;
        $_SESSION[self::SESSION_TEST_KEY] = $recent;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $profileId = self::intParam($_POST['id'] ?? null);
        $stored = $profileId === null ? null : ProxyProfileStore::find($pdo, $profileId);
        $parsed = Socks5Endpoint::parse(self::endpointInput($stored));
        if ($parsed['endpoint'] === null) {
            self::fail('invalid', 422, ['errors' => $parsed['errors']]);
        }
        $endpoint = $parsed['endpoint'];

        $panelId = self::intParam($_POST['panel_id'] ?? null);
        $panels = self::registeredRows($pdo);
        if ($panelId === null || !isset($panels[$panelId])) {
            self::fail('panel_invalid', 422);
        }
        $panel = $panels[$panelId];

        if (function_exists('set_time_limit')) {
            @set_time_limit(self::TEST_DEADLINE_SECONDS + 30);
        }
        $result = PanelProxyRoute::withOverride($panel, $endpoint, static function () use ($panel): array {
            return PanelHealthCheck::run($panel, self::TEST_DEADLINE_SECONDS, false);
        });

        $status = (string) ($result['status'] ?? 'failed');
        $category = (string) ($result['category'] ?? '');
        self::respond([
            'ok' => true,
            'panel_id' => $panelId,
            'panel_name' => (string) ($panel['name_panel'] ?? ''),
            'status' => $status,
            'passed' => $status === 'ok',
            'category' => $category,
            'label' => $category !== '' ? PanelHealthCheck::categoryLabel($category) : '',
            'detail' => self::scrub((string) ($result['detail'] ?? ''), $endpoint, $panel),
            'http' => isset($result['http']) ? (int) $result['http'] : null,
            'duration_ms' => (int) ($result['duration_ms'] ?? 0),
            'endpoint' => $endpoint->display(),
        ]);
    }

    private static function endpointInput(?array $stored): array
    {
        $username = is_string($_POST['username'] ?? null) ? mb_substr($_POST['username'], 0, 300) : '';
        $password = is_string($_POST['password'] ?? null) ? mb_substr($_POST['password'], 0, 300) : '';
        if ($password === '' && ($_POST['keep_password'] ?? '') === '1' && $stored !== null && trim($username) !== '') {
            $password = (string) ($stored['password'] ?? '');
        }
        return [
            'host' => is_string($_POST['host'] ?? null) ? mb_substr($_POST['host'], 0, 300) : '',
            'port' => is_string($_POST['port'] ?? null) ? mb_substr($_POST['port'], 0, 16) : '',
            'username' => $username,
            'password' => $password,
        ];
    }

    private static function profileName(mixed $raw, array &$errors): string
    {
        $name = is_string($raw) ? trim((string) preg_replace('/\s+/u', ' ', $raw)) : '';
        if ($name === '') {
            $errors['name'] = 'یک نام برای پروکسی وارد کنید.';
        } elseif (mb_strlen($name, 'UTF-8') > ProxyProfileStore::NAME_MAX_LENGTH) {
            $errors['name'] = 'نام پروکسی حداکثر ۶۴ نویسه می‌تواند باشد.';
        } elseif (preg_match('/[\x00-\x1F\x7F<>]/u', $name)) {
            $errors['name'] = 'نام پروکسی نویسهٔ نامعتبر دارد.';
        }
        return $name;
    }

    private static function panelIds(mixed $raw, array $catalog, ?array &$errors): array
    {
        $errors ??= [];
        if (is_string($raw)) {
            $raw = $raw === '' ? [] : explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach (array_slice($raw, 0, 1000) as $value) {
            $id = self::intParam(is_string($value) ? trim($value) : $value);
            if ($id === null || !isset($catalog[$id])) {
                $errors['panels'] = 'یک یا چند پنل انتخاب‌شده معتبر نیست یا حذف شده است؛ فهرست را دوباره بارگذاری کنید.';
                continue;
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    private static function sharedAddressConflicts(array $catalog, array $assignments, ?int $profileId, array $panelIds): array
    {
        $self = $profileId ?? -1;
        $final = $assignments;
        foreach ($final as $panelId => $ownerId) {
            if ($profileId !== null && $ownerId === $profileId) {
                unset($final[$panelId]);
            }
        }
        foreach ($panelIds as $panelId) {
            $final[$panelId] = $self;
        }
        $touched = array_flip($panelIds);
        if ($profileId !== null) {
            foreach ($assignments as $panelId => $ownerId) {
                if ($ownerId === $profileId) {
                    $touched[$panelId] = true;
                }
            }
        }

        $groups = [];
        foreach ($catalog as $panelId => $panel) {
            if ($panel['base_key'] !== null) {
                $groups[$panel['base_key']][] = $panelId;
            }
        }
        $conflicts = [];
        foreach ($groups as $members) {
            if (count($members) < 2 || !array_intersect_key(array_flip($members), $touched)) {
                continue;
            }
            $owners = array_unique(array_map(static fn (int $id): int => $final[$id] ?? 0, $members));
            if (count($owners) > 1) {
                $conflicts[] = array_map(static fn (int $id): string => $catalog[$id]['name'], $members);
            }
        }
        return $conflicts;
    }

    private static function catalog(PDO $pdo): array
    {
        $catalog = [];
        foreach (self::registeredRows($pdo) as $panelId => $row) {
            $type = (string) ($row['type'] ?? '');
            $catalog[$panelId] = [
                'name' => (string) ($row['name_panel'] ?? ''),
                'type_label' => PanelHealthCheck::typeLabel($type),
                'base_key' => PanelProxyRoute::baseKey($type, (string) ($row['url_panel'] ?? '')),
            ];
        }
        return $catalog;
    }

    private static function registeredRows(PDO $pdo): array
    {
        return PanelHealthStore::registeredPanels($pdo);
    }

    private static function displayEndpoint(string $host, int $port): string
    {
        return (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port;
    }

    private static function scrub(string $text, Socks5Endpoint $endpoint, array $panel): string
    {
        $text = PanelHealthCheck::sanitize($text, $panel, 250);
        foreach ([$endpoint->password, $endpoint->username] as $secret) {
            if (strlen($secret) >= 3) {
                $text = str_replace($secret, '***', $text);
            }
        }
        return $text;
    }

    private static function intParam(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }
        if (!is_string($raw) || !preg_match('/^[1-9][0-9]{0,9}$/', $raw)) {
            return null;
        }
        $value = (int) $raw;
        return $value <= 4294967295 ? $value : null;
    }

    private static function fail(string $error, int $status, array $extra = []): never
    {
        self::respond(array_merge(['ok' => false, 'error' => $error], $extra), $status);
    }

    private static function respond(array $payload, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
        }
        $out = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        echo $out === false ? '{"ok":false,"error":"encode"}' : $out;
        exit;
    }
}
