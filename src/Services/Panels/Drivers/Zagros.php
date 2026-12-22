<?php

namespace Faoxima\Services\Panels\Drivers;

use PDO;
use Faoxima\Core\Http\CurlRequest;
use Throwable;

/**
 * Zagros panel driver — fully independent implementation.
 *
 * Own token layer (120s cache window, Zagros issues short-lived JWTs), own
 * HTTP transport and own endpoint surface. Shares only generic infrastructure
 * (Db, CurlRequest, PanelSetup token/lock helpers) — deliberately does NOT
 * extend or reference Drivers\Marzban.
 *
 * API docs: https://zagrosgm.github.io/zagros-docs/docs/api (Marzban-compatible
 * current-API generation, version_panel = '0').
 */
final class Zagros
{
    /** In-process session cache freshness (seconds). */
    private const TOKEN_MEMORY_TTL = 60;
    /** Session reuse window (seconds) — Zagros access tokens are short-lived (JWT_ACCESS_TOKEN_EXPIRE_MINUTES). */
    private const TOKEN_MAX_AGE = 120;

    public static function token_panel($code_panel, $verify = true)
    {
        if ($verify) {
            $cachedSession = self::zagrosCachedSession($code_panel);
            if ($cachedSession !== null) {
                return $cachedSession;
            }
        }
        $panel = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "code_panel", $code_panel, "select");
        if (!is_array($panel) || empty($panel)) {
            return ["error" => "Panel configuration not found for the provided code."];
        }
        $requestedAt = time();
        if ($panel['datelogin'] != null && $verify) {
            $date = self::zagrosReusableSession($panel['datelogin'], self::TOKEN_MAX_AGE);
            if ($date !== null) {
                self::zagrosRememberSession($code_panel, $date);
                return $date;
            }
        }
        return self::zagrosAcquireToken($panel, $code_panel, $verify ? null : $requestedAt, null);
    }

    public static function zagrosReusableSession($datelogin, $maxAge, $notBefore = null, $rejectedToken = null)
    {
        $date = is_array($datelogin) ? $datelogin : (is_string($datelogin) ? json_decode($datelogin, true) : null);
        if (!is_array($date) || !isset($date['time']) || empty($date['access_token']) || !is_string($date['access_token'])) {
            return null;
        }
        if ($rejectedToken !== null && $date['access_token'] === $rejectedToken) {
            return null;
        }
        $issuedAt = strtotime($date['time']);
        if ($issuedAt === false || time() - $issuedAt > $maxAge) {
            return null;
        }
        if ($notBefore !== null && $issuedAt < $notBefore) {
            return null;
        }
        $exp = method_exists(\Faoxima\Services\Panels\PanelSetup::class, 'rx_panel_token_jwt_exp') ? \Faoxima\Services\Panels\PanelSetup::rx_panel_token_jwt_exp($date['access_token']) : null;
        if ($exp !== null && $exp - 60 <= time()) {
            return null;
        }
        return $date;
    }

    public static function zagrosCachedSession($code_panel)
    {
        $cached = $GLOBALS['__faoxima_panel_token_cache']['zagros'][$code_panel] ?? null;
        if (is_array($cached) && isset($cached['__cached_at']) && (time() - $cached['__cached_at']) < self::TOKEN_MEMORY_TTL) {
            $session = self::zagrosReusableSession($cached['payload'] ?? null, self::TOKEN_MAX_AGE);
            if ($session !== null) {
                return $session;
            }
        }
        unset($GLOBALS['__faoxima_panel_token_cache']['zagros'][$code_panel]);
        return null;
    }

    public static function zagrosRememberSession($code_panel, array $session)
    {
        $GLOBALS['__faoxima_panel_token_cache']['zagros'][$code_panel] = [
            '__cached_at' => time(),
            'payload'     => $session,
        ];
    }

    private static function zagrosPdo()
    {
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : ($GLOBALS['pdo'] ?? null);
        return $pdo instanceof PDO ? $pdo : null;
    }

    public static function zagrosFreshDatelogin($code_panel)
    {
        $pdo = self::zagrosPdo();
        if ($pdo === null) {
            return null;
        }
        try {
            $stmt = $pdo->prepare("SELECT datelogin FROM marzban_panel WHERE code_panel = ? LIMIT 1");
            $stmt->execute([$code_panel]);
            $value = $stmt->fetchColumn();
            return is_string($value) ? $value : null;
        } catch (Throwable $e) {
            error_log('zagrosFreshDatelogin: ' . $e->getMessage());
            return null;
        }
    }

    public static function zagrosForgetSession($code_panel, $rejectedToken)
    {
        $cached = $GLOBALS['__faoxima_panel_token_cache']['zagros'][$code_panel]['payload']['access_token'] ?? null;
        if ($cached === $rejectedToken) {
            unset($GLOBALS['__faoxima_panel_token_cache']['zagros'][$code_panel]);
        }
        $raw = self::zagrosFreshDatelogin($code_panel);
        $stored = $raw !== null ? json_decode($raw, true) : null;
        if (!is_array($stored) || ($stored['access_token'] ?? null) !== $rejectedToken) {
            return;
        }
        try {
            $stmt = self::zagrosPdo()->prepare("UPDATE marzban_panel SET datelogin = NULL WHERE code_panel = ? AND datelogin = ?");
            $stmt->execute([$code_panel, $raw]);
            $cleared = $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            error_log('zagrosForgetSession: ' . $e->getMessage());
            return;
        }
        if ($cleared) {
            if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
                \Faoxima\Core\Database\SelectCache::clearSelectCache('marzban_panel');
            }
            if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'faoxima_bust_bot_selectcache')) {
                \Faoxima\Core\Database\SelectCache::faoxima_bust_bot_selectcache('marzban_panel');
            }
        }
    }

    public static function zagrosAcquireToken($panel, $code_panel, $notBefore = null, $rejectedToken = null)
    {
        $canLock = method_exists(\Faoxima\Services\Panels\PanelSetup::class, 'rx_panel_token_lock_acquire');
        $lock = $canLock ? \Faoxima\Services\Panels\PanelSetup::rx_panel_token_lock_acquire('zagros', $panel['url_panel'] . '|' . $panel['username_panel']) : null;
        try {
            $fresh = self::zagrosReusableSession(self::zagrosFreshDatelogin($code_panel), self::TOKEN_MAX_AGE, $notBefore, $rejectedToken);
            if ($fresh !== null) {
                self::zagrosRememberSession($code_panel, $fresh);
                return $fresh;
            }
            if ($canLock && $lock === null) {
                return ["error" => "دریافت دسترسی پنل موقتاً انجام نشد؛ لطفاً کمی بعد دوباره تلاش کنید.", "error_code" => "auth_busy"];
            }
            return self::zagrosLoginLocked($panel, $code_panel);
        } finally {
            if ($lock !== null && method_exists(\Faoxima\Services\Panels\PanelSetup::class, 'rx_panel_token_lock_release')) {
                \Faoxima\Services\Panels\PanelSetup::rx_panel_token_lock_release($lock);
            }
        }
    }

    public static function zagrosRefreshRejectedToken($code_panel, $rejectedToken)
    {
        self::zagrosForgetSession($code_panel, $rejectedToken);
        $panel = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "code_panel", $code_panel, "select");
        if (!is_array($panel) || empty($panel)) {
            return ["error" => "Panel configuration not found for the provided code."];
        }
        return self::zagrosAcquireToken($panel, $code_panel, null, $rejectedToken);
    }

    public static function zagrosTokenError($Check_token)
    {
        if (is_array($Check_token) && isset($Check_token['access_token']) && is_string($Check_token['access_token']) && $Check_token['access_token'] !== '') {
            return null;
        }
        if (is_array($Check_token) && !empty($Check_token['error'])) {
            return $Check_token;
        }
        if (is_array($Check_token) && ($Check_token['detail'] ?? null) === 'Incorrect username or password') {
            return ["error" => "ورود به پنل ناموفق بود؛ نام کاربری یا رمز عبور پنل اشتباه است.", "error_code" => "auth_rejected"];
        }
        return ["error" => "ورود به پنل ناموفق بود؛ پنل توکن دسترسی معتبری برنگرداند.", "error_code" => "auth_failed"];
    }

    public static function zagrosSendAuthorized($code_panel, $accessToken, callable $send)
    {
        $response = $send($accessToken);
        if (!is_array($response) || (int) ($response['status'] ?? 0) !== 401 || !empty($response['error'])) {
            return $response;
        }
        if (!is_string($accessToken) || $accessToken === '') {
            return $response;
        }
        $fresh = self::zagrosRefreshRejectedToken($code_panel, $accessToken);
        $freshToken = $fresh['access_token'] ?? null;
        if (!is_string($freshToken) || $freshToken === '' || $freshToken === $accessToken) {
            return $response;
        }
        return $send($freshToken);
    }

    public static function zagrosLoginLocked($panel, $code_panel)
    {
        $url_get_token = $panel['url_panel'] . '/api/admin/token';
        $data_token = array(
            'username' => $panel['username_panel'],
            'password' => $panel['password_panel']
        );
        $headers = array(
            'Content-Type: application/x-www-form-urlencoded',
            'accept: application/json'
        );
        $req = new CurlRequest($url_get_token);
        $req->setHeaders($headers);
        $response = $req->post($data_token);
        if (!empty($response['error'])) {
            return array("error" => $response['error']);
        }
        $body = json_decode($response['body'], true);
        if (isset($body['access_token']) && is_string($body['access_token']) && $body['access_token'] !== '') {
            $time = date('Y/m/d H:i:s');
            $data = json_encode(array(
                'time' => $time,
                'access_token' => $body['access_token']
            ));
            if (isset($panel['name_panel'])) {
                \Faoxima\Core\Database\Db::update("marzban_panel", "datelogin", $data, 'name_panel', $panel['name_panel']);
            }
            $GLOBALS['__faoxima_panel_token_cache']['zagros'][$code_panel] = [
                '__cached_at' => time(),
                'payload'     => ['time' => $time, 'access_token' => $body['access_token']],
            ];
        }
        return $body;
    }

    public static function zagrosPanelByName($location)
    {
        $panel = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "name_panel", $location, "select");
        if (!is_array($panel) || empty($panel)) {
            return null;
        }
        return $panel;
    }

    public static function getuser($username_account, $location)
    {
        $panel = self::zagrosPanelByName($location);
        if ($panel === null) {
            return ["error" => "Panel configuration not found for the requested location."];
        }
        $Check_token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($Check_token);
        if ($tokenError !== null) {
            return $tokenError;
        }
        $url = $panel['url_panel'] . '/api/user/' . $username_account;
        $headers = array('accept: application/json');
        return self::zagrosSendAuthorized($panel['code_panel'], $Check_token['access_token'] ?? null, function ($token) use ($url, $headers) {
            $req = new CurlRequest($url);
            $req->setHeaders($headers);
            $req->setBearerToken($token);
            return $req->get();
        });
    }

    public static function getusers($location, $status)
    {
        $panel = self::zagrosPanelByName($location);
        if ($panel === null) {
            return ["error" => "Panel configuration not found for the requested location."];
        }
        $Check_token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($Check_token);
        if ($tokenError !== null) {
            return $tokenError;
        }
        if (!isset($Check_token['access_token'])) {
            return ["error" => "Panel did not return an access token."];
        }
        $url = $panel['url_panel'] . '/api/users?status=' . $status;
        $output = self::zagrosSendAuthorized($panel['code_panel'], $Check_token['access_token'], function ($token) use ($url) {
            $ch = curl_init();
            \Faoxima\Services\Panels\Proxy\PanelProxyRoute::apply($ch, (string) $url);
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_HTTPGET, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, array(
                'Accept: application/json',
                'Authorization: Bearer ' . $token
            ));
            $output = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);
            return ['status' => $status, 'body' => $output];
        })['body'];
        $data_user = json_decode($output, true);
        if (!is_array($data_user)) {
            return ['error' => 'Unable to decode panel response.'];
        }
        if (isset($data_user['error'])) {
            return $data_user;
        }
        if (!isset($data_user['users'])) {
            $data_user['users'] = [];
        }
        return $data_user;
    }

    public static function getinbounds($location)
    {
        $panel = self::zagrosPanelByName($location);
        if ($panel === null) {
            return ["error" => "Panel configuration not found for the requested location."];
        }
        $Check_token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($Check_token);
        if ($tokenError !== null) {
            return $tokenError;
        }
        $url = $panel['url_panel'] . '/api/inbounds';
        $output = self::zagrosSendAuthorized($panel['code_panel'], $Check_token['access_token'] ?? null, function ($token) use ($url) {
            $ch = curl_init();
            \Faoxima\Services\Panels\Proxy\PanelProxyRoute::apply($ch, (string) $url);
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_HTTPGET, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, array(
                'Accept: application/json',
                'Authorization: Bearer ' . $token
            ));
            $output = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);
            return ['status' => $status, 'body' => $output];
        })['body'];
        return json_decode($output, true);
    }

    public static function ResetUserDataUsage($username_account, $location)
    {
        $panel = self::zagrosPanelByName($location);
        if ($panel === null) {
            return ["error" => "Panel configuration not found for the requested location."];
        }
        $Check_token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($Check_token);
        if ($tokenError !== null) {
            return $tokenError;
        }
        $url = $panel['url_panel'] . '/api/user/' . $username_account . '/reset';
        $headers = array('accept: application/json');
        return self::zagrosSendAuthorized($panel['code_panel'], $Check_token['access_token'] ?? null, function ($token) use ($url, $headers) {
            $req = new CurlRequest($url);
            $req->setHeaders($headers);
            $req->setBearerToken($token);
            return $req->post(array());
        });
    }

    public static function revoke_sub($username_account, $location)
    {
        $panel = self::zagrosPanelByName($location);
        if ($panel === null) {
            return ["error" => "Panel configuration not found for the requested location."];
        }
        $Check_token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($Check_token);
        if ($tokenError !== null) {
            return $tokenError;
        }
        $url = $panel['url_panel'] . '/api/user/' . $username_account . '/revoke_sub';
        $headers = array('accept: application/json');
        return self::zagrosSendAuthorized($panel['code_panel'], $Check_token['access_token'] ?? null, function ($token) use ($url, $headers) {
            $req = new CurlRequest($url);
            $req->setHeaders($headers);
            $req->setBearerToken($token);
            return $req->post(array());
        });
    }

    private static function provisioningProxies(array $proxies): object
    {
        foreach ($proxies as $protocol => $settings) {
            $settings = (array) $settings;
            foreach (['id', 'uuid', 'password', 'secret', 'auth', 'private_key', 'public_key', 'pre_shared_key', 'peer_ips'] as $field) {
                unset($settings[$field]);
            }
            $proxies[$protocol] = (object) $settings;
        }
        return (object) $proxies;
    }

    public static function sampleAccess(string $username, string $location): array
    {
        $response = self::getuser($username, $location);
        if (!empty($response['error'])) {
            return ['error' => $response['error']];
        }
        $status = (int) ($response['status'] ?? 0);
        if ($status !== 200) {
            return ['error' => 'Zagros returned HTTP ' . $status];
        }
        $user = json_decode((string) ($response['body'] ?? ''), true);
        if (!is_array($user['proxies'] ?? null) || !empty($user['core_access_error'])) {
            return ['error' => 'Could not read the sample account access from Zagros.'];
        }

        return [
            'proxies' => json_encode(self::provisioningProxies($user['proxies']), JSON_THROW_ON_ERROR),
            'inbounds' => json_encode((object) ($user['inbounds'] ?? []), JSON_THROW_ON_ERROR),
            'core_access' => isset($user['core_access'])
                ? json_encode((object) $user['core_access'], JSON_THROW_ON_ERROR)
                : null,
        ];
    }

    public static function adduser($location, $data_limit, $username_ac, $timestamp, $note, array $product, $ip_limit, $hwid_limit, $bw_down, $bw_up)
    {
        $panel = self::zagrosPanelByName($location);
        if ($panel === null) {
            return ["error" => "Panel configuration not found for the requested location."];
        }
        $useProductAccess = !empty($product['inbounds']) && $product['inbounds'] !== 'null';
        $access = $useProductAccess ? $product : $panel;
        $proxies = self::provisioningProxies((array) json_decode((string) ($access['proxies'] ?? ''), true));
        $coreAccess = json_decode((string) ($access['zagros_core_access'] ?? ''), true);
        if ((array) $proxies === [] && (!is_array($coreAccess) || !array_filter($coreAccess))) {
            return ["error" => "Zagros access is empty. Import the inbounds from a Zagros sample account."];
        }

        $Check_token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($Check_token);
        if ($tokenError !== null) {
            return $tokenError;
        }
        $url = $panel['url_panel'] . "/api/user";
        $data = array(
            "proxies" => $proxies,
            "data_limit" => $data_limit,
            "username" => $username_ac,
            "note" => $note,
            "data_limit_reset_strategy" => $product['data_limit_reset'] ?? 'no_reset'
        );
        if (is_array($coreAccess)) {
            $data['core_access'] = (object) $coreAccess;
        }
        if ($ip_limit !== null && intval($ip_limit) > 0) {
            $data["ip_limit"] = intval($ip_limit);
        }
        if ($hwid_limit !== null && intval($hwid_limit) > 0) {
            $data["device_limit"] = intval($hwid_limit);
        }
        if ($bw_down !== null && intval($bw_down) > 0) {
            $data["download_limit_mbps"] = intval($bw_down);
        }
        if ($bw_up !== null && intval($bw_up) > 0) {
            $data["upload_limit_mbps"] = intval($bw_up);
        }
        $inbounds = json_decode((string) ($access['inbounds'] ?? ''), true);
        if (is_array($inbounds)) {
            $data['inbounds'] = (object) $inbounds;
        }
        if (($product['name_product'] ?? '') === "usertest") {
            if ($panel['on_hold_test'] == "0") {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = $timestamp;
                }
            } else {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = 0;
                    $data["status"] = "on_hold";
                    $data["on_hold_expire_duration"] = $timestamp - time();
                }
            }
        } else {
            if ($panel['conecton'] == "offconecton") {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = $timestamp;
                }
            } else {
                if ($timestamp == 0) {
                    $data["expire"] = 0;
                } else {
                    $data["expire"] = 0;
                    $data["status"] = "on_hold";
                    $data["on_hold_expire_duration"] = $timestamp - time();
                }
            }
        }
        $headers = array(
            'accept: application/json',
            'Content-Type: application/json'
        );
        return self::zagrosSendAuthorized($panel['code_panel'], $Check_token['access_token'] ?? null, function ($token) use ($url, $headers, $data) {
            $req = new CurlRequest($url);
            $req->setHeaders($headers);
            $req->setBearerToken($token);
            return $req->post(json_encode($data));
        });
    }

    public static function Get_System_Stats($location)
    {
        $panel = self::zagrosPanelByName($location);
        if ($panel === null) {
            return ["error" => "Panel configuration not found for the requested location."];
        }
        $Check_token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($Check_token);
        if ($tokenError !== null) {
            return $tokenError;
        }
        $url = $panel['url_panel'] . '/api/system';
        $output = self::zagrosSendAuthorized($panel['code_panel'], $Check_token['access_token'] ?? null, function ($token) use ($url) {
            $ch = curl_init();
            \Faoxima\Services\Panels\Proxy\PanelProxyRoute::apply($ch, (string) $url);
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_HTTPGET, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, array(
                'Accept: application/json',
                'Authorization: Bearer ' . $token
            ));
            $output = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);
            return ['status' => $status, 'body' => $output];
        })['body'];
        return json_decode($output, true);
    }

    public static function removeuser($location, $username)
    {
        $panel = self::zagrosPanelByName($location);
        if ($panel === null) {
            return ["error" => "Panel configuration not found for the requested location."];
        }
        $Check_token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($Check_token);
        if ($tokenError !== null) {
            return $tokenError;
        }
        $url = $panel['url_panel'] . '/api/user/' . $username;
        $headers = array('accept: application/json');
        return self::zagrosSendAuthorized($panel['code_panel'], $Check_token['access_token'] ?? null, function ($token) use ($url, $headers) {
            $req = new CurlRequest($url);
            $req->setHeaders($headers);
            $req->setBearerToken($token);
            return $req->delete();
        });
    }

    public static function Modifyuser($location, $username, array $data)
    {
        $panel = self::zagrosPanelByName($location);
        if ($panel === null) {
            return ["error" => "Panel configuration not found for the requested location."];
        }
        $Check_token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($Check_token);
        if ($tokenError !== null) {
            return $tokenError;
        }
        $url = $panel['url_panel'] . '/api/user/' . $username;
        $headers = array(
            'accept: application/json',
            'Content-Type: application/json'
        );
        $payload = json_encode($data);
        return self::zagrosSendAuthorized($panel['code_panel'], $Check_token['access_token'] ?? null, function ($token) use ($url, $headers, $payload) {
            $req = new CurlRequest($url);
            $req->setHeaders($headers);
            $req->setBearerToken($token);
            return $req->put($payload);
        });
    }

    public static function zagrosCapabilityGet(array $panel, $path)
    {
        $token = self::token_panel($panel['code_panel']);
        $tokenError = self::zagrosTokenError($token);
        if ($tokenError !== null) {
            return ['status' => 0, 'body' => '', 'error' => (string) ($tokenError['error'] ?? 'Zagros login failed')];
        }
        $url = rtrim((string) $panel['url_panel'], '/') . $path;
        return self::zagrosSendAuthorized($panel['code_panel'], $token['access_token'] ?? null, function ($accessToken) use ($url) {
            $req = new CurlRequest($url);
            $req->setHeaders(['accept: application/json']);
            $req->setBearerToken($accessToken);
            return $req->get();
        });
    }

    public static function zagrosCapabilityReport(array $panel, array &$report)
    {
        \Faoxima\Services\Panels\PanelCapability::rx_cap_info($report, 'نسخه API', 'current (Zagros، کلاسیک)');
        $username = trim((string) ($panel['username_panel'] ?? ''));
        $password = trim((string) ($panel['password_panel'] ?? ''));
        if ($username === '' || $password === '') {
            \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'connection', 'failed', 'نام کاربری یا رمز عبور برای این پنل تنظیم نشده است.');
            \Faoxima\Services\Panels\PanelCapability::rx_cap_mark_untested_after_connection_failure($report);
            return;
        }
        $adminResponse = self::zagrosCapabilityGet($panel, '/api/admin');
        $adminStatus = (int) ($adminResponse['status'] ?? 0);
        $admin = \Faoxima\Services\Panels\PanelCapability::rx_cap_json($adminResponse);
        if (!empty($adminResponse['error']) || $adminStatus < 200 || $adminStatus >= 300 || $admin === null) {
            $note = !empty($adminResponse['error'])
                ? \Faoxima\Services\Panels\PanelCapability::rx_cap_clean_text((string) $adminResponse['error'], 160)
                : ($admin === null && $adminStatus >= 200 && $adminStatus < 300 ? 'پاسخ /api/admin JSON معتبر نبود.' : \Faoxima\Services\Panels\PanelCapability::rx_cap_http_read($adminResponse)[1]);
            \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'connection', 'failed', $note);
            \Faoxima\Services\Panels\PanelCapability::rx_cap_mark_untested_after_connection_failure($report);
            return;
        }
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'connection', 'verified', 'ورود و GET /api/admin موفق بود.');
        \Faoxima\Services\Panels\PanelCapability::rx_cap_info($report, 'ادمین متصل', (string) ($admin['username'] ?? ''));
        $perm = \Faoxima\Services\Panels\PanelCapability::rx_cap_apply_marzban_family($report, $admin);

        $listResponse = self::zagrosCapabilityGet($panel, '/api/users?limit=1');
        $list = \Faoxima\Services\Panels\PanelCapability::rx_cap_http_read($listResponse);
        if ($list[0] === 'verified') {
            $listData = \Faoxima\Services\Panels\PanelCapability::rx_cap_json($listResponse);
            $total = is_array($listData) && isset($listData['total']) ? (int) $listData['total'] : null;
            $scope = $perm['actions']['list_users'][1] ?? null;
            $list[1] = 'GET /api/users موفق بود' . ($total !== null ? '؛ تعداد قابل مشاهده: ' . $total : '') . ($scope === 'own' ? '؛ فقط کاربران متعلق به این ادمین.' : '.');
        }
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'list_users', $list[0], $list[1]);

        \Faoxima\Services\Panels\PanelCapability::rx_cap_probe_sample_user_via_manager($panel, $report);

        $resourceResponse = self::zagrosCapabilityGet($panel, '/api/inbounds');
        $resource = \Faoxima\Services\Panels\PanelCapability::rx_cap_http_read($resourceResponse);
        if ($resource[0] === 'verified') {
            $data = \Faoxima\Services\Panels\PanelCapability::rx_cap_json($resourceResponse);
            $tags = 0;
            foreach ((array) $data as $protocolInbounds) {
                $tags += is_array($protocolInbounds) ? count($protocolInbounds) : 0;
            }
            $resource[1] = 'GET /api/inbounds موفق بود؛ ' . $tags . ' اینباند قابل مشاهده.';
        } else {
            $resource[1] = 'GET /api/inbounds: ' . $resource[1];
        }
        \Faoxima\Services\Panels\PanelCapability::rx_cap_set($report, 'resources', $resource[0], $resource[1]);
    }

    public const ZG_EXPORT_TEMPLATE = 'faoxima-export.html';

    public static function zagrosAugmentLinks(array $links, array $panel, string $username): array
    {
        if ((string) ($panel['type'] ?? '') !== 'zagros' || $username === '') {
            return $links;
        }
        $sections = self::zagrosSectionsCached($panel, $username);
        if (!is_array($sections)) {
            return $links;
        }
        $links = array_values($links);
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $proto = strtolower((string) ($section['protocol'] ?? ''));
            $sectionTitle = trim((string) ($section['title'] ?? ''));
            if ($proto === 'mtproto') {
                $mtprotoAdded = 0;
                foreach (self::zgMtprotoLinks($section, $panel) as $mtprotoLink) {
                    $mtprotoUrl = (string) ($mtprotoLink['url'] ?? '');
                    if ($mtprotoUrl === '' || in_array($mtprotoUrl, $links, true)) {
                        continue;
                    }
                    $mtprotoSha = self::zgArtifactHash('link', 'mtproto', ['content' => $mtprotoUrl]);
                    $mtprotoName = ($sectionTitle !== '' ? $sectionTitle : 'MTProto') . ' · ' . (int) ($mtprotoLink['port'] ?? 0) . ' 🔗';
                    $mtprotoMarker = 'zagros://link:mtproto:' . $mtprotoSha . ':' . rawurlencode($mtprotoUrl) . '#' . rawurlencode($mtprotoName);
                    if (!in_array($mtprotoMarker, $links, true)) {
                        $links[] = $mtprotoMarker;
                        $mtprotoAdded++;
                    }
                }
                if ($mtprotoAdded > 0) {
                    continue;
                }
            }
            $sectionArtifacts = [];
            foreach ((array) ($section['artifacts'] ?? []) as $artifact) {
                if (is_array($artifact)) {
                    $sectionArtifacts[] = $artifact;
                }
            }
            $hasFile = false;
            $hasFields = false;
            foreach ($sectionArtifacts as $artifact) {
                $artifactKind = (string) ($artifact['kind'] ?? '');
                if ($artifactKind === 'file' && trim((string) ($artifact['content'] ?? '')) !== '') {
                    $hasFile = true;
                } elseif ($artifactKind === 'fields' && !empty($artifact['fields']) && is_array($artifact['fields'])) {
                    $hasFields = true;
                }
            }
            foreach ($sectionArtifacts as $artifact) {
                $kind = (string) ($artifact['kind'] ?? '');
                if ($hasFile && $kind !== 'file') {
                    continue;
                }
                if (!$hasFile && $hasFields && $kind !== 'fields') {
                    continue;
                }
                if ($kind === 'file') {
                    if (trim((string) ($artifact['content'] ?? '')) === '') {
                        continue;
                    }
                    $suffix = ' 📄';
                } elseif ($kind === 'fields') {
                    if (empty($artifact['fields']) || !is_array($artifact['fields'])) {
                        continue;
                    }
                    $suffix = ' 🔑';
                } elseif ($kind === 'link') {
                    $linkContent = trim((string) ($artifact['content'] ?? ''));
                    if ($linkContent === '' || in_array($linkContent, $links, true)) {
                        continue;
                    }
                    $suffix = ' 🔗';
                } else {
                    continue;
                }
                $sha = self::zgArtifactHash($kind, $proto, $artifact);
                $label = trim((string) ($artifact['label'] ?? ''));
                $name = ($sectionTitle !== '' ? $sectionTitle : ($label !== '' ? $label : $proto)) . $suffix;
                $marker = 'zagros://' . $kind . ':' . $proto . ':' . $sha . '#' . rawurlencode($name);
                if (!in_array($marker, $links, true)) {
                    $links[] = $marker;
                }
            }
        }
        return $links;
    }

    public static function zagrosResolveMarker(array $panel, string $username, string $marker): ?array
    {
        if (!preg_match('~^zagros://(file|fields|link):([a-z0-9_+-]+):([0-9a-f]{16})(?::([^\\s#]+))?(?:#.*)?$~i', $marker, $m)) {
            return null;
        }
        $kind = strtolower($m[1]);
        $proto = strtolower($m[2]);
        $sha = strtolower($m[3]);
        $embedded = (isset($m[4]) && $m[4] !== '') ? rawurldecode($m[4]) : '';
        if ($embedded !== '' && $kind === 'link') {
            if (self::zgArtifactHash('link', $proto, ['content' => $embedded]) !== $sha) {
                return null;
            }
            $embeddedSection = ['protocol' => $proto, 'title' => '', 'artifacts' => []];
            $embeddedSections = self::zagrosSectionsCached($panel, $username);
            foreach ((array) $embeddedSections as $candidate) {
                if (is_array($candidate) && strtolower((string) ($candidate['protocol'] ?? '')) === $proto) {
                    $embeddedSection = $candidate;
                    break;
                }
            }
            return ['kind' => 'link', 'proto' => $proto, 'sha' => $sha, 'artifact' => ['kind' => 'link', 'content' => $embedded], 'section' => $embeddedSection];
        }
        $sections = self::zagrosSectionsCached($panel, $username);
        if (!is_array($sections)) {
            return null;
        }
        foreach ($sections as $section) {
            if (!is_array($section) || strtolower((string) ($section['protocol'] ?? '')) !== $proto) {
                continue;
            }
            foreach ((array) ($section['artifacts'] ?? []) as $artifact) {
                if (!is_array($artifact) || (string) ($artifact['kind'] ?? '') !== $kind) {
                    continue;
                }
                if (self::zgArtifactHash($kind, $proto, $artifact) === $sha) {
                    return ['kind' => $kind, 'proto' => $proto, 'sha' => $sha, 'artifact' => $artifact, 'section' => $section];
                }
            }
        }
        return null;
    }

    public static function zagrosSectionsCached(array $panel, string $username): ?array
    {
        static $sections = [];
        $panelKey = (string) ($panel['code_panel'] ?? '');
        if (!array_key_exists($username, $sections[$panelKey] ?? [])) {
            $sections[$panelKey][$username] = self::zagrosSections($panel, $username);
        }
        return $sections[$panelKey][$username];
    }

    public static function zagrosSections(array $panel, string $username): ?array
    {
        $base = rtrim((string) ($panel['url_panel'] ?? ''), '/');
        $code = (string) ($panel['code_panel'] ?? '');
        if ($base === '' || $code === '' || $username === '') {
            return null;
        }
        $Check_token = self::token_panel($code);
        if (self::zagrosTokenError($Check_token) !== null) {
            return null;
        }
        $result = self::zagrosSendAuthorized($code, $Check_token['access_token'] ?? null, function ($token) use ($base, $username): array {
            $list = self::zgCurl($base . '/api/zagros/subscription/templates', (string) $token);
            if ((int) $list['status'] === 401) {
                return $list;
            }
            $names = [];
            if ((int) $list['status'] === 200) {
                $decoded = json_decode($list['body'], true);
                foreach ((array) ($decoded['templates'] ?? []) as $template) {
                    $names[] = (string) ($template['name'] ?? '');
                }
            }
            if (!in_array(self::ZG_EXPORT_TEMPLATE, $names, true)) {
                $upload = self::zgCurlTemplateUpload($base . '/api/zagros/subscription/templates', (string) $token);
                if ((int) $upload['status'] === 401) {
                    return $upload;
                }
            }
            $preview = self::zgCurl($base . '/api/zagros/subscription/templates/preview?name=' . rawurlencode(self::ZG_EXPORT_TEMPLATE) . '&username=' . rawurlencode($username), (string) $token);
            if ((int) $preview['status'] === 401) {
                return $preview;
            }
            $body = $preview['body'];
            $cut = strpos($body, '</script>');
            if ($cut !== false) {
                $body = substr($body, $cut + 9);
            }
            $sections = json_decode(ltrim($body), true);
            return ['status' => $preview['status'], 'sections' => is_array($sections) ? $sections : null];
        });
        if (!is_array($result)) {
            return null;
        }
        return isset($result['sections']) && is_array($result['sections']) ? $result['sections'] : null;
    }


    public static function zgWireguardLinkFromConf(string $conf, string $remark = ''): ?string
    {
        if (stripos($conf, '[Interface]') === false) {
            return null;
        }
        $read = static function (string $section, string $key) use ($conf): string {
            if (!preg_match('/\[' . preg_quote($section, '/') . '\](.*?)(?=\n\s*\[|\z)/is', $conf, $block)) {
                return '';
            }
            if (preg_match('/^\s*' . preg_quote($key, '/') . '\s*=\s*(.+)$/mi', $block[1], $valueMatch)) {
                return trim($valueMatch[1]);
            }
            return '';
        };
        $privateKey = $read('Interface', 'PrivateKey');
        $address = $read('Interface', 'Address');
        $dns = $read('Interface', 'DNS');
        $mtu = $read('Interface', 'MTU');
        $publicKey = $read('Peer', 'PublicKey');
        $presharedKey = $read('Peer', 'PresharedKey');
        $allowedIps = $read('Peer', 'AllowedIPs');
        $endpoint = $read('Peer', 'Endpoint');
        $keepalive = $read('Peer', 'PersistentKeepalive');
        if ($privateKey === '' || $publicKey === '' || $endpoint === '') {
            return null;
        }
        $query = ['publickey=' . rawurlencode($publicKey)];
        if ($presharedKey !== '') {
            $query[] = 'presharedkey=' . rawurlencode($presharedKey);
        }
        if ($address !== '') {
            $query[] = 'address=' . rawurlencode($address);
        }
        if ($dns !== '') {
            $query[] = 'dns=' . rawurlencode($dns);
        }
        if ($mtu !== '') {
            $query[] = 'mtu=' . rawurlencode($mtu);
        }
        if ($allowedIps !== '') {
            $query[] = 'allowedips=' . rawurlencode($allowedIps);
        }
        if ($keepalive !== '') {
            $query[] = 'keepalive=' . rawurlencode($keepalive);
        }
        $link = 'wireguard://' . rawurlencode($privateKey) . '@' . $endpoint . '?' . implode('&', $query);
        if (trim($remark) !== '') {
            $link .= '#' . rawurlencode(trim($remark));
        }
        return $link;
    }

    private static function zgCoreSettings(array $panel, string $coreId): ?array
    {
        static $memo = [];
        $base = rtrim((string) ($panel['url_panel'] ?? ''), '/');
        $code = (string) ($panel['code_panel'] ?? '');
        if ($base === '' || $code === '' || $coreId === '') {
            return null;
        }
        $memoKey = $code . '|' . $coreId;
        if (isset($memo[$memoKey])) {
            return $memo[$memoKey];
        }
        $Check_token = self::token_panel($code);
        if (self::zagrosTokenError($Check_token) !== null) {
            $memo[$memoKey] = null;
            return null;
        }
        $result = self::zagrosSendAuthorized($code, $Check_token['access_token'] ?? null, function ($token) use ($base, $coreId): array {
            $response = self::zgCurl($base . '/api/zagros/cores/' . rawurlencode($coreId) . '/settings', (string) $token);
            if ((int) ($response['status'] ?? 0) === 401) {
                return $response;
            }
            $decoded = json_decode((string) ($response['body'] ?? ''), true);
            return ['status' => (int) ($response['status'] ?? 0), 'settings' => is_array($decoded) ? $decoded : null];
        });
        $settings = (is_array($result) && (int) ($result['status'] ?? 0) === 200 && is_array($result['settings'] ?? null)) ? $result['settings'] : null;
        $memo[$memoKey] = $settings;
        return $settings;
    }

    public static function zgMtprotoLinks(array $section, array $panel): array
    {
        $server = '';
        $secret = '';
        $sectionPort = 0;
        foreach ((array) ($section['artifacts'] ?? []) as $artifact) {
            if (!is_array($artifact) || (string) ($artifact['kind'] ?? '') !== 'fields') {
                continue;
            }
            foreach ((array) ($artifact['fields'] ?? []) as $field) {
                $key = strtolower((string) ($field['key'] ?? ''));
                $value = trim((string) ($field['value'] ?? ''));
                if ($key === 'server' && $value !== '') {
                    $server = $value;
                } elseif ($key === 'secret' && $value !== '') {
                    $secret = $value;
                } elseif ($key === 'port' && $value !== '') {
                    $sectionPort = (int) $value;
                }
            }
        }
        if ($server === '' || $secret === '') {
            return [];
        }
        $ports = [];
        if ($sectionPort > 0) {
            $ports[] = $sectionPort;
        }
        $settings = self::zgCoreSettings($panel, 'mtproto');
        foreach ((array) ($settings['settings']['inbounds'] ?? []) as $inbound) {
            $port = (int) ($inbound['port'] ?? 0);
            if ($port > 0) {
                $ports[] = $port;
            }
        }
        $ports = array_values(array_unique($ports));
        sort($ports);
        $links = [];
        foreach ($ports as $port) {
            $links[] = [
                'port' => $port,
                'url' => 'https://t.me/proxy?server=' . rawurlencode($server) . '&port=' . rawurlencode((string) $port) . '&secret=' . rawurlencode($secret),
            ];
        }
        return $links;
    }

    private static function zgArtifactHash(string $kind, string $proto, array $artifact): string
    {
        if ($kind === 'fields') {
            $pairs = [];
            foreach ((array) ($artifact['fields'] ?? []) as $field) {
                $pairs[] = [(string) ($field['key'] ?? ''), (string) ($field['value'] ?? '')];
            }
            return substr(sha1($kind . "\n" . $proto . "\n" . json_encode($pairs)), 0, 16);
        }
        return substr(sha1($kind . "\n" . $proto . "\n" . (string) ($artifact['content'] ?? '') . "\n" . (string) ($artifact['filename'] ?? '')), 0, 16);
    }

    private static function zgCurl(string $url, string $token): array
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $token, 'Accept: application/json']);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => is_string($body) ? $body : ''];
    }

    private static function zgCurlTemplateUpload(string $url, string $token): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'zgtpl');
        if ($tmp === false) {
            return ['status' => 0, 'body' => ''];
        }
        file_put_contents($tmp, self::zgExportTemplateSource());
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $token, 'Accept: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, [
            'file' => new \CURLFile($tmp, 'text/html', self::ZG_EXPORT_TEMPLATE),
            'activate' => 'false',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        @unlink($tmp);
        return ['status' => $status, 'body' => is_string($body) ? $body : ''];
    }

    private static function zgExportTemplateSource(): string
    {
        return <<<'ZFTEOF'
[{% for s in sections %}{"protocol":{{ s.protocol|tojson }},"title":{{ s.title|tojson }},"engine":{{ (s.engine or "")|tojson }},"note":{{ (s.note or "")|tojson }},"artifacts":[{% for a in s.artifacts %}{"kind":{{ a.kind|string|tojson }},"label":{{ (a.label or "")|tojson }},"content":{{ (a.content or "")|tojson }},"filename":{{ (a.filename or "")|tojson }},"mime":{{ (a.mime or "")|tojson }},"qr":{{ a.qr|tojson }},"note":{{ (a.note or "")|tojson }},"fields":[{% for f in (a.fields or []) %}{"key":{{ f.key|tojson }},"label":{{ (f.label or "")|tojson }},"value":{{ (f.value or "")|tojson }},"secret":{{ f.secret|tojson }},"copyable":{{ f.copyable|tojson }}}{% if not loop.last %},{% endif %}{% endfor %}]}{% if not loop.last %},{% endif %}{% endfor %}]}{% if not loop.last %},{% endif %}{% endfor %}]
ZFTEOF;
    }
}

