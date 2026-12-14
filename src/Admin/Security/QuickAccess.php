<?php

declare(strict_types=1);

namespace Faoxima\Admin\Security;

use PDO;
use Throwable;

final class QuickAccess
{
    public const LINK_TTL = 120;
    public const LAUNCH_MAX_AGE = 300;
    public const ROLES = ['administrator'];

    private const KIND_LINK = 'link';
    private const KIND_LAUNCH = 'launch';
    private const RETENTION = 86400;
    private const TOKEN_PATTERN = '/\A[A-Za-z0-9_-]{43}\z/';

    private static bool $schemaReady = false;

    public static function ensureSchema(PDO $pdo): bool
    {
        if (self::$schemaReady) {
            return true;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS admin_quick_access (
                token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                kind VARCHAR(16) NOT NULL,
                id_admin VARCHAR(64) NOT NULL,
                created_at INT UNSIGNED NOT NULL,
                expires_at INT UNSIGNED NOT NULL,
                used_at INT UNSIGNED NULL,
                KEY idx_aqa_admin (id_admin, kind, used_at),
                KEY idx_aqa_expires (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            return false;
        }
        self::$schemaReady = true;
        return true;
    }

    public static function eligibleAdmin(PDO $pdo, mixed $telegramId, int|string|null $installationOwner): ?array
    {
        $id = is_int($telegramId) ? (string) $telegramId : (is_string($telegramId) ? trim($telegramId) : '');
        if ($id === '' || !ctype_digit($id)) {
            return null;
        }
        try {
            $stmt = $pdo->prepare("SELECT * FROM admin WHERE id_admin = :id LIMIT 1");
            $stmt->execute([':id' => $id]);
            $admin = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($admin) || (string) ($admin['id_admin'] ?? '') !== $id) {
                return null;
            }
            $username = (string) ($admin['username'] ?? '');
            if (trim($username) === '' || !WebAccess::allowsRole($admin, self::ROLES, $installationOwner)) {
                return null;
            }
            $owners = $pdo->prepare("SELECT id_admin FROM admin WHERE username = :username LIMIT 2");
            $owners->execute([':username' => $username]);
            $ownerIds = $owners->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return null;
        }
        if (!is_array($ownerIds) || count($ownerIds) !== 1 || (string) $ownerIds[0] !== $id) {
            return null;
        }
        return $admin;
    }

    public static function issueLink(PDO $pdo, string $adminId): ?string
    {
        if ($adminId === '' || $pdo->inTransaction() || !self::ensureSchema($pdo)) {
            return null;
        }
        $lockName = null;
        try {
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            self::purge($pdo, time());
            $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
            $accountLock = hash('sha256', $database . ':faoxima:admin_quick_access:' . $adminId);
            $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $lock->execute([$accountLock]);
            if ((string) $lock->fetchColumn() !== '1') {
                return null;
            }
            $lockName = $accountLock;

            $pdo->beginTransaction();
            $now = time();
            $revoke = $pdo->prepare("UPDATE admin_quick_access SET used_at = :used WHERE id_admin = :id AND kind = :kind AND used_at IS NULL");
            $revoke->execute([':used' => $now, ':id' => $adminId, ':kind' => self::KIND_LINK]);
            $insert = $pdo->prepare("INSERT INTO admin_quick_access (token_hash, kind, id_admin, created_at, expires_at, used_at) VALUES (:hash, :kind, :id, :created, :expires, NULL)");
            $insert->execute([
                ':hash' => hash('sha256', $token),
                ':kind' => self::KIND_LINK,
                ':id' => $adminId,
                ':created' => $now,
                ':expires' => $now + self::LINK_TTL,
            ]);
            $pdo->commit();
            return $token;
        } catch (Throwable $e) {
            if ($lockName !== null && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return null;
        } finally {
            if ($lockName !== null) {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
                } catch (Throwable) {
                }
            }
        }
    }

    public static function consumeLink(PDO $pdo, mixed $token): ?string
    {
        if (!is_string($token) || preg_match(self::TOKEN_PATTERN, $token) !== 1 || !self::ensureSchema($pdo)) {
            return null;
        }
        $hash = hash('sha256', $token);
        try {
            $now = time();
            $claim = $pdo->prepare("UPDATE admin_quick_access SET used_at = :used WHERE token_hash = :hash AND kind = :kind AND used_at IS NULL AND expires_at >= :now");
            $claim->execute([':used' => $now, ':hash' => $hash, ':kind' => self::KIND_LINK, ':now' => $now]);
            if ($claim->rowCount() !== 1) {
                return null;
            }
            $lookup = $pdo->prepare("SELECT id_admin FROM admin_quick_access WHERE token_hash = :hash LIMIT 1");
            $lookup->execute([':hash' => $hash]);
            $adminId = $lookup->fetchColumn();
        } catch (Throwable $e) {
            return null;
        }
        return is_string($adminId) && $adminId !== '' ? $adminId : null;
    }

    public static function verifyLaunch(mixed $initData, string $botToken): ?array
    {
        if (!is_string($initData) || $botToken === '') {
            return null;
        }
        $initData = trim($initData);
        if ($initData === '' || strlen($initData) > 8192) {
            return null;
        }
        try {
            $user = \Faoxima\Api\Runtime\Auth::validateInitData($initData, $botToken);
        } catch (Throwable $e) {
            return null;
        }
        parse_str($initData, $fields);
        $authDate = $fields['auth_date'] ?? null;
        $signature = $fields['hash'] ?? null;
        if (!is_string($authDate) || !ctype_digit($authDate) || !is_string($signature) || $signature === '') {
            return null;
        }
        $authDate = (int) $authDate;
        $now = time();
        if ($authDate <= 0 || $authDate > $now + 30 || $now - $authDate > self::LAUNCH_MAX_AGE) {
            return null;
        }
        $chatType = $fields['chat_type'] ?? '';
        if (!is_string($chatType) || !in_array($chatType, ['', 'sender', 'private'], true)) {
            return null;
        }
        $userId = $user['id'] ?? null;
        $userId = is_int($userId) ? (string) $userId : (is_string($userId) ? $userId : '');
        if ($userId === '' || !ctype_digit($userId) || !empty($user['is_bot'])) {
            return null;
        }
        return ['id' => $userId, 'signature' => $signature, 'auth_date' => $authDate];
    }

    public static function claimLaunch(PDO $pdo, string $signature, string $adminId, int $authDate): bool
    {
        if ($signature === '' || $adminId === '' || !self::ensureSchema($pdo)) {
            return false;
        }
        try {
            $now = time();
            self::purge($pdo, $now);
            $insert = $pdo->prepare("INSERT INTO admin_quick_access (token_hash, kind, id_admin, created_at, expires_at, used_at) VALUES (:hash, :kind, :id, :created, :expires, :used)");
            $insert->execute([
                ':hash' => hash('sha256', self::KIND_LAUNCH . '|' . $signature),
                ':kind' => self::KIND_LAUNCH,
                ':id' => $adminId,
                ':created' => $now,
                ':expires' => $authDate + self::LAUNCH_MAX_AGE,
                ':used' => $now,
            ]);
            return $insert->rowCount() === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function purge(PDO $pdo, int $now): void
    {
        $purge = $pdo->prepare("DELETE FROM admin_quick_access WHERE expires_at < :cutoff");
        $purge->execute([':cutoff' => $now - self::RETENTION]);
    }
}
