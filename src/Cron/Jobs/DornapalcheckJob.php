<?php

namespace Faoxima\Cron\Jobs;

use Faoxima\Core\Database\Db;
use Faoxima\Cron\Runtime\PaymentJob;
use Faoxima\Cron\Runtime\PollRun;
use Faoxima\Cron\Runtime\TaskState;
use Faoxima\Payments\Fulfillment\PaymentPolicy;
use Faoxima\Payments\Gateways\Dornapal\Client;
use Faoxima\Payments\Gateways\Dornapal\Invoices;
use PDO;

final class DornapalcheckJob
{
    public static function run(): void
    {
        global $ManagePanel, $pdo;

        require_once dirname(__DIR__, 3) . '/cronbot/_init.php';
        $context = PaymentJob::begin('dornapalcheck', 120);
        if ($context === null) {
            return;
        }
        $ManagePanel = $context['managePanel'];
        if (!Client::canVerify()) {
            TaskState::rx_cron_task_complete('dornapal_not_configured');
            return;
        }
        $retryAt = (int) Db::getPaySettingValue('dornapal_retry_after', '0');
        if ($retryAt > time()) {
            TaskState::rx_cron_task_defer('dornapal_backoff', $retryAt - time());
            return;
        }

        $window = PaymentPolicy::cronWindowSql('Payment_report', Client::RECOVERY_SECONDS);
        PollRun::cursorBatch($pdo, 'dornapalcheck', 'dornapal_poll',
            static function (string $after, $ceiling) use ($pdo, $window): array {
                $stmt = $pdo->prepare("SELECT * FROM Payment_report WHERE $window
                    AND Payment_Method = 'dornapal' AND payment_Status IN ('Unpaid', 'expire', 'cancelled')
                    AND COALESCE(direct_payment_done, 0) = 0 AND dec_not_confirmed <> ''
                    AND dornapal_next_check <= ? AND id > ? AND id <= ? ORDER BY id LIMIT 8");
                $stmt->execute([time(), $after, $ceiling]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            },
            static function (array $row) use ($pdo): void {
                Invoices::settle($pdo, $row, 'cron');
            },
            'dornapal_poll_finished'
        );
    }
}
