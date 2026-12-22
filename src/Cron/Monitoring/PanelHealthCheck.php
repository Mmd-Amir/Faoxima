<?php

namespace Faoxima\Cron\Monitoring;

use Faoxima\Core\Http\CurlRequest;
use Faoxima\Services\Panels\Drivers\Guard;
use Faoxima\Services\Panels\Drivers\JovadPanel;
use Faoxima\Services\Panels\Drivers\Marzban;
use Faoxima\Services\Panels\Drivers\Zagros;
use Faoxima\Services\Panels\Drivers\PasarGuard;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\Drivers\XuiSingle;
use Faoxima\Services\Panels\PanelHttp;
use Faoxima\Services\Panels\Remnawave\RemnawaveManager;
use Throwable;

final class PanelHealthCheck
{
    public const HEALTHY = 'healthy';
    public const INVALID_CONFIG = 'invalid_config';
    public const DNS = 'dns_failure';
    public const CONNECTION = 'connection_failed';
    public const TLS = 'tls_failure';
    public const TIMEOUT = 'timeout';
    public const AUTH = 'auth_rejected';
    public const PERMISSION = 'insufficient_permission';
    public const UPSTREAM = 'upstream_error';
    public const UNEXPECTED = 'unexpected_response';
    public const NO_API = 'no_remote_api';
    public const UNSUPPORTED = 'unsupported_type';

    public static function remoteTypes(): array
    {
        return ['marzban', 'zagros', 'pasarguard', 'x-ui_single', 'guard', 'WGDashboard', 'remnawave', 'rebecca', 'jovadpanel', 'connector'];
    }

    public static function typeLabel(string $type): string
    {
        $labels = [
            'marzban' => 'مرزبان (Marzban)',
            'zagros' => 'زاگرس (Zagros)',
            'pasarguard' => 'پاسارگارد (PasarGuard)',
            'x-ui_single' => 'ثنایی (3x-ui)',
            'guard' => 'گارد (Guard)',
            'WGDashboard' => 'WGDashboard',
            'remnawave' => 'رمن‌ویو (Remnawave)',
            'rebecca' => 'ربکا (Rebecca)',
            'jovadpanel' => 'جوادپنل (JovadPanel)',
            'connector' => 'کانکتور عمومی (Universal Connector)',
            'Manualsale' => 'فروش دستی',
        ];
        return $labels[$type] ?? $type;
    }

    public static function categoryLabel(string $category): string
    {
        $labels = [
            self::HEALTHY => 'سالم',
            self::INVALID_CONFIG => 'پیکربندی نامعتبر',
            self::DNS => 'خطای DNS',
            self::CONNECTION => 'اتصال برقرار نشد',
            self::TLS => 'خطای TLS',
            self::TIMEOUT => 'پاسخ نداد (Timeout)',
            self::AUTH => 'احراز هویت رد شد',
            self::PERMISSION => 'دسترسی ناکافی',
            self::UPSTREAM => 'خطای سرور پنل',
            self::UNEXPECTED => 'پاسخ نامعتبر',
            self::NO_API => 'بدون API راه‌دور',
            self::UNSUPPORTED => 'نوع پنل پشتیبانی نمی‌شود',
        ];
        return $labels[$category] ?? $category;
    }

    public static function isDeterministic(string $category): bool
    {
        return in_array($category, [self::INVALID_CONFIG, self::TLS, self::AUTH, self::PERMISSION], true);
    }

