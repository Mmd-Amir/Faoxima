<?php

namespace Faoxima\Services\Panels\Drivers;

use PDO;
use Throwable;

final class Connector
{
    public const TYPE = 'connector';
    public const API_VERSION = '1';
    public const REQUIRED = ['create', 'read', 'configs', 'renew', 'delete'];
    public const OPTIONAL = ['set_enabled', 'reset_usage', 'rotate_configs', 'plans', 'lookup', 'on_hold', 'ip_limit', 'device_limit'];
    public const CONFIG_KINDS = ['subscription', 'link', 'file'];
    public const FILE_PROTOCOLS = ['wireguard', 'amneziawg', 'openvpn', 'other'];
    private const MAX_RESPONSE_BYTES = 4194304;
    private const MAX_FILE_BYTES = 1048576;
    private const MAX_MINIAPP_FILE_BYTES = 262144;
    private const MAX_CONFIG_ENTRIES = 32;
    private const MAX_LINK_BYTES = 8192;
    private const HEALTH_TTL = 300;
    private const HEALTH_STALE_TTL = 86400;
    private const CONFIG_CACHE_TTL = 900;
    private const OP_REUSE_WINDOW = 86400;
    private const USER_AGENT = 'Faoxima-Connector/1.0';

    private static $stateCache = [];

    public static function pdo(): ?PDO
    {
        global $pdo;
        if ($pdo instanceof PDO) {
            return $pdo;
        }
        try {
            if (\Faoxima\Core\Database\Db::runtimeReady()) {
                $connection = \Faoxima\Core\Database\Db::getDatabaseConnection();
                if ($connection instanceof PDO) {
                    return $connection;
                }
            }
        } catch (Throwable $e) {
        }
        return null;
    }

