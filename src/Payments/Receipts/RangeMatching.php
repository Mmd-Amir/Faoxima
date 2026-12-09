<?php

namespace Faoxima\Payments\Receipts;

use PDO;
use Throwable;

final class RangeMatching
{
    public const MAX_CANDIDATES = 200;
    public const SOURCE = 'auto_range';

    public static function clockToleranceMs(): int
    {
        return defined('RX_SBV_AUTO_CLOCK_TOLERANCE_MS') ? (int) RX_SBV_AUTO_CLOCK_TOLERANCE_MS : 5000;
    }

    public static function parseRawEvent($raw): ?array
    {
        if (!is_string($raw)) {
            return null;
        }
        if (!preg_match('/^(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2})(?:[.,](\d{1,9}))?\s*(Z|[+-]\d{2}:?\d{2})$/i', trim($raw), $m)) {
            return null;
        }
        $ts = strtotime($m[1] . $m[3]);
        if ($ts === false || $ts <= 0) {
            return null;
        }
        $fraction = (string) ($m[2] ?? '');
        if ($fraction === '') {
            return ['lo' => $ts * 1000, 'hi' => $ts * 1000 + 999];
        }
        $len = strlen($fraction);
        if ($len >= 3) {
            $lo = $ts * 1000 + (int) substr($fraction, 0, 3);
            return ['lo' => $lo, 'hi' => $lo];
        }
        $lo = $ts * 1000 + (int) str_pad($fraction, 3, '0', STR_PAD_RIGHT);
        return ['lo' => $lo, 'hi' => $lo + (10 ** (3 - $len)) - 1];
    }

    public static function eventWindow(array $deposit): ?array
    {
        $storedSec = (int) ($deposit['stored_at'] ?? 0);
        if ($storedSec <= 0) {
            return null;
        }
        $ms = isset($deposit['received_at_ms']) ? (int) $deposit['received_at_ms'] : 0;
        $raw = self::parseRawEvent($deposit['received_at_raw'] ?? null);
        if ($ms > 0) {
            $window = ['lo' => $ms, 'hi' => $ms % 1000 === 0 ? $ms + 999 : $ms];
            if ($raw !== null && ($ms < $raw['lo'] - 1000 || $ms > $raw['hi'] + 1000)) {
                return null;
            }
        } else {
            $window = $raw;
        }
        if ($window === null) {
            return null;
        }
        if ($window['lo'] > $storedSec * 1000 + 999 + self::clockToleranceMs()) {
            return null;
        }
        if ($window['hi'] < $storedSec * 1000 - 604800000) {
            return null;
        }
        return $window;
    }

    public static function creationWindow(array $csp): array
    {
        $ms = isset($csp['created_at_ms']) ? (int) $csp['created_at_ms'] : 0;
        if ($ms > 0) {
            return ['lo' => $ms, 'hi' => $ms];
        }
        $sec = (int) ($csp['created_at'] ?? 0);
        return ['lo' => $sec * 1000, 'hi' => $sec * 1000 + 999];
    }

    public static function expiryWindow(array $csp): array
    {
        $ms = isset($csp['created_at_ms']) ? (int) $csp['created_at_ms'] : 0;
        $life = (int) ($csp['lifetime_sec'] ?? 0);
        if ($ms > 0 && $life > 0) {
            $at = $ms + $life * 1000;
            return ['lo' => $at, 'hi' => $at];
        }
        $sec = (int) ($csp['expires_at'] ?? 0);
        return ['lo' => $sec * 1000, 'hi' => $sec * 1000 + 999];
    }

    public static function classify(array $csp, array $event): string
    {
        $created = self::creationWindow($csp);
        $expiry = self::expiryWindow($csp);
        if ($created['lo'] > $event['hi']) {
            return 'future';
        }
        if ($event['lo'] > $expiry['hi']) {
            return 'expired';
        }
        if ($created['hi'] <= $event['lo'] && $event['hi'] <= $expiry['lo']) {
            return 'qualifies';
        }
        return 'ambiguous';
    }

