<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;
use Throwable;

final class LiveCheck
{
    public const ORDER_COOLDOWN_SECONDS = 20;
    public const GLOBAL_WINDOW_SECONDS = 60;
    public const GLOBAL_MAX_CHECKS = 30;
    public const MAX_PAGES = 3;
    public const TIME_BUDGET_SECONDS = 25;
    public const REQUEST_TIMEOUT_SECONDS = 12;
    public const LOCK_WAIT_SECONDS = 3;
    public const PROCESS_LIMIT = 20;
    private const RATE_KEY = 'blufox_live_checks';

    public static function image(): string
    {
        return dirname(__DIR__, 4) . '/images.jpg';
    }

    public static function check($runtimePdo, string $orderId, string $userId, ?callable $beforeBank = null): array
    {
        $pdo = Settings::pdo($runtimePdo);
        $report = $pdo !== null ? PaymentOrders::report($pdo, $orderId) : null;
        if ($pdo === null || $report === null || (string) $report['id_user'] !== $userId) {
            return ['outcome' => 'not_found', 'message' => Messages::plain('not_found'), 'view' => null, 'checked' => false];
        }
        $csp = \Faoxima\Payments\Receipts\ReceiptOrders::get($pdo, $orderId);
        if (!Settings::enabled($pdo) || !self::eligible($report, $csp)) {
            return self::result($pdo, $orderId, $report, false, null);
        }
        $account = Settings::account($pdo);
        if (!Settings::accountReady($account) || (string) $csp['scope'] !== $account['scope'] || !Requirements::ok()) {
            Settings::log('LIVE_CHECK_FAILED', 'account_or_requirements_unavailable', ['id_order' => $orderId]);
            return self::result($pdo, $orderId, $report, false, 'unavailable');
        }
        $wait = self::acquireRate($pdo, $orderId);
        if ($wait !== null) {
            $res = self::result($pdo, $orderId, $report, false, 'rate_limited');
            $res['retry_after'] = $wait;
            if ($res['outcome'] === 'rate_limited') {
                $res['message'] = Messages::plain('check_rate_limited', ['seconds' => (string) $wait]);
            }
            return $res;
        }
        if (!self::lock($pdo)) {
            return self::result($pdo, $orderId, $report, false, 'busy');
        }
        try {
            $csp = \Faoxima\Payments\Receipts\ReceiptOrders::get($pdo, $orderId);
            $report = PaymentOrders::report($pdo, $orderId) ?? $report;
            if (!Settings::enabled($pdo) || !self::eligible($report, $csp)) {
                return self::result($pdo, $orderId, $report, false, null);
            }
            if ($beforeBank !== null) {
                try {
                    $beforeBank();
                } catch (Throwable $e) {
                }
            }
            $scan = self::scan($pdo, $account, $csp);
            if (!$scan['ok']) {
                Settings::log('LIVE_CHECK_FAILED', (string) $scan['error'], ['id_order' => $orderId]);
                self::settle($pdo, $account, $orderId);
                $fresh = PaymentOrders::report($pdo, $orderId) ?? $report;
                return self::result($pdo, $orderId, $fresh, true, 'unavailable');
            }
            $processed = self::settle($pdo, $account, $orderId);
            $forced = null;
            if ($scan['save_failed'] || !$processed) {
                $forced = 'unavailable';
                Settings::log('LIVE_CHECK_FAILED', $scan['save_failed'] ? 'deposit_save_failed' : 'deposit_processing_failed', ['id_order' => $orderId]);
            } elseif (!$scan['reached_floor'] || self::hasUnprocessed($pdo, $account, $scan['floor_ms'])) {
                $forced = 'incomplete';
                Settings::log('LIVE_CHECK_INCOMPLETE', $scan['reached_floor'] ? 'unprocessed_deposits' : 'window_not_covered', ['id_order' => $orderId, 'pages' => $scan['pages']]);
            }
            $fresh = PaymentOrders::report($pdo, $orderId) ?? $report;
            return self::result($pdo, $orderId, $fresh, true, $forced);
        } catch (Throwable $e) {
            Settings::log('LIVE_CHECK_FAILED', get_class($e), ['id_order' => $orderId]);
            $fresh = PaymentOrders::report($pdo, $orderId) ?? $report;
            return self::result($pdo, $orderId, $fresh, true, 'unavailable');
        } finally {
            self::unlock($pdo);
        }
    }

