<?php

namespace Faoxima\Services\Tutorials;

use Faoxima\Core\Database\Db;
use Faoxima\Core\Database\SelectCache;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

final class TutorialCatalog
{
    public const CATEGORY_CALLBACK_PREFIX = 'helpctgoryـ';
    private const TITLE_BYTES = 150;
    private const APP_TITLE_BYTES = 200;
    private const CALLBACK_BYTES = 64;
    private const EDITABLE = ['name_os', 'Media_os', 'type_Media_os', 'category', 'Description_os', 'app_title', 'app_link'];

    public static function find(PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM help WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return is_array($row) ? $row : null;
    }

    public static function all(PDO $pdo): array
    {
        $stmt = $pdo->prepare('SELECT * FROM help ORDER BY id');
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function published(PDO $pdo, ?string $category = null): array
    {
        try {
            if ($category === null) {
                $rows = self::all($pdo);
            } else {
                $stmt = $pdo->prepare('SELECT * FROM help WHERE category = ? ORDER BY id');
                $stmt->execute([$category]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {
            error_log('[tutorials list] ' . $e->getMessage());
            return [];
        }
        return array_values(array_filter($rows, [self::class, 'isPublished']));
    }

    public static function isPublished(array $row): bool
    {
        return trim((string) ($row['Description_os'] ?? '')) !== '' || (string) ($row['Media_os'] ?? '') !== '';
    }

    public static function categoriesEnabled(): bool
    {
        $row = Db::select('setting', 'categoryhelp', null, null, 'select', ['cache' => false]);
        return is_array($row) && (string) ($row['categoryhelp'] ?? '') === '1';
    }

    public static function titleError(PDO $pdo, string $title, int $exceptId = 0): ?string
    {
        if ($title === '') {
            return '❌ لطفاً نام آموزش را به صورت متن ارسال کنید.';
        }
        if (strlen($title) >= self::TITLE_BYTES) {
            return '❌ نام آموزش باید کمتر از 150 کاراکتر باشد';
        }
        if (self::titleExists($pdo, $title, $exceptId)) {
            return self::duplicateTitleMessage();
        }
        return null;
    }

    public static function duplicateTitleMessage(): string
    {
        return '❌ آموزشی با این نام قبلاً ثبت شده است. نام دیگری ارسال کنید.';
    }

    public static function categoryError(string $category): ?string
    {
        if ($category === '') {
            return '❌ لطفاً نام دسته بندی را به صورت متن ارسال کنید.';
        }
        if (strlen(self::CATEGORY_CALLBACK_PREFIX . $category) > self::CALLBACK_BYTES) {
            return '❌ نام دسته بندی طولانی است. نام کوتاه‌تری ارسال کنید (حداکثر حدود ۲۵ حرف فارسی).';
        }
        return null;
    }

    public static function appTitleError(string $title): ?string
    {
        if ($title === '') {
            return '❌ لطفاً متن دکمه را به صورت متن ارسال کنید.';
        }
        if (strlen($title) > self::APP_TITLE_BYTES) {
            return '📌 نام باید کمتر از ۲۰۰ کاراکتر باشد.';
        }
        return null;
    }

    public static function create(PDO $pdo, array $values): array
    {
        $lock = null;
        try {
            $lock = self::acquireLock($pdo);
            if ($lock === null) {
                return ['status' => 'failed', 'id' => 0];
            }
            if (self::titleExists($pdo, (string) $values['name_os'])) {
                return ['status' => 'duplicate', 'id' => 0];
            }
            self::insert($pdo, $values);
            $id = (int) $pdo->lastInsertId();
            self::bustCache();
            return ['status' => 'ok', 'id' => $id];
        } catch (Throwable $e) {
            error_log('[tutorials create] ' . $e->getMessage());
            return ['status' => 'failed', 'id' => 0];
        } finally {
            self::releaseLock($pdo, $lock);
        }
    }

    public static function update(PDO $pdo, int $id, array $changes): string
    {
        $changes = array_intersect_key($changes, array_flip(self::EDITABLE));
        if ($changes === []) {
            return 'failed';
        }
        $lock = null;
        try {
            if (array_key_exists('name_os', $changes)) {
                $lock = self::acquireLock($pdo);
                if ($lock === null) {
                    return 'failed';
                }
                if (self::titleExists($pdo, (string) $changes['name_os'], $id)) {
                    return 'duplicate';
                }
            }
            $assignments = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($changes)));
            $stmt = self::write($pdo, "UPDATE help SET {$assignments} WHERE id = ?", [...array_values($changes), $id]);
            if ($stmt->rowCount() === 0 && self::find($pdo, $id) === null) {
                self::bustCache();
                return 'missing';
            }
            self::bustCache();
            return 'ok';
        } catch (Throwable $e) {
            error_log('[tutorials update] ' . $e->getMessage());
            return 'failed';
        } finally {
            self::releaseLock($pdo, $lock);
        }
    }

    public static function delete(PDO $pdo, int $id): string
    {
        try {
            $stmt = $pdo->prepare('DELETE FROM help WHERE id = ?');
            $stmt->execute([$id]);
            self::bustCache();
            return $stmt->rowCount() > 0 ? 'ok' : 'missing';
        } catch (Throwable $e) {
            error_log('[tutorials delete] ' . $e->getMessage());
            return 'failed';
        }
    }

    public static function importDefaults(PDO $pdo, array $items): ?array
    {
        $lock = null;
        $added = 0;
        $skipped = 0;
        try {
            $lock = self::acquireLock($pdo);
            if ($lock === null) {
                return null;
            }
            foreach ($items as $item) {
                $name = trim((string) ($item['name_os'] ?? ''));
                if ($name === '' || self::titleExists($pdo, $name)) {
                    $skipped++;
                    continue;
                }
                self::insert($pdo, [
                    'name_os' => $name,
                    'Media_os' => '',
                    'type_Media_os' => 'text',
                    'category' => (string) ($item['category'] ?? ''),
                    'Description_os' => (string) ($item['description'] ?? ''),
                    'app_title' => (string) ($item['app_title'] ?? ''),
                    'app_link' => (string) ($item['app_link'] ?? ''),
                ]);
                $added++;
            }
            return ['added' => $added, 'skipped' => $skipped];
        } catch (Throwable $e) {
            error_log('[tutorials import] ' . $e->getMessage());
            return null;
        } finally {
            if ($added > 0) {
                self::bustCache();
            }
            self::releaseLock($pdo, $lock);
        }
    }

    private static function titleExists(PDO $pdo, string $title, int $exceptId = 0): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM help WHERE name_os = ? AND id <> ? LIMIT 1');
        $stmt->execute([$title, $exceptId]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        return $found;
    }

    private static function insert(PDO $pdo, array $values): void
    {
        self::write(
            $pdo,
            'INSERT INTO help (name_os, Media_os, type_Media_os, category, Description_os, app_title, app_link) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $values['name_os'],
                $values['Media_os'],
                $values['type_Media_os'],
                $values['category'],
                $values['Description_os'],
                $values['app_title'],
                $values['app_link'],
            ]
        );
    }

    private static function write(PDO $pdo, string $sql, array $params): PDOStatement
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException $e) {
            if (!str_contains($e->getMessage(), 'Incorrect string value') || !Db::ensureTableUtf8mb4('help')) {
                throw $e;
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        }
    }

    private static function acquireLock(PDO $pdo): ?string
    {
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $name = 'fx_help_' . md5($database);
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $stmt->execute([$name]);
        $acquired = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $acquired === 1 ? $name : null;
    }

    private static function releaseLock(PDO $pdo, ?string $name): void
    {
        if ($name === null) {
            return;
        }
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$name]);
            $stmt->closeCursor();
        } catch (Throwable $e) {
            error_log('[tutorials unlock] ' . $e->getMessage());
        }
    }

    private static function bustCache(): void
    {
        try {
            SelectCache::clearSelectCache('help');
            SelectCache::faoxima_bust_bot_selectcache('help');
        } catch (Throwable $e) {
            error_log('[tutorials cache] ' . $e->getMessage());
        }
    }
}
