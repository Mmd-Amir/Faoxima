<?php

namespace Faoxima\Orders\Discounts;

use PDO;
use Throwable;

final class CodeCatalogSupport
{
    public const CODE_PATTERN = '/^[A-Za-z0-9_\-]{2,40}$/';
    public const USER_ID_MAX_LENGTH = 20;
    public const LIMIT_MAX = 1000000000;
    public const EXPIRY_DAYS_MAX = 3650;
    public const DELETE_SCOPE_MAX = 5000;
    public const DAY = 86400;

    public static function normalizeText($raw): string
    {
        $value = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', (string) $raw);
        $value = is_string($value) ? $value : (string) $raw;
        return trim($value);
    }

    public static function normalizeNumber($raw): string
    {
        $value = \Faoxima\Orders\Pricing\ExchangePricing::fxAsciiDigits(self::normalizeText($raw));
        $value = str_replace([',', '،'], '', $value);
        $stripped = preg_replace('/[\s\x{00A0}]+/u', '', $value);
        return is_string($stripped) ? $stripped : $value;
    }

    public static function parseInteger($raw, int $min, int $max): ?int
    {
        $value = self::normalizeNumber($raw);
        if ($value === '' || !ctype_digit($value) || strlen($value) > 10) {
            return null;
        }
        $number = (int) $value;
        return ($number < $min || $number > $max) ? null : $number;
    }

    public static function parseDecimal($raw): ?string
    {
        $value = self::normalizeNumber($raw);
        if ($value === '' || strlen($value) > 12 || !preg_match('/^\d+(\.\d+)?$/', $value)) {
            return null;
        }
        if (strpos($value, '.') !== false) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        $value = ltrim($value, '0');
        if ($value === '' || $value[0] === '.') {
            $value = '0' . $value;
        }
        return $value;
    }

    public static function parseUserId($raw): ?string
    {
        $value = self::normalizeNumber($raw);
        if ($value === '' || !ctype_digit($value) || strlen($value) > self::USER_ID_MAX_LENGTH) {
            return null;
        }
        return $value;
    }

    public static function splitCsv($value): array
    {
        $out = [];
        foreach (explode(',', (string) $value) as $token) {
            $token = trim($token);
            if ($token !== '' && !in_array($token, $out, true)) {
                $out[] = $token;
            }
        }
        return $out;
    }

    public static function joinCsv(array $values): string
    {
        return implode(',', array_values($values));
    }