    private static function eligible(array $report, ?array $csp): bool
    {
        if ($csp === null || (string) $csp['state'] !== 'open' || $csp['deposit_id'] !== null) {
            return false;
        }
        if (!in_array((string) ($report['payment_Status'] ?? ''), ['Unpaid', 'waiting'], true) || (int) ($report['direct_payment_done'] ?? 0) === 1) {
            return false;
        }
        return time() - (int) $csp['created_at'] <= Settings::RECOVERY_WINDOW_SECONDS;
    }

    private static function scan(PDO $pdo, array $account, array $csp): array
    {
        $floorMs = max(0, (int) $csp['created_at'] - Settings::CLOCK_SKEW_SECONDS) * 1000;
        $out = ['ok' => true, 'error' => null, 'floor_ms' => $floorMs, 'pages' => 0, 'reached_floor' => false, 'save_failed' => false];
        $built = BluClient::fromSettings($pdo, self::REQUEST_TIMEOUT_SECONDS);
        $client = $built['client'];
        if (!$client instanceof BluClient) {
            return ['ok' => false, 'error' => (string) $built['error']] + $out;
        }
        $session = $client->status();
        if (!$session['logged_in'] || $session['blocked'] || $session['otp_pending']) {
            return ['ok' => false, 'error' => 'no_session'] + $out;
        }
        $started = time();
        $previousKey = '';
        $fullPage = 0;
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            if ($page > 1 && time() - $started >= self::TIME_BUDGET_SECONDS) {
                break;
            }
            $res = $client->transactions($account['deposit_number'], $page, Sync::PAGE_SIZE);
            if (empty($res['ok'])) {
                return ['ok' => false, 'error' => (string) $res['error']] + $out;
            }
            $out['pages']++;
            $rows = $res['rows'];
            if ($rows === []) {
                $out['reached_floor'] = true;
                break;
            }
            $parsed = [];
            $pageOldest = PHP_INT_MAX;
            foreach ($rows as $row) {
                $tx = TransactionParser::normalize($row);
                if ($tx === null) {
                    return ['ok' => false, 'error' => 'bank_protocol_error'] + $out;
                }
                if ($tx['bank_ms'] !== null) {
                    $pageOldest = min($pageOldest, (int) $tx['bank_ms']);
                }
                $parsed[] = $tx;
            }
            foreach ($parsed as $tx) {
                if ($tx['bank_ms'] !== null && (int) $tx['bank_ms'] < $floorMs) {
                    continue;
                }
                if ((Deposits::ingest($pdo, $tx, $account)['status'] ?? 'error') === 'error') {
                    $out['save_failed'] = true;
                }
            }
            if ($pageOldest === PHP_INT_MAX) {
                return ['ok' => false, 'error' => 'bank_protocol_error'] + $out;
            }
            if ($pageOldest < $floorMs) {
                $out['reached_floor'] = true;
                break;
            }
            $pageKey = hash('sha256', implode("\n", array_column($parsed, 'id')));
            if ($pageKey === $previousKey) {
                break;
            }
            if ($fullPage > 0 && count($rows) < $fullPage) {
                $out['reached_floor'] = true;
                break;
            }
            $previousKey = $pageKey;
            $fullPage = max($fullPage, count($rows));
        }
        return $out;
    }

    private static function settle(PDO $pdo, array $account, string $orderId): bool
    {
        $image = self::image();
        $clean = Deposits::settlePending($pdo, (string) $account['scope'], $image, self::PROCESS_LIMIT)['clean'];
        try {
            $report = PaymentOrders::report($pdo, $orderId);
            if ($report !== null && in_array((string) $report['payment_Status'], ['processing', 'reconciling'], true)) {
                \Faoxima\Payments\Receipts\Recovery::recoverOrder($pdo, $orderId, $image);
            }
        } catch (Throwable $e) {
            Settings::log('APPLY_FAILED', $e->getMessage(), ['id_order' => $orderId]);
            $clean = false;
        }
        if (!Deposits::recheckHeld($pdo, (string) $account['scope'], $image)) {
            $clean = false;
        }
        ReviewReports::dispatch($pdo, 3);
        return $clean;
    }

    private static function hasUnprocessed(PDO $pdo, array $account, int $floorMs): bool
    {
        $stmt = $pdo->prepare("SELECT 1 FROM card_sms_deposit WHERE scope = ? AND state = 'pending' AND (received_at_ms IS NULL OR received_at_ms >= ?) LIMIT 1");
        $stmt->execute([$account['scope'], $floorMs]);
        return $stmt->fetchColumn() !== false;
    }

    private static function recordedReview(PDO $pdo, string $orderId): ?string
    {
        try {
            $csp = \Faoxima\Payments\Receipts\ReceiptOrders::get($pdo, $orderId);
            if ($csp === null) {
                return null;
            }
            $scope = (string) $csp['scope'];
            $stmt = $pdo->prepare("SELECT 1 FROM card_sms_deposit WHERE scope = ? AND state = 'ambiguous'
                AND (note LIKE 'multiple_candidates%' OR note LIKE 'blufox_deposit_multiple_exact:%')
                AND FIND_IN_SET(?, SUBSTRING_INDEX(note, ':', -1)) > 0 LIMIT 1");
            $stmt->execute([$scope, $orderId]);
            if ($stmt->fetchColumn() !== false) {
                return 'ambiguous';
            }
            $stmt = $pdo->prepare("SELECT 1 FROM card_sms_deposit WHERE scope = ? AND state = 'ambiguous' AND note = ? LIMIT 1");
            $stmt->execute([$scope, 'multiple_deposits_for_invoice:' . $orderId]);
            return $stmt->fetchColumn() !== false ? 'deposit_conflict' : null;
        } catch (Throwable $e) {
            Settings::log('REVIEW_LOOKUP_FAILED', $e->getMessage(), ['id_order' => $orderId]);
            return null;
        }
    }

    private static function result(PDO $pdo, string $orderId, array $report, bool $checked, ?string $forced): array
    {
        $view = PaymentOrders::view($pdo, $report);
        $phase = (string) $view['phase'];
        if ($phase === 'paid') {
            $outcome = 'confirmed';
        } elseif ($phase === 'confirming') {
            $outcome = 'processing';
        } elseif ($phase === 'under_review') {
            $outcome = 'review';
        } elseif (in_array($phase, ['expired', 'canceled', 'rejected'], true)) {
            $outcome = 'closed';
        } elseif (($recorded = self::recordedReview($pdo, $orderId)) !== null) {
            $outcome = $recorded;
        } else {
            $outcome = $forced ?? ($checked ? 'pending' : 'busy');
        }
        $message = $outcome === 'closed' ? (string) $view['messages']['status'] : Messages::plain('check_' . $outcome);
        return ['outcome' => $outcome, 'message' => $message, 'view' => $view, 'checked' => $checked, 'checked_at' => time()];
    }

    private static function acquireRate(PDO $pdo, string $orderId): ?int
    {
        $lockName = 'rx_blufox_live_rate_' . substr(hash('sha256', (string) ($GLOBALS['dbname'] ?? '')), 0, 16);
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 2)');
            $stmt->execute([$lockName]);
            if ((int) $stmt->fetchColumn() !== 1) {
                return self::ORDER_COOLDOWN_SECONDS;
            }
        } catch (Throwable $e) {
            return self::ORDER_COOLDOWN_SECONDS;
        }
        try {
            $now = time();
            $data = Settings::getJson($pdo, self::RATE_KEY);
            $orders = [];
            foreach (is_array($data['o'] ?? null) ? $data['o'] : [] as $id => $at) {
                if (is_int($at) && $now - $at < self::ORDER_COOLDOWN_SECONDS) {
                    $orders[(string) $id] = $at;
                }
            }
            $global = array_values(array_filter(is_array($data['g'] ?? null) ? $data['g'] : [], static function ($at) use ($now): bool {
                return is_int($at) && $now - $at < self::GLOBAL_WINDOW_SECONDS;
            }));
            if (isset($orders[$orderId])) {
                return max(1, self::ORDER_COOLDOWN_SECONDS - ($now - $orders[$orderId]));
            }
            if (count($global) >= self::GLOBAL_MAX_CHECKS) {
                return max(1, self::GLOBAL_WINDOW_SECONDS - ($now - min($global)));
            }
            $orders[$orderId] = $now;
            $global[] = $now;
            Settings::setJson($pdo, self::RATE_KEY, ['o' => $orders, 'g' => $global]);
            return null;
        } finally {
            try {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            } catch (Throwable $e) {
            }
        }
    }

    private static function lock(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
            $stmt->execute([Sync::lockName(), self::LOCK_WAIT_SECONDS]);
            return (int) $stmt->fetchColumn() === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function unlock(PDO $pdo): void
    {
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([Sync::lockName()]);
        } catch (Throwable $e) {
        }
    }
}
