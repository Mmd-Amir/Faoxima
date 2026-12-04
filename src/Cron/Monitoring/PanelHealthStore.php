<?php

namespace Faoxima\Cron\Monitoring;

use PDO;
use Throwable;

final class PanelHealthStore
{
    public const CREDENTIAL_REVERIFY_SECONDS = 21600;
    public const CONFIRMATION_STREAK = 2;

    public static function ensureTable(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS panel_health_state (
                panel_id INT UNSIGNED NOT NULL,
                panel_name VARCHAR(255) NOT NULL DEFAULT '',
                panel_type VARCHAR(40) NOT NULL DEFAULT '',
                config_hash CHAR(64) NOT NULL DEFAULT '',
                status VARCHAR(16) NOT NULL DEFAULT 'unknown',
                category VARCHAR(32) NOT NULL DEFAULT '',
                detail VARCHAR(255) NOT NULL DEFAULT '',
                http_status SMALLINT UNSIGNED NULL DEFAULT NULL,
                duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
                timeout_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                started_at INT UNSIGNED NOT NULL DEFAULT 0,
                checked_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_ok_at INT UNSIGNED NOT NULL DEFAULT 0,
                failure_since INT UNSIGNED NOT NULL DEFAULT 0,
                failure_streak INT UNSIGNED NOT NULL DEFAULT 0,
                cred_hash CHAR(64) NOT NULL DEFAULT '',
                cred_verified_at INT UNSIGNED NOT NULL DEFAULT 0,
                notified_category VARCHAR(32) NOT NULL DEFAULT '',
                notified_at INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (panel_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            return $ready = true;
        } catch (Throwable $e) {
            error_log('[panel_health] ensureTable: ' . $e->getMessage());
            return $ready = false;
        }
    }

    public static function registeredPanels(PDO $pdo): array
    {
        $stmt = false;
        try {
            $stmt = $pdo->query("SELECT * FROM marzban_panel WHERE name_panel IS NOT NULL AND name_panel <> '' ORDER BY (position = 0) ASC, position ASC, id ASC");
        } catch (Throwable $e) {
            $stmt = false;
        }
        if ($stmt === false) {
            $stmt = $pdo->query("SELECT * FROM marzban_panel WHERE name_panel IS NOT NULL AND name_panel <> '' ORDER BY id ASC");
        }
        $panels = [];
        if ($stmt === false) {
            return $panels;
        }
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $name = trim((string) ($row['name_panel'] ?? ''));
            if ($name === '' || $name[0] === '{' || $name[0] === '[') {
                continue;
            }
            $panels[(int) $row['id']] = $row;
        }
        return $panels;
    }

