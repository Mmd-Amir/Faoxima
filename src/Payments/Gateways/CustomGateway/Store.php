<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

use PDO;
use RuntimeException;
use Throwable;

final class Store
{
    public const METHOD = 'customgw';
    public const OPEN_STATES = ['creating', 'uncertain', 'pending'];
    public const RECONCILE_SECONDS = 172800;

    private static $schemaReady = false;

    public static function ddl(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS custom_payment_gateway (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                gateway_key VARCHAR(32) NOT NULL,
                display_name VARCHAR(120) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'draft',
                definition MEDIUMTEXT NOT NULL,
                secrets TEXT NULL,
                config_version INT UNSIGNED NOT NULL DEFAULT 1,
                last_check_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_check_ok TINYINT NULL,
                last_check_message VARCHAR(255) NOT NULL DEFAULT '',
                rl_window INT UNSIGNED NOT NULL DEFAULT 0,
                rl_count INT UNSIGNED NOT NULL DEFAULT 0,
                created_at INT UNSIGNED NOT NULL,
                updated_at INT UNSIGNED NOT NULL,
                UNIQUE KEY uq_cpg_key (gateway_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS custom_payment_attempt (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                id_order VARCHAR(191) NOT NULL,
                id_user VARCHAR(64) NOT NULL,
                gateway_id INT UNSIGNED NOT NULL,
                gateway_key VARCHAR(32) NOT NULL,
                display_name VARCHAR(120) NOT NULL DEFAULT '',
                config_version INT UNSIGNED NOT NULL,
                mode VARCHAR(8) NOT NULL DEFAULT 'live',
                api_origin VARCHAR(300) NOT NULL,
                definition_snapshot MEDIUMTEXT NOT NULL,
                secrets_snapshot TEXT NULL,
                merchant_ref VARCHAR(64) NOT NULL,
                amount_local BIGINT UNSIGNED NOT NULL,
                amount_provider BIGINT UNSIGNED NOT NULL,
                currency VARCHAR(8) NOT NULL DEFAULT '',
                provider_payment_id VARCHAR(191) NULL,
                checkout_url VARCHAR(1000) NULL,
                provider_tx_ref VARCHAR(191) NULL,
                state VARCHAR(16) NOT NULL DEFAULT 'creating',
                remote_status VARCHAR(64) NOT NULL DEFAULT '',
                review_reason VARCHAR(64) NOT NULL DEFAULT '',
                review_notified TINYINT NOT NULL DEFAULT 0,
                last_error VARCHAR(64) NOT NULL DEFAULT '',
                expires_at INT UNSIGNED NOT NULL DEFAULT 0,
                created_at INT UNSIGNED NOT NULL,
                updated_at INT UNSIGNED NOT NULL,
                confirmed_at INT UNSIGNED NOT NULL DEFAULT 0,
                abandoned_at INT UNSIGNED NOT NULL DEFAULT 0,
                webhook_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_checked_at INT UNSIGNED NOT NULL DEFAULT 0,
                next_check_at INT UNSIGNED NOT NULL DEFAULT 0,
                check_attempts INT UNSIGNED NOT NULL DEFAULT 0,
                user_check_at INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY uq_cpa_order (id_order),
                UNIQUE KEY uq_cpa_ref (gateway_id, merchant_ref),
                UNIQUE KEY uq_cpa_pid (gateway_id, provider_payment_id),
                KEY idx_cpa_due (state, next_check_at),
                KEY idx_cpa_user (id_user, state)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS custom_payment_event (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                gateway_id INT UNSIGNED NOT NULL,
                event_key CHAR(64) NOT NULL,
                id_order VARCHAR(191) NOT NULL,
                signed TINYINT NOT NULL DEFAULT 0,
                remote_status VARCHAR(64) NOT NULL DEFAULT '',
                state VARCHAR(16) NOT NULL DEFAULT 'pending',
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                next_attempt_at INT UNSIGNED NOT NULL DEFAULT 0,
                received_at INT UNSIGNED NOT NULL,
                processed_at INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY uq_cpe_key (gateway_id, event_key),
                KEY idx_cpe_due (state, next_attempt_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    public static function ensureSchema($pdo): bool
    {
        if (self::$schemaReady) {
            return true;
        }
        if (!($pdo instanceof PDO) || $pdo->inTransaction()) {
            return false;
        }
        try {
            $pdo->query('SELECT id FROM custom_payment_event LIMIT 0');
            self::$schemaReady = true;
            return true;
        } catch (Throwable $e) {
        }
        try {
            foreach (self::ddl() as $sql) {
                $pdo->exec($sql);
            }
            self::$schemaReady = true;
            return true;
        } catch (Throwable $e) {
            Http::log('CUSTOM_GATEWAY_SCHEMA_FAILED', $e->getMessage());
            return false;
        }
    }

    public static function gateways(PDO $pdo, bool $listable = false): array
    {
        if (!self::ensureSchema($pdo)) {
            return [];
        }
        $stmt = $pdo->query('SELECT * FROM custom_payment_gateway' . ($listable ? " WHERE status IN ('enabled','draft')" : '') . ' ORDER BY id ASC');
        return $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function gateway(PDO $pdo, int $id, bool $forUpdate = false): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM custom_payment_gateway WHERE id = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function gatewayByKey(PDO $pdo, string $key): ?array
    {
        if (!Definition::validKey($key) || !self::ensureSchema($pdo)) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT * FROM custom_payment_gateway WHERE gateway_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function definition(array $row, string $column = 'definition'): ?array
    {
        $decoded = json_decode((string) ($row[$column] ?? ''), true);
        if (!is_array($decoded)) {
            return null;
        }
        unset($decoded['telegram_presentation']);
        return $decoded;
    }

    public static function telegramPresentation(array $gateway): array
    {
        $definition = json_decode((string) ($gateway['definition'] ?? ''), true);
        $settings = $definition['telegram_presentation'] ?? null;
        return is_array($settings) ? $settings : [];
    }

    public static function saveTelegramPresentation(PDO $pdo, int $id, array $settings): void
    {
        $pdo->beginTransaction();
        try {
            $gateway = self::gateway($pdo, $id, true);
            $definition = $gateway !== null ? self::definition($gateway) : null;
            if ($definition === null) {
                throw new RuntimeException('gateway_missing');
            }
            if ($settings !== []) {
                $definition['telegram_presentation'] = $settings;
            }
            $json = json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $stmt = $pdo->prepare('UPDATE custom_payment_gateway SET definition = ? WHERE id = ?');
            $stmt->execute([$json, $id]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function requiresManualDelivery(PDO $pdo, string $orderId): bool
    {
        $attempt = self::attempt($pdo, $orderId);
        return $attempt !== null && !empty((self::definition($attempt, 'definition_snapshot') ?? [])['requires_delivery_report']);
    }

    public static function secrets(array $row, string $column = 'secrets'): array
    {
        return Secrets::open((string) ($row[$column] ?? ''));
    }

    public static function saveGateway(PDO $pdo, ?int $id, array $definition, array $newSecrets): int
    {
        $now = time();
        $pdo->beginTransaction();
        try {
            $current = $id !== null ? self::gateway($pdo, $id, true) : null;
            if ($id !== null && $current === null) {
                throw new RuntimeException('gateway_missing');
            }
            if ($current !== null && (string) $current['gateway_key'] !== (string) $definition['gateway_key']) {
                throw new RuntimeException('gateway_key_changed');
            }
            $presentation = $current !== null ? self::telegramPresentation($current) : [];
            if ($presentation !== []) {
                $definition['telegram_presentation'] = $presentation;
            }
            $json = json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                throw new RuntimeException('definition_encode_failed');
            }
            $secrets = $current !== null ? self::secrets($current) : [];
            foreach ($newSecrets as $name => $value) {
                if ($value !== null) {
                    $secrets[$name] = $value;
                }
            }
            $sealed = $secrets === [] ? null : Secrets::seal($secrets);
            if ($secrets !== [] && $sealed === null) {
                throw new RuntimeException('secret_store_unavailable');
            }
            if ($current === null) {
                $stmt = $pdo->prepare('INSERT INTO custom_payment_gateway (gateway_key, display_name, status, definition, secrets, config_version, created_at, updated_at) VALUES (?, ?, \'draft\', ?, ?, 1, ?, ?)');
                $stmt->execute([$definition['gateway_key'], $definition['name'], $json, $sealed, $now, $now]);
                $id = (int) $pdo->lastInsertId();
            } else {
                $stmt = $pdo->prepare('UPDATE custom_payment_gateway SET display_name = ?, definition = ?, secrets = ?, config_version = config_version + 1, updated_at = ? WHERE id = ?');
                $stmt->execute([$definition['name'], $json, $sealed, $now, $id]);
            }
            $pdo->commit();
            return (int) $id;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function setStatus(PDO $pdo, int $id, string $status, ?array $expected = null): bool
    {
        if (!in_array($status, ['draft', 'enabled', 'disabled'], true)) {
            return false;
        }
        $sql = 'UPDATE custom_payment_gateway SET status = ?, updated_at = ? WHERE id = ?';
        $params = [$status, time(), $id];
        if ($expected !== null) {
            $sql .= ' AND status = ? AND config_version = ?';
            $params[] = (string) $expected['status'];
            $params[] = (int) $expected['config_version'];
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public static function recordCheck(PDO $pdo, int $id, bool $ok, string $message): void
    {
        $stmt = $pdo->prepare('UPDATE custom_payment_gateway SET last_check_at = ?, last_check_ok = ?, last_check_message = ? WHERE id = ?');
        $stmt->execute([time(), $ok ? 1 : 0, mb_substr($message, 0, 250), $id]);
    }

    public static function allowUnsigned(PDO $pdo, int $gatewayId, int $perMinute = 60): bool
    {
        $window = intdiv(time(), 60);
        try {
            $stmt = $pdo->prepare('UPDATE custom_payment_gateway SET rl_count = IF(rl_window = ?, rl_count + 1, 1), rl_window = ? WHERE id = ? AND (rl_window <> ? OR rl_count < ?)');
            $stmt->execute([$window, $window, $gatewayId, $window, $perMinute]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function attempt(PDO $pdo, string $orderId, bool $forUpdate = false): ?array
    {
        if ($orderId === '' || !self::ensureSchema($pdo)) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT * FROM custom_payment_attempt WHERE id_order = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function attemptByReference(PDO $pdo, int $gatewayId, string $paymentId, string $merchantRef): ?array
    {
        if ($paymentId !== '') {
            $stmt = $pdo->prepare('SELECT * FROM custom_payment_attempt WHERE gateway_id = ? AND provider_payment_id = ? LIMIT 1');
            $stmt->execute([$gatewayId, $paymentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }
        if ($merchantRef !== '') {
            $stmt = $pdo->prepare('SELECT * FROM custom_payment_attempt WHERE gateway_id = ? AND merchant_ref = ? LIMIT 1');
            $stmt->execute([$gatewayId, $merchantRef]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }
        return null;
    }

    public static function insertAttempt(PDO $pdo, array $values): bool
    {
        $columns = array_keys($values);
        $stmt = $pdo->prepare('INSERT INTO custom_payment_attempt (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
        return $stmt->execute(array_values($values)) && $stmt->rowCount() === 1;
    }

    public static function updateAttempt(PDO $pdo, string $orderId, array $columns, ?array $onlyStates = null): int
    {
        $sets = [];
        $params = [];
        foreach ($columns as $name => $value) {
            $name = preg_replace('/[^a-z_]/', '', (string) $name);
            if ($name === '') {
                continue;
            }
            $sets[] = '`' . $name . '` = ?';
            $params[] = $value;
        }
        if ($sets === []) {
            return 0;
        }
        $sets[] = 'updated_at = ?';
        $params[] = time();
        $params[] = $orderId;
        $sql = 'UPDATE custom_payment_attempt SET ' . implode(', ', $sets) . ' WHERE id_order = ?';
        if ($onlyStates !== null && $onlyStates !== []) {
            $sql .= ' AND state IN (' . implode(',', array_fill(0, count($onlyStates), '?')) . ')';
            $params = array_merge($params, array_values($onlyStates));
        }
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (Throwable $e) {
            Http::log('CUSTOM_GATEWAY_ATTEMPT_UPDATE_FAILED', $e->getMessage(), ['order_id' => $orderId]);
            return 0;
        }
    }

    public static function openForUser(PDO $pdo, string $userId): ?array
    {
        if (!self::ensureSchema($pdo)) {
            return null;
        }
        $stmt = $pdo->prepare(
            "SELECT a.* FROM custom_payment_attempt a
               INNER JOIN Payment_report p ON p.id_order = a.id_order
              WHERE a.id_user = ? AND a.state IN ('creating','uncertain','pending') AND a.abandoned_at = 0
                AND p.payment_Status IN ('Unpaid','pending','waiting') AND COALESCE(p.direct_payment_done, 0) = 0
                AND a.created_at >= ?
              ORDER BY a.id DESC LIMIT 1"
        );
        $stmt->execute([$userId, time() - 86400]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function report(PDO $pdo, string $orderId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? AND Payment_Method = ? LIMIT 1');
        $stmt->execute([$orderId, self::METHOD]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function abandonedAt($pdo, string $orderId): int
    {
        if (!($pdo instanceof PDO)) {
            return 0;
        }
        try {
            $stmt = $pdo->prepare('SELECT abandoned_at FROM custom_payment_attempt WHERE id_order = ? LIMIT 1');
            $stmt->execute([$orderId]);
            return (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function recordEvent(PDO $pdo, int $gatewayId, string $eventKey, string $orderId, bool $signed, string $remoteStatus): bool
    {
        $stmt = $pdo->prepare('INSERT IGNORE INTO custom_payment_event (gateway_id, event_key, id_order, signed, remote_status, state, attempts, next_attempt_at, received_at) VALUES (?, ?, ?, ?, ?, \'pending\', 0, 0, ?)');
        $stmt->execute([$gatewayId, $eventKey, $orderId, $signed ? 1 : 0, mb_substr($remoteStatus, 0, 64), time()]);
        return $stmt->rowCount() === 1;
    }

    public static function finishEvent(PDO $pdo, int $gatewayId, string $eventKey, string $state, int $retryIn = 0): void
    {
        if ($state === 'retry') {
            $stmt = $pdo->prepare('UPDATE custom_payment_event SET state = IF(attempts >= 11, \'failed\', \'retry\'), attempts = attempts + 1, next_attempt_at = ? WHERE gateway_id = ? AND event_key = ?');
            $stmt->execute([time() + max(30, $retryIn), $gatewayId, $eventKey]);
            return;
        }
        $stmt = $pdo->prepare('UPDATE custom_payment_event SET state = ?, processed_at = ? WHERE gateway_id = ? AND event_key = ?');
        $stmt->execute([$state, time(), $gatewayId, $eventKey]);
    }

    public static function dueEvents(PDO $pdo, int $limit): array
    {
        $stmt = $pdo->prepare("SELECT gateway_id, event_key, id_order FROM custom_payment_event WHERE state IN ('pending','retry') AND next_attempt_at <= ? AND received_at >= ? ORDER BY id ASC LIMIT " . max(1, min(100, $limit)));
        $stmt->execute([time(), time() - self::RECONCILE_SECONDS]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function hasWork(PDO $pdo): ?bool
    {
        try {
            $pdo->query('SELECT id FROM custom_payment_attempt LIMIT 0');
        } catch (Throwable $e) {
            return false;
        }
        try {
            $now = time();
            $stmt = $pdo->prepare(
                "SELECT 1 FROM custom_payment_attempt
                  WHERE created_at >= ? AND (
                        (state IN ('creating','uncertain','pending') AND next_check_at <= ?)
                     OR (state = 'confirmed' AND confirmed_at >= ? AND NOT EXISTS (
                            SELECT 1 FROM Payment_report p WHERE p.id_order = custom_payment_attempt.id_order AND p.payment_Status = 'paid'))
                  ) LIMIT 1"
            );
            $stmt->execute([$now - self::RECONCILE_SECONDS, $now, $now - self::RECONCILE_SECONDS]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
            $events = $pdo->prepare("SELECT 1 FROM custom_payment_event WHERE state IN ('pending','retry') AND next_attempt_at <= ? AND received_at >= ? LIMIT 1");
            $events->execute([$now, $now - self::RECONCILE_SECONDS]);
            return $events->fetchColumn() !== false;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function cronEligible(PDO $pdo): ?bool
    {
        try {
            $pdo->query('SELECT id FROM custom_payment_gateway LIMIT 0');
        } catch (Throwable $e) {
            return false;
        }
        try {
            $stmt = $pdo->query("SELECT 1 FROM custom_payment_gateway WHERE status = 'enabled' LIMIT 1");
            if ($stmt !== false && $stmt->fetchColumn() !== false) {
                return true;
            }
            $open = $pdo->prepare("SELECT 1 FROM custom_payment_attempt WHERE created_at >= ? AND state IN ('creating','uncertain','pending','confirmed') LIMIT 1");
            $open->execute([time() - self::RECONCILE_SECONDS]);
            return $open->fetchColumn() !== false;
        } catch (Throwable $e) {
            return null;
        }
    }
}
