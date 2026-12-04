<?php

declare(strict_types=1);

namespace Faoxima\Services\Panels\Proxy;

use Faoxima\Core\Http\Socks5Endpoint;
use PDO;
use PDOException;
use Throwable;

final class ProxyProfileStore
{
    public const PAGE_SIZE = 5;
    public const NAME_MAX_LENGTH = 64;

    public static function ensureTables(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS panel_proxy_profile (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(100) NOT NULL,
                host VARCHAR(253) NOT NULL DEFAULT '',
                port INT UNSIGNED NOT NULL DEFAULT 0,
                username VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
                password VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
                created_at INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY uq_panel_proxy_profile_name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS panel_proxy_assignment (
                panel_id INT UNSIGNED NOT NULL,
                profile_id INT UNSIGNED NOT NULL,
                assigned_at INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (panel_id),
                KEY idx_panel_proxy_assignment_profile (profile_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            return $ready = true;
        } catch (Throwable $e) {
            error_log('[panel_proxy] ensureTables failed: ' . $e->getMessage());
            return false;
        }
    }

    public static function page(PDO $pdo, int $page): array
    {
        $total = (int) $pdo->query('SELECT COUNT(*) FROM panel_proxy_profile')->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $stmt = $pdo->prepare('SELECT id, name, host, port, username, updated_at FROM panel_proxy_profile ORDER BY id DESC LIMIT ? OFFSET ?');
        $stmt->bindValue(1, self::PAGE_SIZE, PDO::PARAM_INT);
        $stmt->bindValue(2, ($page - 1) * self::PAGE_SIZE, PDO::PARAM_INT);
        $stmt->execute();
        $profiles = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return ['profiles' => $profiles, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    public static function find(PDO $pdo, int $profileId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, name, host, port, username, password, updated_at FROM panel_proxy_profile WHERE id = ? LIMIT 1');
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function names(PDO $pdo): array
    {
        $names = [];
        $stmt = $pdo->query('SELECT id, name FROM panel_proxy_profile');
        while ($stmt !== false && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $names[(int) $row['id']] = (string) $row['name'];
        }
        return $names;
    }

    public static function assignments(PDO $pdo): array
    {
        $map = [];
        $stmt = $pdo->query('SELECT panel_id, profile_id FROM panel_proxy_assignment');
        while ($stmt !== false && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $map[(int) $row['panel_id']] = (int) $row['profile_id'];
        }
        return $map;
    }

    public static function save(PDO $pdo, ?int $profileId, string $name, Socks5Endpoint $endpoint, array $panelIds, array $reassignIds): array
    {
        $panelIds = array_values(array_unique(array_map('intval', $panelIds)));
        $reassign = array_flip(array_map('intval', $reassignIds));
        $now = time();
        $pdo->beginTransaction();
        try {
            if ($profileId !== null) {
                $lock = $pdo->prepare('SELECT id FROM panel_proxy_profile WHERE id = ? FOR UPDATE');
                $lock->execute([$profileId]);
                if ($lock->fetchColumn() === false) {
                    $pdo->rollBack();
                    return ['ok' => false, 'error' => 'not_found'];
                }
            }

            $current = [];
            if ($panelIds) {
                $placeholders = implode(',', array_fill(0, count($panelIds), '?'));
                $stmt = $pdo->prepare("SELECT panel_id, profile_id FROM panel_proxy_assignment WHERE panel_id IN ({$placeholders}) FOR UPDATE");
                $stmt->execute($panelIds);
                while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $current[(int) $row['panel_id']] = (int) $row['profile_id'];
                }
            }
            $conflicts = [];
            foreach ($current as $panelId => $ownerId) {
                if ($ownerId !== $profileId && !isset($reassign[$panelId])) {
                    $conflicts[$panelId] = $ownerId;
                }
            }
            if ($conflicts) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'conflict', 'conflicts' => $conflicts];
            }

            if ($profileId === null) {
                $pdo->prepare('INSERT INTO panel_proxy_profile (name, host, port, username, password, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$name, $endpoint->host, $endpoint->port, $endpoint->username, $endpoint->password, $now, $now]);
                $profileId = (int) $pdo->lastInsertId();
            } else {
                $pdo->prepare('UPDATE panel_proxy_profile SET name = ?, host = ?, port = ?, username = ?, password = ?, updated_at = ? WHERE id = ?')
                    ->execute([$name, $endpoint->host, $endpoint->port, $endpoint->username, $endpoint->password, $now, $profileId]);
            }

            if ($panelIds) {
                $placeholders = implode(',', array_fill(0, count($panelIds), '?'));
                $pdo->prepare("DELETE FROM panel_proxy_assignment WHERE profile_id = ? AND panel_id NOT IN ({$placeholders})")
                    ->execute(array_merge([$profileId], $panelIds));
                $upsert = $pdo->prepare('INSERT INTO panel_proxy_assignment (panel_id, profile_id, assigned_at) VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE profile_id = VALUES(profile_id), assigned_at = VALUES(assigned_at)');
                foreach ($panelIds as $panelId) {
                    $upsert->execute([$panelId, $profileId, $now]);
                }
            } else {
                $pdo->prepare('DELETE FROM panel_proxy_assignment WHERE profile_id = ?')->execute([$profileId]);
            }

            $pdo->commit();
            $moved = [];
            foreach ($current as $panelId => $ownerId) {
                if ($ownerId !== $profileId) {
                    $moved[] = $panelId;
                }
            }
            return ['ok' => true, 'id' => $profileId, 'reassigned' => $moved];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $e->getCode() === '23000') {
                return ['ok' => false, 'error' => 'duplicate_name'];
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function delete(PDO $pdo, int $profileId): array
    {
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT id FROM panel_proxy_profile WHERE id = ? FOR UPDATE');
            $lock->execute([$profileId]);
            if ($lock->fetchColumn() === false) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'not_found', 'released' => []];
            }
            $released = [];
            $stmt = $pdo->prepare('SELECT panel_id FROM panel_proxy_assignment WHERE profile_id = ? FOR UPDATE');
            $stmt->execute([$profileId]);
            while (($value = $stmt->fetchColumn()) !== false) {
                $released[] = (int) $value;
            }
            $pdo->prepare('DELETE FROM panel_proxy_assignment WHERE profile_id = ?')->execute([$profileId]);
            $pdo->prepare('DELETE FROM panel_proxy_profile WHERE id = ?')->execute([$profileId]);
            $pdo->commit();
            return ['ok' => true, 'released' => $released];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function routes(PDO $pdo): array
    {
        $stmt = $pdo->query('SELECT m.id, m.type, m.url_panel, a.profile_id, p.host, p.port, p.username, p.password
            FROM marzban_panel m
            LEFT JOIN panel_proxy_assignment a ON a.panel_id = m.id
            LEFT JOIN panel_proxy_profile p ON p.id = a.profile_id');
        $rows = [];
        while ($stmt !== false && ($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = $row;
        }
        return $rows;
    }
}
