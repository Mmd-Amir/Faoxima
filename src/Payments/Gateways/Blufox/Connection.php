<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;

final class Connection
{
    public const STATUS_LABELS = [
        'connected' => 'متصل',
        'disconnected' => 'قطع / وارد نشده',
        'otp_required' => 'نیاز به کد تأیید (OTP)',
        'reauth_required' => 'نیاز به ورود مجدد',
        'reconnect_required' => 'نیاز به اتصال دوباره حساب',
        'proxy_failure' => 'خطای پراکسی SOCKS5',
        'gateway_failure' => 'خطای دسترسی به درگاه بلو',
        'stale_sync' => 'همگام‌سازی قدیمی',
        'setup_required' => 'پیش‌نیاز سرور فراهم نیست',
        'route_invalid' => 'مسیر اتصال نامعتبر است',
        'account_missing' => 'حساب دریافت انتخاب نشده',
        'sync_incomplete' => 'همگام‌سازی ناقص؛ در حال ادامه',
        'sync_backlog' => 'عقب‌ماندگی همگام‌سازی؛ نیاز به بررسی ادمین',
        'sync_failed' => 'همگام‌سازی ناموفق',
    ];

    public const BACKLOG_LABELS = [
        'continuity_unverified' => 'پیوستگی صفحه‌های تراکنش هنگام ادامه پویش تأیید نشد؛ پویش از ابتدا تکرار می‌شود.',
        'checkpoint_expired' => 'نقطه ادامه پویش بیش از ۲۴ ساعت قدیمی شد؛ پویش از ابتدا تکرار می‌شود.',
        'bank_time_missing' => 'تراکنش‌های خوانده‌شده زمان بانکی نداشتند و نقطه ادامه قابل اتکا ساخته نشد.',
        'page_budget_exceeded' => 'تعداد تراکنش‌های عقب‌مانده از سقف پویش بیشتر است.',
    ];

    public const STAGE_LABELS = [
        'service' => 'پیش‌نیازهای سرور',
        'config' => 'تنظیمات پراکسی',
        'dns' => 'تبدیل نام دامنه (DNS)',
        'tcp' => 'اتصال TCP به درگاه بلو',
        'proxy_tcp' => 'اتصال به سرور پراکسی',
        'proxy_greeting' => 'دست‌دهی SOCKS5',
        'proxy_auth' => 'احراز هویت پراکسی',
        'proxy_connect' => 'برقراری تونل از پراکسی به بلو',
        'tls' => 'دست‌دهی TLS / HTTP/2 با درگاه بلو',
        'http' => 'پاسخ HTTP درگاه بلو',
        'account' => 'دسترسی به حساب',
    ];

