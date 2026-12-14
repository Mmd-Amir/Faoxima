<?php

namespace Faoxima\Admin\Web\Pages;


/**
 * Handler stage. Inherited by value: $pdo.
 * Inherited or exported by reference: $ip_denied, $otherreport, $password, $result, $setting, $texterrr, $user_ip, $username.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class LoginRequest
{
    public static function handle(
        &$ip_denied,
        &$otherreport,
        &$password,
        $pdo,
        &$result,
        &$setting,
        &$texterrr,
        &$user_ip,
        &$username
    ) {
        $user_ip = $_SERVER['REMOTE_ADDR'] ?? '';
        \Faoxima\Admin\Web\Support\AdBoot::fx_ad_gate();
        if (empty($_SESSION['fx_ad_nonce'])) {
            $_SESSION['fx_ad_nonce'] = bin2hex(random_bytes(16));
        }

        $texterrr = "";
        $ip_denied = false;

        if (isset($_POST['login'])) {
            $username = isset($_POST['username']) ? trim((string)$_POST['username']) : '';
            $password = isset($_POST['password']) ? (string)$_POST['password'] : '';

            if ($username !== '' && $password !== '') {
                $result = \Faoxima\Admin\Web\Support\Csrf::fx_admin_find_by_username($pdo, $username);

                $passwordOk = \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_verify_password($pdo, $result, $password);

                $adminIpOk = \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_ip_allowed($result, $user_ip);

                if (!$result) {
                    $texterrr = 'نام کاربری یا رمزعبور وارد شده اشتباه است!';
                } elseif (!$passwordOk) {
                    $texterrr = 'رمز صحیح نمی باشد';
                } elseif (!$adminIpOk) {
                    http_response_code(403);
                    $ip_denied = true;
                } else {


                    \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_establish_session($result);


                    session_write_close();


                    header('Location: index.php', true, 302);


                    \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_release_client();


                    \Faoxima\Admin\Web\Pages\LoginRequestHelpers::fx_login_report((string) $username, $result['id_admin'], (string) $user_ip);
                    exit;
                }
            } else {
                $texterrr = 'نام کاربری یا رمز عبور خالی است.';
            }
        }

        return true;
    }
}