    public static function ensureSchema(): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }
        $pdo = self::pdo();
        if ($pdo === null) {
            return false;
        }
        try {
            $pdo->query("SELECT 1 FROM panel_connector_services LIMIT 0");
            $pdo->query("SELECT 1 FROM panel_connector LIMIT 0");
            return $ready = true;
        } catch (\PDOException $e) {
            if ($pdo->inTransaction() || $e->getCode() !== '42S02') {
                return false;
            }
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS panel_connector (
                code_panel VARCHAR(100) NOT NULL PRIMARY KEY,
                default_plan VARCHAR(128) NULL,
                health_json MEDIUMTEXT NULL,
                checked_at INT UNSIGNED NOT NULL DEFAULT 0,
                key_hint VARCHAR(16) NULL,
                key_changed_at INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at INT UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS panel_connector_services (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                code_panel VARCHAR(100) NOT NULL,
                username VARCHAR(191) NOT NULL,
                service_id VARCHAR(64) NOT NULL,
                id_invoice VARCHAR(191) NULL,
                plan_id VARCHAR(128) NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                create_payload MEDIUMTEXT NULL,
                pending_op MEDIUMTEXT NULL,
                configs_cache MEDIUMTEXT NULL,
                configs_at INT UNSIGNED NOT NULL DEFAULT 0,
                remote_state MEDIUMTEXT NULL,
                last_error VARCHAR(191) NULL,
                created_at INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY uq_connector_service (code_panel, username),
                UNIQUE KEY uq_connector_remote (code_panel, service_id),
                KEY idx_connector_status (code_panel, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            error_log('[connector] schema: ' . get_class($e));
            return false;
        }
        $ready = true;
        return true;
    }

    public static function isConnector($panel): bool
    {
        return is_array($panel) && (string) ($panel['type'] ?? '') === self::TYPE;
    }

    public static function normalizeBaseUrl($url): array
    {
        $url = trim((string) $url);
        if ($url === '' || strlen($url) > 512 || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return ['ok' => false, 'msg' => 'آدرس کانکتور خالی یا نامعتبر است.'];
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || trim((string) ($parts['host'] ?? '')) === '') {
            return ['ok' => false, 'msg' => 'آدرس کانکتور باید با https:// شروع شود و دامنه داشته باشد.'];
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return ['ok' => false, 'msg' => 'آدرس کانکتور نباید نام کاربری، رمز عبور، پارامتر ? یا # داشته باشد.'];
        }
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if (preg_match('~(^|/)\.{1,2}(/|$)~', $path) || strpos($path, '//') !== false) {
            return ['ok' => false, 'msg' => 'مسیر آدرس کانکتور نامعتبر است.'];
        }
        if (!preg_match('~/v' . self::API_VERSION . '$~i', $path)) {
            $path .= '/v' . self::API_VERSION;
        }
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        return ['ok' => true, 'url' => 'https://' . strtolower((string) $parts['host']) . $port . $path];
    }

    public static function keyValid($key): bool
    {
        $key = (string) $key;
        return strlen($key) >= 24 && strlen($key) <= 512 && preg_match('/^[\x21-\x7e]+$/', $key) === 1;
    }

    public static function keyHint($key): string
    {
        $key = trim((string) $key);
        if ($key === '') {
            return '';
        }
        return '••••' . substr($key, -4);
    }

    public static function config($panel): array
    {
        if (!is_array($panel)) {
            $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', (string) $panel, 'select');
        }
        if (!self::isConnector($panel)) {
            return ['ok' => false, 'msg' => 'connector panel not found'];
        }
        if (($panel['username_panel'] ?? '') === CustomPanelApi::MARKER) {
            $secret = (string) ($panel['api_key'] ?? '');
            $origin = CustomPanelApi::origin((string) ($panel['url_panel'] ?? ''));
            if ($origin === null || !CustomPanelToken::validCredential($secret)) {
                return ['ok' => false, 'msg' => 'آدرس یا اطلاعات ورود API سفارشی نامعتبر است.'];
            }
            return ['ok' => true, 'panel' => $panel, 'key' => $secret, 'base' => $origin];
        }
        $key = trim((string) ($panel['api_key'] ?? ''));
        if ($key === '') {
            return ['ok' => false, 'msg' => 'کلید کانکتور برای این پنل تنظیم نشده است.'];
        }
        $base = self::normalizeBaseUrl($panel['url_panel'] ?? '');
        if (empty($base['ok'])) {
            return ['ok' => false, 'msg' => (string) $base['msg']];
        }
        return ['ok' => true, 'panel' => $panel, 'key' => $key, 'base' => $base['url']];
    }

    public static function http(array $panel, string $method, string $path, $payload = null, string $idempotencyKey = '', array $query = []): array
    {
        if (self::isConnector($panel) && ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER) {
            try {
                $pdo = self::pdo();
                $profile = $pdo === null ? null : CustomPanelApi::profile($pdo, (string) ($panel['code_panel'] ?? ''));
                if ($profile !== null) {
                    return CustomPanelApi::dispatch($panel, $profile, strtoupper($method), $path, $payload, $idempotencyKey, $pdo);
                }
            } catch (Throwable $e) {
                error_log('[custom-panel-api] dispatch: ' . get_class($e));
                return ['http' => 0, 'body' => '', 'transport' => 'network', 'error' => '', 'retry_after' => 0];
            }
            return ['http' => 0, 'body' => '', 'transport' => 'config', 'error' => 'پروفایل API سفارشی پیدا نشد.', 'retry_after' => 0];
        }
        $config = self::config($panel);
        if (empty($config['ok'])) {
            return ['http' => 0, 'body' => '', 'transport' => 'config', 'error' => (string) $config['msg'], 'retry_after' => 0];
        }
        $method = strtoupper($method);
        $url = $config['base'] . '/' . ltrim($path, '/');
        if (!empty($query)) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $config['key'],
            'User-Agent: ' . self::USER_AGENT,
            'X-Faoxima-Request-Id: ' . bin2hex(random_bytes(8)),
        ];
        $body = null;
        if ($payload !== null) {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($body === false) {
                return ['http' => 0, 'body' => '', 'transport' => 'config', 'error' => 'request encoding failed', 'retry_after' => 0];
            }
            $headers[] = 'Content-Type: application/json';
        }
        if ($idempotencyKey !== '') {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $attempts = $method === 'GET' ? 2 : 1;
        $transport = 'network';
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $timeout = \Faoxima\Services\Panels\PanelHttp::faoxima_panel_timeout_info();
            $buffer = '';
            $tooLarge = false;
            $retryAfter = 0;
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_TIMEOUT, max(1, (int) $timeout['timeout']));
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, max(1, (int) $timeout['connect_timeout']));
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 0);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
                curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            }
            $tls = \Faoxima\Services\Panels\PanelHttp::faoxima_curl_tls_options();
            if (isset($tls[CURLOPT_CAINFO])) {
                curl_setopt($ch, CURLOPT_CAINFO, $tls[CURLOPT_CAINFO]);
            }
            if (isset($tls[CURLOPT_CAPATH])) {
                curl_setopt($ch, CURLOPT_CAPATH, $tls[CURLOPT_CAPATH]);
            }
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, $chunk) use (&$buffer, &$tooLarge) {
                if (strlen($buffer) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $buffer .= $chunk;
                return strlen($chunk);
            });
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($handle, $line) use (&$retryAfter) {
                if (preg_match('/^Retry-After:\s*(\d{1,6})\s*$/i', trim((string) $line), $match)) {
                    $retryAfter = (int) $match[1];
                }
                return strlen((string) $line);
            });
            \Faoxima\Services\Panels\Proxy\PanelProxyRoute::apply($ch, $url);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $executed = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = (int) curl_errno($ch);
            unset($ch);
            if ($tooLarge) {
                return ['http' => $httpCode, 'body' => '', 'transport' => 'too_large', 'error' => 'response too large', 'retry_after' => 0];
            }
            if ($executed !== false && $httpCode > 0) {
                return ['http' => $httpCode, 'body' => $buffer, 'transport' => 'ok', 'error' => '', 'retry_after' => $retryAfter];
            }
            if ($errno === 28) {
                $transport = 'timeout';
            } elseif ($errno === 6) {
                $transport = 'dns';
            } elseif (in_array($errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91], true)) {
                $transport = 'tls';
            } elseif ($errno === 7) {
                $transport = 'connection';
            } else {
                $transport = 'network';
            }
            $remaining = \Faoxima\Services\Panels\PanelHttp::faoxima_panel_monitor_remaining();
            if ($attempt >= $attempts || $transport !== 'timeout' || ($remaining !== null && $remaining <= 1.5)) {
                break;
            }
        }
        return ['http' => 0, 'body' => '', 'transport' => $transport, 'error' => $transport, 'retry_after' => 0];
    }

    public static function safeText($text, int $limit = 160): string
    {
        $text = strip_tags((string) $text);
        $text = preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $text);
        $text = preg_replace('/[A-Za-z0-9+\/=_\-]{40,}/', '…', (string) $text);
        $text = preg_replace('~[a-z][a-z0-9+.\-]*://\S+~i', '…', (string) $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $limit, 'UTF-8');
        }
        return substr($text, 0, $limit);
    }

    public static function transportMessage(string $transport): string
    {
        $messages = [
            'timeout' => 'کانکتور در زمان مجاز پاسخ نداد.',
            'dns' => 'دامنه کانکتور پیدا نشد (خطای DNS).',
            'tls' => 'اتصال امن TLS به کانکتور برقرار نشد؛ گواهی سرور را بررسی کنید.',
            'connection' => 'اتصال به سرور کانکتور برقرار نشد.',
            'too_large' => 'پاسخ کانکتور از حد مجاز بزرگ‌تر بود.',
            'network' => 'ارتباط شبکه با کانکتور قطع شد.',
        ];
        return $messages[$transport] ?? $messages['network'];
    }

    public static function decode(array $response): array
    {
        $out = [
            'ok' => false,
            'http' => (int) ($response['http'] ?? 0),
            'class' => 'unavailable',
            'code' => '',
            'message' => '',
            'data' => null,
            'retry_after' => (int) ($response['retry_after'] ?? 0),
        ];
        $transport = (string) ($response['transport'] ?? 'network');
        if ($transport !== 'ok') {
            if ($transport === 'config') {
                $out['class'] = 'config';
                $out['code'] = 'invalid_config';
                $out['message'] = self::safeText($response['error'] ?? '');
                return $out;
            }
            $out['class'] = $transport === 'tls' ? 'tls' : 'unavailable';
            $out['code'] = 'transport_' . $transport;
            $out['message'] = self::transportMessage($transport);
            return $out;
        }
        $http = $out['http'];
        $raw = (string) ($response['body'] ?? '');
        $data = $raw === '' ? null : json_decode($raw, true);
        $errorCode = '';
        $errorMessage = '';
        if (is_array($data) && is_array($data['error'] ?? null)) {
            $errorCode = is_string($data['error']['code'] ?? null) ? substr((string) preg_replace('/[^a-z0-9_]/', '', strtolower($data['error']['code'])), 0, 48) : '';
            $errorMessage = is_string($data['error']['message'] ?? null) ? self::safeText($data['error']['message']) : '';
            if ($out['retry_after'] <= 0 && is_numeric($data['error']['retry_after'] ?? null)) {
                $out['retry_after'] = max(0, min(86400, (int) $data['error']['retry_after']));
            }
        }
        $out['code'] = $errorCode;
        $out['message'] = $errorMessage;
        if ($http >= 300 && $http < 400) {
            $out['class'] = 'invalid';
            $out['code'] = 'redirect_refused';
            $out['message'] = 'کانکتور به آدرس دیگری هدایت کرد؛ هدایت (Redirect) مجاز نیست.';
            return $out;
        }
        if ($http === 202) {
            $out['class'] = 'pending';
            $out['code'] = $errorCode !== '' ? $errorCode : 'operation_pending';
            return $out;
        }
        if ($http === 204) {
            $out['ok'] = true;
            $out['class'] = 'success';
            $out['data'] = [];
            return $out;
        }
        if ($http >= 200 && $http < 300) {
            if (!is_array($data)) {
                $out['class'] = 'invalid';
                $out['code'] = 'invalid_json';
                $out['message'] = 'پاسخ کانکتور JSON معتبر نبود.';
                return $out;
            }
            $out['ok'] = true;
            $out['class'] = 'success';
            $out['data'] = $data;
            return $out;
        }
        if ($http === 401 || $http === 403) {
            $out['class'] = 'auth';
            $out['code'] = $errorCode !== '' ? $errorCode : ($http === 401 ? 'invalid_key' : 'forbidden');
        } elseif ($http === 404) {
            $out['class'] = 'missing';
            $out['code'] = $errorCode !== '' ? $errorCode : 'service_not_found';
        } elseif ($http === 409) {
            $out['class'] = $errorCode === 'operation_in_progress' ? 'pending' : 'conflict';
            $out['code'] = $errorCode !== '' ? $errorCode : 'conflict';
        } elseif ($http === 429) {
            $out['class'] = 'throttled';
            $out['code'] = $errorCode !== '' ? $errorCode : 'rate_limited';
        } elseif ($http === 503 && in_array($errorCode, ['operation_pending', 'config_pending'], true)) {
            $out['class'] = 'pending';
        } elseif ($http >= 500) {
            $out['class'] = 'unavailable';
            $out['code'] = $errorCode !== '' ? $errorCode : 'upstream_unavailable';
        } elseif (in_array($errorCode, ['unsupported_action', 'unsupported_capability', 'unsupported_option'], true) || $http === 501) {
            $out['class'] = 'unsupported';
        } else {
            $out['class'] = 'rejected';
            $out['code'] = $errorCode !== '' ? $errorCode : 'http_' . $http;
        }
        if ($out['message'] === '') {
            $out['message'] = self::classMessage($out['class'], $out['code']);
        }
        return $out;
    }

    public static function classMessage(string $class, string $code = ''): string
    {
        $messages = [
            'auth' => 'کلید کانکتور معتبر نیست یا دسترسی کافی ندارد.',
            'missing' => 'سرویس در کانکتور پیدا نشد.',
            'conflict' => 'درخواست با وضعیت فعلی سرویس در کانکتور تداخل دارد.',
            'throttled' => 'محدودیت تعداد درخواست کانکتور فعال شد؛ کمی بعد دوباره تلاش کنید.',
            'unavailable' => 'کانکتور یا پنل متصل به آن موقتاً در دسترس نیست.',
            'pending' => 'عملیات در کانکتور در حال انجام است و نتیجه آن بعداً بررسی می‌شود.',
            'unsupported' => 'این عملیات توسط پنل متصل پشتیبانی نمی‌شود.',
            'rejected' => 'کانکتور درخواست را نپذیرفت.',
            'invalid' => 'پاسخ کانکتور ساختار مورد انتظار را نداشت.',
            'tls' => 'اتصال امن TLS به کانکتور برقرار نشد.',
            'config' => 'تنظیمات کانکتور کامل نیست.',
        ];
        $message = $messages[$class] ?? $messages['unavailable'];
        return $code !== '' && $class !== 'unavailable' ? $message . ' (' . $code . ')' : $message;
    }

    private static function stringList($value, int $max = 64): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && preg_match('/^[a-z0-9_]{1,40}$/', $item) && !in_array($item, $out, true)) {
                $out[] = $item;
            }
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    public static function healthFromDecoded(array $decoded): array
    {
        $health = [
            'ok' => false,
            'reachable' => (int) $decoded['http'] > 0,
            'auth' => false,
            'upstream' => false,
            'version' => '',
            'status' => '',
            'capabilities' => [],
            'config_kinds' => [],
            'limits' => [],
            'panel' => [],
            'missing_required' => self::REQUIRED,
            'class' => (string) $decoded['class'],
            'code' => (string) $decoded['code'],
            'msg' => (string) $decoded['message'],
            'checked_at' => time(),
        ];
        if (empty($decoded['ok'])) {
            if ($decoded['class'] === 'unavailable' && (int) $decoded['http'] === 503) {
                $health['auth'] = true;
                $health['msg'] = 'کانکتور در دسترس است اما پنل متصل به آن پاسخ نمی‌دهد.';
            }
            return $health;
        }
        $data = is_array($decoded['data']) ? $decoded['data'] : [];
        $health['auth'] = true;
        $health['version'] = is_scalar($data['version'] ?? null) ? substr((string) $data['version'], 0, 16) : '';
        if ($health['version'] !== self::API_VERSION) {
            $health['class'] = 'invalid';
            $health['code'] = 'version_mismatch';
            $health['msg'] = 'نسخه API کانکتور («' . self::safeText($health['version'], 16) . '») با نسخه ' . self::API_VERSION . ' سازگار نیست.';
            return $health;
        }
        $status = is_string($data['status'] ?? null) ? strtolower($data['status']) : '';
        $health['status'] = in_array($status, ['ok', 'degraded'], true) ? $status : 'ok';
        $upstream = is_array($data['upstream'] ?? null) ? $data['upstream'] : [];
        $health['upstream'] = array_key_exists('reachable', $upstream) ? $upstream['reachable'] === true : $health['status'] === 'ok';
        $health['capabilities'] = self::stringList($data['capabilities'] ?? []);
        $health['config_kinds'] = array_values(array_intersect(self::CONFIG_KINDS, self::stringList($data['config_kinds'] ?? [], 8)));
        $limits = is_array($data['limits'] ?? null) ? $data['limits'] : [];
        foreach (['max_file_bytes', 'max_configs', 'rate_limit_per_minute', 'idempotency_retention_seconds', 'max_label_length'] as $limitKey) {
            if (isset($limits[$limitKey]) && is_numeric($limits[$limitKey]) && (int) $limits[$limitKey] > 0) {
                $health['limits'][$limitKey] = (int) $limits[$limitKey];
            }
        }
        $panelInfo = is_array($data['panel'] ?? null) ? $data['panel'] : [];
        foreach (['name', 'version'] as $infoKey) {
            if (is_scalar($panelInfo[$infoKey] ?? null)) {
                $health['panel'][$infoKey] = self::safeText($panelInfo[$infoKey], 60);
            }
        }
        foreach (['cpu_percent', 'ram_percent', 'ram_used_mb', 'ram_total_mb'] as $metric) {
            $value = $data['metrics'][$metric] ?? null;
            if ((is_int($value) || is_float($value)) && $value >= 0
                && $value <= (str_ends_with($metric, '_percent') ? 100 : 1000000000)) {
                $health['metrics'][$metric] = $value;
            }
        }
        $health['missing_required'] = array_values(array_diff(self::REQUIRED, $health['capabilities']));
        if (!empty($health['missing_required'])) {
            $health['class'] = 'invalid';
            $health['code'] = 'missing_required_capabilities';
            $health['msg'] = 'قابلیت‌های الزامی اعلام نشده است: ' . implode(', ', $health['missing_required']);
            return $health;
        }
        if (empty($health['config_kinds'])) {
            $health['class'] = 'invalid';
            $health['code'] = 'no_config_kinds';
            $health['msg'] = 'کانکتور هیچ نوع خروجی کانفیگ (file، link یا subscription) اعلام نکرده است.';
            return $health;
        }
        $health['ok'] = true;
        $health['class'] = 'success';
        $health['code'] = '';
        $health['msg'] = $health['upstream'] ? 'کانکتور و پنل متصل در دسترس هستند.' : 'کانکتور پاسخ داد اما پنل متصل به آن در دسترس نیست.';
        return $health;
    }

    public static function testConnection($url, $key): array
    {
        $base = self::normalizeBaseUrl($url);
        if (empty($base['ok'])) {
            return ['status' => false, 'msg' => (string) $base['msg']];
        }
        $key = trim((string) $key);
        if (!self::keyValid($key)) {
            return ['status' => false, 'msg' => 'کلید کانکتور باید دست‌کم ۲۴ کاراکتر و بدون فاصله باشد.'];
        }
        $panel = ['type' => self::TYPE, 'name_panel' => '__connector_test__', 'code_panel' => '', 'url_panel' => $base['url'], 'api_key' => $key];
        $health = self::healthFromDecoded(self::decode(self::http($panel, 'GET', 'health')));
        return [
            'status' => !empty($health['ok']),
            'msg' => (string) $health['msg'],
            'url' => $base['url'],
            'health' => $health,
        ];
    }

    public static function panelState(array $panel): array
    {
        $empty = ['default_plan' => '', 'health' => [], 'checked_at' => 0, 'key_hint' => '', 'key_changed_at' => 0];
        $code = (string) ($panel['code_panel'] ?? '');
        if ($code === '' || !self::ensureSchema()) {
            return $empty;
        }
        if (isset(self::$stateCache[$code])) {
            return self::$stateCache[$code];
        }
        $pdo = self::pdo();
        try {
            $stmt = $pdo->prepare("SELECT * FROM panel_connector WHERE code_panel = ? LIMIT 1");
            $stmt->execute([$code]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return $empty;
        }
        if (!is_array($row)) {
            return $empty;
        }
        $health = json_decode((string) ($row['health_json'] ?? ''), true);
        return self::$stateCache[$code] = [
            'default_plan' => (string) ($row['default_plan'] ?? ''),
            'health' => is_array($health) ? $health : [],
            'checked_at' => (int) ($row['checked_at'] ?? 0),
            'key_hint' => (string) ($row['key_hint'] ?? ''),
            'key_changed_at' => (int) ($row['key_changed_at'] ?? 0),
        ];
    }

    private static function panelStateSave(array $panel, array $fields): bool
    {
        $code = (string) ($panel['code_panel'] ?? '');
        if ($code === '' || !self::ensureSchema()) {
            return false;
        }
        unset(self::$stateCache[$code]);
        $allowed = ['default_plan', 'health_json', 'checked_at', 'key_hint', 'key_changed_at'];
        $columns = ['code_panel'];
        $values = [$code];
        $updates = [];
        foreach ($fields as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                continue;
            }
            $columns[] = $column;
            $values[] = $value;
            $updates[] = $column . ' = VALUES(' . $column . ')';
        }
        $columns[] = 'updated_at';
        $values[] = time();
        $updates[] = 'updated_at = VALUES(updated_at)';
        try {
            $stmt = self::pdo()->prepare('INSERT INTO panel_connector (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ') ON DUPLICATE KEY UPDATE ' . implode(', ', $updates));
            return $stmt->execute($values);
        } catch (Throwable $e) {
            error_log('[connector] state save: ' . get_class($e));
            return false;
        }
    }

    private static function savePlans(array $panel, array $plans): void
    {
        $state = self::panelState($panel);
        $stored = $state['health'];
        $stored['plans'] = $plans;
        $stored['plans_at'] = time();
        self::panelStateSave($panel, ['health_json' => json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    public static function recordHealth(array $panel, array $health): void
    {
        $state = self::panelState($panel);
        $stored = $state['health'];
        $stored['last'] = $health;
        if (!empty($health['ok'])) {
            $stored['good'] = $health;
        }
        $fields = ['health_json' => json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'checked_at' => time()];
        $hint = ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER
            ? (!empty($panel['api_key']) ? '••••' : '') : self::keyHint($panel['api_key'] ?? '');
        if ($hint !== '' && $hint !== $state['key_hint']) {
            $fields['key_hint'] = $hint;
            if ($state['key_hint'] !== '') {
                $fields['key_changed_at'] = time();
            }
        }
        self::panelStateSave($panel, $fields);
    }

    public static function health(array $panel, bool $force = false): array
    {
        $state = self::panelState($panel);
        $last = is_array($state['health']['last'] ?? null) ? $state['health']['last'] : null;
        $maxAge = PHP_SAPI === 'cli' ? self::HEALTH_TTL * 3 : self::HEALTH_TTL;
        if (!$force && $last !== null && (time() - (int) $state['checked_at']) < $maxAge) {
            return $last;
        }
        $health = self::healthFromDecoded(self::decode(self::http($panel, 'GET', 'health')));
        self::recordHealth($panel, $health);
        return $health;
    }

    public static function capabilities(array $panel): array
    {
        $state = self::panelState($panel);
        $good = is_array($state['health']['good'] ?? null) ? $state['health']['good'] : null;
        $fresh = $good !== null && (time() - (int) ($good['checked_at'] ?? 0)) < self::HEALTH_TTL;
        if (!$fresh && PHP_SAPI !== 'cli') {
            $health = self::health($panel, $good !== null && (time() - (int) $state['checked_at']) >= self::HEALTH_TTL);
            if (!empty($health['ok'])) {
                $good = $health;
            }
        }
        if ($good === null || (time() - (int) ($good['checked_at'] ?? 0)) > self::HEALTH_STALE_TTL) {
            return ['known' => false, 'caps' => [], 'kinds' => [], 'limits' => []];
        }
        return [
            'known' => true,
            'caps' => (array) ($good['capabilities'] ?? []),
            'kinds' => (array) ($good['config_kinds'] ?? []),
            'limits' => (array) ($good['limits'] ?? []),
        ];
    }

    public static function supports(array $panel, string $capability, ?array $serviceCaps = null): bool
    {
        $known = self::capabilities($panel);
        if (empty($known['known'])) {
            return in_array($capability, self::REQUIRED, true);
        }
        if (!in_array($capability, $known['caps'], true)) {
            return false;
        }
        return $serviceCaps === null || in_array($capability, $serviceCaps, true);
    }

    public static function knownUnsupported(array $panel, string $capability, ?array $serviceCaps = null): bool
    {
        $known = self::capabilities($panel);
        if (empty($known['known'])) {
            return false;
        }
        if (!in_array($capability, $known['caps'], true)) {
            return true;
        }
        return $serviceCaps !== null && !in_array($capability, $serviceCaps, true);
    }

    public static function validPlanId($id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,127}$/', $id) === 1;
    }

    public static function validServiceId($id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,63}$/', $id) === 1;
    }

    public static function plans(array $panel, bool $refresh = false): array
    {
        if (!self::supports($panel, 'plans')) {
            return ['ok' => false, 'supported' => false, 'plans' => [], 'msg' => 'کانکتور فهرست پلن ارائه نمی‌دهد.'];
        }
        $state = self::panelState($panel);
        if (!$refresh && is_array($state['health']['plans'] ?? null) && (time() - (int) ($state['health']['plans_at'] ?? 0)) < self::HEALTH_TTL) {
            return ['ok' => true, 'supported' => true, 'plans' => $state['health']['plans'], 'msg' => ''];
        }
        $decoded = self::decode(self::http($panel, 'GET', 'plans'));
        if (empty($decoded['ok'])) {
            $cached = is_array($state['health']['plans'] ?? null) ? $state['health']['plans'] : [];
            return ['ok' => !empty($cached), 'supported' => true, 'plans' => $cached, 'stale' => true, 'msg' => (string) $decoded['message']];
        }
        $plans = [];
        foreach ((array) ($decoded['data']['plans'] ?? []) as $plan) {
            if (!is_array($plan) || !self::validPlanId($plan['id'] ?? null)) {
                continue;
            }
            $plans[] = [
                'id' => (string) $plan['id'],
                'name' => self::safeText($plan['name'] ?? $plan['id'], 80),
                'protocols' => self::stringList($plan['protocols'] ?? [], 16),
                'capabilities' => array_key_exists('capabilities', $plan) ? self::stringList($plan['capabilities']) : null,
            ];
            if (count($plans) >= 100) {
                break;
            }
        }
        self::savePlans($panel, $plans);
        return ['ok' => true, 'supported' => true, 'plans' => $plans, 'msg' => ''];
    }

    public static function planById(array $panel, string $planId): ?array
    {
        $plans = self::plans($panel);
        foreach ((array) $plans['plans'] as $plan) {
            if ((string) ($plan['id'] ?? '') === $planId) {
                return $plan;
            }
        }
        return null;
    }

    public static function setDefaultPlan(array $panel, string $planId): bool
    {
        return self::panelStateSave($panel, ['default_plan' => $planId === '' ? null : $planId]);
    }

    public static function productPlan($product): string
    {
        $raw = is_array($product) ? trim((string) ($product['inbounds'] ?? '')) : '';
        if ($raw === '') {
            return '';
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && is_string($decoded['plan_id'] ?? null)) {
            $raw = $decoded['plan_id'];
        } elseif (is_string($decoded)) {
            $raw = $decoded;
        }
        return self::validPlanId($raw) ? $raw : '';
    }

    public static function planFor(array $panel, $product): string
    {
        $plan = self::productPlan($product);
        if ($plan !== '') {
            return $plan;
        }
        $state = self::panelState($panel);
        if (self::validPlanId($state['default_plan'])) {
            return $state['default_plan'];
        }
        $plans = self::plans($panel);
        if (!empty($plans['ok']) && !empty($plans['plans'])
            && (count($plans['plans']) === 1 || ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER)) {
            return (string) $plans['plans'][0]['id'];
        }
        return '';
    }

    public static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    public static function isoFromTs($ts): ?string
    {
        $ts = (int) $ts;
        return $ts > 0 ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
    }

    public static function tsFromIso($value)
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?Z$/', $value)) {
            return false;
        }
        $ts = strtotime($value);
        return $ts === false || $ts <= 0 ? false : (int) $ts;
    }

    private static function byteValue($value)
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_float($value) && $value >= 0 && floor($value) === $value && $value <= 9.0E18) {
            return (int) $value;
        }
        return false;
    }

    public static function normalizeService($data, string $expectedId = ''): ?array
    {
        if (!is_array($data)) {
            return null;
        }
        $id = is_scalar($data['id'] ?? null) ? (string) $data['id'] : '';
        if (!self::validServiceId($id) || ($expectedId !== '' && strcasecmp($id, $expectedId) !== 0)) {
            return null;
        }
        $statusMap = ['active' => 'active', 'pending' => 'pending', 'on_hold' => 'on_hold', 'disabled' => 'disabled', 'expired' => 'expired', 'limited' => 'limited', 'quota_exhausted' => 'limited'];
        $status = is_string($data['status'] ?? null) ? strtolower($data['status']) : '';
        if (!isset($statusMap[$status])) {
            return null;
        }
        $enabled = array_key_exists('enabled', $data) ? $data['enabled'] : true;
        if (!is_bool($enabled)) {
            return null;
        }
        $quota = self::byteValue($data['quota_bytes'] ?? null);
        $used = self::byteValue($data['used_bytes'] ?? null);
        $expire = self::tsFromIso($data['expires_at'] ?? null);
        if ($quota === false || $used === false || $expire === false) {
            return null;
        }
        $onHold = null;
        if (isset($data['on_hold_duration_seconds']) && is_int($data['on_hold_duration_seconds']) && $data['on_hold_duration_seconds'] > 0) {
            $onHold = (int) $data['on_hold_duration_seconds'];
        }
        $online = self::tsFromIso($data['online_at'] ?? null);
        $sub = is_string($data['subscription_url'] ?? null) ? trim($data['subscription_url']) : '';
        if ($sub !== '' && (!preg_match('~^https?://[^\s]+$~i', $sub) || strlen($sub) > self::MAX_LINK_BYTES)) {
            $sub = '';
        }
        return [
            'id' => $id,
            'label' => is_scalar($data['label'] ?? null) ? self::safeText($data['label'], 191) : '',
            'panel_username' => is_string($data['panel_username'] ?? null)
                && (preg_match('/^[a-f0-9]{8}_[a-f0-9]{23}$/D', $data['panel_username'])
                    || (str_starts_with($id, CustomPanelApi::UNDERSCORE_USERNAME_PREFIX)
                        && preg_match('/^[a-z0-9][a-z0-9_]{1,30}[a-z0-9]$/D', $data['panel_username'])))
                ? $data['panel_username'] : null,
            'plan_id' => self::validPlanId($data['plan_id'] ?? null) ? (string) $data['plan_id'] : '',
            'status' => $statusMap[$status],
            'enabled' => $enabled,
            'quota' => $quota,
            'used' => $used,
            'expire' => (int) $expire,
            'on_hold' => $onHold,
            'online_at' => $online === false ? 0 : (int) $online,
            'subscription_url' => $sub,
            'subscription_state' => in_array($data['subscription_state'] ?? null, ['disabled', 'sample_disabled', 'missing_from_response'], true)
                ? $data['subscription_state'] : null,
            'capabilities' => array_key_exists('capabilities', $data) ? self::stringList($data['capabilities']) : null,
        ];
    }

    public static function faoximaStatus(array $service): string
    {
        if ($service['enabled'] === false) {
            return 'disabled';
        }
        if ($service['status'] === 'pending') {
            return 'active';
        }
        return $service['status'];
    }

    public static function mapping(array $panel, $username): ?array
    {
        if (!self::ensureSchema()) {
            return null;
        }
        try {
            $stmt = self::pdo()->prepare("SELECT * FROM panel_connector_services WHERE code_panel = ? AND username = ? LIMIT 1");
            $stmt->execute([(string) ($panel['code_panel'] ?? ''), (string) $username]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function savedPanelUsername(string $panelName, string $username): string
    {
        try {
            $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $panelName, 'select');
            if (self::isConnector($panel) && ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER) {
                $mapping = self::mapping($panel, $username);
                $state = json_decode((string) ($mapping['remote_state'] ?? ''), true);
                $name = $state['panel_username'] ?? null;
                if (is_string($name) && (preg_match('/^[a-f0-9]{8}_[a-f0-9]{23}$/D', $name)
                    || (str_starts_with((string) ($mapping['service_id'] ?? ''), CustomPanelApi::UNDERSCORE_USERNAME_PREFIX)
                        && preg_match('/^[a-z0-9][a-z0-9_]{1,30}[a-z0-9]$/D', $name)))) {
                    return $name;
                }
            }
        } catch (Throwable $e) {
            // Listing services can fall back to the stored Faoxima username.
        }
        return $username;
    }

    private static function mappingUpdate(array $panel, string $username, array $fields, ?string $expectedServiceId = null): bool
    {
        if (empty($fields) || !self::ensureSchema()) {
            return false;
        }
        $allowed = ['service_id', 'id_invoice', 'plan_id', 'status', 'create_payload', 'pending_op', 'configs_cache', 'configs_at', 'remote_state', 'last_error'];
        $sets = [];
        $values = [];
        foreach ($fields as $column => $value) {
            if (in_array($column, $allowed, true)) {
                $sets[] = $column . ' = ?';
                $values[] = $value;
            }
        }
        $sets[] = 'updated_at = ?';
        $values[] = time();
        $sql = 'UPDATE panel_connector_services SET ' . implode(', ', $sets) . ' WHERE code_panel = ? AND username = ?';
        $values[] = (string) ($panel['code_panel'] ?? '');
        $values[] = $username;
        if ($expectedServiceId !== null) {
            $sql .= ' AND service_id = ?';
            $values[] = $expectedServiceId;
        }
        try {
            return self::pdo()->prepare($sql)->execute($values);
        } catch (Throwable $e) {
            error_log('[connector] mapping update: ' . get_class($e));
            return false;
        }
    }

    private static function mappingPrepare(array $panel, string $username, string $serviceId, string $invoice, string $plan, array $payload, string $status = 'pending', ?string $replaceServiceId = null): bool
    {
        if (!self::ensureSchema()) {
            return false;
        }
        $now = time();
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            if ($replaceServiceId === null) {
                $stmt = self::pdo()->prepare("INSERT INTO panel_connector_services
                    (code_panel, username, service_id, id_invoice, plan_id, status, create_payload, pending_op, configs_cache, configs_at, remote_state, last_error, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NULL, 0, NULL, NULL, ?, ?)");
                return $stmt->execute([(string) ($panel['code_panel'] ?? ''), $username, $serviceId, $invoice, $plan, $status, $payloadJson, $now, $now]);
            }
            $stmt = self::pdo()->prepare("UPDATE panel_connector_services SET service_id = ?, id_invoice = ?, plan_id = ?, status = ?, create_payload = ?,
                pending_op = NULL, configs_cache = NULL, configs_at = 0, remote_state = NULL, last_error = NULL, updated_at = ?
                WHERE code_panel = ? AND username = ? AND service_id = ?");
            $stmt->execute([$serviceId, $invoice, $plan, $status, $payloadJson, $now, (string) ($panel['code_panel'] ?? ''), $username, $replaceServiceId]);
            return $stmt->rowCount() === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function adoptByLabel(array $panel, string $username)
    {
        if (!self::supports($panel, 'lookup')) {
            return null;
        }
        $decoded = self::decode(self::http($panel, 'GET', 'services', null, '', ['label' => $username, 'limit' => 2]));
        if (empty($decoded['ok'])) {
            return false;
        }
        $matches = [];
        foreach ((array) ($decoded['data']['services'] ?? []) as $item) {
            $service = self::normalizeService($item);
            if ($service !== null && $service['label'] === $username) {
                $matches[] = $service;
            }
        }
        if (count($matches) === 0) {
            return null;
        }
        if (count($matches) > 1) {
            return false;
        }
        $service = $matches[0];
        if (!self::mappingPrepare($panel, $username, $service['id'], '', $service['plan_id'], [], 'active')) {
            return false;
        }
        return self::mapping($panel, $username);
    }

    public static function onHoldUsers($panelName): array
    {
        $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', (string) $panelName, 'select');
        if (!self::isConnector($panel) || !self::supports($panel, 'lookup') || !self::supports($panel, 'on_hold') || !self::ensureSchema()) {
            return [];
        }
        $decoded = self::decode(self::http($panel, 'GET', 'services', null, '', ['status' => 'on_hold', 'limit' => 100]));
        if (empty($decoded['ok'])) {
            return [];
        }
        $users = [];
        $lookup = self::pdo()->prepare("SELECT username FROM panel_connector_services WHERE code_panel = ? AND service_id = ? AND status = 'active' LIMIT 1");
        foreach ((array) ($decoded['data']['services'] ?? []) as $item) {
            $service = self::normalizeService($item);
            if ($service === null || $service['status'] !== 'on_hold') {
                continue;
            }
            try {
                $lookup->execute([(string) ($panel['code_panel'] ?? ''), $service['id']]);
                $username = $lookup->fetchColumn();
            } catch (Throwable $e) {
                $username = false;
            }
            if (is_string($username) && $username !== '') {
                $users[] = ['username' => $username, 'status' => 'on_hold'];
            }
        }
        return $users;
    }

    private static function resolveRow(array $panel, string $username, bool $adopt = true)
    {
        $row = self::mapping($panel, $username);
        if ($row !== null) {
            return $row;
        }
        if (!self::ensureSchema()) {
            return false;
        }
        return $adopt ? self::adoptByLabel($panel, $username) : null;
    }

    public static function readService(array $panel, array $row): array
    {
        $decoded = self::decode(self::http($panel, 'GET', 'services/' . rawurlencode((string) $row['service_id'])));
        if ($decoded['class'] === 'missing') {
            return ['state' => 'missing', 'decoded' => $decoded];
        }
        if (empty($decoded['ok'])) {
            return ['state' => 'unknown', 'decoded' => $decoded];
        }
        $service = self::normalizeService($decoded['data'], (string) $row['service_id']);
        if ($service === null) {
            return ['state' => 'unknown', 'decoded' => ['class' => 'invalid', 'code' => 'invalid_service', 'message' => 'پاسخ سرویس از کانکتور ساختار معتبر نداشت.']];
        }
        $fields = ['remote_state' => json_encode($service, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'last_error' => null];
        if ($row['status'] !== 'active') {
            $fields['status'] = 'active';
            $fields['create_payload'] = null;
        }
        self::mappingUpdate($panel, (string) $row['username'], $fields, (string) $row['service_id']);
        return ['state' => 'found', 'service' => $service];
    }

    public static function userMessage(array $decoded): string
    {
        $message = trim((string) ($decoded['message'] ?? ''));
        return $message !== '' ? $message : self::classMessage((string) ($decoded['class'] ?? 'unavailable'), (string) ($decoded['code'] ?? ''));
    }

    public static function dataUser(array $panel, $username, bool $refreshConfigs = false, bool $subscriptionOnly = false, bool $includeConfigs = true): array
    {
        $username = (string) $username;
        $row = self::resolveRow($panel, $username);
        if ($row === false) {
            return ['status' => 'Unsuccessful', 'msg' => 'connector service lookup failed'];
        }
        if ($row === null || in_array((string) $row['status'], ['deleted', 'failed'], true)) {
            return ['status' => 'Unsuccessful', 'msg' => 'User not found', 'verified_missing' => true];
        }
        $read = self::readService($panel, $row);
        if ($read['state'] === 'missing') {
            if ((string) $row['status'] === 'active') {
                self::mappingUpdate($panel, $username, ['last_error' => 'remote_missing'], (string) $row['service_id']);
            }
            return ['status' => 'Unsuccessful', 'msg' => 'User not found', 'verified_missing' => true];
        }
        if ($read['state'] !== 'found') {
            return ['status' => 'Unsuccessful', 'msg' => self::userMessage($read['decoded']), 'connector_code' => (string) ($read['decoded']['code'] ?? '')];
        }
        $service = $read['service'];
        $confirmedNow = (string) $row['status'] !== 'active';
        $row['status'] = 'active';
        if (!$includeConfigs || ($subscriptionOnly && ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER
            && ($service['subscription_url'] !== '' || $service['subscription_state'] !== null))) {
            return self::buildDataUser($panel, $username, $row, $service, ['state'=>'ok', 'entries'=>[], 'invalid'=>0, 'files'=>0, 'msg'=>'']);
        }
        $configs = $refreshConfigs ? self::liveConfigs($panel, $row) : self::configsFor($panel, $row, $confirmedNow);
        return self::buildDataUser($panel, $username, $row, $service, $configs);
    }

    private static function buildDataUser(array $panel, string $username, array $row, array $service, array $configs): array
    {
        $links = [];
        $sub = (string) $service['subscription_url'];
        foreach ((array) $configs['entries'] as $entry) {
            if ($entry['kind'] === 'subscription') {
                if ($sub === '') {
                    $sub = $entry['url'];
                }
            } elseif ($entry['kind'] === 'link') {
                $links[] = $entry['url'];
            } elseif ($entry['kind'] === 'file') {
                $links[] = self::fileMarker($entry);
            }
        }
        $outcome = $configs['state'] === 'ok' ? (empty($links) && $sub === '' ? 'empty' : 'ok') : $configs['state'];
        return [
            'status' => self::faoximaStatus($service),
            'username' => $username,
            'panel_username' => ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER ? ($service['panel_username'] ?? null) : null,
            'data_limit' => (int) ($service['quota'] ?? 0),
            'expire' => (int) $service['expire'],
            'online_at' => $service['online_at'] > 0 ? date('Y-m-d H:i:s', $service['online_at']) : null,
            'is_online' => null,
            'used_traffic' => (int) ($service['used'] ?? 0),
            'links' => $links,
            'configs' => $links,
            'subscription_url' => $sub,
            'subscription_state' => ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER ? ($service['subscription_state'] ?? null) : null,
            'sub_updated_at' => null,
            'sub_last_user_agent' => null,
            'uuid' => null,
            'data_limit_reset' => 'no_reset',
            'on_hold_expire_duration' => $service['on_hold'],
            'connector_service_id' => (string) $row['service_id'],
            'connector_plan_id' => $service['plan_id'],
            'connector_remote_status' => $service['status'],
            'connector_capabilities' => $service['capabilities'],
            'connector_usage_known' => $service['used'] !== null,
            'connector_configs' => ['state' => $configs['state'], 'invalid' => (int) $configs['invalid'], 'files' => (int) $configs['files']],
            'links_diagnostic' => ['panel_type' => self::TYPE, 'outcome' => $outcome, 'error' => $configs['state'] === 'ok' ? null : (string) $configs['msg']],
        ];
    }

    public static function fileMarker(array $entry): string
    {
        $schemes = ['wireguard' => 'fxcwg', 'amneziawg' => 'fxcawg', 'openvpn' => 'fxcovpn'];
        $scheme = $schemes[$entry['protocol'] ?? ''] ?? 'fxcfile';
        $name = (string) ($entry['name'] !== '' ? $entry['name'] : $entry['filename']);
        return $scheme . '://' . rawurlencode((string) $entry['id']) . '#' . rawurlencode($name);
    }

    public static function isFileMarker($value): bool
    {
        return is_string($value) && preg_match('~^fxc(?:wg|awg|ovpn|file)://~i', trim($value)) === 1;
    }

    public static function markerEntryId($value): string
    {
        if (!is_string($value) || !preg_match('~^fxc(?:wg|awg|ovpn|file)://([^#]+)~i', trim($value), $match)) {
            return '';
        }
        return rawurldecode($match[1]);
    }

    private static function wireguardValid(string $content, bool $amnezia): bool
    {
        if (!preg_match('/^\h*\[Interface\]\h*\r?$/mi', $content) || !preg_match('/^\h*\[Peer\]\h*\r?$/mi', $content)) {
            return false;
        }
        foreach (['PrivateKey', 'Address', 'PublicKey', 'Endpoint', 'AllowedIPs'] as $field) {
            if (!preg_match('/^\h*' . $field . '\h*=\h*\S+/mi', $content)) {
                return false;
            }
        }
        if (!preg_match('/^\h*PrivateKey\h*=\h*[A-Za-z0-9+\/]{42,43}=?\h*\r?$/mi', $content)) {
            return false;
        }
        if ($amnezia && !preg_match('/^\h*(Jc|Jmin|Jmax|S1|S2|H1|H2|H3|H4)\h*=/mi', $content)) {
            return false;
        }
        return true;
    }

    private static function openvpnValid(string $content): bool
    {
        if (!preg_match('/^\h*remote\h+\S+/mi', $content)) {
            return false;
        }
        if (!preg_match('/^\h*client\h*\r?$/mi', $content) && !preg_match('/^\h*tls-client\h*\r?$/mi', $content)) {
            return false;
        }
        return preg_match('/<ca>.+<\/ca>/is', $content) === 1 || preg_match('/^\h*ca\h+\S+/mi', $content) === 1;
    }

    public static function validateFileContent(string $protocol, string $filename, string $content): bool
    {
        if ($content === '' || strpos($content, "\0") !== false && $protocol !== 'other') {
            return false;
        }
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        if ($protocol === 'wireguard' || $protocol === 'amneziawg') {
            return $ext === 'conf' && self::wireguardValid($content, $protocol === 'amneziawg');
        }
        if ($protocol === 'openvpn') {
            return $ext === 'ovpn' && self::openvpnValid($content);
        }
        if ($ext === 'conf' && stripos($content, '[Interface]') !== false) {
            return self::wireguardValid($content, false);
        }
        if ($ext === 'ovpn') {
            return self::openvpnValid($content);
        }
        return true;
    }

    public static function safeFilename($name): string
    {
        $name = (string) $name;
        if ($name === '' || strlen($name) > 128 || preg_match('~[\\\\/\x00-\x1f\x7f]~', $name) || $name[0] === '.') {
            return '';
        }
        if (!preg_match('/^[\p{L}\p{N} ._()\-]+\.[A-Za-z0-9]{1,10}$/u', $name)) {
            return '';
        }
        return $name;
    }

    public static function parseConfigs($data, array $limits = [], bool $withContent = true, bool $customApi = false): array
    {
        $result = ['entries' => [], 'invalid' => 0, 'files' => 0, 'pending' => false, 'revision' => ''];
        if (!is_array($data) || !is_array($data['configs'] ?? null)) {
            $result['invalid'] = 1;
            return $result;
        }
        $result['pending'] = ($data['pending'] ?? false) === true;
        $result['revision'] = is_scalar($data['revision'] ?? null) ? self::safeText($data['revision'], 64) : '';
        $maxFile = min(self::MAX_FILE_BYTES, (int) ($limits['max_file_bytes'] ?? self::MAX_FILE_BYTES));
        $ids = [];
        $ordered = [];
        foreach (array_values($data['configs']) as $position => $entry) {
            if (!is_array($entry)) {
                $result['invalid']++;
                continue;
            }
            $order = isset($entry['order']) && is_int($entry['order']) ? $entry['order'] : 1000 + $position;
            $ordered[] = [$order, $position, $entry];
        }
        usort($ordered, static function ($a, $b) {
            return $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0];
        });
        foreach ($ordered as $item) {
            if (count($result['entries']) >= self::MAX_CONFIG_ENTRIES) {
                $result['invalid']++;
                continue;
            }
            $entry = $item[2];
            $kind = is_string($entry['kind'] ?? null) ? strtolower($entry['kind']) : '';
            $id = is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : ('entry-' . $item[1]);
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,63}$/', $id) || isset($ids[$id])) {
                $result['invalid']++;
                continue;
            }
            $name = is_scalar($entry['name'] ?? null) ? self::safeText($entry['name'], 64) : '';
            if ($kind === 'subscription' || $kind === 'link') {
                $url = is_string($entry['url'] ?? null) ? trim($entry['url']) : '';
                $valid = $url !== '' && strlen($url) <= self::MAX_LINK_BYTES && !preg_match('/[\x00-\x20\x7f]/', $url)
                    && ($kind === 'subscription' ? preg_match('~^https?://~i', $url) : preg_match('~^[a-z][a-z0-9+.\-]{1,31}://~i', $url));
                if (!$valid || self::isFileMarker($url)) {
                    $result['invalid']++;
                    continue;
                }
                $ids[$id] = true;
                $result['entries'][] = ['id' => $id, 'kind' => $kind, 'name' => $name, 'url' => $url, 'protocol' => self::stringList([$entry['protocol'] ?? ''], 1)[0] ?? ''];
                continue;
            }
            if ($kind !== 'file') {
                $result['invalid']++;
                continue;
            }
            $filename = self::safeFilename($entry['filename'] ?? '');
            $protocol = is_string($entry['protocol'] ?? null) ? strtolower($entry['protocol']) : 'other';
            if (!in_array($protocol, self::FILE_PROTOCOLS, true)) {
                $protocol = 'other';
            }
            $encoding = is_string($entry['encoding'] ?? null) ? strtolower($entry['encoding']) : '';
            $raw = is_string($entry['content'] ?? null) ? $entry['content'] : null;
            $content = null;
            if ($raw !== null && $encoding === 'base64' && strlen($raw) <= (int) ceil($maxFile * 4 / 3) + 4) {
                $decodedContent = base64_decode($raw, true);
                $content = $decodedContent === false ? null : $decodedContent;
            } elseif ($raw !== null && $encoding === 'utf-8' && strlen($raw) <= $maxFile && preg_match('//u', $raw)) {
                $content = $raw;
            }
            $sha = is_string($entry['sha256'] ?? null) ? strtolower($entry['sha256']) : '';
            $ok = $filename !== '' && $content !== null && strlen($content) > 0 && strlen($content) <= $maxFile
                && ($sha === '' || hash_equals($sha, hash('sha256', $content)))
                && self::validateFileContent($protocol, $filename, $content);
            if (!$ok) {
                $result['invalid']++;
                continue;
            }
            $ids[$id] = true;
            $result['files']++;
            $file = [
                'id' => $id,
                'kind' => 'file',
                'name' => $name,
                'filename' => $filename,
                'protocol' => $protocol,
                'size' => strlen($content),
                'sha256' => hash('sha256', $content),
            ];
            if ($withContent) {
                $file['content'] = $content;
            }
            if ($customApi && ($namingFilename = self::safeFilename($entry['naming_filename'] ?? '')) !== '') {
                $file['naming_filename'] = $namingFilename;
            }
            $result['entries'][] = $file;
        }
        return $result;
    }

    private static function stripContent(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            unset($entry['content']);
            $out[] = $entry;
        }
        return $out;
    }

    public static function liveConfigs(array $panel, array $row): array
    {
        $out = ['state' => 'unavailable', 'entries' => [], 'invalid' => 0, 'files' => 0, 'msg' => '', 'retry_after' => 0];
        $decoded = self::decode(self::http($panel, 'GET', 'services/' . rawurlencode((string) $row['service_id']) . '/configs'));
        if ($decoded['class'] === 'pending') {
            $out['state'] = 'pending';
            $out['msg'] = 'کانفیگ سرویس هنوز آماده نشده است.';
            $out['retry_after'] = (int) $decoded['retry_after'];
            return $out;
        }
        if ($decoded['class'] === 'missing') {
            $out['state'] = 'missing';
            $out['msg'] = 'سرویس در کانکتور پیدا نشد.';
            return $out;
        }
        if (empty($decoded['ok'])) {
            $out['msg'] = self::userMessage($decoded);
            $out['retry_after'] = (int) $decoded['retry_after'];
            return $out;
        }
        $limits = self::capabilities($panel)['limits'];
        $parsed = self::parseConfigs($decoded['data'], $limits, true, ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER);
        $out['entries'] = $parsed['entries'];
        $out['invalid'] = $parsed['invalid'];
        $out['files'] = $parsed['files'];
        $out['retry_after'] = (int) $decoded['retry_after'];
        if (($panel['username_panel'] ?? '') === CustomPanelApi::MARKER && !empty($decoded['data']['files_pending'])) {
            $out['files_pending'] = true;
        }
        if ($parsed['pending'] && empty($parsed['entries'])) {
            $out['state'] = 'pending';
            $out['msg'] = 'کانفیگ سرویس هنوز آماده نشده است.';
            return $out;
        }
        $out['state'] = 'ok';
        if ($parsed['invalid'] > 0) {
            $out['msg'] = 'برخی خروجی‌های کانفیگ کانکتور نامعتبر بودند و نادیده گرفته شدند.';
        }
        self::mappingUpdate($panel, (string) $row['username'], [
            'configs_cache' => json_encode(['entries' => self::stripContent($parsed['entries']), 'invalid' => $parsed['invalid'], 'files' => $parsed['files']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'configs_at' => time(),
        ], (string) $row['service_id']);
        return $out;
    }

    public static function configsFor(array $panel, array $row, bool $force = false): array
    {
        $cached = json_decode((string) ($row['configs_cache'] ?? ''), true);
        $age = time() - (int) ($row['configs_at'] ?? 0);
        if (!$force && is_array($cached) && is_array($cached['entries'] ?? null) && ($age < self::CONFIG_CACHE_TTL || PHP_SAPI === 'cli')) {
            return ['state' => 'ok', 'entries' => $cached['entries'], 'invalid' => (int) ($cached['invalid'] ?? 0), 'files' => (int) ($cached['files'] ?? 0), 'msg' => ''];
        }
        if (!$force && PHP_SAPI === 'cli') {
            return ['state' => 'deferred', 'entries' => [], 'invalid' => 0, 'files' => 0, 'msg' => ''];
        }
        $live = self::liveConfigs($panel, $row);
        if ($live['state'] !== 'ok' && is_array($cached) && is_array($cached['entries'] ?? null)) {
            return ['state' => 'ok', 'entries' => $cached['entries'], 'invalid' => (int) ($cached['invalid'] ?? 0), 'files' => (int) ($cached['files'] ?? 0), 'msg' => '', 'stale' => true];
        }
        $live['entries'] = self::stripContent($live['entries']);
        return $live;
    }

    private static function createdOutput(array $data): array
    {
        return [
            'status' => 'successful',
            'username' => (string) $data['username'],
            'subscription_url' => (string) ($data['subscription_url'] ?? ''),
            'configs' => is_array($data['links'] ?? null) ? $data['links'] : [],
            'connector_service_id' => (string) ($data['connector_service_id'] ?? ''),
            'connector_configs' => $data['connector_configs'] ?? null,
        ];
    }

    private static function uncertain(string $message, string $code = ''): array
    {
        return ['status' => 'Unsuccessful', 'code' => 'uncertain', 'connector_code' => $code, 'msg' => $message !== '' ? $message : 'نتیجه ساخت سرویس در کانکتور نامشخص است و خودکار بررسی می‌شود.'];
    }

    public static function canQueueConnectorFiles(array $panel, array $service, array $kinds): bool
    {
        return ($panel['auto_file'] ?? '') === 'onautofile'
            && in_array('file', $kinds, true)
            && array_diff($kinds, ['file', 'subscription']) === []
            && (($panel['sublink'] ?? '') !== 'onsublink' || !in_array('subscription', $kinds, true)
                || !empty($service['subscription_url']));
    }

    public static function createUser(array $panel, $codeProduct, $username, array $dataConfig, $product): array
    {
        $username = (string) $username;
        if (!self::ensureSchema()) {
            CustomPanelDiagnostics::createBlocked(self::pdo(), $panel, 'connector_storage_unavailable');
            return ['status' => 'Unsuccessful', 'msg' => 'connector storage unavailable', 'no_mutation' => true];
        }
        $config = self::config($panel);
        if (empty($config['ok'])) {
            CustomPanelDiagnostics::createBlocked(self::pdo(), $panel, 'invalid_connection_settings');
            return ['status' => 'Unsuccessful', 'msg' => (string) $config['msg'], 'no_mutation' => true];
        }
        $row = self::mapping($panel, $username);
        $profile = null;
        $observedServiceId = is_array($row) ? (string) $row['service_id'] : null;
        if (is_array($row) && (string) $row['status'] === 'active') {
            $existing = self::dataUser($panel, $username);
            if (!empty($existing['username']) && ($existing['status'] ?? '') !== 'Unsuccessful') {
                return self::createdOutput($existing);
            }
            if (empty($existing['verified_missing'])) {
                return self::uncertain((string) ($existing['msg'] ?? ''));
            }
            $row = null;
        }
        $reuse = is_array($row) && (string) $row['status'] === 'pending' && self::validServiceId((string) $row['service_id']);
        $body = $reuse ? json_decode((string) $row['create_payload'], true) : null;
        if (!is_array($body) || empty($body['plan_id'])) {
            $plan = self::planFor($panel, is_array($product) ? $product : []);
            if ($plan === '') {
                CustomPanelDiagnostics::createBlocked(self::pdo(), $panel, 'product_plan_missing');
                return ['status' => 'Unsuccessful', 'msg' => 'برای این محصول یا پنل، پلن کانکتور تعیین نشده است. از «🧩 پلن پیش‌فرض کانکتور» یا تنظیم اینباند محصول، شناسه پلن را ثبت کنید.', 'no_mutation' => true];
            }
            $planInfo = self::supports($panel, 'plans') ? self::planById($panel, $plan) : null;
            $planCaps = is_array($planInfo) ? ($planInfo['capabilities'] ?? null) : null;
            $isTest = (string) $codeProduct === 'usertest' || (string) ($dataConfig['type'] ?? '') === 'usertest';
            $expire = (int) ($dataConfig['expire'] ?? 0);
            $limit = (int) ($dataConfig['data_limit'] ?? 0);
            $body = [
                'plan_id' => $plan,
                'label' => $username,
                'quota_bytes' => $limit > 0 ? $limit : null,
                'expires_at' => self::isoFromTs($expire),
                'reference' => substr((string) ($dataConfig['id_invoice'] ?? ($dataConfig['id_order'] ?? '')), 0, 64),
                'kind' => $isTest ? 'test' : (in_array((string) ($dataConfig['type'] ?? ''), ['admin', 'bulk', 'gift'], true) ? (string) $dataConfig['type'] : 'paid'),
            ];
            if ($body['reference'] === '') {
                unset($body['reference']);
            }
            $onHold = $isTest ? (($panel['on_hold_test'] ?? '0') !== '0') : (($panel['conecton'] ?? '') === 'onconecton');
            if ($onHold && $expire > time() && self::supports($panel, 'on_hold', $planCaps)) {
                $body['on_hold'] = ['duration_seconds' => max(60, $expire - time())];
                $body['expires_at'] = null;
            }
            $limits = [];
            $ipLimit = isset($dataConfig['ip_limit']) ? (int) $dataConfig['ip_limit'] : (int) (is_array($product) ? ($product['ip_limit'] ?? 0) : 0);
            $deviceLimit = isset($dataConfig['hwid_limit']) ? (int) $dataConfig['hwid_limit'] : (int) (is_array($product) ? ($product['hwid_limit'] ?? 0) : 0);
            if ($ipLimit > 0 && self::supports($panel, 'ip_limit', $planCaps)) {
                $limits['ip_limit'] = $ipLimit;
            }
            if ($deviceLimit > 0 && self::supports($panel, 'device_limit', $planCaps)) {
                $limits['device_limit'] = $deviceLimit;
            }
            if (!empty($limits)) {
                $body['limits'] = $limits;
            }
            $serviceId = self::uuid4();
            if (($panel['username_panel'] ?? '') === CustomPanelApi::MARKER) {
                try {
                    $profile = CustomPanelApi::profile(self::pdo(), (string) $panel['code_panel']);
                } catch (Throwable $e) {
                    $profile = null;
                }
                if ($profile === null) {
                    return ['status' => 'Unsuccessful', 'msg' => 'تنظیمات پنل سفارشی در دسترس نیست.', 'no_mutation' => true];
                }
                if (empty($profile['identity'])) {
                    if (CustomPanelIdentity::safeId($username) === null) {
                        CustomPanelDiagnostics::createBlocked(self::pdo(), $panel, 'invalid_faoxima_username');
                        return ['status' => 'Unsuccessful', 'msg' => 'نام کاربری ساخته‌شده با تنظیمات فاکسیما برای پنل سفارشی معتبر نیست.', 'no_mutation' => true];
                    }
                    $prefix = !empty($profile['normalizeUsername']) ? CustomPanelApi::UNDERSCORE_USERNAME_PREFIX : CustomPanelApi::FAOXIMA_USERNAME_PREFIX;
                    $serviceId = $prefix . $serviceId;
                }
            }
            if (!self::mappingPrepare($panel, $username, $serviceId, (string) ($dataConfig['id_invoice'] ?? ''), $plan, $body, 'pending', $observedServiceId)) {
                $winner = self::mapping($panel, $username);
                $winnerBody = is_array($winner) && (string) $winner['status'] === 'pending' ? json_decode((string) $winner['create_payload'], true) : null;
                if (!is_array($winnerBody) || empty($winnerBody['plan_id']) || !self::validServiceId((string) $winner['service_id'])) {
                    CustomPanelDiagnostics::createBlocked(self::pdo(), $panel, 'service_mapping_not_saved');
                    return ['status' => 'Unsuccessful', 'msg' => 'ذخیره شناسه سرویس کانکتور ممکن نشد.', 'no_mutation' => true];
                }
                $serviceId = (string) $winner['service_id'];
                $body = $winnerBody;
            }
        } else {
            $serviceId = (string) $row['service_id'];
        }
        $decoded = self::decode(self::http($panel, 'PUT', 'services/' . rawurlencode($serviceId), $body, 'create-' . $serviceId));
        if (!empty($decoded['ok'])) {
            $service = self::normalizeService($decoded['data'], $serviceId);
            if ($service === null) {
                CustomPanelDiagnostics::createBlocked(self::pdo(), $panel, 'invalid_created_service');
                self::mappingUpdate($panel, $username, ['last_error' => 'invalid_service'], $serviceId);
                return self::uncertain('پاسخ ساخت سرویس از کانکتور ساختار معتبر نداشت.', 'invalid_service');
            }
            self::mappingUpdate($panel, $username, ['status' => 'active', 'create_payload' => null, 'last_error' => null, 'remote_state' => json_encode($service, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], $serviceId);
            $row = self::mapping($panel, $username) ?? ['service_id' => $serviceId, 'username' => $username, 'status' => 'active'];
            $deferFiles = false;
            if (!empty($dataConfig['defer_connector_files']) && ($panel['auto_file'] ?? '') === 'onautofile') {
                if (($panel['username_panel'] ?? '') === CustomPanelApi::MARKER) {
                    $deferFiles = $profile !== null && CustomPanelApi::canDeferFileDownloads($profile, (string)$body['plan_id']);
                } else {
                    $kinds = self::capabilities($panel)['kinds'];
                    $deferFiles = self::canQueueConnectorFiles($panel, $service, $kinds);
                }
            }
            $configs = $deferFiles ? ['state'=>'deferred', 'entries'=>[], 'invalid'=>0, 'files'=>0, 'msg'=>''] : self::configsFor($panel, $row, true);
            return self::createdOutput(self::buildDataUser($panel, $username, $row, $service, $configs));
        }
        $class = (string) $decoded['class'];
        $code = (string) $decoded['code'];
        if (in_array($class, ['pending', 'unavailable', 'throttled', 'invalid', 'tls'], true) || ($class === 'conflict' && in_array($code, ['idempotency_conflict', 'conflict'], true))) {
            self::mappingUpdate($panel, $username, ['last_error' => substr($code !== '' ? $code : $class, 0, 191)], $serviceId);
            return self::uncertain(self::userMessage($decoded), $code);
        }
        self::mappingUpdate($panel, $username, ['status' => 'failed', 'last_error' => substr($code !== '' ? $code : $class, 0, 191)], $serviceId);
        $result = ['status' => 'Unsuccessful', 'msg' => self::userMessage($decoded), 'connector_code' => $code, 'no_mutation' => true];
        if ($class === 'conflict' && $code === 'label_conflict') {
            $result['http_code'] = 409;
            $result['msg'] = 'already exists';
        }
        return $result;
    }

    private static function writeOp(array $panel, array $row, string $method, string $path, ?array $body, string $action, string $stableKey = ''): array
    {
        $hash = hash('sha256', $method . '|' . $path . '|' . json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $pending = json_decode((string) ($row['pending_op'] ?? ''), true);
        if ($stableKey !== '') {
            $key = $stableKey;
        } elseif (is_array($pending) && ($pending['hash'] ?? '') === $hash && (time() - (int) ($pending['at'] ?? 0)) < self::OP_REUSE_WINDOW && is_string($pending['key'] ?? null)) {
            $key = (string) $pending['key'];
        } else {
            $key = $action . '-' . bin2hex(random_bytes(12));
        }
        $opJson = json_encode(['action' => $action, 'key' => $key, 'hash' => $hash, 'at' => is_array($pending) && ($pending['key'] ?? '') === $key ? (int) $pending['at'] : time()]);
        if (!self::mappingUpdate($panel, (string) $row['username'], ['pending_op' => $opJson], (string) $row['service_id'])) {
            return ['state' => 'rejected', 'decoded' => ['class' => 'config', 'code' => 'state_unavailable', 'message' => 'ذخیره وضعیت عملیات کانکتور ممکن نشد.'], 'key' => $key];
        }
        $decoded = self::decode(self::http($panel, $method, $path, $body, $key));
        $class = (string) $decoded['class'];
        if (!empty($decoded['ok'])) {
            $state = 'done';
        } elseif ($class === 'missing') {
            $state = 'missing';
        } elseif ($class === 'config' || $class === 'auth' || $class === 'rejected' || $class === 'unsupported' || ($class === 'conflict' && !in_array((string) $decoded['code'], ['idempotency_conflict', 'conflict'], true))) {
            $state = 'rejected';
        } else {
            $state = 'uncertain';
        }
        if ($state !== 'uncertain') {
            self::mappingUpdate($panel, (string) $row['username'], ['pending_op' => null, 'last_error' => $state === 'done' ? null : substr((string) $decoded['code'], 0, 191)], (string) $row['service_id']);
        } else {
            self::mappingUpdate($panel, (string) $row['username'], ['last_error' => substr((string) ($decoded['code'] !== '' ? $decoded['code'] : $class), 0, 191)], (string) $row['service_id']);
        }
        return ['state' => $state, 'decoded' => $decoded, 'key' => $key];
    }

    private static function activeRow(array $panel, string $username)
    {
        $row = self::resolveRow($panel, $username);
        if (!is_array($row) || (string) $row['status'] !== 'active') {
            if (is_array($row) && (string) $row['status'] === 'pending') {
                $read = self::readService($panel, $row);
                if ($read['state'] === 'found') {
                    return self::mapping($panel, $username);
                }
            }
            return $row === false ? false : null;
        }
        return $row;
    }

    private static function remoteCaps(array $row): ?array
    {
        $state = json_decode((string) ($row['remote_state'] ?? ''), true);
        return is_array($state) && is_array($state['capabilities'] ?? null) ? $state['capabilities'] : null;
    }

    private static function patchService(array $panel, string $username, array $body, string $capability, string $stableKey = ''): array
    {
        $row = self::activeRow($panel, $username);
        if ($row === false) {
            return ['state' => 'uncertain', 'decoded' => ['class' => 'unavailable', 'code' => 'lookup_failed', 'message' => 'دریافت شناسه سرویس کانکتور ممکن نشد.']];
        }
        if ($row === null) {
            return ['state' => 'missing', 'decoded' => ['class' => 'missing', 'code' => 'service_not_found', 'message' => 'سرویس در کانکتور ثبت نشده است.']];
        }
        if (self::knownUnsupported($panel, $capability, self::remoteCaps($row))) {
            return ['state' => 'rejected', 'decoded' => ['class' => 'unsupported', 'code' => 'unsupported_action', 'message' => self::classMessage('unsupported')]];
        }
        $op = self::writeOp($panel, $row, 'PATCH', 'services/' . rawurlencode((string) $row['service_id']), $body, (string) $body['action'], $stableKey);
        $op['row'] = $row;
        if ($op['state'] === 'done') {
            $service = self::normalizeService($op['decoded']['data'] ?? null, (string) $row['service_id']);
            if ($service !== null) {
                self::mappingUpdate($panel, $username, ['remote_state' => json_encode($service, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], (string) $row['service_id']);
            }
            $op['service'] = $service;
        }
        return $op;
    }

    private static function opResult(array $op, bool $legacyBool = true): array
    {
        $message = self::userMessage((array) ($op['decoded'] ?? []));
        if ($op['state'] === 'done') {
            return ['status' => $legacyBool ? true : 'successful', 'msg' => null, 'data' => $op['service'] ?? null];
        }
        $result = ['status' => $legacyBool ? false : 'Unsuccessful', 'msg' => $message, 'connector_code' => (string) ($op['decoded']['code'] ?? '')];
        if ($op['state'] === 'uncertain') {
            $result['uncertain'] = true;
        } else {
            $result['rejected'] = true;
            $result['no_mutation'] = true;
        }
        return $result;
    }

    public static function modifyUser(array $panel, $username, array $config): array
    {
        $body = ['action' => 'renew'];
        $hasLimit = false;
        if (array_key_exists('data_limit', $config) && is_numeric($config['data_limit'])) {
            $body['quota_bytes'] = (int) $config['data_limit'] > 0 ? (int) $config['data_limit'] : null;
            $hasLimit = true;
        }
        if (array_key_exists('expire', $config) && is_numeric($config['expire'])) {
            $body['expires_at'] = self::isoFromTs((int) $config['expire']);
            $hasLimit = true;
        }
        $status = isset($config['status']) && is_string($config['status']) ? strtolower($config['status']) : '';
        if (!$hasLimit && in_array($status, ['active', 'disabled'], true)) {
            return self::opResult(self::patchService($panel, (string) $username, ['action' => 'set_enabled', 'enabled' => $status === 'active'], 'set_enabled'));
        }
        if (!$hasLimit) {
            return ['status' => false, 'msg' => 'این تغییر برای کانکتور تعریف نشده است.', 'no_mutation' => true, 'rejected' => true];
        }
        if ($status === 'active') {
            $body['enable'] = true;
        }
        return self::opResult(self::patchService($panel, (string) $username, $body, 'renew'));
    }

    public static function setStatus(array $panel, $username, array $dataUser): array
    {
        $current = (string) ($dataUser['status'] ?? '');
        $enable = $current !== 'active';
        if (!self::supports($panel, 'set_enabled')) {
            return ['status' => 'Unsuccessful', 'msg' => 'پنل متصل از فعال/غیرفعال‌سازی سرویس پشتیبانی نمی‌کند.'];
        }
        $op = self::patchService($panel, (string) $username, ['action' => 'set_enabled', 'enabled' => $enable], 'set_enabled');
        return self::opResult($op, false);
    }

    public static function resetUsage(array $panel, $username): array
    {
        $op = self::patchService($panel, (string) $username, ['action' => 'reset_usage'], 'reset_usage');
        return self::opResult($op);
    }

    public static function resetCustomRegisteredIps(array $panel, string $username): array
    {
        if (!self::isConnector($panel) || ($panel['username_panel'] ?? '') !== CustomPanelApi::MARKER
            || !is_array($row = self::activeRow($panel, $username))) {
            return ['status' => false, 'msg' => 'سرویس فعال برای این پنل سفارشی پیدا نشد.'];
        }
        $op = self::writeOp($panel, $row, 'PATCH', 'services/' . rawurlencode((string) $row['service_id']),
            ['action' => 'reset_registered_ips'], 'reset_registered_ips');
        return self::opResult($op);
    }

    public static function addVolume(array $panel, $username, $newLimitBytes): array
    {
        $limit = (int) $newLimitBytes;
        return self::opResult(self::patchService($panel, (string) $username, ['action' => 'renew', 'quota_bytes' => $limit > 0 ? $limit : null], 'renew'));
    }

    public static function addTime(array $panel, $username, $targetExpireTs): array
    {
        return self::opResult(self::patchService($panel, (string) $username, ['action' => 'renew', 'expires_at' => self::isoFromTs((int) $targetExpireTs)], 'renew'));
    }

    public static function renewalKey(string $opId, string $serviceId): string
    {
        return 'renew-' . substr(hash('sha256', $opId . '|' . $serviceId), 0, 48);
    }

    public static function applyRenewalPlan(array $panel, array $dataUser, array $plan, $username, $opId = ''): array
    {
        $username = (string) $username;
        $row = self::activeRow($panel, $username);
        if (!is_array($row)) {
            return ['status' => false, 'msg' => 'connector service not found'];
        }
        $body = ['action' => 'renew'];
        if (($plan['traffic_mode'] ?? '') !== 'keep') {
            $body['quota_bytes'] = (int) ($plan['data_limit'] ?? 0) > 0 ? (int) $plan['data_limit'] : null;
        }
        if (($plan['time_mode'] ?? '') !== 'keep') {
            $body['expires_at'] = self::isoFromTs((int) ($plan['expire'] ?? 0));
        }
        if (!array_key_exists('quota_bytes', $body) && !array_key_exists('expires_at', $body)) {
            $body['quota_bytes'] = (int) ($plan['data_limit'] ?? 0) > 0 ? (int) $plan['data_limit'] : null;
            $body['expires_at'] = self::isoFromTs((int) ($plan['expire'] ?? 0));
        }
        if (!empty($plan['reset_usage'])) {
            if (self::knownUnsupported($panel, 'reset_usage', self::remoteCaps($row))) {
                return ['status' => false, 'msg' => 'پنل متصل از ریست مصرف پشتیبانی نمی‌کند.', 'no_mutation' => true];
            }
            $body['reset_usage'] = true;
        }
        if (!empty($plan['enable'])) {
            $body['enable'] = true;
        }
        $key = self::renewalKey((string) ($opId !== '' ? $opId : bin2hex(random_bytes(8))), (string) $row['service_id']);
        $op = self::patchService($panel, $username, $body, 'renew', $key);
        if ($op['state'] === 'done') {
            self::mappingUpdate($panel, $username, ['configs_at' => 0], (string) $row['service_id']);
        }
        return self::opResult($op);
    }

    public static function removeUser(array $panel, $username): array
    {
        $username = (string) $username;
        $row = self::resolveRow($panel, $username);
        if ($row === false) {
            return ['status' => 'Unsuccessful', 'msg' => 'دریافت شناسه سرویس کانکتور ممکن نشد.'];
        }
        if ($row === null || in_array((string) $row['status'], ['deleted', 'failed'], true)) {
            return ['status' => 'successful', 'username' => $username, 'connector_absent' => true];
        }
        $op = self::writeOp($panel, $row, 'DELETE', 'services/' . rawurlencode((string) $row['service_id']), null, 'delete', 'delete-' . substr(hash('sha256', (string) $row['service_id']), 0, 32));
        if ($op['state'] === 'done' || $op['state'] === 'missing') {
            self::mappingUpdate($panel, $username, ['status' => 'deleted', 'pending_op' => null, 'configs_cache' => null, 'configs_at' => 0, 'last_error' => $op['state'] === 'missing' ? 'already_absent' : null], (string) $row['service_id']);
            return ['status' => 'successful', 'username' => $username, 'connector_absent' => $op['state'] === 'missing'];
        }
        $result = ['status' => 'Unsuccessful', 'msg' => self::userMessage($op['decoded'])];
        if ($op['state'] === 'uncertain') {
            $result['uncertain'] = true;
        }
        return $result;
    }

    public static function rotate(array $panel, $username): array
    {
        $username = (string) $username;
        if (!self::supports($panel, 'rotate_configs')) {
            return ['status' => 'Unsuccessful', 'msg' => 'پنل متصل از تعویض لینک/کانفیگ پشتیبانی نمی‌کند.'];
        }
        $op = self::patchService($panel, $username, ['action' => 'rotate_configs'], 'rotate_configs');
        if ($op['state'] !== 'done') {
            return ['status' => 'Unsuccessful', 'msg' => self::userMessage($op['decoded']), 'uncertain' => $op['state'] === 'uncertain'];
        }
        $row = self::mapping($panel, $username);
        if (!is_array($row) || !is_array($op['service'] ?? null)) {
            $data = self::dataUser($panel, $username);
        } else {
            $data = self::buildDataUser($panel, $username, $row, $op['service'], self::configsFor($panel, $row, true));
        }
        return ['status' => 'successful', 'configs' => $data['links'] ?? [], 'subscription_url' => $data['subscription_url'] ?? ''];
    }

    public static function namingKey(array $entry): string
    {
        $base = \Faoxima\Services\Delivery\FileNaming::rxFileNamingKeyFile((string) ($entry['naming_filename'] ?? $entry['filename']));
        return \Faoxima\Services\Delivery\FileNaming::rxFileNamingScopedKey($base, (string) $entry['protocol']);
    }

    public static function publicFilename(array $panel, array $entry): array
    {
        $wireguard = in_array($entry['protocol'], ['wireguard', 'amneziawg'], true);
        $filename = (string) $entry['filename'];
        $providerName = ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER
            && (!isset($entry['naming_filename']) || $filename !== $entry['naming_filename'])
            && (!$wireguard || preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,14}\.conf$/iD', $filename));
        $default = $providerName || !function_exists('normalizeConfigFilename')
            ? $filename : normalizeConfigFilename($filename, '', $wireguard);
        return \Faoxima\Services\Delivery\FileNaming::rxFileNamingResolve($panel, 'connector', self::namingKey($entry), $default, '');
    }

    public static function fetchFiles(array $panel, $username): array
    {
        $row = self::activeRow($panel, (string) $username);
        if (!is_array($row)) {
            return ['state' => $row === false ? 'unavailable' : 'missing', 'entries' => [], 'invalid' => 0, 'files' => 0, 'msg' => 'سرویس در کانکتور پیدا نشد.', 'row' => null, 'retry_after' => 0];
        }
        $live = self::liveConfigs($panel, $row);
        $live['row'] = $row;
        if (!empty($live['files_pending'])) {
            $live['state'] = 'pending';
            $live['msg'] = 'فایل کانفیگ هنوز آماده نشده است.';
        }
        return $live;
    }

    public static function deliverMarker($chatId, $panel, $username, $marker, $replyMarkup = null, ?array $fetchedFiles = null): array
    {
        if (!self::isConnector($panel)) {
            return ['ok' => false, 'msg' => 'panel mismatch'];
        }
        $entryId = self::markerEntryId($marker);
        if ($entryId === '') {
            return ['ok' => false, 'msg' => 'شناسه فایل کانفیگ نامعتبر است.'];
        }
        $files = $fetchedFiles ?? self::fetchFiles($panel, (string) $username);
        if ($files['state'] !== 'ok' && ($files['state'] !== 'pending' || empty($files['files']))) {
            return ['ok' => false, 'msg' => $files['state'] === 'pending' ? 'فایل کانفیگ هنوز آماده نشده است؛ چند دقیقه دیگر دوباره تلاش کنید.' : 'دریافت فایل کانفیگ از کانکتور ناموفق بود: ' . (string) $files['msg']];
        }
        $target = null;
        foreach ($files['entries'] as $entry) {
            if ($entry['kind'] === 'file' && $entry['id'] === $entryId) {
                $target = $entry;
                break;
            }
        }
        if ($target === null) {
            if ($files['state'] === 'pending') {
                return ['ok' => false, 'msg' => 'این فایل هنوز آماده نشده است؛ کمی بعد دوباره تلاش کنید.'];
            }
            return ['ok' => false, 'msg' => $files['invalid'] > 0 ? 'فایل کانفیگ دریافتی از کانکتور کامل یا معتبر نبود و ارسال نشد.' : 'این فایل دیگر در دسترس نیست؛ دوباره «دریافت کانفیگ» را بزنید.'];
        }
        $resolved = self::publicFilename($panel, $target);
        $temp = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'rxfxc-' . bin2hex(random_bytes(8)) . '.' . strtolower((string) pathinfo((string) $target['filename'], PATHINFO_EXTENSION));
        try {
            if (file_put_contents($temp, (string) $target['content']) === false) {
                return ['ok' => false, 'msg' => 'آماده‌سازی فایل کانفیگ ممکن نشد.'];
            }
            $delivery = null;
            sendDocument($chatId, $temp, (string) $resolved['caption'], (string) $resolved['filename'], $delivery);
            $status = is_array($delivery) ? (string) ($delivery['delivery_status'] ?? 'unknown') : 'unknown';
            if ($status !== 'completed') {
                return ['ok' => false, 'msg' => \Faoxima\Telegram\Support\NavigationFunctionsHelpers::rxConfigDeliveryNotice($status), 'delivery_status' => $status];
            }
            return ['ok' => true, 'msg' => '', 'delivery_status' => $status];
        } finally {
            @unlink($temp);
        }
    }

    public static function autoDeliverFiles(array $panel, $username, $userId, $invoiceId, array $state, ?PDO $pdo, array &$handled): array
    {
        $result = ['ok' => true, 'sent' => 0, 'retry' => 0, 'failed' => 0, 'unknown' => 0, 'skipped' => 0, 'total' => 0];
        $files = self::fetchFiles($panel, (string) $username);
        if ($files['state'] === 'pending') {
            $result['panel_files_pending_after'] = max(2, (int) ($files['retry_after'] ?? 0));
        } elseif ($files['state'] === 'unavailable' && !empty($files['retry_after'])) {
            $result['panel_files_pending_after'] = max(4, (int) $files['retry_after']);
        }
        if ($files['state'] === 'unavailable' || ($files['state'] === 'pending' && empty($files['files']))) {
            $result['ok'] = false;
            $result['retry'] = 1;
            return $result;
        }
        if (!in_array($files['state'], ['ok', 'pending'], true)) {
            $result['ok'] = false;
            $result['failed'] = 1;
            $result['total'] = 1;
            return $result;
        }
        $serviceId = (string) ($files['row']['service_id'] ?? '');
        foreach ($files['entries'] as $entry) {
            if ($entry['kind'] !== 'file') {
                continue;
            }
            $fileKey = \Faoxima\Services\Delivery\ServiceDelivery::rxAutoFileKey('connector', $serviceId . '|' . $entry['id'] . '|' . $entry['sha256']);
            if (isset($handled[$fileKey])) {
                $result['skipped']++;
                continue;
            }
            $handled[$fileKey] = true;
            $resolved = self::publicFilename($panel, $entry);
            $detail = null;
            $status = \Faoxima\Services\Delivery\ServiceDelivery::rxAutoFileSendContent($userId, $invoiceId, $fileKey, (string) $entry['content'], (string) $resolved['filename'], (string) $resolved['caption'], $detail, $state[$fileKey] ?? [], $pdo);
            \Faoxima\Services\Delivery\ServiceDelivery::rxAutoFileRecord($result, $status, is_array($detail) ? $detail : []);
        }
        if ((int) $files['invalid'] > 0) {
            $result['failed'] += (int) $files['invalid'];
            $result['total'] += (int) $files['invalid'];
            $result['ok'] = false;
            error_log('rxAutoFileDelivery invoice=' . substr((string) $invoiceId, 0, 191) . ' stage=connector_validate category=invalid count=' . (int) $files['invalid']);
        }
        if ($files['state'] === 'pending') {
            $result['ok'] = false;
            $result['retry']++;
        }
        return $result;
    }

    public static function miniAppOutput(array $panel, $username, array $remote): array
    {
        $output = [];
        if (($panel['sublink'] ?? '') === 'onsublink' && !empty($remote['subscription_url'])) {
            $output[] = ['type' => 'link', 'value' => (string) $remote['subscription_url']];
        }
        if (($panel['config'] ?? '') !== 'onconfig') {
            return $output;
        }
        $links = [];
        $hasFiles = false;
        foreach ((array) ($remote['links'] ?? []) as $link) {
            if (!is_string($link) || trim($link) === '') {
                continue;
            }
            if (self::isFileMarker($link)) {
                $hasFiles = true;
                continue;
            }
            $links[] = $link;
        }
        if ($hasFiles) {
            $files = self::fetchFiles($panel, (string) $username);
            if ($files['state'] === 'ok') {
                foreach ($files['entries'] as $entry) {
                    if ($entry['kind'] !== 'file' || (int) $entry['size'] > self::MAX_MINIAPP_FILE_BYTES) {
                        continue;
                    }
                    $output[] = [
                        'type' => 'file',
                        'value' => 'data:application/octet-stream;base64,' . base64_encode((string) $entry['content']),
                        'filename' => (string) $entry['filename'],
                        'naming_source' => 'connector',
                        'naming_key' => self::namingKey($entry),
                        'protocol' => (string) $entry['protocol'],
                    ];
                }
            }
        }
        if (!empty($links)) {
            $output[] = ['type' => 'config', 'value' => $links];
        }
        return $output;
    }

    public static function actionCapabilityMap(): array
    {
        return [
            'renew' => 'renew',
            'extra_volume' => 'renew',
            'extra_time' => 'renew',
            'toggle_status' => 'set_enabled',
            'changelink' => 'rotate_configs',
            'reset_usage' => 'reset_usage',
        ];
    }

    public static function unavailableActions(array $panel, ?array $remote = null): array
    {
        if (!self::isConnector($panel)) {
            return [];
        }
        $serviceCaps = is_array($remote) && is_array($remote['connector_capabilities'] ?? null) ? $remote['connector_capabilities'] : null;
        $out = [];
        foreach (self::actionCapabilityMap() as $action => $capability) {
            if (!self::supports($panel, $capability, $serviceCaps)) {
                $out[] = $action;
            }
        }
        return $out;
    }

    public static function probe(array $panel): array
    {
        $decoded = self::decode(self::http($panel, 'GET', 'health'));
        $health = self::healthFromDecoded($decoded);
        self::recordHealth($panel, $health);
        return ['decoded' => $decoded, 'health' => $health];
    }

    public static function capabilityReport(array $panel, array &$report): void
    {
        $cap = \Faoxima\Services\Panels\PanelCapability::class;
        $config = self::config($panel);
        if (empty($config['ok'])) {
            $cap::rx_cap_set($report, 'connection', 'failed', (string) $config['msg']);
            $cap::rx_cap_mark_untested_after_connection_failure($report);
            return;
        }
        $health = self::health($panel, true);
        $cap::rx_cap_info($report, 'نسخه API', $health['version'] !== '' ? $health['version'] : '—');
        $cap::rx_cap_info($report, 'احراز هویت', ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER
            ? 'API سفارشی' : self::keyHint($panel['api_key'] ?? ''));
        if (!empty($health['panel']['name'])) {
            $cap::rx_cap_info($report, 'پنل متصل', (string) $health['panel']['name'] . (!empty($health['panel']['version']) ? ' ' . $health['panel']['version'] : ''));
        }
        if (empty($health['auth'])) {
            $cap::rx_cap_set($report, 'connection', 'failed', (string) $health['msg']);
            $cap::rx_cap_mark_untested_after_connection_failure($report);
            return;
        }
        if (empty($health['ok'])) {
            $cap::rx_cap_set($report, 'connection', 'failed', (string) $health['msg']);
        } else {
            $cap::rx_cap_set($report, 'connection', 'verified', 'GET /health موفق بود؛ ' . ($health['upstream'] ? 'پنل متصل در دسترس است.' : 'پنل متصل در دسترس نیست.'));
        }
        $caps = (array) $health['capabilities'];
        $cap::rx_cap_info($report, 'قابلیت‌های اعلام‌شده', empty($caps) ? '—' : implode(', ', $caps));
        $cap::rx_cap_info($report, 'انواع خروجی', empty($health['config_kinds']) ? '—' : implode(', ', $health['config_kinds']));
        foreach ($health['limits'] as $limitKey => $limitValue) {
            $cap::rx_cap_info($report, $limitKey, (string) $limitValue);
        }
        $declared = 'طبق اعلام GET /health؛ هیچ عملیات نوشتنی در این بررسی اجرا نشد.';
        $map = ['create' => 'create', 'update' => 'renew', 'delete' => 'delete', 'reset' => 'reset_usage', 'revoke' => 'rotate_configs'];
        foreach ($map as $reportKey => $capability) {
            $cap::rx_cap_set($report, $reportKey, in_array($capability, $caps, true) ? 'allowed' : 'unsupported', in_array($capability, $caps, true) ? $declared : '');
        }
        $cap::rx_cap_set($report, 'list_users', in_array('lookup', $caps, true) ? 'allowed' : 'unsupported', in_array('lookup', $caps, true) ? 'جست‌وجوی سرویس بر اساس برچسب (lookup) اعلام شده است.' : '');
        if (in_array('plans', $caps, true)) {
            $plans = self::plans($panel, true);
            if (!empty($plans['ok'])) {
                $cap::rx_cap_set($report, 'resources', 'verified', 'GET /plans موفق بود؛ ' . count($plans['plans']) . ' پلن.');
            } else {
                $cap::rx_cap_set($report, 'resources', 'failed', 'GET /plans: ' . (string) $plans['msg']);
            }
        } else {
            $cap::rx_cap_set($report, 'resources', 'unsupported', 'شناسه پلن را دستی ثبت کنید.');
        }
        $state = self::panelState($panel);
        $cap::rx_cap_info($report, 'پلن پیش‌فرض', $state['default_plan'] !== '' ? $state['default_plan'] : 'تنظیم نشده');
        $sample = self::sampleRow($panel);
        if ($sample === null) {
            $cap::rx_cap_set($report, 'read_user', 'not_tested', 'هنوز سرویسی از طریق این کانکتور ساخته نشده است.');
            $cap::rx_cap_set($report, 'configs', 'not_tested', '');
        } else {
            $read = self::readService($panel, $sample);
            if ($read['state'] === 'found') {
                $cap::rx_cap_set($report, 'read_user', 'verified', 'GET /services/{id} برای یک سرویس موجود موفق بود.');
                $configs = self::liveConfigs($panel, self::mapping($panel, (string) $sample['username']) ?? $sample);
                $cap::rx_cap_set($report, 'configs', $configs['state'] === 'ok' ? 'verified' : ($configs['state'] === 'pending' ? 'unknown' : 'failed'), $configs['state'] === 'ok' ? count($configs['entries']) . ' خروجی، ' . (int) $configs['invalid'] . ' نامعتبر.' : (string) $configs['msg']);
            } else {
                $cap::rx_cap_set($report, 'read_user', $read['state'] === 'missing' ? 'unknown' : 'failed', self::userMessage($read['decoded']));
                $cap::rx_cap_set($report, 'configs', 'not_tested', '');
            }
        }
        if (!empty($health['missing_required'])) {
            $cap::rx_cap_note($report, 'این کانکتور قابلیت‌های الزامی را اعلام نکرده و برای فروش آماده نیست: ' . implode(', ', $health['missing_required']));
        }
    }

    private static function sampleRow(array $panel): ?array
    {
        if (!self::ensureSchema()) {
            return null;
        }
        try {
            $stmt = self::pdo()->prepare("SELECT * FROM panel_connector_services WHERE code_panel = ? AND status = 'active' ORDER BY updated_at DESC LIMIT 1");
            $stmt->execute([(string) ($panel['code_panel'] ?? '')]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function diagnostics(array $panel): string
    {
        $esc = static function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $health = self::health($panel, true);
        $state = self::panelState($panel);
        $custom = ($panel['username_panel'] ?? '') === CustomPanelApi::MARKER;
        $url = (string) ($panel['url_panel'] ?? '');
        $base = $custom ? (CustomPanelApi::origin($url) ?? $url) : (self::normalizeBaseUrl($url)['url'] ?? $url);
        $lines = [];
        $lines[] = $custom ? '🔗 <b>وضعیت پنل سفارشی API</b>' : '🧩 <b>وضعیت کانکتور عمومی</b>';
        $lines[] = 'پنل: <b>' . $esc($panel['name_panel'] ?? '') . '</b>';
        $lines[] = 'آدرس: <code>' . $esc($base) . '</code>';
        $lines[] = $custom
            ? 'اطلاعات احراز هویت: ' . (!empty($panel['api_key']) ? 'ثبت شده' : 'تنظیم نشده')
            : 'کلید: <code>' . $esc(self::keyHint($panel['api_key'] ?? '')) . '</code>'
                . ($state['key_changed_at'] > 0 ? ' (آخرین تغییر: ' . $esc(date('Y-m-d H:i', $state['key_changed_at'])) . ')' : '');
        $lines[] = '';
        $lines[] = (empty($health['auth']) ? '❌' : (!empty($health['ok']) ? '✅' : '⚠️')) . ' ' . $esc($health['msg']);
        $lines[] = 'اتصال: ' . (!empty($health['reachable']) ? 'برقرار' : 'برقرار نشد') . ' | احراز هویت: ' . (!empty($health['auth']) ? 'موفق' : 'ناموفق') . ' | پنل متصل: ' . (!empty($health['upstream']) ? 'در دسترس' : 'نامشخص/خارج از دسترس');
        if ($health['version'] !== '') {
            $lines[] = 'نسخه API: <code>' . $esc($health['version']) . '</code>';
        }
        if ($custom) {
            foreach ($health['metrics'] ?? [] as $metric => $amount) {
                if (isset(CustomPanelApi::HEALTH_FIELDS[$metric])) {
                    $lines[] = $esc(CustomPanelApi::HEALTH_FIELDS[$metric]) . ' <code>' . $esc($amount) . '</code>';
                }
            }
        }
        $caps = (array) $health['capabilities'];
        $lines[] = '';
        $lines[] = '<b>قابلیت‌های الزامی</b>';
        foreach (self::REQUIRED as $capability) {
            $lines[] = (in_array($capability, $caps, true) ? '✅ ' : '❌ ') . '<code>' . $capability . '</code>';
        }
        $lines[] = '<b>قابلیت‌های اختیاری</b>';
        foreach (self::OPTIONAL as $capability) {
            $lines[] = (in_array($capability, $caps, true) ? '🟢 ' : '➖ ') . '<code>' . $capability . '</code>';
        }
        $lines[] = 'انواع خروجی: <code>' . $esc(empty($health['config_kinds']) ? '—' : implode(', ', $health['config_kinds'])) . '</code>';
        $lines[] = 'پلن پیش‌فرض: <code>' . $esc($state['default_plan'] !== '' ? $state['default_plan'] : 'تنظیم نشده') . '</code>';
        $counts = self::serviceCounts($panel);
        if (!empty($counts)) {
            $parts = [];
            foreach ($counts as $status => $count) {
                $parts[] = $esc($status) . ': ' . (int) $count;
            }
            $lines[] = 'سرویس‌های نگاشت‌شده: ' . implode(' | ', $parts);
        }
        $lines[] = '';
        $lines[] = $custom ? 'ℹ️ این بررسی فقط مسیر خواندنی تست اتصال را اجرا کرد.'
            : 'ℹ️ این بررسی فقط GET /health را فراخوانی کرد و هیچ سرویسی ساخته، تغییر داده یا حذف نشد.';
        return implode("\n", $lines);
    }

    private static function serviceCounts(array $panel): array
    {
        if (!self::ensureSchema()) {
            return [];
        }
        try {
            $stmt = self::pdo()->prepare("SELECT status, COUNT(*) AS c FROM panel_connector_services WHERE code_panel = ? GROUP BY status");
            $stmt->execute([(string) ($panel['code_panel'] ?? '')]);
            $out = [];
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $out[(string) $row['status']] = (int) $row['c'];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function plansText(array $panel): string
    {
        $esc = static function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $state = self::panelState($panel);
        $lines = ['🧩 <b>پلن پیش‌فرض کانکتور</b>', ''];
        $lines[] = 'مقدار فعلی: <code>' . $esc($state['default_plan'] !== '' ? $state['default_plan'] : 'تنظیم نشده') . '</code>';
        $plans = self::plans($panel, true);
        if (!empty($plans['supported']) && !empty($plans['plans'])) {
            $lines[] = '';
            $lines[] = 'پلن‌های اعلام‌شده توسط کانکتور:';
            foreach (array_slice($plans['plans'], 0, 30) as $plan) {
                $lines[] = '• <code>' . $esc($plan['id']) . '</code> — ' . $esc($plan['name']) . (!empty($plan['protocols']) ? ' (' . $esc(implode(', ', $plan['protocols'])) . ')' : '');
            }
        } elseif (!empty($plans['supported'])) {
            $lines[] = '⚠️ دریافت فهرست پلن‌ها ناموفق بود: ' . $esc($plans['msg']);
        } else {
            $lines[] = 'این کانکتور فهرست پلن ارائه نمی‌دهد؛ شناسه پلن را از مستندات پنل خود وارد کنید.';
        }
        $lines[] = '';
        $lines[] = '📌 شناسه پلن را ارسال کنید. محصولاتی که پلن اختصاصی ندارند از این مقدار استفاده می‌کنند. برای حذف، «پیش‌فرض» را ارسال کنید.';
        return implode("\n", $lines);
    }
}