    public const ERROR_LABELS = [
        'capability_missing' => 'پیش‌نیازهای PHP روی این سرور کامل نیست (cURL با HTTP/2، OpenSSL با ECDH و AES-GCM).',
        'http2_unavailable' => 'cURL این سرور اتصال HTTP/2 روی TLS را پشتیبانی نمی‌کند.',
        'crypto_unavailable' => 'عملیات رمزنگاری (ECDH / AES-GCM) روی این سرور انجام نشد.',
        'session_store_unavailable' => 'ذخیره امن نشست بلو روی سرور ممکن نشد.',
        'session_unreadable' => 'نشست ذخیره‌شده قابل رمزگشایی نیست (کلید سرور تغییر کرده است)؛ دوباره وارد شوید.',
        'busy' => 'عملیات دیگری روی نشست بلو در حال انجام است؛ چند لحظه بعد دوباره تلاش کنید.',
        'dns_failure' => 'نام دامنه درگاه بلو روی این سرور قابل تبدیل نبود.',
        'gateway_unreachable' => 'اتصال به درگاه بلو برقرار نشد.',
        'gateway_timeout' => 'درگاه بلو در زمان مجاز پاسخ نداد.',
        'tls_failure' => 'دست‌دهی امن TLS با درگاه بلو ناموفق بود یا گواهی معتبر نبود.',
        'gateway_error' => 'درگاه بلو پاسخ خطا داد.',
        'bank_protocol_error' => 'پاسخ بانک با قالب مورد انتظار مطابقت نداشت.',
        'proxy_not_configured' => 'پراکسی SOCKS5 تنظیم نشده است.',
        'proxy_profile_missing' => 'پروکسی انتخاب‌شده در «تنظیمات پروکسی» پنل وب پیدا نشد.',
        'proxy_invalid' => 'تنظیمات پراکسی معتبر نیست.',
        'proxy_unreachable' => 'سرور پراکسی در دسترس نیست.',
        'proxy_auth_failed' => 'نام کاربری یا رمز پراکسی پذیرفته نشد.',
        'proxy_dns_failure' => 'پراکسی نتوانست نام دامنه درگاه بلو را پیدا کند یا به آن برسد.',
        'proxy_rejected' => 'پراکسی اتصال به درگاه بلو را رد کرد.',
        'proxy_failure' => 'خطای پروتکل SOCKS5.',
        'network_error' => 'خطای شبکه هنگام اتصال به بلو.',
        'no_session' => 'هنوز وارد حساب بلو نشده‌اید.',
        'login_required' => 'ورود به حساب بلو لازم است.',
        'otp_required' => 'کد تأیید ارسال‌شده توسط بانک را وارد کنید.',
        'reauth_required' => 'نشست بلو منقضی شده یا دستگاه دیگر معتبر نیست؛ دوباره وارد شوید.',
        'account_missing' => 'حساب انتخاب‌شده در فهرست حساب‌های بلو پیدا نشد.',
        'invalid_credentials' => 'نام کاربری یا رمز عبور بلو پذیرفته نشد.',
        'invalid_otp' => 'کد تأیید نادرست یا منقضی است.',
        'otp_not_pending' => 'درخواست کد تأیید فعالی وجود ندارد؛ دوباره وارد شوید.',
        'validation' => 'اطلاعات ارسالی معتبر نیست.',
        'storage_error' => 'ذخیره تراکنش‌های خوانده‌شده در پایگاه داده ناموفق بود.',
        'rate_limited' => 'بلو تعداد درخواست‌ها را محدود کرده است؛ تلاش بعدی به‌صورت خودکار انجام می‌شود.',
        'sync_incomplete' => 'پویش تراکنش‌ها به سقف صفحه یا زمان رسید و ناقص ماند؛ اجرای بعدی از نقطه ثبت‌شده ادامه می‌دهد.',
        'sync_backlog' => 'ادامه امن پویش ممکن نشد؛ واریزهای عقب‌مانده نیاز به بررسی ادمین دارند.',
        'card_unverified' => 'کارت توسط بلو برای این حساب تأیید نشد.',
        'secret_store_unavailable' => 'رمزنگاری رمز پراکسی روی این سرور ممکن نشد؛ مسیر ذخیره نشد.',
        'db_error' => 'ذخیره تنظیمات در پایگاه داده ناموفق بود.',
        'internal_error' => 'خطای داخلی هنگام ارتباط با بلو.',
    ];

    public static function errorLabel(?string $code): string
    {
        return self::ERROR_LABELS[(string) $code] ?? self::ERROR_LABELS['internal_error'];
    }

