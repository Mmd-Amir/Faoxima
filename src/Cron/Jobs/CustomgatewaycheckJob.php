<?php

namespace Faoxima\Cron\Jobs;

use PDO;
use Throwable;

final class CustomgatewaycheckJob
{
    public static function run()
    {
        global $pdo, $setting, $ManagePanel, $datatextbot;

        require_once (dirname(__DIR__, 3) . '/cronbot') . '/_init.php';
        if ((int) ($_GET['worker'] ?? $_SERVER['BROADCAST_WORKER_ID'] ?? 0) > 0) {
            return;
        }
        \Faoxima\Cron\Runtime\CronRuntime::rx_cron_boot('customgatewaycheck', 180);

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
            error_log('[customgatewaycheck] no PDO connection');
            return;
        }
        if (!\Faoxima\Payments\Fulfillment\Schema::ensureSchema($pdo) || !\Faoxima\Payments\Gateways\CustomGateway\Store::ensureSchema($pdo)) {
            \Faoxima\Cron\Runtime\TaskState::rx_cron_task_defer('custom_gateway_schema_unavailable', 180);
            return;
        }
        try {
            \Faoxima\Payments\Gateways\GatewayRuntime::rxEnsurePaymentRuntime();
        } catch (Throwable $e) {
            error_log('[customgatewaycheck] runtime init failed: ' . $e->getMessage());
            \Faoxima\Cron\Runtime\TaskState::rx_cron_task_defer('payment_runtime_unavailable', 120);
            return;
        }

        $stopped = false;
        \Faoxima\Payments\Gateways\CustomGateway\Recovery::run($pdo, $setting, static function () use (&$stopped): bool {
            if (\Faoxima\Cron\Runtime\CronRuntime::rx_cron_budget_exhausted()) {
                $stopped = true;
            }
            return $stopped;
        });
        if ($stopped) {
            \Faoxima\Cron\Runtime\TaskState::rx_cron_task_defer('time_budget', 60);
            return;
        }
        \Faoxima\Cron\Runtime\TaskState::rx_cron_task_complete('custom_gateway_poll_finished');
    }
}
