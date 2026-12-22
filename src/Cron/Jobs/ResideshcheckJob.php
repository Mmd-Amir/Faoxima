<?php

namespace Faoxima\Cron\Jobs;

use Faoxima\Cron\Runtime\PaymentJob;
use Faoxima\Cron\Services\ResideshPoller;
use Faoxima\Payments\Gateways\Residesh\Client;

final class ResideshcheckJob
{
    public static function run()
    {
        global $ManagePanel, $pdo;

        require_once (dirname(__DIR__, 3) . '/cronbot') . '/_init.php';
        $ctx = PaymentJob::begin('resideshcheck', 120);
        if ($ctx === null) {
            return;
        }
        $ManagePanel = $ctx['managePanel'];

        if (!PaymentJob::requireGateway('resideshcheck', 'residesh', [Client::class, 'settle'], 'residesh_functions_unavailable')) {
            return;
        }

        (new ResideshPoller($pdo))->run();
    }
}