    public static function stageResult(?array $probe, ?string $notRunCode = null, array $fieldErrors = []): array
    {
        if ($notRunCode !== null) {
            return [
                'status' => $notRunCode === 'proxy_not_configured' ? 'not_configured' : 'fail',
                'ok' => false,
                'stage' => $notRunCode === 'capability_missing' ? 'service' : 'config',
                'stage_label' => self::STAGE_LABELS[$notRunCode === 'capability_missing' ? 'service' : 'config'],
                'error' => $notRunCode,
                'message' => self::errorLabel($notRunCode) . ($fieldErrors !== [] ? ' ' . implode(' ', array_map('strval', $fieldErrors)) : ''),
                'latency_ms' => null,
                'http_status' => null,
                'http2' => null,
            ];
        }
        if (!is_array($probe)) {
            return ['status' => 'unknown', 'ok' => false, 'stage' => null, 'stage_label' => '', 'error' => null, 'message' => 'بررسی انجام نشد.', 'latency_ms' => null, 'http_status' => null, 'http2' => null];
        }
        $ok = !empty($probe['ok']);
        $stage = preg_replace('/[^a-z_]/', '', (string) ($probe['stage'] ?? ''));
        $error = preg_replace('/[^a-z0-9_]/', '', (string) ($probe['error'] ?? ''));
        $status = isset($probe['http_status']) && is_numeric($probe['http_status']) ? (int) $probe['http_status'] : null;
        $http2 = !empty($probe['http2']);
        $total = (int) ($probe['timings']['total'] ?? 0);
        if ($ok) {
            $message = 'درگاه بلو از این مسیر پاسخ داد (HTTP ' . (int) $status . ($http2 ? '، HTTP/2' : '، بدون HTTP/2') . '). این نتیجه فقط دسترسی شبکه را نشان می‌دهد، نه ورود به حساب.';
        } else {
            $message = self::errorLabel($error);
            $detail = trim((string) ($probe['message'] ?? ''));
            if ($detail !== '') {
                $message .= ' (' . $detail . ')';
            }
        }
        return [
            'status' => $ok ? ($http2 ? 'ok' : 'warn') : 'fail',
            'ok' => $ok,
            'stage' => $stage === '' ? null : $stage,
            'stage_label' => self::STAGE_LABELS[$stage] ?? '',
            'error' => $ok || $error === '' ? null : $error,
            'message' => $message,
            'latency_ms' => $total > 0 ? $total : null,
            'http_status' => $status,
            'http2' => $http2,
        ];
    }

    public static function accountCheck(PDO $pdo, BluClient $client): array
    {
        $status = $client->status();
        if ($status['unreadable']) {
            return ['status' => 'reconnect_required', 'ok' => false, 'error' => 'session_unreadable', 'message' => self::errorLabel('session_unreadable'), 'accounts' => 0];
        }
        if (!$status['logged_in']) {
            $code = $status['otp_pending'] ? 'otp_required' : 'login_required';
            return ['status' => $code, 'ok' => false, 'error' => $code, 'message' => self::errorLabel($code), 'accounts' => 0];
        }
        $res = $client->deposits();
        if (empty($res['ok'])) {
            return self::accountFailure($pdo, (string) $res['error'], (string) ($res['message'] ?? ''));
        }
        $list = $res['accounts'];
        Settings::setAuthState($pdo, 'connected');
        $account = Settings::account($pdo);
        $selected = null;
        foreach ($list as $item) {
            if ($item['deposit_number'] === $account['deposit_number']) {
                $selected = $item;
                break;
            }
        }
        if ($account['deposit_number'] !== '' && $selected === null) {
            return ['status' => 'account_missing', 'ok' => false, 'error' => 'account_missing', 'message' => self::errorLabel('account_missing'), 'accounts' => count($list)];
        }
        if ($selected !== null) {
            Settings::setJson($pdo, 'blufox_balance', [
                'available_rial' => $selected['available_rial'],
                'current_rial' => $selected['current_rial'],
                'at' => time(),
            ]);
        }
        return [
            'status' => 'ok',
            'ok' => true,
            'error' => null,
            'message' => $selected !== null ? 'ورود معتبر است و موجودی حساب انتخاب‌شده با یک درخواست فقط‌خواندنی دریافت شد.' : 'ورود معتبر است؛ هنوز حساب دریافت انتخاب نشده است.',
            'accounts' => count($list),
        ];
    }

