<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

use PDO;
use Throwable;

final class Recovery
{
    private const PER_GATEWAY_RUN_LIMIT = 20;

    public static function run($pdo, $setting, callable $stop): array
    {
        $stats = ['events' => 0, 'checked' => 0, 'paid' => 0, 'closed' => 0];
        if (!($pdo instanceof PDO) || !Store::ensureSchema($pdo)) {
            return $stats;
        }
        $calls = [];
        try {
            foreach (Store::dueEvents($pdo, 30) as $event) {
                if ($stop()) {
                    return $stats;
                }
                $gatewayId = (int) $event['gateway_id'];
                if (($calls[$gatewayId] ?? 0) >= self::PER_GATEWAY_RUN_LIMIT) {
                    continue;
                }
                $calls[$gatewayId] = ($calls[$gatewayId] ?? 0) + 1;
                $result = Verification::verify($pdo, $setting, (string) $event['id_order'], ['source' => 'webhook_queue', 'lock_wait' => 2]);
                $state = (string) ($result['state'] ?? 'error');
                Store::finishEvent($pdo, $gatewayId, (string) $event['event_key'], in_array($state, ['retry', 'busy', 'error', 'auth_error'], true) ? 'retry' : 'done', 120);
                $stats['events']++;
            }
            $now = time();
            $stmt = $pdo->prepare(
                "SELECT id_order, gateway_id FROM custom_payment_attempt
                  WHERE created_at >= ?
                    AND ((state IN ('creating','uncertain','pending') AND next_check_at <= ?)
                      OR (state = 'confirmed' AND NOT EXISTS (
                            SELECT 1 FROM Payment_report p WHERE p.id_order = custom_payment_attempt.id_order AND p.payment_Status = 'paid')))
                  ORDER BY next_check_at ASC, id ASC LIMIT 60"
            );
            $stmt->execute([$now - Store::RECONCILE_SECONDS, $now]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($stop()) {
                    return $stats;
                }
                $gatewayId = (int) $row['gateway_id'];
                if (($calls[$gatewayId] ?? 0) >= self::PER_GATEWAY_RUN_LIMIT) {
                    continue;
                }
                $calls[$gatewayId] = ($calls[$gatewayId] ?? 0) + 1;
                $result = Verification::verify($pdo, $setting, (string) $row['id_order'], ['source' => 'poll', 'lock_wait' => 0]);
                $stats['checked']++;
                if (($result['state'] ?? '') === 'paid') {
                    $stats['paid']++;
                }
            }
            $stats['closed'] = self::closeStale($pdo, $setting);
        } catch (Throwable $e) {
            Http::log('CUSTOM_GATEWAY_RECOVERY_FAILED', $e->getMessage());
        }
        return $stats;
    }

    public static function closeStale(PDO $pdo, $setting): int
    {
        $cutoff = time() - Store::RECONCILE_SECONDS;
        $closed = 0;
        try {
            $stmt = $pdo->prepare("SELECT id_order FROM custom_payment_attempt WHERE state IN ('creating','uncertain','pending','failed','cancelled','expired') AND created_at < ? LIMIT 100");
            $stmt->execute([$cutoff]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN, 0) as $orderId) {
                $orderId = (string) $orderId;
                $attempt = Store::attempt($pdo, $orderId);
                if ($attempt === null) {
                    continue;
                }
                if (in_array((string) $attempt['state'], ['creating', 'uncertain'], true)) {
                    Verification::toReview($pdo, $setting, $attempt, 'create_unresolved');
                    continue;
                }
                $closed += Store::updateAttempt($pdo, $orderId, ['state' => 'closed'], ['pending', 'failed', 'cancelled', 'expired']);
                \Faoxima\Payments\Settlement\Confirmation::markUnsettledTerminal($pdo, $orderId, 'expire');
            }
        } catch (Throwable $e) {
            Http::log('CUSTOM_GATEWAY_CLOSE_FAILED', $e->getMessage());
        }
        return $closed;
    }
}
