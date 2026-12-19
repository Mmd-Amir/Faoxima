<?php

namespace Faoxima\Cron\Jobs;

use Faoxima\Cron\Runtime\CronRuntime;
use Faoxima\Cron\Runtime\TaskState;
use Faoxima\Payments\Recovery\RecoveryFlow;
use Faoxima\Payments\Recovery\RecoveryStore;
use ManagePanel;
use Throwable;

final class FulfillmentRecoveryJob
{
    public static function run()
    {
        global $ManagePanel, $pdo, $setting, $textbotlang;

        require_once (dirname(__DIR__, 3) . '/cronbot') . '/_init.php';
        CronRuntime::rx_cron_boot('fulfillment_recovery', 180);

        ini_set('error_log', 'error_log');
        $root = dirname(__DIR__, 3) . '/cronbot/..';
        if (!CronRuntime::rx_cron_require_or_skip('fulfillment_recovery', [
            $root . '/config.php',
            $root . '/botapi.php',
            $root . '/panels.php',
            $root . '/function.php',
            $root . '/keyboard.php',
            $root . '/jdf.php',
        ])) {
            return;
        }
        if (!CronRuntime::rx_cron_db_ready('fulfillment_recovery')) {
            return;
        }
        if (is_file($root . '/vendor/autoload.php')) {
            require_once $root . '/vendor/autoload.php';
        }
        if (!\Faoxima\Payments\Fulfillment\Schema::ensureSchema($pdo) || !RecoveryStore::ensure($pdo)) {
            TaskState::rx_cron_task_defer('fulfillment_recovery_unavailable', 180);
            return;
        }
        $ManagePanel = new ManagePanel();
        $setting = \Faoxima\Core\Database\Db::select("setting", "*");
        $textbotlang = \Faoxima\Telegram\Conversation\ConversationData::languagechange(dirname(__DIR__, 3) . '/text.json');
        $stopped = false;
        $stop = static function () use (&$stopped): bool {
            if (CronRuntime::rx_cron_budget_exhausted()) {
                $stopped = true;
            }
            return $stopped;
        };
        try {
            \Faoxima\Services\Fulfillment\WalletRecovery::escalateDue(
                $pdo, $ManagePanel, $stop,
                static fn (string $panel) => $panel === '' ? null : \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $panel, 'select')
            );
        } catch (Throwable $e) {
            error_log('[fulfillment_recovery] wallet purchase escalation: ' . $e->getMessage());
        }
        try {
            RecoveryFlow::sweep($pdo, dirname(__DIR__, 3) . '/images.jpg', $stop);
        } catch (Throwable $e) {
            error_log('[fulfillment_recovery] ' . $e->getMessage());
            TaskState::rx_cron_task_defer('fulfillment_recovery_failed', 120);
            return;
        }
        if ($stopped) {
            TaskState::rx_cron_task_defer('time_budget', 60);
            return;
        }
        TaskState::rx_cron_task_complete('fulfillment_recovery_finished');
    }
}
