<?php

namespace Faoxima\Payments\Crypto;

use PDO;
use Throwable;

final class CryptoClaims
{
    public static function pdo(): ?PDO
    {
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        return $pdo instanceof PDO ? $pdo : null;
    }

    public static function orderRow(string $orderId): ?array
    {
        $pdo = self::pdo();
        if ($pdo === null || $orderId === '') {
            return null;
        }
        try {
            $stmt = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? LIMIT 1');
            $stmt->execute([$orderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            error_log('[crypto] order_row: ' . $e->getMessage());
            return null;
        }
    }

    public static function claimById(int $id): ?array
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            return null;
        }
        try {
            $stmt = $pdo->prepare('SELECT * FROM crypto_tx_claims WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function claimByHash(string $currency, string $hash): ?array
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            return null;
        }
        try {
            $stmt = $pdo->prepare('SELECT * FROM crypto_tx_claims WHERE currency = ? AND tx_hash = ? LIMIT 1');
            $stmt->execute([$currency, $hash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function upsertClaim(string $currency, array $tx, string $wallet): ?array
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            return null;
        }
        $hash = strtolower((string) ($tx['hash'] ?? ''));
        if ($hash === '') {
            return null;
        }
        $transfers = [];
        foreach ((array) ($tx['transfers'] ?? []) as $transfer) {
            if (is_array($transfer)) {
                $transfers[] = [
                    'to' => (string) ($transfer['to'] ?? ''),
                    'from' => (string) ($transfer['from'] ?? ''),
                    'amount' => CryptoPolicy::cleanAtomic($transfer['amount'] ?? '0'),
                    'memo' => (string) ($transfer['memo'] ?? ''),
                ];
            }
        }
        $network = CryptoPolicy::network($currency);
        $primary = null;
        foreach ($transfers as $transfer) {
            if (CryptoPolicy::sameAddress($network, $transfer['to'], $wallet)) {
                $primary = $transfer;
                break;
            }
        }
        if ($primary === null) {
            return null;
        }
        try {
            $now = time();
            $ins = $pdo->prepare(
                "INSERT IGNORE INTO crypto_tx_claims
                    (tx_hash, currency, network, wallet_to, amount_atomic, sender_address, transfers, tx_time, state, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'verified', ?, ?)"
            );
            $ins->execute([
                $hash,
                $currency,
                $network,
                $primary['to'],
                $primary['amount'],
                $primary['from'] !== '' ? $primary['from'] : null,
                json_encode($transfers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (int) ($tx['time'] ?? 0),
                $now,
                $now,
            ]);
        } catch (Throwable $e) {
            error_log('[crypto] upsert_claim: ' . $e->getMessage());
            return null;
        }
        return self::claimByHash($currency, $hash);
    }

    public static function transitionClaim(int $id, array $from, string $to, array $extra = []): bool
    {
        $pdo = self::pdo();
        if ($pdo === null || empty($from)) {
            return false;
        }
        $set = ['state = ?', 'updated_at = ?'];
        $params = [$to, time()];
        foreach ($extra as $column => $value) {
            if (!preg_match('/^[a-z_]+$/', (string) $column)) {
                continue;
            }
            $set[] = $column . ' = ?';
            $params[] = $value;
        }
        $params[] = $id;
        $placeholders = implode(',', array_fill(0, count($from), '?'));
        foreach ($from as $state) {
            $params[] = $state;
        }
        try {
            $stmt = $pdo->prepare('UPDATE crypto_tx_claims SET ' . implode(', ', $set) . ' WHERE id = ? AND state IN (' . $placeholders . ')');
            $stmt->execute($params);
            return $stmt->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('[crypto] transition_claim: ' . $e->getMessage());
            return false;
        }
    }

    public static function claimTransfers(array $claim): array
    {
        $decoded = json_decode((string) ($claim['transfers'] ?? ''), true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function matchTransfer(array $transfers, array $invoice): ?array
    {
        $currency = (string) ($invoice['crypto_currency'] ?? '');
        $network = CryptoPolicy::network($currency);
        $atomic = CryptoPolicy::invoiceAtomic($invoice);
        $wallet = (string) ($invoice['crypto_wallet_to'] ?? '');
        foreach ($transfers as $transfer) {
            if (!is_array($transfer)) {
                continue;
            }
            if (!CryptoPolicy::sameAddress($network, (string) ($transfer['to'] ?? ''), $wallet)) {
                continue;
            }
            if (!CryptoPolicy::atomicEquals($transfer['amount'] ?? '0', $atomic)) {
                continue;
            }
            if (!CryptoChain::memoAccepted($currency, (string) ($transfer['memo'] ?? ''))) {
                continue;
            }
            return $transfer;
        }
        return null;
    }

    public static function isPayable(array $invoice, ?int $now = null): bool
    {
        $now = $now ?? time();
        return (string) ($invoice['payment_Status'] ?? '') === 'Unpaid'
            && (int) ($invoice['crypto_closed_at'] ?? 0) === 0
            && $now <= (int) ($invoice['crypto_expires_at'] ?? 0) + CryptoPolicy::SUBMIT_GRACE_SECONDS;
    }

    public static function candidates(array $claim): array
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            return [];
        }
        $transfers = self::claimTransfers($claim);
        $amounts = [];
        foreach ($transfers as $transfer) {
            $amount = CryptoPolicy::cleanAtomic($transfer['amount'] ?? '0');
            if ($amount !== '0') {
                $amounts[$amount] = true;
            }
        }
        if (empty($amounts)) {
            return [];
        }
        $txTime = (int) ($claim['tx_time'] ?? 0);
        $amountList = array_keys($amounts);
        $placeholders = implode(',', array_fill(0, count($amountList), '?'));
        $params = array_merge([(string) $claim['currency']], $amountList, [$txTime, $txTime, $txTime]);
        try {
            $stmt = $pdo->prepare(
                "SELECT id_order, id_user, price, payment_Status, source, crypto_currency, crypto_network, crypto_amount,
                        crypto_amount_atomic, crypto_wallet_to, crypto_verify_mode, crypto_created_at, crypto_expires_at,
                        crypto_closed_at, crypto_hash_at
                   FROM Payment_report
                  WHERE crypto_verify_mode IS NOT NULL
                    AND crypto_currency = ?
                    AND crypto_amount_atomic IN ($placeholders)
                    AND crypto_created_at <= ?
                    AND crypto_expires_at >= ?
                    AND (crypto_closed_at IS NULL OR crypto_closed_at > ?)
                  ORDER BY id ASC
                  LIMIT 50"
            );
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            error_log('[crypto] candidates: ' . $e->getMessage());
            return [];
        }
        $out = [];
        $now = time();
        foreach ($rows as $row) {
            $transfer = self::matchTransfer($transfers, $row);
            if ($transfer === null) {
                continue;
            }
            $row['transfer'] = $transfer;
            $row['payable'] = self::isPayable($row, $now);
            $out[] = $row;
        }
        return $out;
    }

    public static function usernameFor(string $userId): string
    {
        $pdo = self::pdo();
        if ($pdo === null || $userId === '') {
            return '';
        }
        try {
            $stmt = $pdo->prepare('SELECT username FROM user WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $value = $stmt->fetchColumn();
            return is_string($value) ? trim($value) : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    public static function submissionsForClaim(array $claim): array
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            return [];
        }
        try {
            $stmt = $pdo->prepare('SELECT * FROM crypto_hash_submissions WHERE tx_hash = ? OR canonical_hash = ? ORDER BY id ASC');
            $stmt->execute([(string) $claim['tx_hash'], (string) $claim['tx_hash']]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function submissionsForOrder(string $orderId): array
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            return [];
        }
        try {
            $stmt = $pdo->prepare('SELECT * FROM crypto_hash_submissions WHERE order_id = ? ORDER BY id DESC LIMIT 20');
            $stmt->execute([$orderId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function submission(int $id): ?array
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            return null;
        }
        try {
            $stmt = $pdo->prepare('SELECT * FROM crypto_hash_submissions WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function createSubmission(string $orderId, string $userId, string $hash, string $source): ?array
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            return null;
        }
        try {
            $ins = $pdo->prepare(
                "INSERT IGNORE INTO crypto_hash_submissions (order_id, id_user, tx_hash, source, state, check_count, submitted_at)
                 VALUES (?, ?, ?, ?, 'pending', 0, ?)"
            );
            $ins->execute([$orderId, $userId, $hash, $source, time()]);
            $sel = $pdo->prepare('SELECT * FROM crypto_hash_submissions WHERE order_id = ? AND tx_hash = ? LIMIT 1');
            $sel->execute([$orderId, $hash]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            error_log('[crypto] create_submission: ' . $e->getMessage());
            return null;
        }
    }

    public static function updateSubmission(int $id, array $fields): bool
    {
        $pdo = self::pdo();
        if ($pdo === null || empty($fields)) {
            return false;
        }
        $set = [];
        $params = [];
        foreach ($fields as $column => $value) {
            if (!preg_match('/^[a-z_]+$/', (string) $column)) {
                continue;
            }
            $set[] = $column . ' = ?';
            $params[] = $value;
        }
        if (empty($set)) {
            return false;
        }
        $params[] = $id;
        try {
            $stmt = $pdo->prepare('UPDATE crypto_hash_submissions SET ' . implode(', ', $set) . ' WHERE id = ?');
            $stmt->execute($params);
            return true;
        } catch (Throwable $e) {
            error_log('[crypto] update_submission: ' . $e->getMessage());
            return false;
        }
    }

    public static function pendingSubmissions(int $limit): array
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            return [];
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT * FROM crypto_hash_submissions
                  WHERE state = 'pending'
                  ORDER BY COALESCE(last_checked_at, 0) ASC, id ASC
                  LIMIT " . max(1, (int) $limit)
            );
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }
}
