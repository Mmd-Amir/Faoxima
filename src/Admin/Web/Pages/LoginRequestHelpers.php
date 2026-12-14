<?php

namespace Faoxima\Admin\Web\Pages;

use PDO;

final class LoginRequestHelpers
{
    public static function fx_login_ip_allowed($result, $user_ip): bool
{
    $adminIpOk = true;
    if ($result) {
        $rawAdminIp = $result['iplogin'] ?? null;
        if ($rawAdminIp !== null && $rawAdminIp !== '') {
            $adminIpDecoded = \Faoxima\Admin\Web\Support\Csrf::fx_admin_decode_ip_entries((string)$rawAdminIp);
            if ($adminIpDecoded !== null) {
                if (in_array('*', $adminIpDecoded, true) || in_array('all', $adminIpDecoded, true) || in_array('unlimited', $adminIpDecoded, true)) {
                    $adminIpOk = true;
                } else {
                    $adminIpOk = in_array($user_ip, $adminIpDecoded, true);
                }
            } elseif ($rawAdminIp === '*' || $rawAdminIp === 'all' || $rawAdminIp === 'unlimited') {
                $adminIpOk = true;
            } elseif (filter_var($rawAdminIp, FILTER_VALIDATE_IP)) {
                $adminIpOk = ($rawAdminIp === $user_ip);
            }
        }
    }
    return $adminIpOk;
}

    public static function fx_login_verify_password(PDO $pdo, $result, string $password): bool
{
    $passwordOk = false;
    if ($result) {
        $storedHash = (string)($result["password_hash"] ?? '');
        if ($storedHash !== '' && password_verify($password, $storedHash)) {
            $passwordOk = true;
            if (password_needs_rehash($storedHash, PASSWORD_DEFAULT)) {
                $rehash = $pdo->prepare("UPDATE admin SET password_hash = :h WHERE id_admin = :id");
                $rehash->execute([':h' => password_hash($password, PASSWORD_DEFAULT), ':id' => $result['id_admin']]);
            }
        } elseif ($storedHash === '' && (string)$password === (string)($result["password"] ?? '') && $password !== '') {
            $passwordOk = true;
            $migrate = $pdo->prepare("UPDATE admin SET password_hash = :h WHERE id_admin = :id");
            $migrate->execute([':h' => password_hash($password, PASSWORD_DEFAULT), ':id' => $result['id_admin']]);
        }
    }
    return $passwordOk;
}

    public static function fx_login_establish_session(array $admin): void
    {
        session_regenerate_id(true);
        $_SESSION["user"] = $admin["username"];
    }

    public static function fx_login_release_client(): void
    {
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } else {
            if (!headers_sent()) {
                @header('Connection: close');
                @header('Content-Length: 0');
            }
            while (ob_get_level() > 0) { @ob_end_flush(); }
            @flush();
        }
    }

    public static function fx_login_report(string $username, $adminId, string $userIp, string $method = ''): void
    {
        try {
            $setting = \Faoxima\Core\Database\Db::select("setting", "*", null, null);
            $otherreport = \Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "otherreport", "select")['idreport'] ?? null;
            if (!empty($setting['Channel_Report']) && !empty($otherreport)) {
                $loginText = "🔐 ورود موفق به پنل تحت وب\n\n"
                    . "👤 نام کاربری:\n" . $username . "\n\n"
                    . "🪪 شناسه ادمین:\n" . $adminId . "\n\n"
                    . ($method !== '' ? "🔗 روش ورود:\n" . $method . "\n\n" : '')
                    . "🌐 IP ورود:\n" . $userIp . "\n\n"
                    . "🕐 زمان ورود:\n" . (function_exists('jdate') ? jdate('Y/m/d H:i:s', time(), '', 'Asia/Tehran', 'en') : date('Y/m/d H:i:s'));
                telegram('sendmessage', [
                    'chat_id'           => $setting['Channel_Report'],
                    'message_thread_id' => $otherreport,
                    'text'              => $loginText,
                    'parse_mode'        => "HTML"
                ]);
            }
        } catch (\Throwable $e) {
            @error_log('Login notify failed: ' . $e->getMessage());
        }
    }
}
