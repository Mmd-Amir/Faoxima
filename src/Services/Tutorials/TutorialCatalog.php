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
    public const MAX_BUTTONS = 10;
    public const DEFAULT_BUTTON_LABEL = 'دانلود برنامه';
    private const LEGACY_BUTTON_ID = '00000000';
    private const BUTTON_COLUMN = 'link_buttons';
    private const TITLE_BYTES = 150;
    private const BUTTON_LABEL_BYTES = 200;
    private const BUTTON_URL_BYTES = 512;
    private const CALLBACK_BYTES = 64;
    private const EDITABLE = ['name_os', 'Media_os', 'type_Media_os', 'category', 'Description_os'];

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

    public static function buttons(array $row): array
    {
        $stored = $row[self::BUTTON_COLUMN] ?? null;
        if ($stored === null) {
            $url = (string) ($row['app_link'] ?? '');
            if (empty($url)) {
                return [];
            }
            return [['id' => self::LEGACY_BUTTON_ID, 'label' => (string) ($row['app_title'] ?? ''), 'url' => $url]];
        }
        $decoded = json_decode((string) $stored, true);
        $buttons = [];
        foreach (is_array($decoded) ? $decoded : [] as $button) {
            if (is_array($button) && !empty($button['id']) && !empty($button['url'])) {
                $buttons[] = [
                    'id' => (string) $button['id'],
                    'label' => (string) ($button['label'] ?? ''),
                    'url' => (string) $button['url'],
                ];
            }
        }
        return $buttons;
    }

    public static function buttonLabel(array $button): string
    {
        return (string) ($button['label'] ?? '') ?: self::DEFAULT_BUTTON_LABEL;
    }

    public static function encodeButtons(array $buttons): string
    {
        $list = [];
        foreach ($buttons as $button) {
            $list[] = [
                'id' => (string) $button['id'],
                'label' => (string) $button['label'],
                'url' => (string) $button['url'],
            ];
        }
        return (string) json_encode($list, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function newButtonId(): string
    {
        return bin2hex(random_bytes(4));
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

    public static function buttonCountError(string $count): ?string
    {
        if (preg_match('/^\d{1,3}$/D', $count) && (int) $count <= self::MAX_BUTTONS) {
            return null;
        }
        return '❌ یک عدد بین 0 تا ' . self::MAX_BUTTONS . ' ارسال کنید.';
    }

    public static function buttonLabelError(string $label): ?string
    {
        if ($label === '') {
            return '❌ لطفاً متن دکمه را به صورت متن ارسال کنید.';
        }
        if (preg_match('/[\r\n]/', $label)) {
            return '❌ متن دکمه باید در یک خط باشد.';
        }
        if (strlen($label) > self::BUTTON_LABEL_BYTES) {
            return '❌ متن دکمه طولانی است. متن کوتاه‌تری ارسال کنید (حداکثر حدود ۱۰۰ حرف فارسی).';
        }
        return null;
    }

    public static function buttonUrlError(string $url): ?string
    {
        if (strlen($url) > self::BUTTON_URL_BYTES) {
            return '❌ لینک طولانی است. حداکثر ' . self::BUTTON_URL_BYTES . ' کاراکتر مجاز است.';
        }
        if (!preg_match('~^(?:https?|tg)://~i', $url) || preg_match('/\s/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return '❌ لینک معتبر نیست. آدرس کامل و بدون فاصله ارسال کنید که با https:// یا http:// یا tg:// شروع شود.';
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (stripos($url, 'tg://') !== 0 && !str_contains($host, '.') && !str_starts_with($host, '[')) {
            return '❌ دامنه لینک معتبر نیست.';
        }
        return null;
    }

    public static function create(PDO $pdo, array $values): array
    {
        $buttons = array_values($values['buttons'] ?? []);
        if (count($buttons) > self::MAX_BUTTONS) {
            return ['status' => 'failed', 'id' => 0];
        }
        foreach ($buttons as $button) {
            if (self::buttonLabelError((string) $button['label']) !== null || self::buttonUrlError((string) $button['url']) !== null) {
                return ['status' => 'failed', 'id' => 0];
            }
        }
        $lock = null;
        try {
            $lock = self::acquireLock($pdo);
            if ($lock === null) {
                return ['status' => 'failed', 'id' => 0];
            }
            if (self::titleExists($pdo, (string) $values['name_os'])) {
                return ['status' => 'duplicate', 'id' => 0];
            }
            self::insert($pdo, array_merge($values, [
                'app_title' => null,
                'app_link' => null,
                self::BUTTON_COLUMN => self::encodeButtons($buttons),
            ]));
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

    public static function addButton(PDO $pdo, int $id, array $button): string
    {
        return self::changeButtons($pdo, $id, static function (array $buttons) use ($button) {
            if (self::buttonPosition($buttons, (string) $button['id']) !== null) {
                return 'ok';
            }
            if (count($buttons) >= self::MAX_BUTTONS) {
                return 'full';
            }
            if (self::buttonLabelError((string) $button['label']) !== null || self::buttonUrlError((string) $button['url']) !== null) {
                return 'failed';
            }
            $buttons[] = $button;
            return $buttons;
        });
    }

    public static function updateButton(PDO $pdo, int $id, string $buttonId, array $changes): string
    {
        return self::changeButtons($pdo, $id, static function (array $buttons) use ($buttonId, $changes) {
            $position = self::buttonPosition($buttons, $buttonId);
            if ($position === null) {
                return 'missing_button';
            }
            if (isset($changes['label'])) {
                if (self::buttonLabelError((string) $changes['label']) !== null) {
                    return 'failed';
                }
                $buttons[$position]['label'] = (string) $changes['label'];
            }
            if (isset($changes['url'])) {
                if (self::buttonUrlError((string) $changes['url']) !== null) {
                    return 'failed';
                }
                $buttons[$position]['url'] = (string) $changes['url'];
            }
            return $buttons;
        });
    }

    public static function removeButton(PDO $pdo, int $id, string $buttonId): string
    {
        return self::changeButtons($pdo, $id, static function (array $buttons) use ($buttonId) {
            $position = self::buttonPosition($buttons, $buttonId);
            if ($position === null) {
                return 'missing_button';
            }
            array_splice($buttons, $position, 1);
            return $buttons;
        });
    }

    public static function reorderButtons(PDO $pdo, int $id, array $order, array $base): string
    {
        return self::changeButtons($pdo, $id, static function (array $buttons) use ($order, $base) {
            $current = array_column($buttons, 'id');
            if ($current === $order) {
                return 'ok';
            }
            if ($current !== $base || count($order) !== count($current) || array_diff($current, $order) !== []) {
                return 'changed';
            }
            $byId = array_column($buttons, null, 'id');
            return array_map(static fn (string $buttonId): array => $byId[$buttonId], $order);
        });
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
                    self::BUTTON_COLUMN => null,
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

    private static function changeButtons(PDO $pdo, int $id, callable $mutate): string
    {
        $lock = null;
        try {
            $lock = self::acquireLock($pdo);
            if ($lock === null) {
                return 'failed';
            }
            $row = self::find($pdo, $id);
            if ($row === null) {
                return 'missing';
            }
            $buttons = $mutate(self::buttons($row));
            if (is_string($buttons)) {
                return $buttons;
            }
            $stmt = self::write(
                $pdo,
                'UPDATE help SET link_buttons = ?, app_title = NULL, app_link = NULL WHERE id = ?',
                [self::encodeButtons($buttons), $id]
            );
            if ($stmt->rowCount() === 0 && self::find($pdo, $id) === null) {
                self::bustCache();
                return 'missing';
            }
            self::bustCache();
            return 'ok';
        } catch (Throwable $e) {
            error_log('[tutorials buttons] ' . $e->getMessage());
            return 'failed';
        } finally {
            self::releaseLock($pdo, $lock);
        }
    }

    private static function buttonPosition(array $buttons, string $buttonId): ?int
    {
        foreach ($buttons as $position => $button) {
            if ((string) $button['id'] === $buttonId) {
                return $position;
            }
        }
        return null;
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
            'INSERT INTO help (name_os, Media_os, type_Media_os, category, Description_os, app_title, app_link, link_buttons) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $values['name_os'],
                $values['Media_os'],
                $values['type_Media_os'],
                $values['category'],
                $values['Description_os'],
                $values['app_title'],
                $values['app_link'],
                $values[self::BUTTON_COLUMN],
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
            if ((int) ($e->errorInfo[1] ?? 0) === 1054 && str_contains($e->getMessage(), self::BUTTON_COLUMN)) {
                ob_start();
                try {
                    Db::addFieldToTable('help', self::BUTTON_COLUMN, null, 'TEXT');
                } finally {
                    ob_end_clean();
                }
            } elseif (!str_contains($e->getMessage(), 'Incorrect string value') || !Db::ensureTableUtf8mb4('help')) {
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