    public static function payable(PDO $pdo, array $csp): bool
    {
        $orderId = (string) $csp['id_order'];
        $pr = $pdo->prepare("SELECT payment_Status, direct_payment_done FROM Payment_report WHERE id_order = ? ORDER BY id ASC LIMIT 1");
        $pr->execute([$orderId]);
        $report = $pr->fetch(PDO::FETCH_ASSOC);
        if ($report === false || (int) ($report['direct_payment_done'] ?? 0) === 1 || !in_array((string) $report['payment_Status'], ['Unpaid', 'waiting', 'pending'], true)) {
            return false;
        }
        try {
            $pf = $pdo->prepare("SELECT state, lease_expires_at FROM payment_fulfillment WHERE id_order = ? LIMIT 1");
            $pf->execute([$orderId]);
            $record = $pf->fetch(PDO::FETCH_ASSOC);
            if (is_array($record)) {
                $state = (string) ($record['state'] ?? '');
                if ($state === 'completed') {
                    return false;
                }
                if (in_array($state, ['claimed', 'applying', 'reconciling'], true) && (int) ($record['lease_expires_at'] ?? 0) > time()) {
                    return false;
                }
            }
        } catch (Throwable $e) {
        }
        return true;
    }

    public static function decide(PDO $pdo, array $deposit, int $amountRial, int $rangeToman): array
    {
        if ($amountRial < 10) {
            return ['state' => 'unmatched', 'note' => 'invalid_amount', 'csp' => null];
        }
        $rangeRial = max(0, $rangeToman) * 10;
        $low = max(0, $amountRial - $rangeRial);
        $high = $amountRial + $rangeRial;
        $storedSec = (int) $deposit['stored_at'];
        $event = self::eventWindow($deposit) ?? ['lo' => $storedSec * 1000, 'hi' => $storedSec * 1000 + 999];
        $lowSec = intdiv($event['lo'], 1000);
        $highSec = intdiv($event['hi'], 1000);
        $stmt = $pdo->prepare(
            "SELECT * FROM card_sms_payment WHERE scope = ? AND payable_rial BETWEEN ? AND ? AND state = 'open' AND deposit_id IS NULL AND created_at <= ? AND expires_at >= ? ORDER BY id ASC LIMIT " . (self::MAX_CANDIDATES + 1) . " FOR UPDATE"
        );
        $stmt->execute([RX_SBV_SCOPE, $low, $high, min($highSec, $storedSec), max($lowSec, time())]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > self::MAX_CANDIDATES) {
            return ['state' => 'ambiguous', 'note' => 'multiple_candidates_in_range:' . self::MAX_CANDIDATES . '+', 'csp' => null];
        }
        $candidates = [];
        foreach ($rows as $row) {
            $class = self::classify($row, $event);
            if (($class === 'qualifies' || $class === 'ambiguous') && self::payable($pdo, $row)) {
                $candidates[] = $row;
            }
        }
        if (count($candidates) > 1) {
            return ['state' => 'ambiguous', 'note' => 'multiple_candidates_in_range:' . self::orderList($candidates), 'csp' => null];
        }
        if (count($candidates) === 1) {
            $csp = $candidates[0];
            return ['state' => 'matched', 'note' => null, 'csp' => $csp, 'diff_rial' => $amountRial - (int) $csp['payable_rial'], 'range_toman' => $rangeToman];
        }
        $late = $pdo->prepare(
            "SELECT id_order FROM card_sms_payment WHERE scope = ? AND payable_rial BETWEEN ? AND ? AND created_at <= ? AND expires_at >= ? ORDER BY id DESC LIMIT 1"
        );
        $late->execute([RX_SBV_SCOPE, $low, $high, $highSec, $lowSec - RX_SBV_REUSE_COOLDOWN]);
        $lateOrder = $late->fetchColumn();
        if ($lateOrder !== false) {
            return ['state' => 'late', 'note' => 'range_amount_inactive_payment:' . (string) $lateOrder, 'csp' => null];
        }
        return ['state' => 'unmatched', 'note' => 'no_matching_payment', 'csp' => null];
    }

