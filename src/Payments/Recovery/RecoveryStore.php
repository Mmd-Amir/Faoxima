<?php

namespace Faoxima\Payments\Recovery;

use PDO;
use Throwable;

final class RecoveryStore
{
    public const PAYMENT_CUTOFF_KEY = 'fulfillment_recovery_cutoff';
    public const WALLET_CUTOFF_KEY = 'fulfillment_recovery_wallet_cutoff';
    public const MAX_ATTEMPTS = 8;
    public const RECOVERY_WINDOW_SECONDS = 259200;
    public const CALLBACK_METHODS = ['zarinpal', 'cubepay', 'tonpay', 'iranpay2'];
    private const DELAYS = [60, 180, 300, 600, 1200, 1800, 3600, 7200];

    private static ?bool $ready = null;
    private static ?int $paymentCutoff = null;
    private static ?int $walletCutoff = null;

    public static function ddl(): string
    {
        return "CREATE TABLE IF NOT EXISTS fulfillment_recovery (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            id_order VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
            id_user VARCHAR(64) NOT NULL,
            payment_method VARCHAR(100) NULL,
            operation VARCHAR(40) NOT NULL,
            state VARCHAR(20) NOT NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            next_attempt_at INT UNSIGNED NULL,
            last_error TEXT NULL,
            cashback_key VARCHAR(100) NULL,
            pending_notified_at INT UNSIGNED NULL,
            review_notified_at INT UNSIGNED NULL,
            outcome_notified_at INT UNSIGNED NULL,
            alert_chat_id VARCHAR(64) NULL,
            alert_message_id BIGINT NULL,
            alert_claimed_at INT UNSIGNED NULL,
            refunded_at INT UNSIGNED NULL,
            refunded_by VARCHAR(64) NULL,
            refund_amount BIGINT NULL,
            created_at INT UNSIGNED NOT NULL,
            updated_at INT UNSIGNED NOT NULL,
            closed_at INT UNSIGNED NULL,
            UNIQUE KEY uniq_fr_id_order (id_order),
            KEY idx_fr_state_next (state, next_attempt_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    public static function cutoffSql(string $key, string $table): string
    {
        return "INSERT IGNORE INTO shopSetting (Namevalue, value) SELECT '" . $key . "', CAST(COALESCE(MAX(id), 0) AS CHAR) FROM " . $table;
    }

    public static function ensure($runtimePdo): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        if (!($runtimePdo instanceof PDO)) {
            return false;
        }
        if ($runtimePdo->inTransaction()) {
            try {
                $runtimePdo->query("SELECT id FROM fulfillment_recovery LIMIT 0");
                $runtimePdo->query("SELECT fulfillment_recovery FROM Payment_report LIMIT 0");
                return true;
            } catch (Throwable $e) {
                return false;
            }
        }
        try {
            $runtimePdo->exec(self::ddl());
            $column = $runtimePdo->query("SHOW COLUMNS FROM Payment_report LIKE 'fulfillment_recovery'");
            if ($column !== false && $column->fetch(PDO::FETCH_ASSOC) === false) {
                $runtimePdo->exec("ALTER TABLE Payment_report ADD COLUMN fulfillment_recovery TINYINT NULL");
            }
            $runtimePdo->exec(self::cutoffSql(self::PAYMENT_CUTOFF_KEY, 'Payment_report'));
            $runtimePdo->exec(self::cutoffSql(self::WALLET_CUTOFF_KEY, 'service_other'));
            self::$ready = true;
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_SCHEMA_FAILED', $e->getMessage());
            self::$ready = false;
        }
        return self::$ready;
    }

    public static function pdo(): ?PDO
    {
        if (!\Faoxima\Core\Database\Db::runtimeReady()) {
            return null;
        }
        $pdo = \Faoxima\Core\Database\Db::getDatabaseConnection();
        return $pdo instanceof PDO ? $pdo : null;
    }

    private static function cutoff(PDO $pdo, string $key): ?int
    {
        try {
            $stmt = $pdo->prepare("SELECT value FROM shopSetting WHERE Namevalue = ? LIMIT 1");
            $stmt->execute([$key]);
            $value = $stmt->fetchColumn();
        } catch (Throwable $e) {
            return null;
        }
        return $value === false || !is_numeric($value) ? null : (int) $value;
    }

    public static function eligible($runtimePdo, ?array $payment): bool
    {
        if (!is_array($payment) || !is_numeric($payment['id'] ?? null) || trim((string) ($payment['bottype'] ?? '')) !== '') {
            return false;
        }
        if (!self::ensure($runtimePdo)) {
            return false;
        }
        if (self::$paymentCutoff === null) {
            self::$paymentCutoff = self::cutoff($runtimePdo, self::PAYMENT_CUTOFF_KEY);
        }
        return self::$paymentCutoff !== null && (int) $payment['id'] > self::$paymentCutoff;
    }

    public static function walletEligible($runtimePdo, string $userId, string $invoice): bool
    {
        if ($invoice === '' || !self::ensure($runtimePdo)) {
            return false;
        }
        if (self::$walletCutoff === null) {
            self::$walletCutoff = self::cutoff($runtimePdo, self::WALLET_CUTOFF_KEY);
        }
        if (self::$walletCutoff === null) {
            return false;
        }
        try {
            $stmt = $runtimePdo->prepare("SELECT id FROM service_other WHERE id_user = ? AND value = ? AND type = 'wallet_purchase' LIMIT 1");
            $stmt->execute([$userId, $invoice]);
            $id = $stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
        return $id !== false && (int) $id > self::$walletCutoff;
    }

    public static function walletOperationEligible($runtimePdo, int $serviceOtherId): bool
    {
        if ($serviceOtherId <= 0 || !self::ensure($runtimePdo)) {
            return false;
        }
        if (self::$walletCutoff === null) {
            self::$walletCutoff = self::cutoff($runtimePdo, self::WALLET_CUTOFF_KEY);
        }
        return self::$walletCutoff !== null && $serviceOtherId > self::$walletCutoff;
    }

    public static function payment(PDO $pdo, string $orderId): ?array
    {
        $stmt = $pdo->prepare("SELECT * FROM Payment_report WHERE id_order = ? ORDER BY id ASC LIMIT 1");
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public static function find(PDO $pdo, string $orderId): ?array
    {
        $stmt = $pdo->prepare("SELECT * FROM fulfillment_recovery WHERE id_order = ? LIMIT 1");
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public static function findById(PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare("SELECT * FROM fulfillment_recovery WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public static function due(PDO $pdo, int $now, int $limit): array
    {
        $stmt = $pdo->prepare("SELECT * FROM fulfillment_recovery WHERE " . self::dueSql() . " ORDER BY next_attempt_at ASC, id ASC LIMIT " . max(1, min(100, $limit)));
        $stmt->execute([$now, $now]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function dueSql(): string
    {
        return "(state = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= ?))
            OR (state IN ('post_delivered', 'post_refunded', 'post_wallet_credit') AND next_attempt_at <= ?)";
    }

    public static function delay(int $attempts): int
    {
        $index = max(0, min(count(self::DELAYS) - 1, $attempts - 1));
        return self::DELAYS[$index];
    }

    public static function register(PDO $pdo, array $payment, string $reason, bool $countAttempt): ?array
    {
        $orderId = (string) $payment['id_order'];
        $now = time();
        $operation = \Faoxima\Payments\Fulfillment\Claims::operationType($payment['id_invoice'] ?? '');
        $error = self::clip($reason);
        $stmt = $pdo->prepare("INSERT INTO fulfillment_recovery (id_order, id_user, payment_method, operation, state, attempts, next_attempt_at, last_error, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                attempts = IF(state = 'pending', attempts + ?, attempts),
                next_attempt_at = IF(state = 'pending', ? + ELT(LEAST(GREATEST(attempts, 1), 8), 60, 180, 300, 600, 1200, 1800, 3600, 7200), next_attempt_at),
                last_error = IF(state IN ('pending', 'manual_review'), ?, last_error),
                updated_at = ?");
        $first = $countAttempt ? 1 : 0;
        $stmt->execute([
            $orderId,
            (string) ($payment['id_user'] ?? ''),
            substr((string) ($payment['Payment_Method'] ?? ''), 0, 100),
            $operation,
            $first,
            $now + ($countAttempt ? self::delay(1) : 60),
            $error,
            $now,
            $now,
            $first,
            $now,
            $error,
            $now,
        ]);
        $pdo->prepare("UPDATE Payment_report SET fulfillment_recovery = 1 WHERE id_order = ? AND (fulfillment_recovery IS NULL OR fulfillment_recovery <> 1)")
            ->execute([$orderId]);
        \Faoxima\Payments\Fulfillment\Store::clearCache();
        return self::find($pdo, $orderId);
    }

    public static function registerConfirmed(PDO $pdo, array $payment, ?int $dueAt = null): void
    {
        $now = time();
        $pdo->prepare("INSERT IGNORE INTO fulfillment_recovery (id_order, id_user, payment_method, operation, state, attempts, next_attempt_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'pending', 0, ?, ?, ?)")
            ->execute([
                (string) $payment['id_order'],
                (string) ($payment['id_user'] ?? ''),
                substr((string) ($payment['Payment_Method'] ?? ''), 0, 100),
                \Faoxima\Payments\Fulfillment\Claims::operationType($payment['id_invoice'] ?? ''),
                $dueAt ?? ($now + RX_PF_LEASE_SECONDS),
                $now,
                $now,
            ]);
        $pdo->prepare("UPDATE Payment_report SET fulfillment_recovery = 1 WHERE id_order = ? AND (fulfillment_recovery IS NULL OR fulfillment_recovery <> 1)")
            ->execute([(string) $payment['id_order']]);
    }

    public static function track(PDO $pdo, ?array $payment): void
    {
        try {
            if (is_array($payment) && (int) ($payment['direct_payment_done'] ?? 0) !== 1 && self::eligible($pdo, $payment)) {
                self::registerConfirmed($pdo, $payment);
            }
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_TRACK_FAILED', $e->getMessage(), ['id_order' => (string) ($payment['id_order'] ?? '')]);
        }
    }

    public static function discover(PDO $pdo, int $now, int $limit): array
    {
        if (self::$paymentCutoff === null) {
            self::$paymentCutoff = self::cutoff($pdo, self::PAYMENT_CUTOFF_KEY);
        }
        if (self::$paymentCutoff === null) {
            return [];
        }
        $receiptJoin = '';
        $ordinary = '1 = 1';
        $deposit = 'NULL';
        $forapp = '';
        if (\Faoxima\Payments\Receipts\Settings::hasSchema($pdo, true)) {
            $receiptJoin = " LEFT JOIN card_sms_payment csp ON csp.id_order = pr.id_order
                LEFT JOIN card_sms_deposit d ON d.id = csp.deposit_id AND d.id_order = pr.id_order
                    AND d.state = 'matched' AND d.scope = csp.scope";
            $ordinary = 'csp.id_order IS NULL';
            $deposit = 'd.id';
            $scope = \Faoxima\Payments\Receipts\GatewayScope::paymentSql(\Faoxima\Payments\Receipts\GatewayScope::FORAPP);
            $forapp = " OR ({$scope} AND csp.state = 'matched' AND d.id IS NOT NULL AND csp.updated_at <= ?
                AND pr.payment_Status IN ('Unpaid', 'waiting', 'processing', 'reconciling', 'paid')
                AND (pf.id IS NULL OR pf.state IN ('claimed', 'released', 'applying', 'reconciling')))";
        }
        $methods = implode(', ', array_fill(0, count(self::CALLBACK_METHODS), '?'));
        $window = \Faoxima\Payments\Fulfillment\PaymentPolicy::cronWindowSql('pr', self::RECOVERY_WINDOW_SECONDS);
        $stmt = $pdo->prepare("SELECT pr.*, {$deposit} AS recovery_deposit_id FROM Payment_report pr
            LEFT JOIN payment_fulfillment pf ON pf.id_order = pr.id_order{$receiptJoin}
            WHERE pr.id > ? AND (pr.bottype IS NULL OR pr.bottype = '') AND COALESCE(pr.direct_payment_done, 0) = 0
              AND {$window}
              AND (pf.lease_expires_at IS NULL OR pf.lease_expires_at <= ?)
              AND (pf.id IS NULL OR pf.updated_at <= ?)
              AND NOT EXISTS (SELECT 1 FROM fulfillment_recovery fr WHERE fr.id_order = pr.id_order)
              AND (({$ordinary} AND (
                  (pf.state IN ('claimed', 'applying', 'reconciling') AND pr.payment_Status IN ('paid', 'processing', 'reconciling'))
                  OR (pf.id IS NULL AND pr.payment_Status = 'paid' AND pr.Payment_Method IN ({$methods}))
              )){$forapp})
            ORDER BY pr.id ASC LIMIT " . max(1, min(100, $limit)));
        $stale = $now - RX_PF_LEASE_SECONDS;
        $params = [self::$paymentCutoff, $now, $stale, ...self::CALLBACK_METHODS];
        if ($forapp !== '') {
            $params[] = $stale;
        }
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function reschedule(PDO $pdo, int $id, int $delay, bool $countAttempt, string $reason = ''): void
    {
        $now = time();
        $stmt = $pdo->prepare("UPDATE fulfillment_recovery SET attempts = attempts + ?, next_attempt_at = ?, last_error = IF(? = '', last_error, ?), updated_at = ?
            WHERE id = ? AND state = 'pending'");
        $error = self::clip($reason);
        $stmt->execute([$countAttempt ? 1 : 0, $now + max(30, $delay), $error, $error, $now, $id]);
    }

    public static function rescheduleIfDue(PDO $pdo, int $id, int $startedAt, string $reason): void
    {
        $row = self::findById($pdo, $id);
        if ($row === null || (string) $row['state'] !== 'pending' || (int) ($row['next_attempt_at'] ?? 0) > $startedAt) {
            return;
        }
        $attempts = (int) $row['attempts'] + 1;
        self::reschedule($pdo, $id, self::delay($attempts), true, $reason);
    }

    public static function markReview(PDO $pdo, string $orderId, string $reason): bool
    {
        $stmt = $pdo->prepare("UPDATE fulfillment_recovery SET state = 'manual_review', next_attempt_at = NULL, last_error = ?, updated_at = ?
            WHERE id_order = ? AND state IN ('pending', 'manual_review')");
        $stmt->execute([self::clip($reason), time(), $orderId]);
        return $stmt->rowCount() > 0 || (($row = self::find($pdo, $orderId)) !== null && (string) $row['state'] === 'manual_review');
    }

    public static function close(PDO $pdo, string $orderId, string $state): bool
    {
        $now = time();
        $stmt = $pdo->prepare("UPDATE fulfillment_recovery SET state = ?, next_attempt_at = NULL, closed_at = ?, updated_at = ?
            WHERE id_order = ? AND state IN ('pending', 'manual_review')");
        $stmt->execute([$state, $now, $now, $orderId]);
        return $stmt->rowCount() > 0;
    }

    public static function startFollowup(PDO $pdo, string $orderId, string $outcome, bool $retryCompleted = false): bool
    {
        $now = time();
        $from = $retryCompleted ? 'state = ?' : "state IN ('pending', 'manual_review')";
        $stmt = $pdo->prepare("UPDATE fulfillment_recovery SET state = ?, attempts = 0, next_attempt_at = ?, last_error = NULL, closed_at = NULL, updated_at = ?
            WHERE id_order = ? AND {$from}");
        $params = ['post_' . $outcome, $now, $now, $orderId];
        if ($retryCompleted) {
            $params[] = $outcome;
        }
        $stmt->execute($params);
        return $stmt->rowCount() === 1;
    }

    public static function updateFollowup(PDO $pdo, array $row, ?string $error): bool
    {
        $now = time();
        $attempt = (int) $row['attempts'] + 1;
        $state = $error === null ? substr((string) $row['state'], 5) : (string) $row['state'];
        $next = $error !== null && $attempt < self::MAX_ATTEMPTS ? $now + self::delay($attempt) : null;
        $stmt = $pdo->prepare("UPDATE fulfillment_recovery SET state = ?, attempts = ?, next_attempt_at = ?, last_error = ?, closed_at = ?, updated_at = ?
            WHERE id = ? AND state = ? AND attempts = ?");
        $stmt->execute([$state, $attempt, $next, $error === null ? null : self::clip($error), $error === null ? $now : null,
            $now, (int) $row['id'], (string) $row['state'], (int) $row['attempts']]);
        return $stmt->rowCount() === 1;
    }

    public static function rememberCashback(PDO $pdo, string $orderId, string $key): void
    {
        if ($key === '') {
            return;
        }
        $pdo->prepare("UPDATE fulfillment_recovery SET cashback_key = ?, updated_at = ? WHERE id_order = ? AND (cashback_key IS NULL OR cashback_key = '')")
            ->execute([substr($key, 0, 100), time(), $orderId]);
    }

    public static function claimFlag(PDO $pdo, int $id, string $column): bool
    {
        if (!in_array($column, ['pending_notified_at', 'review_notified_at', 'outcome_notified_at'], true)) {
            return false;
        }
        $stmt = $pdo->prepare("UPDATE fulfillment_recovery SET $column = ?, updated_at = ? WHERE id = ? AND $column IS NULL");
        $now = time();
        $stmt->execute([$now, $now, $id]);
        return $stmt->rowCount() === 1;
    }

    public static function claimAlert(PDO $pdo, int $id): ?int
    {
        $now = time();
        $stmt = $pdo->prepare("UPDATE fulfillment_recovery SET alert_claimed_at = ?, updated_at = ?
            WHERE id = ? AND alert_message_id IS NULL AND (alert_claimed_at IS NULL OR alert_claimed_at < ?)");
        $stmt->execute([$now, $now, $id, $now - 300]);
        return $stmt->rowCount() === 1 ? $now : null;
    }

    public static function storeAlert(PDO $pdo, int $id, int $claimedAt, ?string $chatId, ?int $messageId): void
    {
        if ($chatId === null || $messageId === null || $messageId <= 0) {
            $pdo->prepare("UPDATE fulfillment_recovery SET alert_claimed_at = NULL WHERE id = ? AND alert_claimed_at = ? AND alert_message_id IS NULL")
                ->execute([$id, $claimedAt]);
            return;
        }
        $pdo->prepare("UPDATE fulfillment_recovery SET alert_chat_id = ?, alert_message_id = ?, updated_at = ? WHERE id = ? AND alert_claimed_at = ?")
            ->execute([$chatId, $messageId, time(), $id, $claimedAt]);
    }

    public static function clip(string $text): string
    {
        return function_exists('mb_substr') ? mb_substr($text, 0, 1000, 'UTF-8') : substr($text, 0, 1000);
    }
}
