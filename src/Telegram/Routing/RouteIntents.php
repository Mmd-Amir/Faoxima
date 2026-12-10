<?php

namespace Faoxima\Telegram\Routing;

use PDO;
use Throwable;

final class RouteIntents
{
    public const PENDING = 'pending';
    public const CATALOG = 'catalog';

    private const TTL = [self::PENDING => 7200, self::CATALOG => 900];

    public static function begin(PDO $pdo, $userId, string $kind, string $payload, string $stage = '', array $extra = [], ?int $ttl = null): ?string
    {
        if (!isset(self::TTL[$kind])) {
            return null;
        }
        try {
            $ref = bin2hex(random_bytes(4));
            $now = time();
            $stmt = $pdo->prepare(
                'INSERT INTO route_intent (id_user, kind, ref, payload, stage, extra, created_at, expires_at)'
                . ' VALUES (:user, :kind, :ref, :payload, :stage, :extra, :created, :expires)'
                . ' ON DUPLICATE KEY UPDATE ref = VALUES(ref), payload = VALUES(payload), stage = VALUES(stage),'
                . ' extra = VALUES(extra), created_at = VALUES(created_at), expires_at = VALUES(expires_at)'
            );
            $stmt->execute([
                ':user' => (string) $userId,
                ':kind' => $kind,
                ':ref' => $ref,
                ':payload' => $payload,
                ':stage' => $stage,
                ':extra' => (string) json_encode($extra, JSON_UNESCAPED_UNICODE),
                ':created' => $now,
                ':expires' => $now + ($ttl ?? self::TTL[$kind]),
            ]);
            return $ref;
        } catch (Throwable $e) {
            error_log('[route_intent] begin: ' . $e->getMessage());
            return null;
        }
    }

    public static function find(PDO $pdo, $userId, string $kind, bool $includeExpired = false): ?array
    {
        if (!isset(self::TTL[$kind])) {
            return null;
        }
        try {
            $stmt = $pdo->prepare('SELECT ref, payload, stage, extra, expires_at FROM route_intent WHERE id_user = :user AND kind = :kind LIMIT 1');
            $stmt->execute([':user' => (string) $userId, ':kind' => $kind]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        } catch (Throwable $e) {
            return null;
        }
        if (!is_array($row)) {
            return null;
        }
        $expired = (int) $row['expires_at'] < time();
        if ($expired && !$includeExpired) {
            return null;
        }
        $extra = json_decode((string) $row['extra'], true);
        return [
            'expired' => $expired,
            'ref' => (string) $row['ref'],
            'payload' => (string) $row['payload'],
            'stage' => (string) $row['stage'],
            'extra' => is_array($extra) ? $extra : [],
        ];
    }

    public static function advance(PDO $pdo, $userId, string $kind, string $ref, string $fromStage, string $toStage): bool
    {
        try {
            $stmt = $pdo->prepare(
                'UPDATE route_intent SET stage = :to_stage WHERE id_user = :user AND kind = :kind AND ref = :ref'
                . ' AND stage = :from_stage AND expires_at >= :now'
            );
            $stmt->execute([':to_stage' => $toStage, ':user' => (string) $userId, ':kind' => $kind, ':ref' => $ref, ':from_stage' => $fromStage, ':now' => time()]);
            return $stmt->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('[route_intent] advance: ' . $e->getMessage());
            return false;
        }
    }

    public static function consume(PDO $pdo, $userId, string $kind, string $ref, ?string $stage = null): bool
    {
        try {
            $sql = 'DELETE FROM route_intent WHERE id_user = :user AND kind = :kind AND ref = :ref AND expires_at >= :now';
            $params = [':user' => (string) $userId, ':kind' => $kind, ':ref' => $ref, ':now' => time()];
            if ($stage !== null) {
                $sql .= ' AND stage = :stage';
                $params[':stage'] = $stage;
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('[route_intent] consume: ' . $e->getMessage());
            return false;
        }
    }

    public static function release(PDO $pdo, $userId, string $kind, string $ref): bool
    {
        try {
            $stmt = $pdo->prepare('DELETE FROM route_intent WHERE id_user = :user AND kind = :kind AND ref = :ref');
            $stmt->execute([':user' => (string) $userId, ':kind' => $kind, ':ref' => $ref]);
            return $stmt->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('[route_intent] release: ' . $e->getMessage());
            return false;
        }
    }

    public static function route(PDO $pdo, ?array $intent): ?array
    {
        return $intent === null ? null : (DeepLinkEntry::classify($pdo, $intent['payload'])['route'] ?? null);
    }
}