    public static function sameSet(array $left, array $right): bool
    {
        $left = array_values(array_unique(array_map('strval', $left)));
        $right = array_values(array_unique(array_map('strval', $right)));
        sort($left);
        sort($right);
        return $left === $right;
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['|', '%', '_'], ['||', '|%', '|_'], $value);
    }

    public static function expiryFromDays(int $days, ?int $now = null): int
    {
        return $days > 0 ? ($now ?? time()) + $days * self::DAY : 0;
    }

    public static function remainingDays(int $expiry, ?int $now = null): int
    {
        $now ??= time();
        return $expiry > $now ? (int) ceil(($expiry - $now) / self::DAY) : 0;
    }

    public static function storedTimestamp($value): int
    {
        $raw = trim((string) $value);
        if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 12) {
            return 0;
        }
        return (int) $raw;
    }

    public static function counter($value): int
    {
        $raw = trim((string) $value);
        if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 12) {
            return 0;
        }
        return (int) $raw;
    }

    public static function usage($used, $limit): array
    {
        $used = self::counter($used);
        $limit = self::counter($limit);
        return [
            'used' => $used,
            'limit' => $limit,
            'unlimited' => $limit === 0,
            'remaining' => $limit > 0 ? max(0, $limit - $used) : null,
            'reached' => $limit > 0 && $used >= $limit,
        ];
    }

    public static function usageText(array $usage): string
    {
        if ($usage['unlimited']) {
            return $usage['used'] . ' استفاده · نامحدود';
        }
        return $usage['used'] . ' از ' . $usage['limit'] . ' استفاده شده · ' . $usage['remaining'] . ' باقی‌مانده';
    }

    public static function usageShort(array $usage): string
    {
        return $usage['unlimited'] ? $usage['used'] . '/∞' : $usage['used'] . '/' . $usage['limit'];
    }

    public static function statusOf($status, int $expiry, ?int $now = null): string
    {
        $now ??= time();
        $status = strtolower(trim((string) $status));
        if ($status !== '' && $status !== 'active') {
            return $status === 'expired' ? 'expired' : 'inactive';
        }
        if ($expiry !== 0 && $now >= $expiry) {
            return 'expired';
        }
        return 'active';
    }

    public static function statusLabel(string $state): string
    {
        $labels = ['active' => '🟢 فعال', 'expired' => '🔴 منقضی‌شده', 'inactive' => '⚫️ غیرفعال'];
        return $labels[$state] ?? $state;
    }

    public static function expiryText(int $expiry): string
    {
        if ($expiry <= 0) {
            return 'بدون انقضا';
        }
        $date = function_exists('jdate') ? (string) jdate('Y/m/d H:i', $expiry) : date('Y-m-d H:i', $expiry);
        $diff = $expiry - time();
        if ($diff <= 0) {
            return $date . ' (منقضی‌شده)';
        }
        $days = (int) floor($diff / self::DAY);
        $hours = (int) floor(($diff % self::DAY) / 3600);
        return $date . ' (' . ($days > 0 ? $days . ' روز و ' : '') . $hours . ' ساعت مانده)';
    }

    public static function listWhere(string $codeColumn, string $expiryColumn, array $criteria): array
    {
        $sql = '1=1';
        $params = [];
        $from = $criteria['from'] ?? null;
        $to = $criteria['to'] ?? null;
        if ($from !== null && $to !== null) {
            $sql .= " AND `{$expiryColumn}` BETWEEN ? AND ?";
            $params[] = (int) $from;
            $params[] = (int) $to;
        }
        $query = self::normalizeText($criteria['q'] ?? '');
        if ($query !== '') {
            $like = '%' . self::escapeLike($query) . '%';
            $sql .= " AND (`{$codeColumn}` LIKE ? ESCAPE '|' OR `target_user` LIKE ? ESCAPE '|')";
            $params[] = $like;
            $params[] = $like;
        }
        return [$sql, $params];
    }

    public static function criteriaActive(array $criteria): bool
    {
        return self::normalizeText($criteria['q'] ?? '') !== ''
            || (($criteria['from'] ?? null) !== null && ($criteria['to'] ?? null) !== null);
    }

    public static function countWhere(PDO $pdo, string $table, string $codeColumn, string $expiryColumn, array $criteria): int
    {
        [$sql, $params] = self::listWhere($codeColumn, $expiryColumn, $criteria);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE {$sql}");
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public static function rows(PDO $pdo, string $table, string $codeColumn, string $expiryColumn, array $criteria, int $limit, int $offset): array
    {
        [$sql, $params] = self::listWhere($codeColumn, $expiryColumn, $criteria);
        $stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE {$sql} ORDER BY id DESC LIMIT ? OFFSET ?");
        $index = 1;
        foreach ($params as $value) {
            $stmt->bindValue($index++, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue($index++, max(1, $limit), PDO::PARAM_INT);
        $stmt->bindValue($index, max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    }

    public static function page(PDO $pdo, string $table, string $codeColumn, string $expiryColumn, array $criteria, int $page, int $perPage): array
    {
        $perPage = max(1, $perPage);
        $total = self::countWhere($pdo, $table, $codeColumn, $expiryColumn, $criteria);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        return [
            'rows' => self::rows($pdo, $table, $codeColumn, $expiryColumn, $criteria, $perPage, ($page - 1) * $perPage),
            'total' => $total,
            'pages' => $pages,
            'page' => $page,
            'perPage' => $perPage,
        ];
    }

    public static function matchingIds(PDO $pdo, string $table, string $codeColumn, string $expiryColumn, array $criteria): array
    {
        [$sql, $params] = self::listWhere($codeColumn, $expiryColumn, $criteria);
        $stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE {$sql} ORDER BY id ASC LIMIT " . (self::DELETE_SCOPE_MAX + 1));
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function scopeHash(array $ids): string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return sha1(implode(',', $ids));
    }

    public static function findById(PDO $pdo, string $table, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function existingIds(PDO $pdo, string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        $found = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE id IN ({$marks})");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $found[] = (int) $id;
            }
        }
        sort($found);
        return $found;
    }

    public static function codeTaken(PDO $pdo, string $table, string $codeColumn, string $code, int $excludeId = 0): bool
    {
        $stmt = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE `{$codeColumn}` = ? AND id <> ? LIMIT 1");
        $stmt->execute([$code, $excludeId]);
        return $stmt->fetchColumn() !== false;
    }

    public static function deleteIds(PDO $pdo, string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if (!$ids) {
            return ['requested' => 0, 'deleted' => 0, 'failed' => false];
        }
        $ownsTransaction = !$pdo->inTransaction();
        try {
            if ($ownsTransaction) {
                $pdo->beginTransaction();
            }
            $deleted = 0;
            foreach (array_chunk($ids, 500) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare("DELETE FROM `{$table}` WHERE id IN ({$marks})");
                $stmt->execute($chunk);
                $deleted += $stmt->rowCount();
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return ['requested' => count($ids), 'deleted' => $deleted, 'failed' => false];
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('[CodeCatalogSupport::deleteIds] table=' . preg_replace('/[^A-Za-z0-9_]/', '', $table) . ' error=' . get_class($e));
            return ['requested' => count($ids), 'deleted' => 0, 'failed' => true];
        }
    }

    public static function acquireLock(PDO $pdo, string $scope): ?string
    {
        try {
            $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            $name = 'fx_cc_' . $scope . '_' . md5($database);
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
            $stmt->execute([$name]);
            $acquired = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            return $acquired === 1 ? $name : null;
        } catch (Throwable $e) {
            error_log('[CodeCatalogSupport::acquireLock] ' . $e->getMessage());
            return null;
        }
    }

    public static function releaseLock(PDO $pdo, string $name): void
    {
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$name]);
            $stmt->closeCursor();
        } catch (Throwable $e) {
            error_log('[CodeCatalogSupport::releaseLock] ' . $e->getMessage());
        }
    }

    public static function bustCaches(array $tables): void
    {
        foreach ($tables as $table) {
            try {
                if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
                    \Faoxima\Core\Database\SelectCache::clearSelectCache($table);
                }
                if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'faoxima_bust_bot_selectcache')) {
                    \Faoxima\Core\Database\SelectCache::faoxima_bust_bot_selectcache($table);
                }
            } catch (Throwable $e) {
                error_log('[CodeCatalogSupport::bustCaches] ' . $e->getMessage());
            }
        }
    }

    public static function result(bool $ok, string $code, string $message = '', array $extra = []): array
    {
        return array_merge(['ok' => $ok, 'code' => $code, 'message' => $message, 'errors' => [], 'id' => null], $extra);
    }

    public static function error(string $field, string $message): array
    {
        return ['field' => $field, 'message' => $message];
    }
}
