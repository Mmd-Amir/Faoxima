<?php

require_once __DIR__ . '/../src/bootstrap.php';

if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}

ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
ini_set('display_errors', '0');
session_start();

$ppFail = static function (string $error, int $status): void {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode(['ok' => false, 'error' => $error]);
    exit;
};

try {
    ob_start();
    require_once __DIR__ . '/../config.php';
    if (!@include_once __DIR__ . '/lib/ad_boot.php') {
        http_response_code(503);
        header('Retry-After: 3600');
        exit;
    }
    ob_end_clean();
} catch (Throwable $e) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    $ppFail('server', 500);
}

require_once __DIR__ . '/lib/csrf.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    $ppFail('server', 500);
}

$ppUser = (string) ($_SESSION['user'] ?? '');
if ($ppUser === '') {
    $ppFail('auth', 401);
}
try {
    $ppAdmin = \Faoxima\Admin\Security\WebAccess::findByUsername($pdo, $ppUser);
} catch (Throwable $e) {
    $ppFail('server', 500);
}
if (!is_array($ppAdmin) || !\Faoxima\Admin\Web\Support\Csrf::fx_admin_ip_allowed($ppAdmin['iplogin'] ?? null)) {
    $ppFail('auth', 401);
}

$ppMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$ppAction = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';

if (in_array($ppAction, \Faoxima\Admin\Web\Actions\PanelProxyActions::WRITE_ACTIONS, true)) {
    if ($ppMethod !== 'POST') {
        $ppFail('method', 405);
    }
    \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
} elseif (in_array($ppAction, \Faoxima\Admin\Web\Actions\PanelProxyActions::READ_ACTIONS, true)) {
    if ($ppMethod !== 'GET') {
        $ppFail('method', 405);
    }
} else {
    $ppFail('unknown_action', 400);
}

if (in_array($ppAction, \Faoxima\Admin\Web\Actions\PanelProxyActions::ADMIN_ACTIONS, true)
    && !\Faoxima\Admin\Security\WebAccess::allowsRole($ppAdmin, ['administrator'], $adminnumber ?? null)) {
    $ppFail('forbidden', 403);
}
if ($ppAction !== 'test' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if ($ppAction === 'test') {
    $ppBufferLevel = ob_get_level();
    try {
        ob_start();
        require_once __DIR__ . '/../panels.php';
        while (ob_get_level() > $ppBufferLevel) {
            ob_end_clean();
        }
    } catch (Throwable $e) {
        while (ob_get_level() > $ppBufferLevel) {
            ob_end_clean();
        }
        error_log('[panel_proxy_api bootstrap] ' . get_class($e));
        $ppFail('server', 500);
    }
}

\Faoxima\Admin\Web\Actions\PanelProxyActions::handle($pdo, $ppAction);
