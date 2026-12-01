<?php

namespace Faoxima\Telegram\Media;

use PDO;

final class BannerSections
{
    public const PER_PAGE = 5;

    public static function all(): array
    {
        return [
            'start' => ['label' => 'استارت ربات (/start)', 'entry' => false],
            'cart' => ['label' => 'کارت به کارت', 'entry' => false],
            'buy' => ['label' => 'خرید اشتراک', 'entry' => false],
            'extend' => ['label' => 'تمدید سرویس', 'entry' => true],
            'test' => ['label' => 'اکانت تست', 'entry' => true],
            'wheel' => ['label' => 'گردونه شانس', 'entry' => true],
            'services' => ['label' => 'سرویس‌های من', 'entry' => true],
            'wallet' => ['label' => 'کیف پول + شارژ', 'entry' => true],
            'referral' => ['label' => 'زیرمجموعه‌گیری', 'entry' => true],
            'tariff' => ['label' => 'تعرفه اشتراک‌ها', 'entry' => true],
            'help' => ['label' => 'آموزش', 'entry' => true],
            'support' => ['label' => 'پشتیبانی', 'entry' => true],
            'agentrequest' => ['label' => 'درخواست نمایندگی', 'entry' => true],
            'admin' => ['label' => 'پنل مدیریت', 'entry' => true],
        ];
    }

    public static function has($key): bool
    {
        return is_string($key) && array_key_exists($key, self::all());
    }

    public static function isEntrySection($key): bool
    {
        $all = self::all();
        return is_string($key) && isset($all[$key]) && $all[$key]['entry'] === true;
    }

    public static function isTableStored($key): bool
    {
        return self::isEntrySection($key);
    }

    public static function statusColumn(string $key): string
    {
        return "banner_{$key}_status";
    }

    public static function fileColumn(string $key): string
    {
        return "banner_{$key}_file_id";
    }

    public static function ensureTable(PDO $pdo): bool
    {
        static $ready = false;
        if ($ready) {
            return true;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS banner_section (
            section_key VARCHAR(32) NOT NULL PRIMARY KEY,
            banner_status VARCHAR(4) NOT NULL DEFAULT '0',
            banner_file_id TEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ready = true;
        return true;
    }

    public static function tableRows($refresh = false): array
    {
        global $pdo;
        static $rows = null;
        if ($refresh) {
            $rows = null;
        }
        if ($rows !== null) {
            return $rows;
        }
        if (!($pdo instanceof PDO)) {
            return [];
        }
        $rows = [];
        try {
            $stmt = $pdo->query("SELECT section_key, banner_status, banner_file_id FROM banner_section");
            foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $record) {
                $rows[(string) $record['section_key']] = [
                    'status' => (string) ($record['banner_status'] ?? '0'),
                    'file_id' => trim((string) ($record['banner_file_id'] ?? '')),
                ];
            }
        } catch (\Throwable $tableError) {
            $rows = [];
        }
        return $rows;
    }

    public static function current(string $key, ?array $settingRow = null): array
    {
        if (self::isTableStored($key)) {
            return self::tableRows()[$key] ?? ['status' => '0', 'file_id' => ''];
        }
        $settingRow = $settingRow ?? ($GLOBALS['setting'] ?? []);
        return [
            'status' => (string) (is_array($settingRow) ? ($settingRow[self::statusColumn($key)] ?? '0') : '0'),
            'file_id' => trim((string) (is_array($settingRow) ? ($settingRow[self::fileColumn($key)] ?? '') : '')),
        ];
    }

    public static function saveTableRow(PDO $pdo, string $key, string $status, string $fileId): void
    {
        $stmt = $pdo->prepare("INSERT INTO banner_section (section_key, banner_status, banner_file_id) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE banner_status = VALUES(banner_status), banner_file_id = VALUES(banner_file_id)");
        $stmt->execute([$key, $status, $fileId]);
        self::tableRows(true);
    }

    public static function pageCount(int $perPage = self::PER_PAGE): int
    {
        $perPage = max(1, $perPage);
        return max(1, (int) ceil(count(self::all()) / $perPage));
    }

    public static function normalizePage($page, int $perPage = self::PER_PAGE): int
    {
        $last = self::pageCount($perPage);
        if (is_int($page)) {
            $value = $page;
        } elseif (is_string($page) && preg_match('/\A[0-9]{1,6}\z/', $page) === 1) {
            $value = (int) $page;
        } else {
            return 1;
        }
        return max(1, min($last, $value));
    }

    public static function pageSections($page, int $perPage = self::PER_PAGE): array
    {
        $perPage = max(1, $perPage);
        $page = self::normalizePage($page, $perPage);
        return array_slice(self::all(), ($page - 1) * $perPage, $perPage, true);
    }
}
