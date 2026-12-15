<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Security\QuickAccess;
use Faoxima\Admin\Web\Support\Csrf;

final class QuickAccessRequest
{
    private const MESSAGES = [
        'link_invalid'   => 'این لینک ورود نامعتبر، منقضی یا قبلاً استفاده شده است.',
        'launch_invalid' => 'اعتبار نشست تلگرام تأیید نشد یا منقضی شده است. صفحه را ببندید و دوباره از ربات باز کنید.',
        'launch_used'    => 'این نشست تلگرام قبلاً برای ورود استفاده شده است. صفحه را ببندید و دوباره از ربات باز کنید.',
        'denied'         => 'این حساب اجازه ورود سریع به پنل مدیریت را ندارد.',
        'ip'             => 'IP فعلی شما در لیست IPهای مجاز این حساب قرار ندارد.',
        'https'          => 'ورود سریع فقط از طریق اتصال امن HTTPS امکان‌پذیر است.',
        'request'        => 'درخواست ورود نامعتبر است.',
    ];

    public static function requireHttps(): void
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        $scheme = strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? ''));
        if (in_array($https, ['on', '1'], true) || $scheme === 'https') {
            return;
        }

        http_response_code(403);
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=utf-8');
        echo self::message('https');
        exit;
    }

    public static function handle(
        $pdo,
        &$qaCsrf,
        &$qaError,
        &$qaMode
    ) {
        $qaMode = (($_GET['via'] ?? '') === 'telegram') ? 'telegram' : 'browser';
        $framePolicy = $qaMode === 'browser' ? "; frame-ancestors 'none'" : '';
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'" . $framePolicy);

        $qaError = '';
        $qaCsrf = '';
        $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
        $action = $isPost && is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

        if ($isPost) {
            Csrf::fx_csrf_guard();
            if (!($pdo instanceof \PDO)) {
                if ($action === 'telegram') {
                    self::fail(503, 'request');
                }
                $qaError = 'request';
            } elseif ($action === 'telegram') {
                self::signInWithTelegram($pdo);
            } elseif ($action === 'link') {
                $qaError = self::signInWithLink($pdo);
            } else {
                $qaError = 'request';
            }
        }

        $qaCsrf = Csrf::fx_csrf_token();
        return true;
    }

    public static function message(string $code): string
    {
        return self::MESSAGES[$code] ?? self::MESSAGES['request'];
    }

    private static function signInWithLink(\PDO $pdo): string
    {
        $adminId = QuickAccess::consumeLink($pdo, $_POST['token'] ?? null);
        if ($adminId === null) {
            return 'link_invalid';
        }
        $error = '';
        $admin = self::authorize($pdo, $adminId, $error);
        if ($admin === null) {
            return $error;
        }

        \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_establish_session($admin);
        session_write_close();
        header('Location: ' . self::browserDestination($_POST['page'] ?? null), true, 303);
        \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_release_client();
        \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_report((string) $admin['username'], $admin['id_admin'], self::clientIp(), 'دسترسی سریع (مرورگر)');
        exit;
    }

    public static function browserDestination(mixed $page): string
    {
        $destinations = ['custom_api' => 'custom_panel_api.php', 'custom_gateway' => 'custom_payment_gateway.php', 'payment_connector' => 'payment_connector.php'];
        return is_string($page) && isset($destinations[$page]) ? $destinations[$page] : 'index.php';
    }

    private static function signInWithTelegram(\PDO $pdo): void
    {
        $launch = QuickAccess::verifyLaunch($_POST['init_data'] ?? null, (string) ($GLOBALS['APIKEY'] ?? ''));
        if ($launch === null) {
            self::fail(401, 'launch_invalid');
        }
        $error = '';
        $admin = self::authorize($pdo, $launch['id'], $error);
        if ($admin === null) {
            self::fail(403, $error);
        }
        if (!QuickAccess::claimLaunch($pdo, $launch['signature'], (string) $admin['id_admin'], $launch['auth_date'])) {
            self::fail(409, 'launch_used');
        }

        \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_establish_session($admin);
        session_write_close();
        self::emit(200, ['ok' => true, 'redirect' => 'index.php']);
        \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_release_client();
        \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_report((string) $admin['username'], $admin['id_admin'], self::clientIp(), 'دسترسی سریع (مینی‌اپ تلگرام)');
        exit;
    }

    private static function authorize(\PDO $pdo, string $adminId, string &$error): ?array
    {
        $admin = QuickAccess::eligibleAdmin($pdo, $adminId, $GLOBALS['adminnumber'] ?? null);
        if ($admin === null) {
            $error = 'denied';
            return null;
        }
        if (!\Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_ip_allowed($admin, self::clientIp())
            || !Csrf::fx_admin_ip_allowed($admin['iplogin'] ?? null)) {
            $error = 'ip';
            return null;
        }
        return $admin;
    }

    private static function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    private static function fail(int $status, string $code): void
    {
        self::emit($status, ['ok' => false, 'error' => $code, 'message' => self::message($code)]);
        exit;
    }

    private static function emit(int $status, array $payload): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        @flush();
    }
}
