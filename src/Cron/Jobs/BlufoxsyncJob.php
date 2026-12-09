<?php

namespace Faoxima\Cron\Jobs;

use PDO;
use Throwable;

final class BlufoxsyncJob
{
    public static function run()
    {
        global $pdo, $setting, $ManagePanel, $datatextbot;

        require_once (dirname(__DIR__, 3) . '/cronbot') . '/_init.php';
        if ((int) ($_GET['worker'] ?? $_SERVER['BROADCAST_WORKER_ID'] ?? 0) > 0) {
            return;
        }
        \Faoxima\Cron\Runtime\CronRuntime::rx_cron_boot('blufoxsync', 180);

        ini_set('error_log', 'error_log');

        $ctx = \Faoxima\Cron\Runtime\CronBatches::rx_cron_require_payment_context();
        if ($ctx === null) {
            return;
        }

        global $pdo, $setting, $ManagePanel, $datatextbot;
        $setting = $ctx['setting'];
        $datatextbot = $ctx['datatextbot'];
        $ManagePanel = $ctx['managePanel'];

        if (!($pdo instanceof PDO)) {
            error_log('[blufoxsync] no PDO connection');
            return;
        }
        if (!is_callable([\Faoxima\Payments\Fulfillment\Schema::class, 'ensureSchema']) || !\Faoxima\Payments\Fulfillment\Schema::ensureSchema($pdo)) {
            \Faoxima\Cron\Runtime\TaskState::rx_cron_task_defer('payment_fulfillment_unavailable', 180);
            return;
        }
        try {
            \Faoxima\Payments\Gateways\GatewayRuntime::rxEnsurePaymentRuntime();
            if (method_exists(\Faoxima\Payments\Gateways\Tronado\Runtime::class, 'rxPaymentV2PrepareContext')) {
                \Faoxima\Payments\Gateways\Tronado\Runtime::rxPaymentV2PrepareContext();
            }
        } catch (Throwable $e) {
            error_log('[blufoxsync] runtime init failed: ' . $e->getMessage());
            \Faoxima\Cron\Runtime\TaskState::rx_cron_task_defer('payment_runtime_unavailable', 120);
            return;
        }

        \Faoxima\Payments\Gateways\Blufox\Sync::run($pdo, dirname(__DIR__, 3) . '/images.jpg');

        if (method_exists(\Faoxima\Cron\Runtime\TaskState::class, 'rx_cron_task_complete')) {
            \Faoxima\Cron\Runtime\TaskState::rx_cron_task_complete('blufox_sync_finished');
        }
    }
}
