<?php

declare(strict_types=1);

if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}

require_once __DIR__ . '/../src/bootstrap.php';

ob_start();

@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
@ini_set('log_errors', '1');
error_reporting(E_ALL);

$GLOBALS['__blufox_response_sent'] = false;

register_shutdown_function(static function () {
    if (!empty($GLOBALS['__blufox_response_sent'])) {
        return;
    }
    $err = error_get_last();
    if (is_array($err)) {
        @error_log('[blufox-admin] shutdown: ' . $err['message'] . ' @ ' . (string) $err['file'] . ':' . (int) $err['line']);
    }
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
    }
    echo json_encode(['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'خطای داخلی سرور']], JSON_UNESCAPED_UNICODE);
});

try {
    require_once __DIR__ . '/../src/Api/Runtime/bootstrap.php';

    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    ob_start();

    \Faoxima\Payments\Gateways\Blufox\AdminApi::dispatch();
} catch (Throwable $e) {
    @error_log('[blufox-admin] exception: ' . get_class($e) . ' @ ' . $e->getFile() . ':' . $e->getLine());
    \Faoxima\Payments\Gateways\Blufox\AdminApi::emit(500, ['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'خطای داخلی سرور']]);
}
