<?php

namespace Faoxima\Payments\Receipts;

use PDO;
use Throwable;

final class TransferGuard
{
    public const WINDOW_SECONDS = 1800;
    public const LOCK_WAIT_SECONDS = 10;
    public const NOTE_DUPLICATE = 'possible_duplicate_transfer';
    public const NOTE_SHARED = 'shared_receiving_account';

    public static function lock(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
            $stmt->execute([self::lockName(), self::LOCK_WAIT_SECONDS]);
            return (int) $stmt->fetchColumn() === 1;
        } catch (Throwable $e) {
            Settings::log('TRANSFER_LOCK_FAILED', $e->getMessage());
            return false;
        }
    }

    public static function unlock(PDO $pdo): void
    {
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([self::lockName()]);
        } catch (Throwable $e) {
        }
    }

    public static function holdNote(PDO $pdo, array $deposit): ?string
    {
        if (AccountSeparation::autoConfirmBlocked($pdo)) {
            return self::NOTE_SHARED;
        }
        $twin = self::twin($pdo, $deposit);
        return $twin === null ? null : self::NOTE_DUPLICATE . ':' . $twin;
    }

    public static function twin(PDO $pdo, array $deposit): ?string
    {
        $amount = (int) ($deposit['amount_rial'] ?? 0);
        if ($amount <= 0) {
            return null;
        }
        $blufox = GatewayScope::isBlufox((string) ($deposit['scope'] ?? RX_SBV_SCOPE));
        $other = GatewayScope::paymentSql($blufox ? GatewayScope::FORAPP : GatewayScope::BLUFOX, 'p');
        $ms = (int) ($deposit['received_at_ms'] ?? 0);
        $at = $ms > 0 ? intdiv($ms, 1000) : (int) ($deposit['stored_at'] ?? time());
        $skew = \Faoxima\Payments\Gateways\Blufox\Settings::CLOCK_SKEW_SECONDS;

        $order = self::firstOrder(
            $pdo,
            "SELECT p.id_order FROM card_sms_deposit d JOIN card_sms_payment p ON p.deposit_id = d.id
              WHERE d.amount_rial = ? AND d.id <> ? AND " . $other . " AND p.state IN ('matched', 'review', 'approved', 'credited')
                AND COALESCE(NULLIF(d.received_at_ms, 0) DIV 1000, d.stored_at) BETWEEN ? AND ?
              ORDER BY p.id DESC LIMIT 1",
            [$amount, (int) ($deposit['id'] ?? 0), $at - self::WINDOW_SECONDS, $at + self::WINDOW_SECONDS]
        );
        if ($order !== null) {
            return $order;
        }

        $order = self::firstOrder(
            $pdo,
            "SELECT p.id_order FROM card_sms_payment p
              WHERE p.payable_rial = ? AND " . $other . " AND p.deposit_id IS NULL AND p.state IN ('approved', 'credited')
                AND p.created_at <= ? AND COALESCE(p.resolved_at, p.updated_at) >= ?
              ORDER BY p.id DESC LIMIT 1",
            [$amount, $at + $skew, $at - self::WINDOW_SECONDS]
        );
        if ($order !== null || $blufox) {
            return $order;
        }

        return self::firstOrder(
            $pdo,
            "SELECT p.id_order FROM card_sms_payment p
              WHERE p.payable_rial = ? AND " . $other . " AND p.state = 'open' AND p.created_at <= ? AND p.expires_at >= ?
              ORDER BY p.id DESC LIMIT 1",
            [$amount, $at + $skew, $at]
        );
    }

    private static function firstOrder(PDO $pdo, string $sql, array $params): ?string
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $order = $stmt->fetchColumn();
        return $order === false ? null : (string) $order;
    }

    private static function lockName(): string
    {
        return 'rx_transfer_claim_' . substr(hash('sha256', (string) ($GLOBALS['dbname'] ?? '')), 0, 16);
    }
}
