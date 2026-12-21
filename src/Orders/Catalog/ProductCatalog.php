<?php

namespace Faoxima\Orders\Catalog;

use PDO;
use Throwable;

final class ProductCatalog
{
    public const GROUPS = ['f', 'n', 'n2'];
    public const NAME_MAX = 150;
    public const NOTE_MAX = 2000;
    public const CATEGORY_MAX = 100;
    public const LIMIT_MAX = 50;
    public const BW_MAX = 100000;
    public const BW_PRESETS = [1, 5, 10, 100];
    public const NUMBER_MAX_LENGTH = 12;
    public const CSV_MAX = 500;
    public const NO_CATEGORY_LABEL = 'بدون دسته‌بندی';
    public const OWNED_COLUMNS = [
        'name_product', 'price_product', 'Volume_constraint', 'Service_time', 'Location', 'agent',
        'note', 'category', 'ip_limit', 'hwid_limit', 'bw_download_mbps', 'bw_upload_mbps', 'symbolic_limit_enabled', 'symbolic_limit_users',
    ];

    public static function defaults(): array
    {
        return [
            'name' => '',
            'volume' => '',
            'duration' => '',
            'price' => '',
            'panels' => ['/all'],
            'group' => 'f',
            'categories' => [],
            'ip' => 0,
            'hwid' => 0,
            'bw_down' => 0,
            'bw_up' => 0,
            'sym_on' => false,
            'sym_users' => 0,
            'note' => '',
        ];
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

    public static function limitFromStored($value): int
    {
        $raw = trim((string) $value);
        if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 9) {
            return 0;
        }
        return (int) $raw;
    }

    public static function draftFromRow(array $row): array
    {
        $panels = self::splitCsv($row['Location'] ?? '');
        if (in_array('/all', $panels, true)) {
            $panels = ['/all'];
        }
        $symUsers = self::limitFromStored($row['symbolic_limit_users'] ?? '0');
        return [
            'name' => (string) ($row['name_product'] ?? ''),
            'volume' => (string) ($row['Volume_constraint'] ?? ''),
            'duration' => (string) ($row['Service_time'] ?? ''),
            'price' => (string) ($row['price_product'] ?? ''),
            'panels' => $panels,
            'group' => (string) ($row['agent'] ?? 'f'),
            'categories' => self::splitCsv($row['category'] ?? ''),
            'ip' => self::limitFromStored($row['ip_limit'] ?? '0'),
            'hwid' => self::limitFromStored($row['hwid_limit'] ?? '0'),
            'bw_down' => self::limitFromStored($row['bw_download_mbps'] ?? '0'),
            'bw_up' => self::limitFromStored($row['bw_upload_mbps'] ?? '0'),
            'sym_on' => (string) ($row['symbolic_limit_enabled'] ?? '0') === '1' && $symUsers > 0,
            'sym_users' => $symUsers,
            'note' => (string) ($row['note'] ?? ''),
        ];
    }

    public static function fingerprint(array $row): string
    {
        $parts = [];
        foreach (self::OWNED_COLUMNS as $column) {
            $parts[$column] = (string) ($row[$column] ?? '');
        }
        return sha1((string) json_encode($parts, JSON_UNESCAPED_UNICODE));
    }

    public static function normalizeNumber($raw): string
    {
        $value = \Faoxima\Orders\Pricing\ExchangePricing::fxAsciiDigits(trim((string) $raw));
        $value = str_replace([',', '،'], '', $value);
        $stripped = preg_replace('/[\s\x{00A0}\x{200C}\x{200D}]+/u', '', $value);
        return is_string($stripped) ? $stripped : $value;
    }

