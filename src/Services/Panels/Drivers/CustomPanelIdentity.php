<?php

namespace Faoxima\Services\Panels\Drivers;

use PDO;

final class CustomPanelIdentity
{
    public function __construct(private PDO $pdo, private string $panelCode, private int $retention)
    {
    }

    public static function ensureSchema(PDO $pdo): void
    {
        try {
            $pdo->query('SELECT code_panel, service_id, remote_id, request_hash, expected, reserved_at, confirmed_at FROM panel_custom_api_ids LIMIT 0');
        } catch (\PDOException $exception) {
            if ($exception->getCode() !== '42S02') {
                throw $exception;
            }
            $pdo->exec('CREATE TABLE IF NOT EXISTS panel_custom_api_ids (
            code_panel VARCHAR(100) NOT NULL,
            service_id CHAR(36) NOT NULL,
            remote_id VARBINARY(120) NULL,
            request_hash CHAR(64) NOT NULL,
            expected TEXT NOT NULL,
            reserved_at BIGINT UNSIGNED NOT NULL,
            confirmed_at BIGINT UNSIGNED NULL,
            PRIMARY KEY (code_panel, service_id),
            UNIQUE KEY uq_custom_remote (code_panel, remote_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
    }

    public function find(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT remote_id, request_hash, expected, reserved_at, confirmed_at FROM panel_custom_api_ids WHERE code_panel = ? AND service_id = ?');
        $stmt->execute([$this->panelCode, $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function reserve(string $id, array $body, array $expected): bool
    {
        $hash = hash('sha256', json_encode($body, JSON_THROW_ON_ERROR));
        $now = time();
        $stmt = $this->pdo->prepare('INSERT INTO panel_custom_api_ids (code_panel, service_id, request_hash, expected, reserved_at)
            VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE reserved_at = reserved_at');
        $stmt->execute([$this->panelCode, $id, $hash, json_encode($expected, JSON_THROW_ON_ERROR), $now]);
        $row = $this->find($id);
        return $row !== null && $row['remote_id'] === null && hash_equals($row['request_hash'], $hash)
            // Do not write after the upstream's documented idempotency-key retention window.
            && $now < (int) $row['reserved_at'] + $this->retention;
    }

    public function bind(string $localId, string $remoteId): bool
    {
        $stmt = $this->pdo->prepare('UPDATE panel_custom_api_ids SET remote_id = ? WHERE code_panel = ? AND service_id = ? AND remote_id IS NULL');
        $stmt->execute([$remoteId, $this->panelCode, $localId]);
        return ($this->find($localId)['remote_id'] ?? null) === $remoteId;
    }

    public function confirm(string $localId): void
    {
        $stmt = $this->pdo->prepare('UPDATE panel_custom_api_ids SET confirmed_at = ? WHERE code_panel = ? AND service_id = ? AND confirmed_at IS NULL');
        $stmt->execute([time(), $this->panelCode, $localId]);
    }

    public static function safeId(mixed $value): ?string
    {
        if (is_int($value) && $value >= 0) {
            $value = (string) $value;
        }
        return is_string($value) && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,119}$/D', $value) ? $value : null;
    }
}