    public static function findPanel(PDO $pdo, int $panelId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM marzban_panel WHERE id = ? LIMIT 1');
        $stmt->execute([$panelId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function loadStates(PDO $pdo): array
    {
        $states = [];
        $stmt = $pdo->query('SELECT * FROM panel_health_state');
        if ($stmt === false) {
            return $states;
        }
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $states[(int) $row['panel_id']] = $row;
        }
        return $states;
    }

    public static function loadState(PDO $pdo, int $panelId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM panel_health_state WHERE panel_id = ? LIMIT 1');
        $stmt->execute([$panelId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function purgeDeleted(PDO $pdo): void
    {
        try {
            $pdo->exec('DELETE FROM panel_health_state WHERE panel_id NOT IN (SELECT id FROM marzban_panel)');
        } catch (Throwable $e) {
            error_log('[panel_health] purgeDeleted: ' . $e->getMessage());
        }
    }

    public static function configHash(array $panel): string
    {
        $parts = [];
        foreach (['type', 'url_panel', 'username_panel', 'password_panel', 'api_key', 'pasarguard_auth_mode', 'xui_api_token', 'xui_api_mode', 'remna_api_token', 'inboundid', 'version_panel', 'guard_version'] as $field) {
            $parts[] = $field . '=' . trim((string) ($panel[$field] ?? ''));
        }
        return hash_hmac('sha256', implode("\n", $parts), 'faoxima-panel-health|' . (int) ($panel['id'] ?? 0));
    }

    public static function needsCredentialCheck(?array $state, string $hash, int $now): bool
    {
        if ($state === null) {
            return true;
        }
        if ((string) ($state['cred_hash'] ?? '') !== $hash) {
            return true;
        }
        return $now - (int) ($state['cred_verified_at'] ?? 0) >= self::CREDENTIAL_REVERIFY_SECONDS;
    }

    public static function record(PDO $pdo, array $panel, string $hash, array $result, int $startedAt, int $finishedAt, int $timeoutSeconds, string $legacyNotified = ''): array
    {
        $panelId = (int) ($panel['id'] ?? 0);
        $status = (string) ($result['status'] ?? '');
        if ($panelId <= 0 || $status === 'skipped') {
            return ['applied' => false, 'reason' => 'skipped'];
        }
        $inTransaction = false;
        try {
            $pdo->beginTransaction();
            $inTransaction = true;
            $pdo->prepare('INSERT IGNORE INTO panel_health_state (panel_id, panel_name, panel_type) VALUES (?, ?, ?)')
                ->execute([$panelId, mb_substr((string) ($panel['name_panel'] ?? ''), 0, 255), mb_substr((string) ($panel['type'] ?? ''), 0, 40)]);
            $stmt = $pdo->prepare('SELECT * FROM panel_health_state WHERE panel_id = ? FOR UPDATE');
            $stmt->execute([$panelId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $pdo->rollBack();
                return ['applied' => false, 'reason' => 'error'];
            }
            $live = self::findPanel($pdo, $panelId);
            if ($live === null) {
                $pdo->rollBack();
                return ['applied' => false, 'reason' => 'deleted'];
            }
            if (!hash_equals($hash, self::configHash($live))) {
                $pdo->rollBack();
                return ['applied' => false, 'reason' => 'stale_config'];
            }
            if ((int) $row['started_at'] > $startedAt) {
                $pdo->rollBack();
                return ['applied' => false, 'reason' => 'superseded'];
            }

            $previousStatus = (string) $row['status'];
            $notified = (string) $row['notified_category'];
            if ((int) $row['checked_at'] === 0 && $notified === '' && $legacyNotified !== '') {
                $notified = $legacyNotified;
            }
            $category = (string) ($result['category'] ?? '');
            $lastOkAt = (int) $row['last_ok_at'];
            $failureSince = (int) $row['failure_since'];
            $streak = (int) $row['failure_streak'];
            $notifiedAt = (int) $row['notified_at'];
            $event = null;

            if ($status === 'ok') {
                $lastOkAt = $finishedAt;
                $failureSince = 0;
                $streak = 0;
                if ($notified !== '') {
                    $event = 'recovery';
                    $notifiedAt = $finishedAt;
                }
                $previousNotified = $notified;
                $notified = '';
            } elseif ($status === 'failed') {
                if ($previousStatus === 'failed' && $failureSince > 0) {
                    $streak++;
                } else {
                    $streak = 1;
                    $failureSince = $finishedAt;
                }
                $previousNotified = $notified;
                $confirmed = PanelHealthCheck::isDeterministic($category) || $streak >= self::CONFIRMATION_STREAK;
                if ($confirmed && $notified !== $category) {
                    $event = 'alert';
                    $notified = $category;
                    $notifiedAt = $finishedAt;
                }
            } else {
                $previousNotified = $notified;
                $failureSince = 0;
                $streak = 0;
                $notified = '';
            }

            $credHash = (string) $row['cred_hash'];
            $credVerifiedAt = (int) $row['cred_verified_at'];
            if (!empty($result['cred_verified'])) {
                $credHash = $hash;
                $credVerifiedAt = $finishedAt;
            }
            $detail = mb_substr((string) ($result['detail'] ?? ''), 0, 250);
            $http = isset($result['http']) && $result['http'] !== null ? (int) $result['http'] : null;

            $pdo->prepare('UPDATE panel_health_state SET panel_name = ?, panel_type = ?, config_hash = ?, status = ?, category = ?, detail = ?, http_status = ?, duration_ms = ?, timeout_seconds = ?, started_at = ?, checked_at = ?, last_ok_at = ?, failure_since = ?, failure_streak = ?, cred_hash = ?, cred_verified_at = ?, notified_category = ?, notified_at = ? WHERE panel_id = ?')
                ->execute([
                    mb_substr((string) ($live['name_panel'] ?? ''), 0, 255),
                    mb_substr((string) ($live['type'] ?? ''), 0, 40),
                    $hash,
                    $status,
                    mb_substr($category, 0, 32),
                    $detail,
                    $http,
                    max(0, (int) ($result['duration_ms'] ?? 0)),
                    max(0, min(65535, $timeoutSeconds)),
                    $startedAt,
                    $finishedAt,
                    $lastOkAt,
                    $failureSince,
                    $streak,
                    $credHash,
                    $credVerifiedAt,
                    $notified,
                    $notifiedAt,
                    $panelId,
                ]);
            $pdo->commit();
            $inTransaction = false;
            return [
                'applied' => true,
                'event' => $event,
                'category' => $category,
                'previous_notified' => $previousNotified,
                'detail' => $detail,
                'failure_since' => $failureSince,
                'panel_name' => (string) ($live['name_panel'] ?? ''),
            ];
        } catch (Throwable $e) {
            if ($inTransaction) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $ignored) {
                }
            }
            error_log('[panel_health] record: ' . get_class($e));
            return ['applied' => false, 'reason' => 'error'];
        }
    }
}