    private static function accountFailure(PDO $pdo, string $code, string $detail): array
    {
        $status = 'fail';
        if ($code === 'no_session' || $code === 'login_required') {
            Settings::setAuthState($pdo, 'disconnected');
            $status = 'login_required';
        } elseif ($code === 'otp_required') {
            Settings::setAuthState($pdo, 'otp_required');
            $status = 'otp_required';
        } elseif ($code === 'reauth_required') {
            Settings::setAuthState($pdo, 'reauth_required');
            $status = 'reauth_required';
        } elseif (self::isNetworkError($code)) {
            $status = 'network_failure';
        }
        return ['status' => $status, 'ok' => false, 'error' => $code, 'message' => self::errorLabel($code) . ($detail !== '' ? ' (' . $detail . ')' : ''), 'accounts' => 0];
    }

    public static function isNetworkError(string $code): bool
    {
        return in_array($code, ['dns_failure', 'gateway_unreachable', 'gateway_timeout', 'gateway_error', 'rate_limited', 'tls_failure', 'http2_unavailable', 'network_error','proxy_unreachable', 'proxy_auth_failed', 'proxy_dns_failure', 'proxy_rejected', 'proxy_failure', 'proxy_not_configured', 'proxy_profile_missing', 'proxy_invalid'], true);
    }

    public static function isProxyError(string $code): bool
    {
        return strpos($code, 'proxy_') === 0;
    }

    public static function test(PDO $pdo, array $form): array
    {
        $requirements = Requirements::check();
        $resolved = Settings::endpointFromInput($pdo, $form);
        $mode = $resolved['mode'];
        $endpoint = $resolved['endpoint'];
        $result = [
            'tested_at' => time(),
            'active_route' => $mode,
            'active_route_label' => $mode === 'socks5' ? 'SOCKS5' . ($resolved['label'] !== '' ? ' — ' . $resolved['label'] : '') : 'مستقیم',
            'saved_route' => Settings::route($pdo)['mode'],
            'requirements' => ['ok' => $requirements['ok'], 'missing' => $requirements['missing']],
            'direct' => self::stageResult(null),
            'socks5' => self::stageResult(null),
            'account' => ['status' => 'unknown', 'ok' => false, 'error' => null, 'message' => 'بررسی انجام نشد.', 'accounts' => 0],
        ];
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
        $result['direct'] = Requirements::transportOk(false)
            ? self::stageResult((new BluTransport(null))->probe())
            : self::stageResult(null, 'capability_missing');
        if ($endpoint === null) {
            $result['socks5'] = self::stageResult(null, (string) ($resolved['error'] ?? 'proxy_not_configured'), $resolved['errors']);
        } elseif (!Requirements::transportOk(true)) {
            $result['socks5'] = self::stageResult(null, 'capability_missing');
        } else {
            $result['socks5'] = self::stageResult((new BluTransport($endpoint))->probe());
        }
        if (!$requirements['ok']) {
            $result['account'] = ['status' => 'fail', 'ok' => false, 'error' => 'capability_missing', 'message' => self::errorLabel('capability_missing'), 'accounts' => 0];
        } elseif ($mode === 'socks5' && $endpoint === null) {
            $code = (string) ($resolved['error'] ?? 'proxy_not_configured');
            $result['account'] = ['status' => 'fail', 'ok' => false, 'error' => $code, 'message' => self::errorLabel($code), 'accounts' => 0];
        } else {
            $result['account'] = self::accountCheck($pdo, new BluClient($pdo, new BluTransport($mode === 'socks5' ? $endpoint : null)));
        }
        Settings::setJson($pdo, 'blufox_last_test', $result);
        return $result;
    }

