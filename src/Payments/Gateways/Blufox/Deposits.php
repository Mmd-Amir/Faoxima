<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;
use PDOException;
use Throwable;

final class Deposits
{
    private const CANDIDATE_LIMIT = 200;

    public static function ensureSchema($runtimePdo): bool
    {
        static $ready = false;
        if ($ready) {
            return true;
        }
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null || !\Faoxima\Payments\Receipts\Settings::ensureSchema($pdo)) {
            return false;
        }
        try {
            $col = $pdo->query("SHOW COLUMNS FROM card_sms_deposit LIKE 'scope'");
            if ($col === false || $col->rowCount() !== 1) {
                if ($pdo->inTransaction()) {
                    return false;
                }
                $pdo->exec("ALTER TABLE card_sms_deposit ADD COLUMN scope VARCHAR(32) NOT NULL DEFAULT 'global' AFTER event_id");
            }
            $idx = $pdo->query("SHOW INDEX FROM card_sms_deposit WHERE Key_name = 'idx_csd_scope'");
            if ($idx !== false && $idx->rowCount() === 0 && !$pdo->inTransaction()) {
                $pdo->exec("ALTER TABLE card_sms_deposit ADD INDEX idx_csd_scope (scope, state)");
            }
            $ready = true;
            return true;
        } catch (Throwable $e) {
            Settings::log('SCHEMA_FAILED', $e->getMessage());
            return false;
        }
    }

    public static function eventId(string $scope, string $txId): string
    {
        return 'blufox:' . $scope . ':' . hash('sha256', $txId);
    }

    public static function ingest($runtimePdo, array $tx, array $account): array
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null) {
            return ['status' => 'error'];
        }
        $scope = (string) $account['scope'];
        if ($tx['direction'] === 'debit') {
            return ['status' => 'skipped_direction'];
        }
        if ($account['iban'] !== '' && $tx['iban'] !== '' && $tx['iban'] !== $account['iban']) {
            return ['status' => 'skipped_account'];
        }
        $eventId = self::eventId($scope, (string) $tx['id']);
        $now = time();
        $state = 'pending';
        $note = null;
        if ($tx['amount_rial'] === null) {
            $state = 'unmatched';
            $note = 'invalid_amount';
        } elseif ($tx['bank_ms'] === null) {
            $state = 'unmatched';
            $note = 'blufox_bank_time_missing';
        } elseif ($tx['direction'] !== 'credit') {
            $state = 'unmatched';
            $note = 'blufox_direction_unknown';
        } elseif (!$tx['card_transfer'] && !TransactionParser::isSupportedBankTransfer($tx)) {
            $state = 'unmatched';
            $note = 'blufox_non_card_credit';
        }
        $bankMs = $tx['bank_ms'];
        $receivedRaw = $bankMs !== null ? gmdate('Y-m-d\TH:i:s', intdiv($bankMs, 1000)) . '.' . str_pad((string) ($bankMs % 1000), 3, '0', STR_PAD_LEFT) . 'Z' : null;
        $payload = json_encode([
            'source' => 'blufox',
            'scope' => $scope,
            'type' => $tx['type_label'],
            'currency' => $tx['currency'],
            'amount_raw' => $tx['amount_raw'],
            'bank_ms' => $bankMs,
            'balance_after' => $tx['balance_after'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $locks = \Faoxima\Payments\Receipts\ReceiptRetention::identityLock($pdo, $eventId, null);
        } catch (Throwable $e) {
            Settings::log('IDENTITY_LOCK_FAILED', $e->getMessage());
            return ['status' => 'error'];
        }
        try {
            if (\Faoxima\Payments\Receipts\ReceiptRetention::deletedIdentityExists($pdo, $eventId, null)) {
                return ['status' => 'deleted'];
            }
            $pdo->prepare(
                "INSERT INTO card_sms_deposit (event_id, scope, fingerprint, is_test, is_deposit, amount_raw, unit, amount_rial, sender, bank, code, body, device, attempt, received_at_raw, received_at_ms, stored_at, state, note, updated_at, payload) VALUES (?, ?, NULL, 0, 1, ?, 'IRR', ?, NULL, 'blufox', ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $eventId,
                $scope,
                $tx['amount_raw'] === null ? null : substr((string) $tx['amount_raw'], 0, 64),
                $tx['amount_rial'],
                substr((string) $tx['id'], 0, 191),
                trim($tx['type_label'] . "\n" . $tx['description']) ?: null,
                Settings::maskAccount((string) $account['deposit_number']),
                $receivedRaw,
                $bankMs,
                $now,
                $state,
                $note,
                $now,
                $payload === false ? null : $payload,
            ]);
            return ['status' => 'stored', 'id' => (int) $pdo->lastInsertId(), 'state' => $state];
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return ['status' => 'duplicate'];
            }
            Settings::log('INGEST_FAILED', $e->getMessage());
            return ['status' => 'error'];
        } catch (Throwable $e) {
            Settings::log('INGEST_FAILED', $e->getMessage());
            return ['status' => 'error'];
        } finally {
            \Faoxima\Payments\Receipts\ReceiptRetention::identityUnlock($pdo, $locks);
        }
    }

    public static function match(PDO $pdo, array $dep, int $amount, int $now, callable $mark): string
    {
        $scope = (string) $dep['scope'];
        if (!Settings::isBlufoxScope($scope)) {
            return $mark('ignored', 'not_eligible', null);
        }
        $bankMs = $dep['received_at_ms'] === null ? 0 : (int) $dep['received_at_ms'];
        if ($bankMs <= 0) {
            return $mark('unmatched', 'blufox_bank_time_missing', null);
        }
        $eventSec = intdiv($bankMs, 1000);
        $mode = Settings::matchMode($pdo);
        $autoConfirm = Settings::autoConfirm($pdo);
        $rangeToman = Settings::suggestRangeToman($pdo);
        $payload = json_decode((string) ($dep['payload'] ?? ''), true);
        // Keep the rules under which an existing deposit was registered.
        $exactOnly = ($payload['exact_only'] ?? false) === true;
        $exact = $exactOnly
            ? self::eligibleAtTransfer($pdo, $scope, $amount, $amount, $eventSec, true)
            : self::openCandidates($pdo, $scope, $amount, $amount, $eventSec, self::CANDIDATE_LIMIT);
        if (count($exact) > 1) {
            $note = $exactOnly ? 'blufox_deposit_multiple_exact' : 'multiple_candidates';
            return $mark('ambiguous', $note . ':' . self::candidateList($exact), null);
        }
        if (count($exact) === 1 && (!$exactOnly || ($exact[0]['state'] === 'open' && $exact[0]['deposit_id'] === null))) {
            $csp = $exact[0];
            $blocker = self::blocker($pdo, $csp);
            if ($blocker !== null) {
                return $mark('unmatched', $blocker, null);
            }
        } else {
            $lateOrder = self::inactiveOrder($pdo, $scope, $amount, $amount, $eventSec);
            if ($lateOrder !== null) {
                return $mark('late', 'exact_amount_inactive_payment:' . $lateOrder, null);
            }
            if ($exactOnly || $rangeToman <= 0) {
                return $mark('unmatched', 'no_matching_payment', null);
            }
            $low = max(0, $amount - $rangeToman * 10);
            $high = $amount + $rangeToman * 10;
            $candidates = self::eligibleAtTransfer($pdo, $scope, $low, $high, $eventSec);
            if (count($candidates) > 1) {
                return $mark('ambiguous', 'multiple_candidates_in_range:' . self::candidateList($candidates), null);
            }
            if ($mode !== Settings::MATCH_AUTO) {
                return $mark('unmatched', 'no_matching_payment', null);
            }
            if (count($candidates) === 0 || !self::settleable($pdo, $candidates[0])) {
                $lateOrder = self::inactiveOrder($pdo, $scope, $low, $high, $eventSec);
                if ($lateOrder !== null) {
                    return $mark('late', 'range_amount_inactive_payment:' . $lateOrder, null);
                }
                return $mark('unmatched', 'no_matching_payment', null);
            }
            $csp = $candidates[0];
        }
        $diff = $amount - (int) $csp['payable_rial'];
        if ($exactOnly || $diff !== 0) {
            $competing = $pdo->prepare("SELECT 1 FROM card_sms_deposit
                WHERE scope = ? AND id <> ? AND amount_rial = ? AND state IN ('pending', 'ambiguous')
                  AND received_at_ms BETWEEN ? AND ? LIMIT 1");
            $competing->execute([
                $scope,
                (int) $dep['id'],
                $amount,
                max(0, (int) $csp['created_at'] - Settings::CLOCK_SKEW_SECONDS) * 1000,
                (int) $csp['expires_at'] * 1000 + 999,
            ]);
            if ($competing->fetchColumn() !== false) {
                return $mark('ambiguous', 'multiple_deposits_for_invoice:' . (string) $csp['id_order'], null);
            }
        }
        $depositId = (int) $dep['id'];
        $orderId = (string) $csp['id_order'];
        $holdNote = $autoConfirm ? \Faoxima\Payments\Receipts\TransferGuard::holdNote($pdo, $dep) : 'blufox_manual_confirm';
        if ($holdNote !== null) {
            $upd = $pdo->prepare("UPDATE card_sms_payment SET state = 'review', deposit_id = ?, received_rial = ?, resolution_note = ?, updated_at = ? WHERE id = ? AND state = 'open' AND deposit_id IS NULL");
            $upd->execute([$depositId, $amount, $holdNote, $now, (int) $csp['id']]);
            if ($upd->rowCount() !== 1) {
                return $mark('unmatched', 'candidate_changed', null);
            }
            self::recordDecision($pdo, $depositId, $csp, $amount, $rangeToman, $mode, $diff === 0 ? 'held_exact' : 'held_range', $now);
            $mark('linked', $holdNote, $orderId);
            return 'linked';
        }
        if ($diff !== 0) {
            $claimed = \Faoxima\Payments\Receipts\RangeMatching::claim($pdo, $depositId, $csp, $amount, ['diff_rial' => $diff, 'range_toman' => $rangeToman], $now);
            if (!$claimed) {
                return $mark('unmatched', 'candidate_changed', null);
            }
            $mark('matched', 'range_match:' . $diff, $orderId);
            return 'matched';
        }
        $upd = $pdo->prepare("UPDATE card_sms_payment SET state = 'matched', deposit_id = ?, received_rial = ?, updated_at = ? WHERE id = ? AND state = 'open' AND deposit_id IS NULL");
        $upd->execute([$depositId, $amount, $now, (int) $csp['id']]);
        if ($upd->rowCount() !== 1) {
            return $mark('unmatched', 'candidate_changed', null);
        }
        self::recordDecision($pdo, $depositId, $csp, $amount, $rangeToman, $mode, 'auto_exact', $now);
        $mark('matched', null, $orderId);
        return 'matched';
    }

    private static function openCandidates(PDO $pdo, string $scope, int $lowRial, int $highRial, int $eventSec, int $limit): array
    {
        $stmt = $pdo->prepare(
            "SELECT * FROM card_sms_payment WHERE scope = ? AND payable_rial BETWEEN ? AND ? AND state = 'open' AND deposit_id IS NULL AND created_at <= ? AND expires_at >= ? ORDER BY id ASC LIMIT " . max(1, $limit) . " FOR UPDATE"
        );
        $stmt->execute([$scope, $lowRial, $highRial, $eventSec + Settings::CLOCK_SKEW_SECONDS, $eventSec]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function eligibleAtTransfer(PDO $pdo, string $scope, int $lowRial, int $highRial, int $eventSec, bool $exactOnly = false): array
    {
        $unlinked = $exactOnly ? '' : 'AND deposit_id IS NULL ';
        $clockSkew = $exactOnly ? 0 : Settings::CLOCK_SKEW_SECONDS;
        $stmt = $pdo->prepare(
            "SELECT * FROM card_sms_payment WHERE scope = ? AND payable_rial BETWEEN ? AND ? AND created_at <= ? AND expires_at >= ?
                AND (state IN ('open', 'matched', 'review')
                    OR (state = 'closed' AND resolved_at >= ?)
                    OR (state IN ('approved', 'credited') {$unlinked}AND resolved_at >= ?))
              ORDER BY id ASC LIMIT " . self::CANDIDATE_LIMIT . " FOR UPDATE"
        );
        $stmt->execute([$scope, $lowRial, $highRial, $eventSec + $clockSkew, $eventSec, $eventSec, $eventSec]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function settleable(PDO $pdo, array $csp): bool
    {
        return (string) $csp['state'] === 'open' && $csp['deposit_id'] === null && self::blocker($pdo, $csp) === null;
    }

    private static function candidateList(array $rows): string
    {
        return implode(',', array_map('strval', array_column($rows, 'id_order')));
    }

    public static function settlePending($runtimePdo, ?string $scope, string $image, int $limit, ?callable $timeUp = null): array
    {
        $out = ['processed' => 0, 'clean' => true];
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null) {
            return ['processed' => 0, 'clean' => false];
        }
        $params = $scope === null ? [] : [$scope];
        try {
            $stmt = $pdo->prepare(
                "SELECT d.id FROM card_sms_deposit d WHERE " . ($scope === null ? "d.scope LIKE 'bf%'" : 'd.scope = ?') . " AND d.state = 'pending'
                  ORDER BY EXISTS (SELECT 1 FROM card_sms_payment p WHERE p.scope = d.scope AND p.payable_rial = d.amount_rial AND p.state = 'open' AND p.deposit_id IS NULL
                        AND p.created_at <= d.received_at_ms DIV 1000 + " . (int) Settings::CLOCK_SKEW_SECONDS . " AND p.expires_at >= d.received_at_ms DIV 1000) DESC,
                    d.received_at_ms ASC, d.id ASC LIMIT " . max(1, $limit)
            );
            $stmt->execute($params);
            $pending = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            Settings::log('PROCESS_FAILED', $e->getMessage());
            $pending = [];
            $out['clean'] = false;
        }
        foreach ($pending as $depositId) {
            if ($timeUp !== null && $timeUp()) {
                break;
            }
            try {
                $result = \Faoxima\Payments\Receipts\Recovery::processDeposit($pdo, (int) $depositId, $image);
                $out['processed']++;
                if (($result['status'] ?? '') === 'error') {
                    $out['clean'] = false;
                }
            } catch (Throwable $e) {
                Settings::log('PROCESS_FAILED', $e->getMessage(), ['deposit_id' => (int) $depositId]);
                $out['clean'] = false;
            }
        }
        try {
            $stmt = $pdo->prepare("SELECT id_order FROM card_sms_payment WHERE " . ($scope === null ? "scope LIKE 'bf%'" : 'scope = ?') . " AND state = 'matched' ORDER BY updated_at ASC LIMIT 20");
            $stmt->execute($params);
            $matched = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            Settings::log('APPLY_FAILED', $e->getMessage());
            $matched = [];
            $out['clean'] = false;
        }
        foreach ($matched as $orderId) {
            try {
                \Faoxima\Payments\Receipts\Recovery::applyMatched($pdo, (string) $orderId, $image);
            } catch (Throwable $e) {
                Settings::log('APPLY_FAILED', $e->getMessage(), ['id_order' => (string) $orderId]);
                $out['clean'] = false;
            }
        }
        return $out;
    }

    public static function recheckHeld($runtimePdo, ?string $scope, string $image): bool
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null) {
            return false;
        }
        $rangeRial = Settings::suggestRangeToman($pdo) * 10;
        if ($rangeRial <= 0 || Settings::matchMode($pdo) !== Settings::MATCH_AUTO) {
            return true;
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT d.id, d.scope, d.amount_rial, d.received_at_ms FROM card_sms_deposit d
                  WHERE " . ($scope === null ? "d.scope LIKE 'bf%'" : 'd.scope = ?') . " AND d.state = 'ambiguous' AND d.note LIKE 'multiple_candidates%'
                    AND EXISTS (SELECT 1 FROM card_sms_payment p WHERE p.scope = d.scope AND p.state = 'open' AND p.deposit_id IS NULL
                        AND p.payable_rial BETWEEN CAST(d.amount_rial AS SIGNED) - " . (int) $rangeRial . " AND d.amount_rial + " . (int) $rangeRial . "
                        AND p.expires_at >= d.received_at_ms DIV 1000)
                  ORDER BY d.received_at_ms ASC, d.id ASC LIMIT 50"
            );
            $stmt->execute($scope === null ? [] : [$scope]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $heldScope = (string) $row['scope'];
                $amount = (int) $row['amount_rial'];
                $eventSec = intdiv((int) $row['received_at_ms'], 1000);
                $low = max(0, $amount - $rangeRial);
                $high = $amount + $rangeRial;
                if (!self::exactPaymentConfirmed($pdo, $heldScope, $low, $high, $eventSec)) {
                    continue;
                }
                $left = self::eligibleAtTransfer($pdo, $heldScope, $low, $high, $eventSec);
                if (count($left) !== 1 || !self::settleable($pdo, $left[0])) {
                    continue;
                }
                $update = $pdo->prepare("UPDATE card_sms_deposit SET state = 'pending', note = NULL, updated_at = ? WHERE id = ? AND state = 'ambiguous'");
                $update->execute([time(), (int) $row['id']]);
                if ($update->rowCount() === 1) {
                    \Faoxima\Payments\Receipts\Recovery::processDeposit($pdo, (int) $row['id'], $image);
                }
            }
        } catch (Throwable $e) {
            Settings::log('OVERLAP_RECHECK_FAILED', $e->getMessage());
            return false;
        }
        return true;
    }

    private static function exactPaymentConfirmed(PDO $pdo, string $scope, int $lowRial, int $highRial, int $eventSec): bool
    {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM card_sms_payment p JOIN card_sms_deposit x ON x.id = p.deposit_id
              WHERE p.scope = ? AND p.payable_rial BETWEEN ? AND ? AND p.created_at <= ? AND p.expires_at >= ?
                AND p.state IN ('approved', 'credited') AND x.amount_rial = p.payable_rial LIMIT 1"
        );
        $stmt->execute([$scope, $lowRial, $highRial, $eventSec + Settings::CLOCK_SKEW_SECONDS, $eventSec]);
        return $stmt->fetchColumn() !== false;
    }

    private static function inactiveOrder(PDO $pdo, string $scope, int $lowRial, int $highRial, int $eventSec): ?string
    {
        $stmt = $pdo->prepare("SELECT id_order FROM card_sms_payment WHERE scope = ? AND payable_rial BETWEEN ? AND ? AND created_at <= ? AND expires_at >= ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$scope, $lowRial, $highRial, $eventSec + Settings::CLOCK_SKEW_SECONDS, $eventSec - RX_SBV_REUSE_COOLDOWN]);
        $order = $stmt->fetchColumn();
        return $order === false ? null : (string) $order;
    }

    private static function blocker(PDO $pdo, array $csp): ?string
    {
        $stmt = $pdo->prepare("SELECT Payment_Method FROM Payment_report WHERE id_order = ? ORDER BY id ASC LIMIT 1");
        $stmt->execute([(string) $csp['id_order']]);
        $method = $stmt->fetchColumn();
        if ($method === false || !\Faoxima\Payments\Receipts\RangeMatching::payable($pdo, $csp)) {
            return 'order_not_payable';
        }
        return (string) $method === Settings::METHOD ? null : 'blufox_order_not_blufox';
    }

    private static function recordDecision(PDO $pdo, int $depositId, array $csp, int $amount, int $rangeToman, string $mode, string $outcome, int $now): void
    {
        $pdo->prepare(
            "INSERT INTO card_sms_audit (id_order, deposit_id, actor, action, principal_toman, fee_toman, expected_rial, received_rial, credit_toman, outcome, reason, created_at) VALUES (?, ?, 'system', 'blufox_match', ?, ?, ?, ?, NULL, ?, ?, ?)"
        )->execute([
            (string) $csp['id_order'],
            $depositId,
            (int) $csp['principal_toman'],
            (int) $csp['fee_toman'],
            (int) $csp['payable_rial'],
            $amount,
            $outcome,
            json_encode(['diff_rial' => $amount - (int) $csp['payable_rial'], 'range_toman' => $rangeToman, 'match_mode' => $mode], JSON_UNESCAPED_UNICODE),
            $now,
        ]);
    }

    public static function expireCovered($runtimePdo, int $coveredUntil, int $limit = 50): int
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null || $coveredUntil <= 0) {
            return 0;
        }
        $grace = max(RX_SBV_EXPIRE_GRACE, Settings::SETTLE_LAG_SECONDS);
        $cutoff = min(time(), $coveredUntil) - $grace;
        try {
            $stmt = $pdo->prepare(
                "SELECT csp.id_order, csp.id_user FROM card_sms_payment csp
                   JOIN Payment_report pr ON pr.id_order = csp.id_order
                  WHERE csp.scope LIKE 'bf%' AND csp.state = 'open' AND csp.deposit_id IS NULL AND csp.expires_at <= ?
                    AND pr.Payment_Method = 'blufox' AND pr.payment_Status = 'Unpaid'
                  ORDER BY csp.expires_at ASC LIMIT " . max(1, $limit)
            );
            $stmt->execute([$cutoff]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            Settings::log('EXPIRE_SCAN_FAILED', $e->getMessage());
            return 0;
        }
        $count = 0;
        foreach ($rows as $row) {
            $res = \Faoxima\Payments\Receipts\Cancellation::cancelAbandonedCardPayment($pdo, (string) $row['id_order'], (string) $row['id_user'], 'timeout', [
                'status' => 'expire',
                'methods' => [Settings::METHOD],
            ]);
            if (!empty($res['ok'])) {
                $count++;
                if (method_exists(\Faoxima\Orders\Checkout\CheckoutRuntime::class, 'rx_ck_release_for_order')) {
                    try {
                        \Faoxima\Orders\Checkout\CheckoutRuntime::rx_ck_release_for_order((string) $row['id_order'], 'expired', 'payment_expired');
                    } catch (Throwable $e) {
                    }
                }
                PaymentOrders::notifyExpired($pdo, (string) $row['id_order'], (string) $row['id_user']);
            }
        }
        return $count;
    }

    public static function list($runtimePdo, string $filter, int $offset, int $limit): array
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null || !self::ensureSchema($pdo)) {
            return ['rows' => [], 'total' => 0];
        }
        $states = [
            'all' => null,
            'confirmed' => ['applied'],
            'pending' => ['pending', 'matched', 'linked'],
            'unmatched' => ['unmatched'],
            'ambiguous' => ['ambiguous'],
            'late' => ['late'],
            'review' => ['unmatched', 'ambiguous', 'late', 'linked'],
            'dismissed' => ['dismissed', 'reviewed_rejected'],
        ];
        if (!array_key_exists($filter, $states)) {
            $filter = 'all';
        }
        $where = "scope LIKE 'bf%'";
        $params = [];
        if ($states[$filter] !== null) {
            $where .= ' AND state IN (' . implode(',', array_fill(0, count($states[$filter]), '?')) . ')';
            $params = $states[$filter];
        }
        try {
            $count = $pdo->prepare('SELECT COUNT(*) FROM card_sms_deposit WHERE ' . $where);
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $stmt = $pdo->prepare('SELECT id, scope, amount_rial, code, body, received_at_ms, stored_at, state, note, id_order, reviewed_by, reviewed_at FROM card_sms_deposit WHERE ' . $where . ' ORDER BY COALESCE(received_at_ms, stored_at * 1000) DESC, id DESC LIMIT ' . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset));
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            Settings::log('LIST_FAILED', $e->getMessage());
            return ['rows' => [], 'total' => 0];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::present($row);
        }
        return ['rows' => $out, 'total' => $total];
    }

    public static function present(array $row): array
    {
        $state = (string) $row['state'];
        $status = 'pending';
        if ($state === 'applied') {
            $status = 'confirmed';
        } elseif (in_array($state, ['unmatched', 'ambiguous', 'late'], true)) {
            $status = $state;
        } elseif ($state === 'linked') {
            $status = 'review';
        } elseif (in_array($state, ['dismissed', 'reviewed_rejected'], true)) {
            $status = 'dismissed';
        } elseif ($state === 'ignored' || $state === 'test') {
            $status = 'ignored';
        }
        $ref = (string) ($row['code'] ?? '');
        $bodyLines = preg_split('/\R/u', (string) ($row['body'] ?? ''));
        return [
            'id' => (int) $row['id'],
            'amount_rial' => $row['amount_rial'] === null ? null : (int) $row['amount_rial'],
            'bank_at' => $row['received_at_ms'] === null ? null : intdiv((int) $row['received_at_ms'], 1000),
            'stored_at' => (int) $row['stored_at'],
            'reference' => strlen($ref) > 24 ? substr($ref, 0, 10) . '…' . substr($ref, -8) : $ref,
            'reference_full' => $ref,
            'type' => (string) ($bodyLines[0] ?? ''),
            'state' => $state,
            'status' => $status,
            'note' => (string) ($row['note'] ?? ''),
            'note_label' => (string) ($row['note'] ?? '') !== '' ? \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_match_failure_label($state, (string) $row['note']) : '',
            'order_id' => (string) ($row['id_order'] ?? ''),
            'reviewable' => ReviewReports::reviewable($row),
        ];
    }

    public static function recentIncoming($runtimePdo, int $limit = 8): array
    {
        return self::list($runtimePdo, 'all', 0, $limit)['rows'];
    }

    public static function counts($runtimePdo): array
    {
        $pdo = Settings::pdo($runtimePdo);
        $out = ['confirmed' => 0, 'review' => 0, 'unmatched' => 0, 'ambiguous' => 0, 'late' => 0, 'today_rial' => 0];
        if ($pdo === null || !self::ensureSchema($pdo)) {
            return $out;
        }
        try {
            $stmt = $pdo->query("SELECT state, COUNT(*) AS c FROM card_sms_deposit WHERE scope LIKE 'bf%' GROUP BY state");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $state = (string) $row['state'];
                $c = (int) $row['c'];
                if ($state === 'applied') {
                    $out['confirmed'] += $c;
                } elseif ($state === 'linked') {
                    $out['review'] += $c;
                } elseif (isset($out[$state])) {
                    $out[$state] += $c;
                }
            }
            $midnight = strtotime('today');
            $sum = $pdo->prepare("SELECT COALESCE(SUM(amount_rial), 0) FROM card_sms_deposit WHERE scope LIKE 'bf%' AND received_at_ms >= ?");
            $sum->execute([$midnight * 1000]);
            $out['today_rial'] = (int) $sum->fetchColumn();
        } catch (Throwable $e) {
        }
        return $out;
    }
}