    public static function parseDecimal($raw): ?string
    {
        $value = self::normalizeNumber($raw);
        if ($value === '' || strlen($value) > self::NUMBER_MAX_LENGTH || !preg_match('/^\d+(\.\d+)?$/', $value)) {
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

    public static function parseInteger($raw, int $min, int $max): ?int
    {
        $value = self::normalizeNumber($raw);
        if ($value === '' || !ctype_digit($value) || strlen($value) > 9) {
            return null;
        }
        $number = (int) $value;
        return ($number < $min || $number > $max) ? null : $number;
    }

    public static function listPanels(PDO $pdo): array
    {
        $out = [];
        foreach (self::fetchOrdered($pdo, 'marzban_panel') as $row) {
            $name = (string) ($row['name_panel'] ?? '');
            if ($name === '') {
                continue;
            }
            $type = (string) ($row['type'] ?? '');
            $usesToken = false;
            if ($type === 'x-ui_single' && method_exists(\Faoxima\Services\Panels\Drivers\XuiSingle::class, 'xui_panel_uses_token')) {
                try {
                    $usesToken = (bool) \Faoxima\Services\Panels\Drivers\XuiSingle::xui_panel_uses_token($row);
                } catch (Throwable $e) {
                    $usesToken = false;
                }
            }
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'code_panel' => (string) ($row['code_panel'] ?? ''),
                'name_panel' => $name,
                'type' => $type,
                'xui_token' => $usesToken,
            ];
        }
        return $out;
    }

    public static function listCategories(PDO $pdo): array
    {
        $out = [];
        foreach (self::fetchOrdered($pdo, 'category') as $row) {
            $remark = (string) ($row['remark'] ?? '');
            if (trim($remark) === '') {
                continue;
            }
            $out[] = ['id' => (int) ($row['id'] ?? 0), 'remark' => $remark];
        }
        return $out;
    }

    public static function findProduct(PDO $pdo, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT * FROM product WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function listProducts(PDO $pdo, int $page, int $perPage): array
    {
        $perPage = max(1, $perPage);
        $total = (int) $pdo->query('SELECT COUNT(*) FROM product')->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * $perPage;
        $rows = [];
        foreach (['ORDER BY (position = 0) ASC, position ASC, id ASC', 'ORDER BY id ASC'] as $order) {
            try {
                $stmt = $pdo->prepare("SELECT id, name_product, price_product FROM product {$order} LIMIT ? OFFSET ?");
                $stmt->bindValue(1, $perPage, PDO::PARAM_INT);
                $stmt->bindValue(2, $offset, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                break;
            } catch (Throwable $e) {
                $rows = [];
            }
        }
        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total];
    }

    public static function limitSupport(array $panelRows, array $selected): array
    {
        $all = !$selected || in_array('/all', $selected, true);
        $support = [
            'all' => $all,
            'ip' => ['apply' => [], 'skip' => []],
            'hwid' => ['apply' => [], 'skip' => []],
            'bw' => ['apply' => [], 'skip' => []],
        ];
        foreach ($panelRows as $row) {
            $name = (string) ($row['name_panel'] ?? '');
            if ($name === '' || (!$all && !in_array($name, $selected, true))) {
                continue;
            }
            $type = (string) ($row['type'] ?? '');
            $xuiToken = $type === 'x-ui_single' && !empty($row['xui_token']);
            $ipApplies = $type === 'rebecca' || $xuiToken || $type === 'zagros';
            $hwidApplies = $type === 'pasarguard' || $type === 'remnawave' || $xuiToken || $type === 'zagros';
            $bwApplies = $type === 'zagros';
            $support['ip'][$ipApplies ? 'apply' : 'skip'][] = $name;
            $support['hwid'][$hwidApplies ? 'apply' : 'skip'][] = $name;
            $support['bw'][$bwApplies ? 'apply' : 'skip'][] = $name;
        }
        return $support;
    }

    public static function validate(PDO $pdo, array $draft, ?int $productId = null): array
    {
        $existing = $productId !== null ? self::findProduct($pdo, $productId) : null;
        if ($productId !== null && $existing === null) {
            return [['field' => 'product', 'code' => 'not_found', 'message' => 'محصول مورد نظر یافت نشد.']];
        }
        $prepared = self::prepare($draft, $existing, self::listPanels($pdo), self::listCategories($pdo), $productId === null);
        $errors = $prepared['errors'];
        $name = (string) ($prepared['values']['name_product'] ?? '');
        if ($name !== '' && ($existing === null || $name !== (string) ($existing['name_product'] ?? '')) && self::nameTaken($pdo, $name, $productId)) {
            $errors[] = self::duplicateError();
        }
        return $errors;
    }

    public static function save(PDO $pdo, array $draft, ?int $productId = null, ?string $baseline = null): array
    {
        $lock = self::acquireLock($pdo);
        if ($lock === null) {
            return self::failure('busy', 'ذخیره‌سازی دیگری در حال انجام است؛ چند لحظه بعد دوباره تلاش کنید.');
        }
        $ownsTransaction = false;
        $abort = function (string $code, string $message, array $errors = []) use ($pdo, &$ownsTransaction) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $ownsTransaction = false;
            return self::failure($code, $message, $errors);
        };
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $ownsTransaction = true;
            }
            $existing = null;
            if ($productId !== null) {
                $stmt = $pdo->prepare('SELECT * FROM product WHERE id = ? FOR UPDATE');
                $stmt->execute([$productId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $existing = is_array($row) ? $row : null;
                if ($existing === null) {
                    return $abort('not_found', 'محصول مورد نظر یافت نشد.');
                }
                if ($baseline !== null && !hash_equals($baseline, self::fingerprint($existing))) {
                    return $abort('stale', 'این محصول پس از شروع ویرایش تغییر کرده است. ویرایش را دوباره از ابتدا شروع کنید.');
                }
            }
            $prepared = self::prepare($draft, $existing, self::listPanels($pdo), self::listCategories($pdo), $productId === null);
            $errors = $prepared['errors'];
            $values = $prepared['values'];
            $name = (string) ($values['name_product'] ?? '');
            if ($name !== '' && ($existing === null || $name !== (string) ($existing['name_product'] ?? '')) && self::nameTaken($pdo, $name, $productId)) {
                $errors[] = self::duplicateError();
            }
            if ($errors) {
                return $abort('invalid', (string) $errors[0]['message'], $errors);
            }
            if ($prepared['create']) {
                $insertCategory = $pdo->prepare('INSERT INTO category (remark) VALUES (?)');
                foreach ($prepared['create'] as $remark) {
                    $insertCategory->execute([$remark]);
                }
            }
            $changed = true;
            $renamedFrom = null;
            if ($existing === null) {
                $insert = $pdo->prepare('INSERT INTO product (name_product, code_product, price_product, Volume_constraint, Service_time, Location, agent, data_limit_reset, note, category, hide_panel, one_buy_status, ip_limit, hwid_limit, bw_download_mbps, bw_upload_mbps, symbolic_limit_enabled, symbolic_limit_users) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $insert->execute([
                    $values['name_product'],
                    self::uniqueCode($pdo),
                    $values['price_product'],
                    $values['Volume_constraint'],
                    $values['Service_time'],
                    $values['Location'],
                    $values['agent'],
                    'no_reset',
                    $values['note'],
                    $values['category'],
                    '{}',
                    '0',
                    $values['ip_limit'],
                    $values['hwid_limit'],
                    $values['bw_download_mbps'],
                    $values['bw_upload_mbps'],
                    $values['symbolic_limit_enabled'],
                    $values['symbolic_limit_users'],
                ]);
                $productId = (int) $pdo->lastInsertId();
                if ($productId <= 0) {
                    throw new \RuntimeException('product insert returned no id');
                }
            } else {
                $changes = [];
                foreach (self::OWNED_COLUMNS as $column) {
                    if (!array_key_exists($column, $values)) {
                        continue;
                    }
                    $current = (string) ($existing[$column] ?? '');
                    $next = (string) $values[$column];
                    if ($current === $next) {
                        continue;
                    }
                    if (($column === 'category' || $column === 'Location') && self::sameSet(self::splitCsv($current), self::splitCsv($next))) {
                        continue;
                    }
                    $changes[$column] = $next;
                }
                $changed = (bool) $changes;
                if ($changes) {
                    $assignments = [];
                    $params = [];
                    foreach ($changes as $column => $next) {
                        $assignments[] = "`{$column}` = ?";
                        $params[] = $next;
                    }
                    $params[] = $productId;
                    $update = $pdo->prepare('UPDATE product SET ' . implode(', ', $assignments) . ' WHERE id = ?');
                    $update->execute($params);
                    if (isset($changes['name_product'])) {
                        $renamedFrom = (string) ($existing['name_product'] ?? '');
                        $cascade = $pdo->prepare('UPDATE invoice SET name_product = ? WHERE name_product = ?');
                        $cascade->execute([$changes['name_product'], $renamedFrom]);
                    }
                }
            }
            if ($ownsTransaction) {
                $pdo->commit();
                $ownsTransaction = false;
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[ProductCatalog::save] ' . $e->getMessage());
            return self::failure('error', 'ذخیره‌سازی محصول با خطا مواجه شد. لطفاً دوباره تلاش کنید.');
        } finally {
            self::releaseLock($pdo, $lock);
        }
        $touched = ['product', 'category'];
        if ($renamedFrom !== null) {
            $touched[] = 'invoice';
        }
        self::bustCaches($touched);
        return [
            'ok' => true,
            'code' => 'saved',
            'message' => '',
            'errors' => [],
            'id' => $productId,
            'changed' => $changed,
            'created_categories' => $prepared['create'],
        ];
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
                error_log('[ProductCatalog::bustCaches] ' . $e->getMessage());
            }
        }
    }

    private static function prepare(array $draft, ?array $existing, array $panelRows, array $categoryRows, bool $allowAllGroup): array
    {
        $errors = [];
        $values = [];
        $add = static function (string $field, string $code, string $message) use (&$errors) {
            $errors[] = ['field' => $field, 'code' => $code, 'message' => $message];
        };

        $name = (string) ($draft['name'] ?? '');
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? $name;
        $name = trim($name);
        $existingName = $existing !== null ? (string) ($existing['name_product'] ?? '') : null;
        if ($name === '') {
            $add('name', 'required', 'نام محصول نمی‌تواند خالی باشد.');
        } elseif ($name !== $existingName && mb_strlen($name, 'UTF-8') > self::NAME_MAX) {
            $add('name', 'too_long', 'نام محصول باید حداکثر ' . self::NAME_MAX . ' کاراکتر باشد.');
        }
        $values['name_product'] = $name;

        $numeric = [
            ['volume', 'Volume_constraint', 'حجم محصول'],
            ['duration', 'Service_time', 'زمان محصول'],
            ['price', 'price_product', 'قیمت محصول'],
        ];
        foreach ($numeric as [$key, $column, $label]) {
            $raw = (string) ($draft[$key] ?? '');
            if ($existing !== null && trim($raw) !== '' && $raw === (string) ($existing[$column] ?? '')) {
                $values[$column] = $raw;
                continue;
            }
            $parsed = self::parseDecimal($raw);
            if ($parsed === null) {
                $add($key, 'invalid', $label . ' باید یک عدد معتبر (۰ یا بیشتر) باشد.');
            } else {
                $values[$column] = $parsed;
            }
        }

        $knownPanels = [];
        foreach ($panelRows as $panelRow) {
            $knownPanels[] = (string) $panelRow['name_panel'];
        }
        $panels = self::cleanList((array) ($draft['panels'] ?? []));
        if (in_array('/all', $panels, true)) {
            $panels = ['/all'];
        }
        $existingPanels = $existing !== null ? self::splitCsv($existing['Location'] ?? '') : [];
        if (!$panels) {
            if (!($existing !== null && !$existingPanels)) {
                $add('panels', 'required', 'حداقل یک پنل یا گزینه «تمام پنل‌ها» باید انتخاب شود.');
            }
        } elseif ($panels !== ['/all']) {
            foreach ($panels as $panelName) {
                if (!in_array($panelName, $knownPanels, true) && !in_array($panelName, $existingPanels, true)) {
                    $add('panels', 'unknown', 'پنل «' . $panelName . '» دیگر وجود ندارد.');
                }
            }
        }
        $location = implode(',', $panels);
        if (mb_strlen($location, 'UTF-8') > self::CSV_MAX && !($existing !== null && $location === (string) ($existing['Location'] ?? ''))) {
            $add('panels', 'too_long', 'تعداد پنل‌های انتخاب‌شده بیش از حد مجاز است.');
        }
        $values['Location'] = $location;

        $group = strtolower(trim((string) ($draft['group'] ?? '')));
        $existingGroup = $existing !== null ? strtolower(trim((string) ($existing['agent'] ?? ''))) : '';
        $allowedGroups = self::GROUPS;
        if ($allowAllGroup) {
            $allowedGroups[] = 'all';
        }
        if ($existingGroup !== '') {
            $allowedGroups[] = $existingGroup;
        }
        if (!in_array($group, $allowedGroups, true)) {
            $add('group', 'invalid', 'گروه کاربری نامعتبر است.');
        } else {
            $values['agent'] = ($existing !== null && $group === $existingGroup) ? (string) $existing['agent'] : $group;
        }

        $remarks = [];
        foreach ($categoryRows as $categoryRow) {
            $remarks[] = (string) $categoryRow['remark'];
        }
        $selectedExisting = [];
        $create = [];
        foreach ((array) ($draft['categories'] ?? []) as $rawCategory) {
            $category = self::cleanCategoryName($rawCategory);
            if ($category === '') {
                continue;
            }
            $match = null;
            foreach ($remarks as $remark) {
                if (\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals($remark, $category)) {
                    $match = $remark;
                    break;
                }
            }
            if ($match !== null) {
                if (!in_array($match, $selectedExisting, true)) {
                    $selectedExisting[] = $match;
                }
                continue;
            }
            $pendingMatch = false;
            foreach ($create as $pending) {
                if (\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals($pending, $category)) {
                    $pendingMatch = true;
                    break;
                }
            }
            if ($pendingMatch) {
                continue;
            }
            $nameError = self::categoryNameError($category);
            if ($nameError !== null) {
                $add('categories', 'invalid_name', $nameError);
                continue;
            }
            $create[] = $category;
        }
        $orderedExisting = [];
        foreach ($remarks as $remark) {
            if (in_array($remark, $selectedExisting, true) && !in_array($remark, $orderedExisting, true)) {
                $orderedExisting[] = $remark;
            }
        }
        $categoryTokens = array_merge($orderedExisting, $create);
        $categoryCsv = implode(',', $categoryTokens);
        if (mb_strlen($categoryCsv, 'UTF-8') > self::CSV_MAX && !($existing !== null && self::sameSet($categoryTokens, self::splitCsv($existing['category'] ?? '')))) {
            $add('categories', 'too_long', 'مجموع نام دسته‌بندی‌های انتخاب‌شده بیش از ۵۰۰ کاراکتر است.');
        }
        $values['category'] = $categoryCsv;

        $limits = [
            ['ip', 'ip_limit', 'محدودیت IP', self::LIMIT_MAX],
            ['hwid', 'hwid_limit', 'محدودیت HWID', self::LIMIT_MAX],
            ['bw_down', 'bw_download_mbps', 'محدودیت پهنای باند دانلود', self::BW_MAX],
            ['bw_up', 'bw_upload_mbps', 'محدودیت پهنای باند آپلود', self::BW_MAX],
        ];
        foreach ($limits as [$key, $column, $label, $max]) {
            $raw = $draft[$key] ?? 0;
            $parsed = self::parseInteger($raw, 0, $max);
            if ($parsed !== null) {
                $values[$column] = (string) $parsed;
            } elseif ($existing !== null && (string) self::limitFromStored($existing[$column] ?? '0') === (string) self::limitFromStored($raw)) {
                $values[$column] = (string) self::limitFromStored($raw);
            } else {
                $add($key, 'invalid', $label . ' باید عددی بین ۰ تا ' . $max . ' باشد.');
            }
        }

        $symbolicOn = !empty($draft['sym_on']);
        $symbolicUsers = self::parseInteger($draft['sym_users'] ?? 0, 0, self::LIMIT_MAX);
        if ($symbolicUsers === null) {
            $add('symbolic', 'invalid', 'تعداد کاربر Limiet باید عددی بین ۰ تا ' . self::LIMIT_MAX . ' باشد.');
        } elseif ($symbolicOn && $symbolicUsers < 1) {
            $add('symbolic', 'invalid', 'در صورت فعال بودن Limiet، تعداد کاربر باید بین ۱ تا ' . self::LIMIT_MAX . ' باشد.');
        } else {
            $values['symbolic_limit_enabled'] = $symbolicOn ? '1' : '0';
            $values['symbolic_limit_users'] = $symbolicOn ? (string) $symbolicUsers : '0';
        }

        $note = (string) ($draft['note'] ?? '');
        $note = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $note) ?? $note);
        if (mb_strlen($note, 'UTF-8') > self::NOTE_MAX && !($existing !== null && $note === trim((string) ($existing['note'] ?? '')))) {
            $add('note', 'too_long', 'یادداشت محصول باید حداکثر ' . self::NOTE_MAX . ' کاراکتر باشد.');
        }
        $values['note'] = ($existing !== null && $note === trim((string) ($existing['note'] ?? ''))) ? (string) ($existing['note'] ?? '') : $note;

        return ['errors' => $errors, 'values' => $values, 'create' => $create];
    }

    private static function cleanList(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $item = trim((string) $item);
            if ($item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    public static function cleanCategoryName($value): string
    {
        $value = (string) $value;
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return trim($value);
    }

    public static function categoryNameError(string $name): ?string
    {
        if ($name === '') {
            return 'نام دسته‌بندی نمی‌تواند خالی باشد.';
        }
        if (strpos($name, ',') !== false) {
            return 'نام دسته‌بندی نمی‌تواند شامل ویرگول انگلیسی (,) باشد.';
        }
        if (mb_strlen($name, 'UTF-8') > self::CATEGORY_MAX) {
            return 'نام دسته‌بندی باید حداکثر ' . self::CATEGORY_MAX . ' کاراکتر باشد.';
        }
        $normalized = \Faoxima\Telegram\Support\AdminInput::nmNormalizeText($name);
        if (ctype_digit(self::normalizeNumber($normalized))) {
            return 'نام دسته‌بندی نمی‌تواند فقط عدد باشد.';
        }
        if (strtolower($normalized) === 'all' || $normalized === self::NO_CATEGORY_LABEL) {
            return 'این نام برای دسته‌بندی مجاز نیست.';
        }
        return null;
    }

    private static function sameSet(array $a, array $b): bool
    {
        $a = array_values(array_unique($a));
        $b = array_values(array_unique($b));
        sort($a);
        sort($b);
        return $a === $b;
    }

    private static function nameTaken(PDO $pdo, string $name, ?int $excludeId): bool
    {
        if ($excludeId !== null) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE name_product = ? AND id <> ?');
            $stmt->execute([$name, $excludeId]);
        } else {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE name_product = ?');
            $stmt->execute([$name]);
        }
        return (int) $stmt->fetchColumn() > 0;
    }

    private static function duplicateError(): array
    {
        return ['field' => 'name', 'code' => 'duplicate', 'message' => 'محصولی با این نام از قبل وجود دارد.'];
    }

    private static function uniqueCode(PDO $pdo): string
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM product WHERE code_product = ?');
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = bin2hex(random_bytes(2));
            $stmt->execute([$code]);
            $count = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($count === 0) {
                return $code;
            }
        }
        return bin2hex(random_bytes(4));
    }

    private static function fetchOrdered(PDO $pdo, string $table): array
    {
        $queries = [
            "SELECT * FROM `{$table}` ORDER BY (position = 0) ASC, position ASC, id ASC",
            "SELECT * FROM `{$table}` ORDER BY id ASC",
        ];
        foreach ($queries as $sql) {
            try {
                $stmt = $pdo->query($sql);
                if ($stmt !== false) {
                    return $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
            } catch (Throwable $e) {
            }
        }
        return [];
    }

    private static function acquireLock(PDO $pdo): ?string
    {
        try {
            $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            $name = 'fx_pc_' . md5($database);
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
            $stmt->execute([$name]);
            $acquired = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            return $acquired === 1 ? $name : null;
        } catch (Throwable $e) {
            error_log('[ProductCatalog::acquireLock] ' . $e->getMessage());
            return null;
        }
    }

    private static function releaseLock(PDO $pdo, string $name): void
    {
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$name]);
            $stmt->closeCursor();
        } catch (Throwable $e) {
            error_log('[ProductCatalog::releaseLock] ' . $e->getMessage());
        }
    }

    private static function failure(string $code, string $message, array $errors = []): array
    {
        return [
            'ok' => false,
            'code' => $code,
            'message' => $message,
            'errors' => $errors,
            'id' => null,
            'changed' => false,
            'created_categories' => [],
        ];
    }
}