    public static function run(array $panel, int $deadlineSeconds, bool $verifyCredentials): array
    {
        $startedAt = microtime(true);
        $type = (string) ($panel['type'] ?? '');
        if ($type === 'Manualsale') {
            return self::finish(self::status('no_api', self::NO_API, 'فروش دستی API راه‌دور ندارد؛ این پنل در هشدارها نادیده گرفته می‌شود.'), $startedAt, $deadlineSeconds);
        }
        if (!in_array($type, self::remoteTypes(), true)) {
            return self::finish(self::status('unsupported', self::UNSUPPORTED, 'نوع پنل («' . self::sanitize($type, [], 40) . '») برای بررسی خودکار پشتیبانی نمی‌شود.'), $startedAt, $deadlineSeconds);
        }
        $invalid = self::validateConfig($panel);
        if ($invalid !== null) {
            return self::finish(self::fail(self::INVALID_CONFIG, $invalid), $startedAt, $deadlineSeconds);
        }
        PanelHttp::faoxima_panel_monitor_begin(max(1, $deadlineSeconds));
        try {
            switch ($type) {
                case 'zagros':
                    $result = self::probeZagros($panel, $verifyCredentials);
                    break;
                case 'marzban':
                    $result = self::probeMarzban($panel, $verifyCredentials);
                    break;
                case 'pasarguard':
                    $result = self::probePasarGuard($panel, $verifyCredentials);
                    break;
                case 'x-ui_single':
                    $result = XuiSingle::xui_panel_uses_token($panel) ? self::probeXuiToken($panel) : self::probeXuiLegacy($panel, $verifyCredentials);
                    break;
                case 'rebecca':
                    $result = self::probeRebecca($panel);
                    break;
                case 'guard':
                    $result = self::probeGuard($panel);
                    break;
                case 'jovadpanel':
                    $result = self::probeJovad($panel);
                    break;
                case 'connector':
                    $result = self::probeConnector($panel);
                    break;
                case 'remnawave':
                    $result = self::probeRemnawave($panel);
                    break;
                default:
                    $result = self::probeWgDashboard($panel);
                    break;
            }
        } catch (Throwable $e) {
            error_log('[panel_health] probe ' . $type . ': ' . get_class($e));
            $result = self::fail(self::UNEXPECTED, 'بررسی با خطای داخلی متوقف شد (' . get_class($e) . ').');
        } finally {
            PanelHttp::faoxima_panel_monitor_end();
        }
        return self::finish($result, $startedAt, $deadlineSeconds);
    }