    public static function orderList(array $rows): string
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (string) $row['id_order'];
        }
        return substr(implode(',', $ids), 0, 400);
    }

    public static function claim(PDO $pdo, int $depositId, array $csp, int $amountRial, array $decision, int $now): bool
    {
        $diff = (int) $decision['diff_rial'];
        $upd = $pdo->prepare(
            "UPDATE card_sms_payment SET state = 'matched', deposit_id = ?, received_rial = ?, resolution = ?, updated_at = ? WHERE id = ? AND state = 'open' AND deposit_id IS NULL"
        );
        $upd->execute([$depositId, $amountRial, $diff !== 0 ? self::SOURCE : null, $now, (int) $csp['id']]);
        if ($upd->rowCount() !== 1) {
            return false;
        }
        if ($diff !== 0) {
            $pdo->prepare(
                "INSERT INTO card_sms_audit (id_order, deposit_id, actor, action, principal_toman, fee_toman, expected_rial, received_rial, credit_toman, outcome, reason, created_at) VALUES (?, ?, 'system', 'auto_range_match', ?, ?, ?, ?, NULL, 'matched', ?, ?)"
            )->execute([
                (string) $csp['id_order'],
                $depositId,
                (int) $csp['principal_toman'],
                (int) $csp['fee_toman'],
                (int) $csp['payable_rial'],
                $amountRial,
                json_encode(['source' => self::SOURCE, 'diff_rial' => $diff, 'range_toman' => (int) $decision['range_toman']], JSON_UNESCAPED_UNICODE),
                $now,
            ]);
        }
        return true;
    }

    public static function walletCreditCap($runtimePdo, string $orderId, int $principalToman): ?int
    {
        $csp = \Faoxima\Payments\Receipts\ReceiptOrders::get($runtimePdo, $orderId);
        if ($csp === null || (string) $csp['state'] !== 'matched' || (string) ($csp['resolution'] ?? '') !== self::SOURCE || $csp['received_rial'] === null) {
            return null;
        }
        $receivedToman = intdiv((int) $csp['received_rial'], 10);
        return $receivedToman < $principalToman ? max(0, $receivedToman) : null;
    }

    public static function auditDetail($runtimePdo, array $csp, ?array $outcome): ?array
    {
        if ($csp['received_rial'] === null || (int) $csp['received_rial'] === (int) $csp['payable_rial'] || strpos((string) ($csp['resolution'] ?? ''), self::SOURCE) !== 0) {
            return null;
        }
        $received = (int) $csp['received_rial'];
        $payable = (int) $csp['payable_rial'];
        $detail = [
            'source' => self::SOURCE,
            'diff_rial' => $received - $payable,
            'excess_rial' => max(0, $received - $payable),
            'shortfall_rial' => max(0, $payable - $received),
            'range_toman' => GatewayScope::suggestionRangeToman($runtimePdo, (string) ($csp['scope'] ?? RX_SBV_SCOPE)),
            'credit_toman' => (int) $csp['principal_toman'],
        ];
        $pdo = \Faoxima\Payments\Receipts\Settings::pdo($runtimePdo);
        $report = \Faoxima\Payments\Receipts\ReceiptOrders::paymentReport($runtimePdo, (string) $csp['id_order']);
        if ($pdo !== null && is_array($report) && \Faoxima\Payments\Fulfillment\Claims::operationType($report['id_invoice'] ?? '') === 'wallet') {
            try {
                $st = $pdo->prepare("SELECT amount FROM wallet_ledger WHERE fulfillment_key = ? AND direction = 'credit' LIMIT 1");
                $st->execute([(string) $csp['id_order']]);
                $amount = $st->fetchColumn();
                if ($amount !== false) {
                    $detail['credit_toman'] = (int) $amount;
                }
            } catch (Throwable $e) {
            }
        }
        $detail['fulfillment'] = is_array($outcome) ? (string) ($outcome['outcome'] ?? '') : '';
        return $detail;
    }
}
