<?php

namespace Faoxima\Services\Delivery;

use Faoxima\Cron\Runtime\CronRuntime;
use Faoxima\Telegram\Support\MessageTemplates;
use ManagePanel;
use PDO;
use RuntimeException;
use Throwable;

final class AutoFileQueue
{
    private const FAST_JOB_LIMIT = 3;
    private const FAST_RETRY_MAX_SECONDS = 3;

    public static function hasEnabledPanel(PDO $pdo): ?bool
    {
        try {
            $stmt = $pdo->query("SELECT 1 FROM marzban_panel WHERE auto_file = 'onautofile' AND COALESCE(type, '') <> 'Manualsale' LIMIT 1");
            return $stmt === false ? null : $stmt->fetchColumn() !== false;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function enqueue(PDO $pdo, array $panel, string $invoice, string $user): ?bool
    {
        if ($invoice === '' || $user === '' || ($panel['type'] ?? '') === 'Manualsale' || ($panel['auto_file'] ?? '') !== 'onautofile') {
            return null;
        }
        try {
            $statement = $pdo->prepare("INSERT INTO auto_file_delivery_queue (id_invoice, id_user, next_attempt_at)
                VALUES (?, ?, UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE next_attempt_at = auto_file_delivery_queue.next_attempt_at");
            if (!$statement->execute([$invoice, $user])) {
                throw new RuntimeException('Could not enqueue file delivery');
            }
            if (($panel['type'] ?? '') === 'connector') {
                self::scheduleAfterResponse($pdo, $invoice, $user);
            }
            return true;
        } catch (Throwable $e) {
            error_log('rxAutoFileDelivery invoice=' . $invoice . ' stage=enqueue category=' . get_class($e));
            return false;
        }
    }

    public static function drain(PDO $pdo, ManagePanel $panels): void
    {
        self::drainDue($pdo, $panels);
    }

    private static function scheduleAfterResponse(PDO $pdo, string $invoice, string $user): void
    {
        static $scheduled = [];
        if (PHP_SAPI === 'cli'
            || (!function_exists('fastcgi_finish_request') && !function_exists('litespeed_finish_request'))) {
            return;
        }
        $connection = spl_object_id($pdo);
        $key = $invoice . '|' . $user;
        if (isset($scheduled[$connection])) {
            if (count($scheduled[$connection]) < self::FAST_JOB_LIMIT) {
                $scheduled[$connection][$key] = [$invoice, $user];
            }
            return;
        }
        $scheduled[$connection] = [$key => [$invoice, $user]];
        register_shutdown_function(static function () use ($pdo, $connection, &$scheduled): void {
            $previousPdo = $GLOBALS['pdo'] ?? null;
            $previousAbort = ignore_user_abort(true);
            try {
                if ($pdo->inTransaction()) {
                    return;
                }
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                if (empty($GLOBALS['rxWebhookResponseFinished'])) {
                    $finished = function_exists('fastcgi_finish_request') ? fastcgi_finish_request() : litespeed_finish_request();
                    if ($finished !== true) {
                        return;
                    }
                }
                $GLOBALS['pdo'] = $pdo;
                $panels = new ManagePanel();
                $deadline = microtime(true) + 8;
                $retries = [];
                foreach ($scheduled[$connection] as $job) {
                    if (microtime(true) >= $deadline) {
                        break;
                    }
                    $delay = self::drainDue($pdo, $panels, $job);
                    if ($delay !== null && $delay <= self::FAST_RETRY_MAX_SECONDS) {
                        $retries[] = [microtime(true) + $delay, $job];
                    }
                }
                foreach ($retries as [$due, $job]) {
                    if (max($due, microtime(true)) >= $deadline) {
                        break;
                    }
                    $wait = $due - microtime(true);
                    if ($wait > 0) {
                        usleep((int) ceil($wait * 1000000));
                    }
                    self::drainDue($pdo, $panels, $job);
                }
            } catch (Throwable $e) {
                error_log('rxAutoFileDelivery stage=after_response category=' . get_class($e));
            } finally {
                $GLOBALS['pdo'] = $previousPdo;
                ignore_user_abort((bool) $previousAbort);
            }
        });
    }

    private static function drainDue(PDO $pdo, ManagePanel $panels, ?array $only = null): ?int
    {
        $lockName = 'rxafq:' . substr(hash('sha256', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 56);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        $acquired = (string) $lock->fetchColumn() === '1';
        $lock->closeCursor();
        if (!$acquired) {
            return $only === null ? null : 1;
        }

        try {
            if ($pdo->query('SELECT 1 FROM auto_file_delivery_queue WHERE blocked_until > UNIX_TIMESTAMP() LIMIT 1')->fetchColumn()) {
                return null;
            }
            $query = "SELECT id_invoice, id_user, attempts FROM auto_file_delivery_queue
                WHERE status = 'pending' AND next_attempt_at <= UNIX_TIMESTAMP()";
            if ($only === null) {
                $rows = $pdo->query($query . ' ORDER BY next_attempt_at, id_invoice LIMIT 10')->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $statement = $pdo->prepare($query . ' AND id_invoice = ? AND id_user = ? AND attempts = 0 LIMIT 1');
                $statement->execute($only);
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
                $statement->closeCursor();
            }
            foreach ($rows as $job) {
                if (CronRuntime::rx_cron_time_up()) {
                    break;
                }
                $attempt = (int) $job['attempts'] + 1;
                $delay = min(3600, 60 * (2 ** min(6, $attempt - 1)));
                $blockedUntil = 0;
                $panelWait = null;
                try {
                    $status = self::deliver($pdo, $panels, $job, $panelWait);
                } catch (AutoFileRateLimit $e) {
                    $status = 'pending';
                    $delay = max($delay, $e->seconds);
                    $blockedUntil = time() + $e->seconds;
                } catch (Throwable $e) {
                    $status = 'pending';
                    error_log('rxAutoFileDelivery invoice=' . $job['id_invoice'] . ' stage=worker category=' . get_class($e));
                }
                if ($only !== null && $status === 'pending' && $blockedUntil === 0) {
                    if ($panelWait !== null) {
                        $retry = $pdo->prepare("UPDATE auto_file_delivery_queue SET next_attempt_at = UNIX_TIMESTAMP() + ?
                            WHERE id_invoice = ? AND id_user = ? AND status = 'pending'");
                        $retry->execute([$panelWait, $job['id_invoice'], $job['id_user']]);
                    }
                    return $panelWait;
                }
                $delay = max($delay, $panelWait ?? 0);
                if ($status === 'pending' && $attempt >= 10 && $blockedUntil === 0) {
                    $status = 'failed';
                }
                $update = $pdo->prepare('UPDATE auto_file_delivery_queue
                    SET status = ?, attempts = ?, next_attempt_at = ?, blocked_until = ?
                    WHERE id_invoice = ? AND id_user = ?');
                if (!$update->execute([$status, $blockedUntil > 0 ? (int) $job['attempts'] : $attempt,
                    $status === 'pending' ? time() + $delay : 0, $blockedUntil, $job['id_invoice'], $job['id_user']])) {
                    throw new RuntimeException('Could not save file delivery queue state');
                }
                if ($status === 'failed' || $status === 'unknown') {
                    error_log('rxAutoFileDelivery invoice=' . $job['id_invoice'] . ' stage=worker category=' . $status);
                    try {
                        $notice = $status === 'unknown' ? 'service_files_pending_retry' : 'service_files_incomplete_contact_support';
                        if ($status === 'failed') {
                            \Faoxima\Telegram\Media\EventMedia::notify(\Faoxima\Telegram\Media\EventMedia::DELIVERY_FAILED, $job['id_user'], $job['id_invoice']);
                        }
                        sendmessage($job['id_user'], MessageTemplates::get($notice), null, 'HTML');
                    } catch (Throwable $e) {
                        error_log('rxAutoFileDelivery invoice=' . $job['id_invoice'] . ' stage=notice category=' . get_class($e));
                    }
                }
                if ($blockedUntil > 0) {
                    break;
                }
            }
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
            $release->closeCursor();
        }
        return null;
    }

    private static function deliver(PDO $pdo, ManagePanel $panels, array $job, ?int &$panelWait): string
    {
        $read = $pdo->prepare('SELECT username, Service_location, Status, user_info FROM invoice
            WHERE id_invoice = ? AND id_user = ? LIMIT 1');
        $read->execute([$job['id_invoice'], $job['id_user']]);
        $invoice = $read->fetch(PDO::FETCH_ASSOC);
        if ($invoice && $invoice['Status'] === 'processing') {
            return 'pending';
        }
        if (!$invoice || !in_array($invoice['Status'], ['active', 'sendedwarn', 'send_on_hold'], true)) {
            return 'skipped';
        }
        $panel = ServiceDelivery::rxAutoFilePanelRow($invoice['Service_location']);
        if (!$panel) {
            return 'pending';
        }
        if (($panel['type'] ?? '') === 'Manualsale' || ($panel['auto_file'] ?? '') !== 'onautofile') {
            return 'skipped';
        }
        $saved = json_decode((string) $invoice['user_info'], true);
        if (!is_array($saved) || ($saved['username'] ?? null) !== $invoice['username']) {
            $saved = [];
        }
        $configs = $saved['configs'] ?? $saved['links'] ?? [];
        $link = (string) ($saved['subscription_url'] ?? '');
        $type = $panel['type'] ?? '';
        if (!in_array($type, ['jovadpanel', 'connector'], true) && ($type === 'WGDashboard' ? $link === '' : empty($configs))) {
            $remote = $panels->DataUser($invoice['Service_location'], $invoice['username']);
            if (!is_array($remote) || empty($remote['username'])) {
                return 'pending';
            }
            $configs = $remote['configs'] ?? $remote['links'] ?? $configs;
            $link = (string) ($remote['subscription_url'] ?? $link);
        }
        $result = ServiceDelivery::rxAutoDeliverPurchaseFiles($panel, $configs, $link, $invoice['username'],
            $job['id_user'], $job['id_invoice'], $pdo);
        if (isset($result['panel_files_pending_after']) && empty($result['unknown']) && empty($result['failed'])) {
            $panelWait = max(1, (int) $result['panel_files_pending_after']);
        }
        if (!empty($result['retry']) || (empty($result['ok']) && empty($result['total']))) {
            return 'pending';
        }
        if (!empty($result['unknown'])) {
            return 'unknown';
        }
        if (!empty($result['failed'])) {
            return 'failed';
        }
        return empty($result['sent']) ? 'skipped' : 'sent';
    }
}