    public static function overview(PDO $pdo): array
    {
        $state = Settings::state($pdo);
        $account = Settings::account($pdo);
        $route = Settings::route($pdo);
        $resolved = Settings::routeEndpoint($pdo);
        $requirements = Requirements::check();
        $session = (new BluClient($pdo, new BluTransport(null)))->status();
        $legacyOnly = !$session['logged_in'] && BluSession::load($pdo) === null && in_array($state['auth'], ['connected', 'otp_required', 'reauth_required'], true);
        if ($session['otp_pending']) {
            $auth = 'otp_required';
        } elseif ($session['blocked']) {
            $auth = 'reauth_required';
        } elseif ($session['logged_in']) {
            $auth = 'connected';
        } else {
            $auth = $session['unreadable'] || $legacyOnly ? 'reconnect_required' : 'disconnected';
        }
        $backlog = Settings::getJson($pdo, 'blufox_sync_backlog');
        $err = $state['last_sync_error'];
        $errFresh = $err !== '' && $state['last_sync_error_at'] > 0 && $state['last_sync_error_at'] >= $state['last_sync_ok_at'];
        if (!$requirements['ok']) {
            $code = 'setup_required';
        } elseif ($resolved['error'] !== null) {
            $code = 'route_invalid';
        } elseif ($auth !== 'connected') {
            $code = $auth;
        } elseif ($errFresh && self::isProxyError($err)) {
            $code = 'proxy_failure';
        } elseif ($errFresh && self::isNetworkError($err)) {
            $code = 'gateway_failure';
        } elseif ($errFresh && in_array($err, ['reauth_required', 'no_session'], true)) {
            $code = 'reauth_required';
        } elseif ($backlog !== []) {
            $code = 'sync_backlog';
        } elseif ($errFresh && $err === 'sync_incomplete') {
            $code = 'sync_incomplete';
        } elseif ($errFresh && in_array($err, ['bank_protocol_error', 'storage_error', 'internal_error'], true)) {
            $code = 'sync_failed';
        } elseif (!Settings::accountReady($account)) {
            $code = 'account_missing';
        } elseif ($state['last_sync_ok_at'] <= 0 || time() - $state['last_sync_ok_at'] > Settings::SYNC_STALE_SECONDS) {
            $code = 'stale_sync';
        } else {
            $code = 'connected';
        }
        $balance = Settings::getJson($pdo, 'blufox_balance');
        return [
            'code' => $code,
            'label' => self::STATUS_LABELS[$code] ?? $code,
            'healthy' => $code === 'connected',
            'auth' => $auth,
            'auth_label' => self::STATUS_LABELS[$auth] ?? $auth,
            'session' => ['token_fresh' => $session['token_fresh'], 'expires_in' => $session['expires_in']],
            'route' => [
                'mode' => $route['mode'],
                'label' => $resolved['label'],
                'error' => $resolved['error'],
                'error_label' => $resolved['error'] !== null ? self::errorLabel($resolved['error']) : '',
            ],
            'requirements' => $requirements,
            'last_sync_ok_at' => $state['last_sync_ok_at'],
            'last_sync_attempt_at' => $state['last_sync_attempt_at'],
            'last_sync_error' => $err,
            'last_sync_error_label' => $err !== '' ? self::errorLabel($err) : '',
            'covered_until' => $state['covered_until'],
            'new_invoices_paused' => !PaymentOrders::syncHealthy($pdo),
            'backlog' => $backlog === [] ? null : [
                'reason' => (string) ($backlog['reason'] ?? ''),
                'reason_label' => self::BACKLOG_LABELS[(string) ($backlog['reason'] ?? '')] ?? '',
                'at' => (int) ($backlog['at'] ?? 0),
                'from' => intdiv(max(0, (int) ($backlog['from_ms'] ?? 0)), 1000),
                'until' => (int) ($backlog['until'] ?? 0),
            ],
            'balance' => [
                'available_rial' => isset($balance['available_rial']) && is_numeric($balance['available_rial']) ? (int) $balance['available_rial'] : null,
                'current_rial' => isset($balance['current_rial']) && is_numeric($balance['current_rial']) ? (int) $balance['current_rial'] : null,
                'at' => (int) ($balance['at'] ?? 0),
            ],
            'last_test' => Settings::getJson($pdo, 'blufox_last_test'),
        ];
    }
}