    public static function sanitize($text, array $panel = [], int $limit = 160): string
    {
        $text = strip_tags((string) $text);
        $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
        $text = is_string($converted) ? $converted : '';
        foreach (['password_panel', 'api_key', 'xui_api_token', 'remna_api_token'] as $field) {
            $secret = trim((string) ($panel[$field] ?? ''));
            if (strlen($secret) >= 4) {
                $text = str_replace($secret, '***', $text);
            }
        }
        $text = (string) preg_replace('#://[^/\s@]+@#', '://***@', $text);
        $text = (string) preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i', '$1 ***', $text);
        $text = (string) preg_replace('/\b(x-api-key|authorization|wg-dashboard-apikey|set-cookie|cookie)\s*[:=]\s*[^\r\n;,]*/i', '$1: ***', $text);
        $text = (string) preg_replace('/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}(\.[A-Za-z0-9_-]*)?/', '***', $text);
        $text = (string) preg_replace('/\b[A-Fa-f0-9]{32,}\b/', '***', $text);
        $text = (string) preg_replace('/[A-Za-z0-9+\/_-]{40,}={0,2}/', '***', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($text, 'UTF-8') > $limit ? mb_substr($text, 0, $limit, 'UTF-8') : $text;
    }

    private static function status(string $status, string $category, string $detail): array
    {
        return ['status' => $status, 'category' => $category, 'detail' => $detail, 'http' => null, 'cred_verified' => false, 'xray' => null, 'duration_ms' => 0];
    }

    private static function ok(?int $http, string $detail, bool $credVerified = false, ?string $xray = null): array
    {
        $result = self::status('ok', self::HEALTHY, $detail);
        $result['http'] = $http;
        $result['cred_verified'] = $credVerified;
        $result['xray'] = $xray;
        return $result;
    }

    private static function fail(string $category, string $detail, ?int $http = null): array
    {
        $result = self::status('failed', $category, $detail);
        $result['http'] = $http;
        return $result;
    }

    private static function skipped(string $detail): array
    {
        return self::status('skipped', '', $detail);
    }

    private static function finish(array $result, float $startedAt, int $deadlineSeconds): array
    {
        $result['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
        if (($result['category'] ?? '') === self::TIMEOUT) {
            $technical = trim((string) ($result['detail'] ?? ''));
            $result['detail'] = 'پنل در مهلت تنظیم‌شدهٔ ' . $deadlineSeconds . ' ثانیه پاسخ نداد.' . ($technical !== '' ? ' (' . $technical . ')' : '');
        }
        $result['detail'] = mb_substr((string) ($result['detail'] ?? ''), 0, 250, 'UTF-8');
        return $result;
    }

    private static function validateConfig(array $panel): ?string
    {
        $type = (string) ($panel['type'] ?? '');
        $url = trim((string) ($panel['url_panel'] ?? ''));
        if (!($type === 'guard' && $url === '')) {
            if ($url === '') {
                return 'آدرس پنل ثبت نشده است.';
            }
            $parts = parse_url($url);
            if (!is_array($parts)) {
                return 'آدرس پنل قابل پردازش نیست؛ قالب یا پورت نامعتبر است.';
            }
            if (!in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || trim((string) ($parts['host'] ?? '')) === '') {
                return 'آدرس پنل باید با http:// یا https:// شروع شود و نام میزبان معتبر داشته باشد.';
            }
            if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
                return 'پورت آدرس پنل نامعتبر است.';
            }
        }
        $blank = static function ($value): bool {
            $value = strtolower(trim((string) $value));
            return $value === '' || $value === 'null';
        };
        switch ($type) {
            case 'marzban':
            case 'zagros':
                if ($blank($panel['username_panel'] ?? '') || $blank($panel['password_panel'] ?? '')) {
                    return 'نام کاربری یا رمز عبور پنل ثبت نشده است.';
                }
                if ($blank($panel['code_panel'] ?? '')) {
                    return 'شناسه داخلی پنل (code_panel) ثبت نشده است.';
                }
                break;
            case 'pasarguard':
                if (PasarGuard::pasarguardAuthMode($panel) === 'password') {
                    if ($blank($panel['username_panel'] ?? '') || $blank($panel['password_panel'] ?? '')) {
                        return 'نام کاربری یا رمز عبور پنل ثبت نشده است.';
                    }
                } elseif ($blank($panel['api_key'] ?? '')) {
                    return 'کلید API پنل ثبت نشده است.';
                }
                break;
            case 'rebecca':
            case 'jovadpanel':
                if ($blank($panel['api_key'] ?? '')) {
                    return 'کلید API پنل ثبت نشده است.';
                }
                break;
            case 'connector':
                if ($blank($panel['api_key'] ?? '')) {
                    return 'کلید کانکتور ثبت نشده است.';
                }
                $connectorBase = \Faoxima\Services\Panels\Drivers\Connector::normalizeBaseUrl($panel['url_panel'] ?? '');
                if (empty($connectorBase['ok'])) {
                    return (string) $connectorBase['msg'];
                }
                break;
            case 'guard':
                if ($blank($panel['api_key'] ?? '') && $blank($panel['password_panel'] ?? '')) {
                    return 'کلید API پنل ثبت نشده است.';
                }
                break;
            case 'remnawave':
                if ($blank($panel['remna_api_token'] ?? '')) {
                    return 'توکن API پنل ثبت نشده است.';
                }
                $path = parse_url($url, PHP_URL_PATH);
                if (is_string($path) && trim($path, '/') !== '') {
                    return 'آدرس پنل رمن‌ویو باید فقط دامنه باشد، بدون مسیری مانند /dashboard.';
                }
                break;
            case 'x-ui_single':
                if (XuiSingle::xui_panel_uses_token($panel)) {
                    break;
                }
                if ($blank($panel['username_panel'] ?? '') || $blank($panel['password_panel'] ?? '')) {
                    return 'نام کاربری یا رمز عبور پنل ثبت نشده است.';
                }
                if ($blank($panel['code_panel'] ?? '')) {
                    return 'شناسه داخلی پنل (code_panel) ثبت نشده است.';
                }
                break;
            case 'WGDashboard':
                if ($blank($panel['inboundid'] ?? '')) {
                    return 'نام کانفیگ WireGuard ثبت نشده است.';
                }
                if ($blank($panel['password_panel'] ?? '')) {
                    return 'کلید API پنل ثبت نشده است.';
                }
                break;
        }
        return null;
    }

    private static function decode($body): ?array
    {
        if (!is_string($body) || $body === '') {
            return null;
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function transportCategory(string $message, ?int $errno): string
    {
        $m = strtolower($message);
        if ($errno === 28 || str_contains($m, 'timed out') || str_contains($m, 'timeout')) {
            return self::TIMEOUT;
        }
        if ($errno === 6 || str_contains($m, 'could not resolve') || str_contains($m, 'name or service not known') || str_contains($m, 'getaddrinfo') || str_contains($m, 'no address associated')) {
            return self::DNS;
        }
        if (in_array($errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91], true) || str_contains($m, 'ssl') || str_contains($m, 'tls') || str_contains($m, 'certificate')) {
            return self::TLS;
        }
        return self::CONNECTION;
    }

    private static function transportFailure(string $error, ?int $errno, array $panel): array
    {
        $category = self::transportCategory($error, $errno);
        $technical = self::sanitize($error, $panel, 120);
        switch ($category) {
            case self::TIMEOUT:
                return self::fail($category, $technical);
            case self::DNS:
                return self::fail($category, 'نام میزبان پنل resolve نشد.' . ($technical !== '' ? ' (' . $technical . ')' : ''));
            case self::TLS:
                return self::fail($category, 'مذاکرهٔ TLS یا اعتبارسنجی گواهی ناموفق بود.' . ($technical !== '' ? ' (' . $technical . ')' : ''));
            default:
                return self::fail($category, 'اتصال به پنل برقرار نشد (رد شد، قطع شد یا در دسترس نیست).' . ($technical !== '' ? ' (' . $technical . ')' : ''));
        }
    }

    private static function httpFailure(int $status): array
    {
        if ($status === 401) {
            return self::fail(self::AUTH, 'پنل اعتبارنامه را رد کرد (HTTP 401).', 401);
        }
        if ($status === 403) {
            return self::fail(self::PERMISSION, 'پنل دسترسی این حساب یا کلید را به API رد کرد (HTTP 403).', 403);
        }
        if (in_array($status, [404, 405, 410], true)) {
            return self::fail(self::UNEXPECTED, 'مسیر API روی آدرس ثبت‌شده پیدا نشد (HTTP ' . $status . ')؛ آدرس یا مسیر پایهٔ پنل را بررسی کنید.', $status);
        }
        if ($status === 429) {
            return self::fail(self::UPSTREAM, 'پنل درخواست را به‌دلیل محدودیت نرخ رد کرد (HTTP 429).', 429);
        }
        if ($status >= 500) {
            return self::fail(self::UPSTREAM, 'سرور پنل خطای HTTP ' . $status . ' برگرداند.', $status);
        }
        if ($status >= 300 && $status < 400) {
            return self::fail(self::UNEXPECTED, 'پنل به آدرس دیگری هدایت کرد (HTTP ' . $status . ')؛ پروتکل یا مسیر پایه را بررسی کنید.', $status);
        }
        return self::fail(self::UNEXPECTED, 'پاسخ غیرمنتظره از پنل (HTTP ' . $status . ').', $status);
    }

    private static function failFromResponse(array $response, array $panel): ?array
    {
        $status = (int) ($response['status'] ?? 0);
        $error = trim((string) ($response['error'] ?? ''));
        if ($status >= 500) {
            $failure = self::httpFailure($status);
            if ($error !== '') {
                $failure['detail'] .= ' (' . self::sanitize($error, $panel, 80) . ')';
            }
            return $failure;
        }
        if ($status >= 200 && $status < 300) {
            if ($error !== '') {
                if (preg_match('/unauthori[sz]ed|invalid (api )?token|forbidden|credentials?|api key/i', $error)) {
                    return self::fail(self::AUTH, 'پنل توکن یا اعتبارنامه را رد کرد: ' . self::sanitize($error, $panel, 100), $status);
                }
                return self::fail(self::UNEXPECTED, 'پنل پاسخ ناموفق اعلام کرد: ' . self::sanitize($error, $panel, 120), $status);
            }
            return null;
        }
        if ($status >= 300) {
            return self::httpFailure($status);
        }
        if ($error !== '') {
            return self::transportFailure($error, isset($response['errno']) ? (int) $response['errno'] : null, $panel);
        }
        return self::fail(self::CONNECTION, 'پاسخ HTTP از پنل دریافت نشد.');
    }

    private static function failFromMessage(string $message, array $panel): array
    {
        $message = trim($message);
        if (preg_match('/^HTTP\s+(\d{3})\b/i', $message, $m)) {
            return self::httpFailure((int) $m[1]);
        }
        $lower = strtolower($message);
        if (preg_match('/incorrect|invalid (user|credential|password|token|key)|unauthori[sz]ed|wrong|bad credentials|credentials|api key|password/', $lower)) {
            return self::fail(self::AUTH, 'پنل اعتبارنامه را رد کرد: ' . self::sanitize($message, $panel, 100));
        }
        $category = self::transportCategory($message, null);
        if ($category !== self::CONNECTION || preg_match('/refused|failed to connect|couldn\'t connect|unreachable|reset|empty reply|recv failure|send failure|proxy|connection/', $lower)) {
            return self::transportFailure($message, null, $panel);
        }
        return self::fail(self::UNEXPECTED, 'پاسخ غیرمنتظره از پنل: ' . self::sanitize($message, $panel, 120));
    }

    private static function probeMarzban(array $panel, bool $verify): array
    {
        $code = (string) $panel['code_panel'];
        $token = $verify ? Marzban::token_panel($code, false) : Marzban::token_panel($code);
        $tokenError = Marzban::marzbanTokenError($token);
        if ($tokenError !== null) {
            $errorCode = (string) ($tokenError['error_code'] ?? '');
            if ($errorCode === 'auth_busy') {
                return self::skipped('دریافت نشست پنل موقتاً مشغول بود.');
            }
            if ($errorCode === 'auth_rejected') {
                return self::fail(self::AUTH, 'نام کاربری یا رمز عبور پنل رد شد.');
            }
            if ($errorCode === 'auth_failed') {
                return self::fail(self::UNEXPECTED, 'پاسخ ورود شامل توکن دسترسی معتبر نبود.');
            }
            $message = (string) ($tokenError['error'] ?? '');
            if (stripos($message, 'not found') !== false && stripos($message, 'configuration') !== false) {
                return self::fail(self::INVALID_CONFIG, 'پیکربندی پنل در پایگاه داده پیدا نشد.');
            }
            return self::transportFailure($message, null, $panel);
        }
        $url = rtrim(trim((string) $panel['url_panel']), '/') . '/api/admin';
        $response = Marzban::marzbanSendAuthorized($code, (string) $token['access_token'], function ($accessToken) use ($url) {
            $request = new CurlRequest($url);
            $request->setHeaders(['accept: application/json']);
            $request->setBearerToken($accessToken);
            return $request->get();
        });
        $failure = self::failFromResponse(is_array($response) ? $response : [], $panel);
        if ($failure !== null) {
            return $failure;
        }
        $admin = self::decode($response['body'] ?? null);
        if ($admin === null || !isset($admin['username'])) {
            return self::fail(self::UNEXPECTED, 'پاسخ /api/admin ساختار مورد انتظار مرزبان را ندارد.', (int) $response['status']);
        }
        return self::ok((int) $response['status'], 'ورود و GET /api/admin موفق بود.', $verify);
    }

    private static function probeZagros(array $panel, bool $verify): array
    {
        $code = (string) $panel['code_panel'];
        $token = $verify ? Zagros::token_panel($code, false) : Zagros::token_panel($code);
        $tokenError = Zagros::zagrosTokenError($token);
        if ($tokenError !== null) {
            $errorCode = (string) ($tokenError['error_code'] ?? '');
            if ($errorCode === 'auth_busy') {
                return self::skipped('دریافت نشست پنل موقتاً مشغول بود.');
            }
            if ($errorCode === 'auth_rejected') {
                return self::fail(self::AUTH, 'نام کاربری یا رمز عبور پنل رد شد.');
            }
            if ($errorCode === 'auth_failed') {
                return self::fail(self::UNEXPECTED, 'پاسخ ورود شامل توکن دسترسی معتبر نبود.');
            }
            $message = (string) ($tokenError['error'] ?? '');
            if (stripos($message, 'not found') !== false && stripos($message, 'configuration') !== false) {
                return self::fail(self::INVALID_CONFIG, 'پیکربندی پنل در پایگاه داده پیدا نشد.');
            }
            return self::transportFailure($message, null, $panel);
        }
        $url = rtrim(trim((string) $panel['url_panel']), '/') . '/api/admin';
        $response = Zagros::zagrosSendAuthorized($code, (string) $token['access_token'], function ($accessToken) use ($url) {
            $request = new CurlRequest($url);
            $request->setHeaders(['accept: application/json']);
            $request->setBearerToken($accessToken);
            return $request->get();
        });
        $failure = self::failFromResponse(is_array($response) ? $response : [], $panel);
        if ($failure !== null) {
            return $failure;
        }
        $admin = self::decode($response['body'] ?? null);
        if ($admin === null || !isset($admin['username'])) {
            return self::fail(self::UNEXPECTED, 'پاسخ /api/admin ساختار مورد انتظار را ندارد.', (int) $response['status']);
        }
        return self::ok((int) $response['status'], 'ورود و GET /api/admin موفق بود.', $verify);
    }

    private static function probePasarGuard(array $panel, bool $verify): array
    {
        $verified = false;
        if (PasarGuard::pasarguardAuthMode($panel) === 'password' && $verify) {
            $base = rtrim(trim((string) $panel['url_panel']), '/');
            $username = (string) $panel['username_panel'];
            $login = PasarGuard::pasarguardLogin($base, $username, (string) $panel['password_panel']);
            if (empty($login['status'])) {
                return self::failFromMessage((string) ($login['msg'] ?? ''), $panel);
            }
            PasarGuard::pasarguardStoreToken($base, $username, $login['access_token']);
            $verified = true;
        }
        $response = PasarGuard::pasarguardRequest($panel, 'GET', '/api/admin');
        $response = is_array($response) ? $response : [];
        if (!empty($response['error']) && (int) ($response['status'] ?? 0) === 0 && !isset($response['errno'])) {
            return self::failFromMessage((string) $response['error'], $panel);
        }
        $failure = self::failFromResponse($response, $panel);
        if ($failure !== null) {
            return $failure;
        }
        $admin = self::decode($response['body'] ?? null);
        if ($admin === null || !isset($admin['username'])) {
            return self::fail(self::UNEXPECTED, 'پاسخ /api/admin ساختار مورد انتظار پاسارگارد را ندارد.', (int) $response['status']);
        }
        return self::ok((int) $response['status'], 'GET /api/admin موفق بود.', $verified || PasarGuard::pasarguardAuthMode($panel) === 'api_key');
    }

    private static function probeRebecca(array $panel): array
    {
        $base = Rebecca::rebeccaGetBaseUrl($panel['url_panel'] ?? null);
        $config = ['status' => true, 'panel' => array_merge($panel, ['url_panel' => $base]), 'api_key' => trim((string) $panel['api_key'])];
        $response = Rebecca::rebeccaApiRequest($config, 'GET', '/api/admin');
        $endpoint = '/api/admin';
        if (empty($response['error']) && in_array((int) ($response['status'] ?? 0), [404, 405], true)) {
            $response = Rebecca::rebeccaApiRequest($config, 'GET', '/api/system');
            $endpoint = '/api/system';
        }
        $failure = self::failFromResponse($response, $panel);
        if ($failure !== null) {
            return $failure;
        }
        $data = self::decode($response['body'] ?? null);
        if ($data === null || ($endpoint === '/api/admin' && !isset($data['username'])) || ($endpoint === '/api/system' && $data === [])) {
            return self::fail(self::UNEXPECTED, 'پاسخ ' . $endpoint . ' ساختار مورد انتظار ربکا را ندارد.', (int) $response['status']);
        }
        return self::ok((int) $response['status'], 'GET ' . $endpoint . ' موفق بود.', true);
    }

    private static function probeGuard(array $panel): array
    {
        $key = trim((string) (!empty($panel['api_key']) ? $panel['api_key'] : ($panel['password_panel'] ?? '')));
        $config = [
            'status' => true,
            'panel' => array_merge($panel, ['url_panel' => Guard::guardGetBaseUrl($panel['url_panel'] ?? null)]),
            'api_key' => $key,
        ];
        $response = Guard::guardApiRequest($config, 'GET', '/api/admins/current');
        $failure = self::failFromResponse($response, $panel);
        if ($failure !== null) {
            return $failure;
        }
        $data = self::decode($response['body'] ?? null);
        if ($data === null || $data === []) {
            return self::fail(self::UNEXPECTED, 'پاسخ /api/admins/current ساختار مورد انتظار گارد را ندارد.', (int) $response['status']);
        }
        return self::ok((int) $response['status'], 'GET /api/admins/current موفق بود.', true);
    }

    private static function probeJovad(array $panel): array
    {
        $config = JovadPanel::jovadpanelPanelConfig($panel);
        if (empty($config['status'])) {
            return self::fail(self::INVALID_CONFIG, 'پیکربندی جوادپنل کامل نیست.');
        }
        $response = JovadPanel::jovadpanelHttp($panel, 'GET', 'me');
        if ((string) ($response['error'] ?? '') === 'rate_limited') {
            return self::skipped('محدودیت نرخ داخلی جوادپنل اجازهٔ بررسی نداد.');
        }
        $failure = self::failFromResponse($response, $panel);
        if ($failure !== null) {
            return $failure;
        }
        $decoded = JovadPanel::jovadpanelDecode($response);
        if (empty($decoded['ok'])) {
            return self::fail(self::UNEXPECTED, 'پاسخ GET /me ساختار مورد انتظار جوادپنل را ندارد.', (int) ($response['status'] ?? 0));
        }
        return self::ok((int) $response['status'], 'GET /me موفق بود.', true);
    }

    private static function probeConnector(array $panel): array
    {
        $probe = \Faoxima\Services\Panels\Drivers\Connector::probe($panel);
        $decoded = $probe['decoded'];
        $health = $probe['health'];
        $http = (int) ($decoded['http'] ?? 0);
        $class = (string) ($decoded['class'] ?? '');
        if ($class === 'tls') {
            return self::fail(self::TLS, (string) $decoded['message']);
        }
        if ($http === 0) {
            $code = (string) ($decoded['code'] ?? '');
            if ($code === 'transport_timeout') {
                return self::fail(self::TIMEOUT, (string) $decoded['message']);
            }
            if ($code === 'transport_dns') {
                return self::fail(self::DNS, (string) $decoded['message']);
            }
            if ($code === 'invalid_config') {
                return self::fail(self::INVALID_CONFIG, (string) $decoded['message']);
            }
            return self::fail(self::CONNECTION, (string) $decoded['message']);
        }
        if ($class === 'auth') {
            return self::fail($http === 403 ? self::PERMISSION : self::AUTH, 'کلید کانکتور رد شد (' . (string) $decoded['code'] . ').', $http);
        }
        if ($class === 'throttled') {
            return self::skipped('محدودیت نرخ کانکتور اجازهٔ بررسی نداد.');
        }
        if ($http >= 500) {
            return self::fail(self::UPSTREAM, (string) $health['msg'], $http);
        }
        if (empty($health['ok'])) {
            return self::fail(self::UNEXPECTED, (string) $health['msg'], $http);
        }
        if (empty($health['upstream'])) {
            return self::fail(self::UPSTREAM, 'کانکتور پاسخ داد اما پنل متصل به آن در دسترس نیست.', $http);
        }
        return self::ok($http, 'GET /health موفق بود؛ نسخه ' . (string) $health['version'] . '.', true);
    }

    private static function probeRemnawave(array $panel): array
    {
        $manager = new RemnawaveManager($panel);
        $probe = $manager->probeGet('/api/system/stats');
        $status = (int) ($probe['status'] ?? 0);
        if ($status === 0) {
            $error = trim((string) ($probe['error'] ?? ''));
            return $error !== '' ? self::transportFailure($error, null, $panel) : self::fail(self::CONNECTION, 'پاسخ HTTP از پنل دریافت نشد.');
        }
        $failure = self::failFromResponse(['status' => $status], $panel);
        if ($failure !== null) {
            return $failure;
        }
        if (!is_array($probe['json'] ?? null)) {
            return self::fail(self::UNEXPECTED, 'پاسخ /api/system/stats JSON معتبر نبود؛ آدرس پنل را بدون /dashboard وارد کنید.', $status);
        }
        return self::ok($status, 'GET /api/system/stats موفق بود.', true);
    }

    private static function probeWgDashboard(array $panel): array
    {
        $url = rtrim(trim((string) $panel['url_panel']), '/') . '/api/getWireguardConfigurationInfo?' . http_build_query(['configurationName' => trim((string) $panel['inboundid'])]);
        $request = new CurlRequest($url);
        $request->setHeaders(['Accept: application/json', 'wg-dashboard-apikey: ' . trim((string) $panel['password_panel'])]);
        $response = $request->get();
        $failure = self::failFromResponse($response, $panel);
        if ($failure !== null) {
            return $failure;
        }
        $data = self::decode($response['body'] ?? null);
        if ($data === null) {
            return self::fail(self::UNEXPECTED, 'پاسخ WGDashboard JSON معتبر نبود.', (int) $response['status']);
        }
        if (($data['status'] ?? null) === false) {
            $message = is_scalar($data['message'] ?? null) ? (string) $data['message'] : '';
            if ($message !== '' && preg_match('/api ?key|unauthori[sz]ed|not authori[sz]ed|invalid key/i', $message)) {
                return self::fail(self::AUTH, 'کلید API توسط WGDashboard رد شد: ' . self::sanitize($message, $panel, 100), (int) $response['status']);
            }
            return self::fail(self::UNEXPECTED, 'WGDashboard خطا گزارش کرد' . ($message !== '' ? ': ' . self::sanitize($message, $panel, 100) : '.'), (int) $response['status']);
        }
        return self::ok((int) $response['status'], 'GET /api/getWireguardConfigurationInfo موفق بود.', true);
    }

    private static function probeXuiToken(array $panel): array
    {
        $timeout = (int) PanelHttp::faoxima_panel_timeout_info()['timeout'];
        $response = XuiSingle::xui_api_token_request($panel, 'GET', '/panel/api/server/status', null, max(1, $timeout), 'uptime_monitor');
        $failure = self::failFromResponse(is_array($response) ? $response : [], $panel);
        if ($failure !== null) {
            return $failure;
        }
        $data = self::decode($response['body'] ?? null);
        if ($data === null || empty($data['success']) || !is_array($data['obj'] ?? null)) {
            return self::fail(self::UNEXPECTED, 'پاسخ /panel/api/server/status ساختار مورد انتظار 3x-ui را ندارد.', (int) $response['status']);
        }
        $xray = $data['obj']['xray']['state'] ?? null;
        return self::ok((int) $response['status'], 'GET /panel/api/server/status موفق بود.', true, is_string($xray) ? $xray : null);
    }

    private static function probeXuiLegacy(array $panel, bool $verify): array
    {
        $code = (string) $panel['code_panel'];
        $base = rtrim(trim((string) $panel['url_panel']), '/');
        $cookie = XuiSingle::xuisingle_cookie_path();
        $verified = false;
        try {
            $sessionModes = $verify ? [false] : [true, false];
            foreach ($sessionModes as $useCached) {
                if ($useCached) {
                    $login = XuiSingle::login($code, true);
                    if (is_array($login) && array_key_exists('success', $login)) {
                        if ($login['success'] === false && isset($login['msg'])) {
                            return self::fail(self::AUTH, 'ورود به پنل رد شد: ' . self::sanitize((string) $login['msg'], $panel, 100));
                        }
                        if ($login['success'] === true) {
                            $verified = true;
                        }
                    }
                } else {
                    $body = XuiSingle::panel_login_cookie($code);
                    if (is_array($body)) {
                        return self::transportFailure((string) ($body['errror'] ?? ''), null, $panel);
                    }
                    $json = self::decode($body);
                    if ($json === null) {
                        return self::fail(self::UNEXPECTED, 'پاسخ صفحهٔ ورود JSON نبود؛ آدرس یا مسیر پایهٔ پنل را بررسی کنید.');
                    }
                    if (($json['success'] ?? null) === false) {
                        return self::fail(self::AUTH, 'ورود به پنل رد شد: ' . self::sanitize((string) ($json['msg'] ?? ''), $panel, 100));
                    }
                    $verified = true;
                }
                $response = XuiSingle::panel_get_inbounds_list($base);
                $failure = self::failFromResponse($response, $panel);
                if ($failure === null) {
                    $data = self::decode($response['body'] ?? null);
                    if ($data !== null && !empty($data['success'])) {
                        return self::ok((int) $response['status'], 'GET /panel/api/inbounds/list موفق بود.', $verified);
                    }
                    $failure = self::fail(self::UNEXPECTED, 'پاسخ پنل JSON موفق نبود؛ نشست ورود معتبر نیست یا آدرس پنل نادرست است.', (int) $response['status']);
                }
                if ($useCached && !in_array($failure['category'], [self::TIMEOUT, self::DNS, self::CONNECTION, self::TLS, self::UPSTREAM], true)) {
                    continue;
                }
                return $failure;
            }
        } finally {
            @unlink($cookie);
        }
        return self::fail(self::UNEXPECTED, 'نشست ورود معتبر برای 3x-ui ساخته نشد.');
    }
}
