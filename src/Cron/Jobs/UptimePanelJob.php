<?php

namespace Faoxima\Cron\Jobs;

final class UptimePanelJob
{
    public static function run()
    {
        global $admin_ids, $setting, $status_cron;

require_once (dirname(__DIR__, 3) . '/cronbot') . '/_init.php';
        \Faoxima\Cron\Runtime\CronRuntime::rx_cron_boot('uptime_panel', 330);

        ini_set('error_log', 'error_log');
        require_once (dirname(__DIR__, 3) . '/cronbot') . '/../config.php';
        require_once (dirname(__DIR__, 3) . '/cronbot') . '/../botapi.php';
        require_once (dirname(__DIR__, 3) . '/cronbot') . '/../function.php';

        if (!\Faoxima\Cron\Runtime\CronRuntime::rx_cron_db_ready('uptime_panel')) {
            return;
        }

        $setting = \Faoxima\Core\Database\Db::select("setting", "*");
        $status_cron = json_decode($setting['cron_status'] ?? '', true);
        if (!is_array($status_cron) || empty($status_cron['uptime_panel'])) return;
        $admin_ids = \Faoxima\Core\Database\Db::select("admin", "id_admin",null,null,"FETCH_COLUMN");
        $admin_ids = is_array($admin_ids) ? $admin_ids : [];

        $outcome = \Faoxima\Cron\Monitoring\Uptime::rx_uptime_run_panels($admin_ids);
        if (($outcome['status'] ?? '') === 'deferred') {
            if (method_exists(\Faoxima\Cron\Runtime\TaskState::class, 'rx_cron_task_defer')) {
                \Faoxima\Cron\Runtime\TaskState::rx_cron_task_defer((string) ($outcome['reason'] ?? 'deferred'), 60);
            }
            return;
        }
        if (method_exists(\Faoxima\Cron\Runtime\TaskState::class, 'rx_cron_task_complete')) {
            \Faoxima\Cron\Runtime\TaskState::rx_cron_task_complete('uptime_panel_finished');
        }
    }
}
