<?php

namespace Faoxima\Cron\Services;

use Faoxima\Cron\Runtime\PollRun;
use Faoxima\Payments\Fulfillment\PaymentPolicy;
use Faoxima\Payments\Gateways\Residesh\Client;
use PDO;

/**
 * Asks Residesh about open Residesh invoices, so a payment is credited even when
 * the notice address is not set in Residesh or the bot was down when it came.
 */
final class ResideshPoller
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function run(): void
    {
        if (!Client::isReady()) {
            return;
        }
        $window = PaymentPolicy::cronWindowSql();
        $stmt = null;
        PollRun::cursorBatch(
            $this->pdo,
            'resideshcheck',
            'residesh_poll',
            function (string $after, $ceiling) use ($window, &$stmt): array {
                if ($stmt === null) {
                    $stmt = $this->pdo->prepare(
                        "SELECT * FROM Payment_report
                          WHERE $window AND payment_Status = 'Unpaid'
                            AND Payment_Method = 'residesh'
                            AND dec_not_confirmed IS NOT NULL AND dec_not_confirmed <> ''
                            AND id > ? AND id <= ?
                          ORDER BY id ASC
                          LIMIT 30"
                    );
                }
                $stmt->execute([$after, $ceiling]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            },
            function (array $row): void {
                Client::settle($row, 'cron');
            },
            'residesh_poll_finished'
        );
    }
}
