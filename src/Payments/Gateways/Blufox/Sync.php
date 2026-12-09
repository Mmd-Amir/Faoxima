<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;
use Throwable;

final class Sync
{
    public const PAGE_SIZE = 50;
    public const MAX_PAGES_NORMAL = 4;
    public const MAX_PAGES_CATCHUP = 40;
    public const OVERLAP_MS = 900000;
    public const BALANCE_REFRESH_SECONDS = 300;
    public const ALERT_COOLDOWN_SECONDS = 1800;
    public const MAX_RESUME_PAGES = 400;
    public const CHECKPOINT_MAX_AGE_SECONDS = 86400;
    private const CHECKPOINT_KEY = 'blufox_sync_checkpoint';

    public static function run($runtimePdo, string $image = '../images.jpg'): array
    {
        $out = ['status' => 'skipped', 'pages' => 0, 'stored' => 0, 'processed' => 0, 'expired' => 0];
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null) {
            return $out;
        }
        $account = Settings::account($pdo);
        if (!Settings::accountReady($account) || !Requirements::ok()) {
            return $out;
        }
        if (!Settings::enabled($pdo) && !self::hasOpenInvoices($pdo)) {
            return $out;
        }
        if (!Deposits::ensureSchema($pdo)) {
            $out['status'] = 'schema_unavailable';
            return $out;
        }
        $lockName = self::lockName();
        try {
            $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $lock->execute([$lockName]);
            if ((int) $lock->fetchColumn() !== 1) {
                $out['status'] = 'busy';
                return $out;
            }
        } catch (Throwable $e) {
            $out['status'] = 'busy';
            return $out;
        }
        try {
            $out = self::runLocked($pdo, $account, $image, $out);
        } catch (Throwable $e) {
            Settings::log('SYNC_FAILED', $e->getMessage());
            $out['status'] = 'error';
        } finally {
            try {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            } catch (Throwable $e) {
            }
        }
        return $out;
    }

    public static function lockName(): string
    {
        return 'rx_blufox_sync_' . substr(hash('sha256', (string) ($GLOBALS['dbname'] ?? '')), 0, 16);
    }

    private static function runLocked(PDO $pdo, array $account, string $image, array $out): array
    {
        $now = time();
        Settings::set($pdo, 'blufox_last_sync_attempt_at', (string) $now);
        $built = BluClient::fromSettings($pdo);
        $client = $built['client'];
        if (!$client instanceof BluClient) {
            self::recordFailure($pdo, (string) $built['error']);
            $out['status'] = 'route_invalid';
            return self::settleOnly($pdo, $image, $out);
        }
        $session = $client->status();
        if (!$session['logged_in'] || $session['blocked'] || $session['otp_pending']) {
            self::recordFailure($pdo, $session['otp_pending'] ? 'otp_required' : ($session['blocked'] ? 'reauth_required' : 'no_session'));
            $out['status'] = 'not_logged_in';
            return self::settleOnly($pdo, $image, $out);
        }
        $state = Settings::state($pdo);
        $resume = self::loadCheckpoint($pdo, $account);
        if ($resume !== null) {
            $scanStart = $resume['scan_start'];
            $floor = $resume['floor_ms'];
            $startPage = $resume['next_page'];
            $maxSeen = max($state['cursor_ms'], $resume['max_seen']);
            $oldestSeen = $resume['oldest_ms'];
            $maxPages = self::MAX_PAGES_CATCHUP;
        } else {
            $scanStart = time();
            $floor = self::floorMs($pdo, $account, $state, $scanStart);
            $startPage = 1;
            $maxSeen = $state['cursor_ms'];
            $oldestSeen = PHP_INT_MAX;
            $catchUp = $state['last_sync_ok_at'] <= 0 || $scanStart - $state['last_sync_ok_at'] > Settings::SYNC_STALE_SECONDS;
            $maxPages = $catchUp ? self::MAX_PAGES_CATCHUP : self::MAX_PAGES_NORMAL;
        }
        $complete = false;
        $storageError = false;
        $lastPage = 0;
        $previousKey = '';
        $fullPage = 0;
        for ($page = $startPage; $page < $startPage + $maxPages; $page++) {
            if (method_exists(\Faoxima\Cron\Runtime\CronRuntime::class, 'rx_cron_time_up') && \Faoxima\Cron\Runtime\CronRuntime::rx_cron_time_up()) {
                break;
            }
            $res = $client->transactions($account['deposit_number'], $page, self::PAGE_SIZE);
            if (empty($res['ok'])) {
                self::recordFailure($pdo, (string) $res['error']);
                $out['status'] = 'read_failed';
                return self::settleOnly($pdo, $image, $out);
            }
            $out['pages']++;
            $rows = $res['rows'];
            if ($rows === [] && $resume !== null && $page === $startPage) {
                self::flagBacklog($pdo, 'continuity_unverified', $floor, $scanStart);
                self::clearCheckpoint($pdo);
                self::recordFailure($pdo, 'sync_backlog');
                $out['status'] = 'backlog';
                return self::settleOnly($pdo, $image, $out);
            }
            if ($rows === []) {
                $complete = true;
                $lastPage = $page;
                break;
            }
            $parsed = [];
            $pageOldest = PHP_INT_MAX;
            $pageNewest = null;
            foreach ($rows as $row) {
                $tx = TransactionParser::normalize($row);
                if ($tx === null) {
                    self::recordFailure($pdo, 'bank_protocol_error');
                    Settings::log('SYNC_PARSE_FAILED', 'unreadable transaction row', ['page' => $page]);
                    $out['status'] = 'parse_failed';
                    return self::settleOnly($pdo, $image, $out);
                }
                if ($tx['bank_ms'] !== null) {
                    $pageOldest = min($pageOldest, (int) $tx['bank_ms']);
                    $pageNewest = max((int) $pageNewest, (int) $tx['bank_ms']);
                }
                $parsed[] = $tx;
            }
            if ($resume !== null && $page === $startPage && ($pageNewest === null || $pageNewest < $resume['oldest_ms'])) {
                self::flagBacklog($pdo, 'continuity_unverified', $floor, $scanStart);
                self::clearCheckpoint($pdo);
                self::recordFailure($pdo, 'sync_backlog');
                $out['status'] = 'backlog';
                return self::settleOnly($pdo, $image, $out);
            }
            foreach ($parsed as $tx) {
                if ($tx['bank_ms'] !== null) {
                    $oldestSeen = min($oldestSeen, (int) $tx['bank_ms']);
                    $maxSeen = max($maxSeen, (int) $tx['bank_ms']);
                    if ((int) $tx['bank_ms'] < $floor) {
                        continue;
                    }
                }
                $stored = Deposits::ingest($pdo, $tx, $account);
                if (($stored['status'] ?? '') === 'stored') {
                    $out['stored']++;
                } elseif (($stored['status'] ?? '') === 'error') {
                    $storageError = true;
                }
            }
            if ($storageError) {
                break;
            }
            $lastPage = $page;
            if ($pageOldest !== PHP_INT_MAX && $pageOldest < $floor) {
                $complete = true;
                break;
            }
            $pageKey = hash('sha256', implode("\n", array_column($parsed, 'id')));
            if ($pageKey === $previousKey || ($fullPage > 0 && count($rows) < $fullPage)) {
                $complete = true;
                break;
            }
            $previousKey = $pageKey;
            $fullPage = max($fullPage, count($rows));
        }
        if ($storageError) {
            self::recordFailure($pdo, 'storage_error');
            $out['status'] = 'storage_error';
        } elseif ($complete) {
            self::clearCheckpoint($pdo);
            Settings::set($pdo, 'blufox_sync_backlog', '');
            self::recordSuccess($pdo, $scanStart, $maxSeen);
            $out['status'] = 'ok';
            self::refreshBalance($pdo, $client, $account);
        } else {
            Settings::set($pdo, 'blufox_last_sync_partial_at', (string) time());
            $out['status'] = self::saveProgress($pdo, $account, $resume, $lastPage, $scanStart, $floor, $oldestSeen, $maxSeen);
            self::recordFailure($pdo, $out['status'] === 'backlog' ? 'sync_backlog' : 'sync_incomplete');
        }
        $out = self::settleOnly($pdo, $image, $out);
        if ($complete && !$storageError) {
            $out['expired'] = Deposits::expireCovered($pdo, $scanStart);
        }
        return $out;
    }

    private static function loadCheckpoint(PDO $pdo, array $account): ?array
    {
        $cp = Settings::getJson($pdo, self::CHECKPOINT_KEY);
        if ($cp === []) {
            return null;
        }
        $valid = ($cp['scope'] ?? '') === $account['scope']
            && (int) ($cp['scan_start'] ?? 0) > 0
            && (int) ($cp['next_page'] ?? 0) >= 1
            && (int) ($cp['oldest_ms'] ?? 0) > 0
            && isset($cp['floor_ms']) && is_numeric($cp['floor_ms']);
        if (!$valid) {
            self::clearCheckpoint($pdo);
            return null;
        }
        if (time() - (int) ($cp['created_at'] ?? 0) > self::CHECKPOINT_MAX_AGE_SECONDS) {
            self::flagBacklog($pdo, 'checkpoint_expired', (int) $cp['floor_ms'], (int) $cp['scan_start']);
            self::clearCheckpoint($pdo);
            return null;
        }
        return [
            'scan_start' => (int) $cp['scan_start'],
            'floor_ms' => (int) $cp['floor_ms'],
            'next_page' => (int) $cp['next_page'],
            'oldest_ms' => (int) $cp['oldest_ms'],
            'max_seen' => (int) ($cp['max_seen'] ?? 0),
            'created_at' => (int) $cp['created_at'],
        ];
    }

    private static function saveProgress(PDO $pdo, array $account, ?array $resume, int $lastPage, int $scanStart, int $floor, int $oldestSeen, int $maxSeen): string
    {
        if ($lastPage <= 0) {
            return 'partial';
        }
        if ($oldestSeen === PHP_INT_MAX) {
            self::flagBacklog($pdo, 'bank_time_missing', $floor, $scanStart);
            self::clearCheckpoint($pdo);
            return 'backlog';
        }
        if ($lastPage >= self::MAX_RESUME_PAGES) {
            self::flagBacklog($pdo, 'page_budget_exceeded', $floor, $scanStart);
            self::clearCheckpoint($pdo);
            return 'backlog';
        }
        Settings::setJson($pdo, self::CHECKPOINT_KEY, [
            'scope' => $account['scope'],
            'scan_start' => $scanStart,
            'floor_ms' => $floor,
            'next_page' => $lastPage,
            'oldest_ms' => $oldestSeen,
            'max_seen' => $maxSeen,
            'created_at' => $resume !== null ? $resume['created_at'] : time(),
            'updated_at' => time(),
        ]);
        return 'partial';
    }

    private static function clearCheckpoint(PDO $pdo): void
    {
        if (Settings::get($pdo, self::CHECKPOINT_KEY, '') !== '') {
            Settings::set($pdo, self::CHECKPOINT_KEY, '');
        }
    }

    private static function flagBacklog(PDO $pdo, string $reason, int $floorMs, int $scanStart): void
    {
        Settings::setJson($pdo, 'blufox_sync_backlog', [
            'reason' => $reason,
            'at' => time(),
            'from_ms' => $floorMs,
            'until' => $scanStart,
        ]);
        Settings::log('SYNC_BACKLOG', $reason, ['from_ms' => $floorMs, 'until' => $scanStart]);
    }

    private static function floorMs(PDO $pdo, array $account, array $state, int $now): int
    {
        $recoveryFloor = ($now - Settings::RECOVERY_WINDOW_SECONDS) * 1000;
        $linkedFloor = max(0, $account['linked_at'] - Settings::CLOCK_SKEW_SECONDS) * 1000;
        $floor = $state['cursor_ms'] > 0 ? $state['cursor_ms'] - self::OVERLAP_MS : $linkedFloor;
        try {
            $stmt = $pdo->prepare("SELECT MIN(created_at) FROM card_sms_payment WHERE scope = ? AND state = 'open' AND deposit_id IS NULL");
            $stmt->execute([$account['scope']]);
            $earliest = $stmt->fetchColumn();
            if ($earliest !== false && $earliest !== null && (int) $earliest > 0) {
                $floor = min($floor, ((int) $earliest - Settings::CLOCK_SKEW_SECONDS) * 1000);
            }
        } catch (Throwable $e) {
        }
        return max($floor, $linkedFloor, $recoveryFloor);
    }

    public static function hasOpenInvoices(PDO $pdo): bool
    {
        if (!\Faoxima\Payments\Receipts\Settings::hasSchema($pdo)) {
            return false;
        }
        try {
            $stmt = $pdo->query("SELECT 1 FROM card_sms_payment WHERE scope LIKE 'bf%' AND state IN ('open', 'matched') LIMIT 1");
            return $stmt !== false && $stmt->fetchColumn() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function settleOnly(PDO $pdo, string $image, array $out): array
    {
        $settled = Deposits::settlePending($pdo, null, $image, 100, static function (): bool {
            return method_exists(\Faoxima\Cron\Runtime\CronRuntime::class, 'rx_cron_time_up') && \Faoxima\Cron\Runtime\CronRuntime::rx_cron_time_up();
        });
        $out['processed'] += $settled['processed'];
        try {
            $stuck = $pdo->query("SELECT id_order FROM Payment_report WHERE Payment_Method = 'blufox' AND payment_Status IN ('processing', 'reconciling') ORDER BY id ASC LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $stuck = [];
        }
        foreach ($stuck as $orderId) {
            try {
                \Faoxima\Payments\Receipts\Recovery::recoverOrder($pdo, (string) $orderId, $image);
            } catch (Throwable $e) {
                Settings::log('RECOVER_FAILED', $e->getMessage(), ['id_order' => (string) $orderId]);
            }
        }
        Deposits::recheckHeld($pdo, null, $image);
        ReviewReports::dispatch($pdo);
        try {
            \Faoxima\Payments\Receipts\Recovery::sweep($pdo, 50);
        } catch (Throwable $e) {
        }
        return $out;
    }

    private static function recordFailure(PDO $pdo, string $code): void
    {
        $code = $code === '' ? 'internal_error' : $code;
        $previous = Settings::get($pdo, 'blufox_last_sync_error', '');
        Settings::set($pdo, 'blufox_last_sync_error', $code);
        Settings::set($pdo, 'blufox_last_sync_error_at', (string) time());
        if ($code === 'no_session' || $code === 'login_required') {
            Settings::setAuthState($pdo, 'disconnected');
        } elseif ($code === 'reauth_required') {
            Settings::setAuthState($pdo, 'reauth_required');
        } elseif ($code === 'otp_required') {
            Settings::setAuthState($pdo, 'otp_required');
        }
        $lastAlert = (int) Settings::get($pdo, 'blufox_last_alert_at', '0');
        if ($code !== 'sync_incomplete' && $previous !== $code && time() - $lastAlert >= self::ALERT_COOLDOWN_SECONDS) {
            Settings::set($pdo, 'blufox_last_alert_at', (string) time());
            $lastOk = (int) Settings::get($pdo, 'blufox_last_sync_ok_at', '0');
            self::alert("⚠️ <b>بلو فاکس: خواندن تراکنش‌ها متوقف شد</b>\n\n<blockquote>علت: " . htmlspecialchars(Connection::errorLabel($code), ENT_QUOTES, 'UTF-8') . "</blockquote>\n<blockquote>آخرین همگام‌سازی موفق: " . ($lastOk > 0 ? htmlspecialchars(\Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_clock($lastOk, true), ENT_QUOTES, 'UTF-8') : 'هرگز') . "</blockquote>\nفاکتورهای باز در انتظار می‌مانند و پس از رفع مشکل، واریزها بر اساس زمان بانکی بررسی می‌شوند. از دکمه «🦊 بلو فاکس» در بخش مالی و گزارشات وضعیت را بررسی کنید.");
        }
    }

    private static function recordSuccess(PDO $pdo, int $coveredUntil, int $cursorMs): void
    {
        $previous = Settings::get($pdo, 'blufox_last_sync_error', '');
        $now = time();
        Settings::set($pdo, 'blufox_last_sync_ok_at', (string) $now);
        Settings::set($pdo, 'blufox_last_sync_error', '');
        Settings::setAuthState($pdo, 'connected');
        Settings::set($pdo, 'blufox_covered_until', (string) $coveredUntil);
        if ($cursorMs > (int) Settings::get($pdo, 'blufox_sync_cursor_ms', '0')) {
            Settings::set($pdo, 'blufox_sync_cursor_ms', (string) $cursorMs);
        }
        if ($previous !== '' && $previous !== 'storage_error' && $previous !== 'sync_incomplete') {
            Settings::set($pdo, 'blufox_last_alert_at', '0');
            self::alert("✅ <b>بلو فاکس دوباره متصل شد</b>\n\nخواندن تراکنش‌ها از سر گرفته شد و واریزهای دوره قطعی بر اساس زمان بانکی بررسی می‌شوند.");
        }
    }

    private static function refreshBalance(PDO $pdo, BluClient $client, array $account): void
    {
        $balance = Settings::getJson($pdo, 'blufox_balance');
        if (time() - (int) ($balance['at'] ?? 0) < self::BALANCE_REFRESH_SECONDS) {
            return;
        }
        $res = $client->deposits();
        if (empty($res['ok'])) {
            return;
        }
        foreach ($res['accounts'] as $item) {
            if ($item['deposit_number'] === $account['deposit_number']) {
                Settings::setJson($pdo, 'blufox_balance', [
                    'available_rial' => $item['available_rial'],
                    'current_rial' => $item['current_rial'],
                    'at' => time(),
                ]);
                return;
            }
        }
    }

    private static function alert(string $text): void
    {
        try {
            \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_report($text);
        } catch (Throwable $e) {
            Settings::log('ALERT_FAILED', $e->getMessage());
        }
    }
}
