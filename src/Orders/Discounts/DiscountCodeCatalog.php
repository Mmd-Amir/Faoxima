<?php

namespace Faoxima\Orders\Discounts;

use PDO;
use Throwable;

final class DiscountCodeCatalog
{
    public const TABLE = 'DiscountSell';
    public const VALUE_TYPES = ['percent', 'amount', 'free'];
    public const TARGETING_MODES = ['none', 'category', 'panel'];
    public const AMOUNT_MAX = 100000000;
    public const CSV_MAX = 500;
    public const SECTION_CSV_MAX = 200;
    public const OWNED_COLUMNS = [
        'codeDiscount', 'price', 'limitDiscount', 'agent', 'usefirst', 'useuser', 'code_product',
        'code_panel', 'time', 'type', 'section', 'value_type', 'target_user', 'targeting_mode', 'code_category',
    ];

    public static function sectionOptions(): array
    {
        return [
            'all' => 'همه بخش‌ها',
            'buy' => 'خرید سرویس',
            'extend' => 'تمدید سرویس',
            'volume' => 'حجم اضافه',
            'time' => 'زمان اضافه',
            'charge' => 'شارژ کیف پول',
        ];
    }

    public static function agentOptions(): array
    {
        return [
            'allusers' => 'همه کاربران',
            'f' => 'فقط کاربر عادی',
            'n' => 'فقط نمایندگان',
            'n2' => 'فقط نمایندگان پیشرفته',
        ];
    }

    public static function valueTypeLabels(): array
    {
        return ['percent' => 'درصدی', 'amount' => 'مبلغی', 'free' => 'رایگان'];
    }

    public static function defaults(): array
    {
        return [
            'code' => '',
            'vtype' => 'percent',
            'value' => '',
            'limit' => 0,
            'exp' => 0,
            'exp_set' => false,
            'sections' => ['all'],
            'agents' => ['allusers'],
            'tmode' => 'none',
            'categories' => [],
            'panels' => [],
            'target' => '',
            'first' => false,
            'once' => false,
            'once_raw' => 1,
        ];
    }

    public static function kindOf(array $row): string
    {
        $kind = strtolower(trim((string) ($row['value_type'] ?? '')));
        if (in_array($kind, self::VALUE_TYPES, true)) {
            return $kind;
        }
        $legacy = strtolower(trim((string) ($row['type'] ?? '')));
        return in_array($legacy, self::VALUE_TYPES, true) ? $legacy : 'percent';
    }

    public static function sectionsOf(array $row): array
    {
        $sections = CodeCatalogSupport::splitCsv($row['section'] ?? '');
        if (!$sections) {
            $legacy = trim((string) ($row['type'] ?? ''));
            $sections = [in_array($legacy, ['buy', 'extend'], true) ? $legacy : 'all'];
        }
        return $sections;
    }

    public static function agentsOf(array $row): array
    {
        return self::normalizeAgents(CodeCatalogSupport::splitCsv($row['agent'] ?? ''));
    }

    public static function normalizeAgents(array $agents): array
    {
        $out = [];
        foreach ($agents as $agent) {
            $agent = trim((string) $agent);
            if ($agent === 'all') {
                $agent = 'allusers';
            }
            if ($agent !== '' && !in_array($agent, $out, true)) {
                $out[] = $agent;
            }
        }
        return $out ?: ['allusers'];
    }

    public static function targetingOf(array $row): array
    {
        $mode = (string) ($row['targeting_mode'] ?? '');
        $mode = in_array($mode, ['category', 'panel'], true) ? $mode : 'none';
        $categories = array_values(array_filter(CodeCatalogSupport::splitCsv($row['code_category'] ?? ''), static function (string $name): bool {
            return $name !== 'all';
        }));
        $panels = array_values(array_filter(CodeCatalogSupport::splitCsv($row['code_panel'] ?? ''), static function (string $code): bool {
            return $code !== '/all';
        }));
        $product = trim((string) ($row['code_product'] ?? ''));
        $legacyScope = $mode === 'none' && (($product !== '' && $product !== 'all') || $panels);
        return ['mode' => $mode, 'categories' => $categories, 'panels' => $panels, 'legacy_scope' => $legacyScope];
    }

    public static function draftFromRow(array $row): array
    {
        $kind = self::kindOf($row);
        $targeting = self::targetingOf($row);
        $price = trim((string) ($row['price'] ?? ''));
        $useUser = CodeCatalogSupport::counter($row['useuser'] ?? '0');
        return [
            'code' => (string) ($row['codeDiscount'] ?? ''),
            'vtype' => $kind,
            'value' => $kind === 'free' ? '' : $price,
            'limit' => CodeCatalogSupport::counter($row['limitDiscount'] ?? '0'),
            'exp' => CodeCatalogSupport::storedTimestamp($row['time'] ?? '0'),
            'exp_set' => false,
            'sections' => self::sectionsOf($row),
            'agents' => self::agentsOf($row),
            'tmode' => $targeting['mode'],
            'categories' => $targeting['mode'] === 'category' ? $targeting['categories'] : [],
            'panels' => $targeting['mode'] === 'panel' ? $targeting['panels'] : [],
            'target' => trim((string) ($row['target_user'] ?? '')),
            'first' => (string) ($row['usefirst'] ?? '') === '1',
            'once' => $useUser > 0,
            'once_raw' => $useUser > 0 ? $useUser : 1,
        ];
    }

    public static function normalizeDraft(array $draft): array
    {
        $draft = array_merge(self::defaults(), $draft);
        $draft['code'] = CodeCatalogSupport::normalizeText($draft['code']);
        $draft['vtype'] = (string) $draft['vtype'];
        $draft['value'] = (string) $draft['value'];
        $draft['limit'] = (int) $draft['limit'];
        $draft['exp'] = max(0, (int) $draft['exp']);
        $draft['exp_set'] = (bool) $draft['exp_set'];
        $draft['sections'] = array_values(array_unique(array_map('strval', (array) $draft['sections'])));
        $draft['agents'] = self::normalizeAgents((array) $draft['agents']);
        $draft['tmode'] = (string) $draft['tmode'];
        $draft['categories'] = array_values(array_unique(array_map('strval', (array) $draft['categories'])));
        $draft['panels'] = array_values(array_unique(array_map('strval', (array) $draft['panels'])));
        $draft['target'] = trim((string) $draft['target']);
        $draft['first'] = (bool) $draft['first'];
        $draft['once'] = (bool) $draft['once'];
        $draft['once_raw'] = max(1, (int) $draft['once_raw']);
        return $draft;
    }

    public static function fingerprint(array $row): string
    {
        $parts = [];
        foreach (self::OWNED_COLUMNS as $column) {
            $parts[$column] = (string) ($row[$column] ?? '');
        }
        return sha1((string) json_encode($parts, JSON_UNESCAPED_UNICODE));
    }

    public static function find(PDO $pdo, int $id): ?array
    {
        return CodeCatalogSupport::findById($pdo, self::TABLE, $id);
    }

    public static function countMatching(PDO $pdo, array $criteria): int
    {
        return CodeCatalogSupport::countWhere($pdo, self::TABLE, 'codeDiscount', 'time', $criteria);
    }

    public static function rows(PDO $pdo, array $criteria, int $limit, int $offset): array
    {
        return CodeCatalogSupport::rows($pdo, self::TABLE, 'codeDiscount', 'time', $criteria, $limit, $offset);
    }

    public static function page(PDO $pdo, array $criteria, int $page, int $perPage): array
    {
        return CodeCatalogSupport::page($pdo, self::TABLE, 'codeDiscount', 'time', $criteria, $page, $perPage);
    }

    public static function usageOf(array $row): array
    {
        return CodeCatalogSupport::usage($row['usedDiscount'] ?? '0', $row['limitDiscount'] ?? '0');
    }

    public static function stateOf(array $row, ?int $now = null): string
    {
        return CodeCatalogSupport::statusOf($row['status'] ?? '', CodeCatalogSupport::storedTimestamp($row['time'] ?? '0'), $now);
    }

    public static function describeValue(array $row): string
    {
        return DiscountRules::describe($row);
    }

    public static function validate(PDO $pdo, array $draft, ?int $id = null): array
    {
        $draft = self::normalizeDraft($draft);
        $errors = [];
        $add = static function (string $field, string $message) use (&$errors): void {
            $errors[] = CodeCatalogSupport::error($field, $message);
        };

        if ($draft['code'] === '') {
            $add('code', 'کد تخفیف نمی‌تواند خالی باشد.');
        } elseif (!preg_match(CodeCatalogSupport::CODE_PATTERN, $draft['code'])) {
            $add('code', 'کد تخفیف فقط شامل حروف انگلیسی، عدد، خط تیره و آندرلاین (۲ تا ۴۰ کاراکتر).');
        } else {
            try {
                if (CodeCatalogSupport::codeTaken($pdo, self::TABLE, 'codeDiscount', $draft['code'], (int) $id)) {
                    $add('code', 'این کد تخفیف از قبل ثبت شده است.');
                }
            } catch (Throwable $e) {
            }
        }

        if (!in_array($draft['vtype'], self::VALUE_TYPES, true)) {
            $add('vtype', 'نوع تخفیف نامعتبر است.');
        } elseif ($draft['vtype'] === 'percent') {
            $number = CodeCatalogSupport::parseDecimal($draft['value']);
            if ($number === null || (float) $number <= 0 || (float) $number > 100) {
                $add('value', 'درصد تخفیف باید بین ۱ تا ۱۰۰ باشد.');
            }
        } elseif ($draft['vtype'] === 'amount') {
            $number = CodeCatalogSupport::parseDecimal($draft['value']);
            if ($number === null || (float) $number <= 0) {
                $add('value', 'مبلغ تخفیف باید بزرگ‌تر از صفر باشد.');
            } elseif ((float) $number > self::AMOUNT_MAX) {
                $add('value', 'مبلغ تخفیف بیش از حد بزرگ است.');
            }
        }

        if ($draft['limit'] < 0) {
            $add('limit', 'سقف کل استفاده نمی‌تواند منفی باشد.');
        } elseif ($draft['limit'] > CodeCatalogSupport::LIMIT_MAX) {
            $add('limit', 'سقف کل استفاده بیش از حد بزرگ است.');
        }

        if ($draft['exp_set'] && $draft['exp'] !== 0 && $draft['exp'] <= time()) {
            $add('exp', 'زمان انقضا باید در آینده باشد.');
        }

        $sectionOptions = array_keys(self::sectionOptions());
        if (!$draft['sections']) {
            $add('sections', 'حداقل یک بخش کد باید انتخاب شود.');
        } elseif (array_diff($draft['sections'], $sectionOptions) !== []) {
            $add('sections', 'بخش کد نامعتبر است.');
        } elseif (strlen(CodeCatalogSupport::joinCsv($draft['sections'])) > self::SECTION_CSV_MAX) {
            $add('sections', 'فهرست بخش‌ها بیش از حد طولانی است.');
        }

        if (array_diff($draft['agents'], array_keys(self::agentOptions())) !== []) {
            $add('agents', 'گروه هدف نامعتبر است.');
        } elseif (strlen(CodeCatalogSupport::joinCsv($draft['agents'])) > self::CSV_MAX) {
            $add('agents', 'فهرست گروه‌های هدف بیش از حد طولانی است.');
        }

        if ($draft['target'] !== '' && CodeCatalogSupport::parseUserId($draft['target']) === null) {
            $add('target', 'آیدی عددی کاربر هدف نامعتبر است.');
        }

        if (!in_array($draft['tmode'], self::TARGETING_MODES, true)) {
            $add('tmode', 'نحوه هدف‌گیری نامعتبر است.');
        } elseif ($draft['tmode'] === 'category') {
            if (!$draft['categories']) {
                $add('categories', 'حداقل یک دسته‌بندی باید انتخاب شود.');
            } elseif (self::containsComma($draft['categories'])) {
                $add('categories', 'نام دسته‌بندی انتخاب‌شده شامل ویرگول است و در کد تخفیف ذخیره نمی‌شود.');
            } elseif (strlen(CodeCatalogSupport::joinCsv($draft['categories'])) > self::CSV_MAX) {
                $add('categories', 'فهرست دسته‌بندی‌ها بیش از حد طولانی است.');
            }
        } elseif ($draft['tmode'] === 'panel') {
            if (!$draft['panels']) {
                $add('panels', 'حداقل یک پنل باید انتخاب شود.');
            } elseif (self::containsComma($draft['panels'])) {
                $add('panels', 'کد پنل انتخاب‌شده نامعتبر است.');
            } elseif (strlen(CodeCatalogSupport::joinCsv($draft['panels'])) > self::CSV_MAX) {
                $add('panels', 'فهرست پنل‌ها بیش از حد طولانی است.');
            }
        }

        return $errors;
    }

    public static function create(PDO $pdo, array $draft): array
    {
        $draft = self::normalizeDraft($draft);
        $lock = CodeCatalogSupport::acquireLock($pdo, 'discount');
        if ($lock === null) {
            return CodeCatalogSupport::result(false, 'busy', 'عملیات دیگری روی کدهای تخفیف در حال انجام است؛ چند لحظه بعد دوباره تلاش کنید.');
        }
        try {
            $errors = self::validate($pdo, $draft, null);
            if ($errors) {
                return CodeCatalogSupport::result(false, 'invalid', (string) $errors[0]['message'], ['errors' => $errors]);
            }
            $values = self::columnsFromDraft($draft);
            $stmt = $pdo->prepare(
                'INSERT INTO DiscountSell
                 (codeDiscount, price, limitDiscount, agent, usefirst, useuser, code_product, code_panel, time, type, usedDiscount, section, value_type, target_user, status, targeting_mode, code_category)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $values['codeDiscount'],
                $values['price'],
                $values['limitDiscount'],
                $values['agent'],
                $values['usefirst'],
                $values['useuser'],
                $values['code_product'],
                $values['code_panel'],
                $values['time'],
                $values['type'],
                '0',
                $values['section'],
                $values['value_type'],
                $values['target_user'],
                'active',
                $values['targeting_mode'],
                $values['code_category'],
            ]);
            $id = (int) $pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('[DiscountCodeCatalog::create] ' . $e->getMessage());
            return CodeCatalogSupport::result(false, 'error', 'ثبت کد تخفیف با خطا مواجه شد. لطفاً دوباره تلاش کنید.');
        } finally {
            CodeCatalogSupport::releaseLock($pdo, $lock);
        }
        CodeCatalogSupport::bustCaches([self::TABLE]);
        return CodeCatalogSupport::result(true, 'created', '', ['id' => $id]);
    }

    public static function update(PDO $pdo, int $id, array $draft, ?string $baseline = null): array
    {
        $draft = self::normalizeDraft($draft);
        $lock = CodeCatalogSupport::acquireLock($pdo, 'discount');
        if ($lock === null) {
            return CodeCatalogSupport::result(false, 'busy', 'عملیات دیگری روی کدهای تخفیف در حال انجام است؛ چند لحظه بعد دوباره تلاش کنید.');
        }
        $ownsTransaction = false;
        $renamed = false;
        $changes = [];
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $ownsTransaction = true;
            }
            $stmt = $pdo->prepare('SELECT * FROM DiscountSell WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($existing)) {
                return self::abort($pdo, $ownsTransaction, 'not_found', 'کد تخفیف مورد نظر یافت نشد؛ ممکن است حذف شده باشد.');
            }
            if ($baseline !== null && !hash_equals($baseline, self::fingerprint($existing))) {
                return self::abort($pdo, $ownsTransaction, 'stale', 'این کد تخفیف پس از شروع ویرایش تغییر کرده است. ویرایش را دوباره از ابتدا شروع کنید.');
            }
            $errors = self::validate($pdo, $draft, $id);
            if ($errors) {
                return self::abort($pdo, $ownsTransaction, 'invalid', (string) $errors[0]['message'], $errors);
            }
            $changes = self::changesFor($existing, $draft);
            $oldCode = (string) ($existing['codeDiscount'] ?? '');
            if (isset($changes['codeDiscount'])) {
                $renamed = true;
                self::cascadeRename($pdo, $oldCode, (string) $changes['codeDiscount']);
            }
            if ($changes) {
                $assignments = [];
                $params = [];
                foreach ($changes as $column => $value) {
                    $assignments[] = "`{$column}` = ?";
                    $params[] = $value;
                }
                $params[] = $id;
                $pdo->prepare('UPDATE DiscountSell SET ' . implode(', ', $assignments) . ' WHERE id = ?')->execute($params);
            }
            if ($ownsTransaction) {
                $pdo->commit();
                $ownsTransaction = false;
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('[DiscountCodeCatalog::update] ' . $e->getMessage());
            return CodeCatalogSupport::result(false, 'error', 'ذخیره کد تخفیف با خطا مواجه شد. لطفاً دوباره تلاش کنید.');
        } finally {
            CodeCatalogSupport::releaseLock($pdo, $lock);
        }
        CodeCatalogSupport::bustCaches([self::TABLE]);
        return CodeCatalogSupport::result(true, 'saved', '', ['id' => $id, 'changed' => (bool) $changes, 'renamed' => $renamed]);
    }

    public static function delete(PDO $pdo, int $id, ?string $baseline = null): array
    {
        $ownsTransaction = false;
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $ownsTransaction = true;
            }
            $stmt = $pdo->prepare('SELECT * FROM DiscountSell WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($existing)) {
                return self::abort($pdo, $ownsTransaction, 'not_found', 'کد تخفیف مورد نظر یافت نشد؛ ممکن است قبلاً حذف شده باشد.');
            }
            if ($baseline !== null && !hash_equals($baseline, self::fingerprint($existing))) {
                return self::abort($pdo, $ownsTransaction, 'stale', 'این کد تخفیف پس از نمایش تغییر کرده است. اطلاعات به‌روز را بررسی کنید.');
            }
            $pdo->prepare('DELETE FROM DiscountSell WHERE id = ?')->execute([$id]);
            if ($ownsTransaction) {
                $pdo->commit();
                $ownsTransaction = false;
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('[DiscountCodeCatalog::delete] ' . $e->getMessage());
            return CodeCatalogSupport::result(false, 'error', 'حذف کد تخفیف با خطا مواجه شد. لطفاً دوباره تلاش کنید.');
        }
        CodeCatalogSupport::bustCaches([self::TABLE]);
        return CodeCatalogSupport::result(true, 'deleted', '', ['id' => $id, 'label' => (string) ($existing['codeDiscount'] ?? '')]);
    }

    public static function deleteMany(PDO $pdo, array $ids): array
    {
        $outcome = CodeCatalogSupport::deleteIds($pdo, self::TABLE, $ids);
        if ($outcome['deleted'] > 0) {
            CodeCatalogSupport::bustCaches([self::TABLE]);
        }
        return $outcome;
    }

    public static function deleteMatching(PDO $pdo, array $criteria): array
    {
        if (!CodeCatalogSupport::criteriaActive($criteria)) {
            return ['matched' => 0, 'deleted' => 0, 'failed' => false];
        }
        try {
            $ids = CodeCatalogSupport::matchingIds($pdo, self::TABLE, 'codeDiscount', 'time', $criteria);
        } catch (Throwable $e) {
            error_log('[DiscountCodeCatalog::deleteMatching] ' . $e->getMessage());
            return ['matched' => 0, 'deleted' => 0, 'failed' => true];
        }
        if (!$ids) {
            return ['matched' => 0, 'deleted' => 0, 'failed' => false];
        }
        $outcome = self::deleteMany($pdo, $ids);
        return ['matched' => count($ids), 'deleted' => $outcome['deleted'], 'failed' => $outcome['failed']];
    }

    public static function resetUsage(PDO $pdo, int $id, ?string $baseline = null): array
    {
        $ownsTransaction = false;
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $ownsTransaction = true;
            }
            $stmt = $pdo->prepare('SELECT * FROM DiscountSell WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($existing)) {
                return self::abort($pdo, $ownsTransaction, 'not_found', 'کد تخفیف مورد نظر یافت نشد؛ ممکن است حذف شده باشد.');
            }
            if ($baseline !== null && !hash_equals($baseline, self::fingerprint($existing))) {
                return self::abort($pdo, $ownsTransaction, 'stale', 'این کد تخفیف پس از نمایش تغییر کرده است. اطلاعات به‌روز را بررسی کنید.');
            }
            $previous = CodeCatalogSupport::counter($existing['usedDiscount'] ?? '0');
            $pdo->prepare("UPDATE DiscountSell SET usedDiscount = '0' WHERE id = ?")->execute([$id]);
            if ($ownsTransaction) {
                $pdo->commit();
                $ownsTransaction = false;
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('[DiscountCodeCatalog::resetUsage] ' . $e->getMessage());
            return CodeCatalogSupport::result(false, 'error', 'بازنشانی شمارنده با خطا مواجه شد. لطفاً دوباره تلاش کنید.');
        }
        CodeCatalogSupport::bustCaches([self::TABLE]);
        return CodeCatalogSupport::result(true, 'reset', '', ['id' => $id, 'previous' => $previous, 'label' => (string) ($existing['codeDiscount'] ?? '')]);
    }

    private static function columnsFromDraft(array $draft): array
    {
        $free = $draft['vtype'] === 'free';
        $codeCategory = 'all';
        $codePanel = '/all';
        if ($draft['tmode'] === 'category') {
            $codeCategory = CodeCatalogSupport::joinCsv($draft['categories']);
        } elseif ($draft['tmode'] === 'panel') {
            $codePanel = CodeCatalogSupport::joinCsv($draft['panels']);
        }
        $sections = CodeCatalogSupport::joinCsv($draft['sections']);
        return [
            'codeDiscount' => $draft['code'],
            'price' => $free ? '0' : (string) CodeCatalogSupport::parseDecimal($draft['value']),
            'limitDiscount' => (string) $draft['limit'],
            'agent' => CodeCatalogSupport::joinCsv($draft['agents']),
            'usefirst' => $draft['first'] ? '1' : '0',
            'useuser' => $draft['once'] ? (string) max(1, (int) $draft['once_raw']) : '0',
            'code_product' => 'all',
            'code_panel' => $codePanel,
            'time' => (string) $draft['exp'],
            'type' => $sections,
            'section' => $sections,
            'value_type' => $draft['vtype'],
            'target_user' => $draft['target'] === '' ? null : (string) CodeCatalogSupport::parseUserId($draft['target']),
            'targeting_mode' => $draft['tmode'],
            'code_category' => $codeCategory,
        ];
    }

    private static function changesFor(array $existing, array $draft): array
    {
        $next = self::columnsFromDraft($draft);
        $orig = self::draftFromRow($existing);
        $changes = [];

        if ($draft['code'] !== (string) ($existing['codeDiscount'] ?? '')) {
            $changes['codeDiscount'] = $next['codeDiscount'];
        }

        if ($draft['vtype'] !== $orig['vtype']) {
            $changes['value_type'] = $next['value_type'];
            $changes['price'] = $next['price'];
        } elseif ($draft['vtype'] !== 'free') {
            $currentValue = (float) trim((string) ($existing['price'] ?? '0'));
            if ($currentValue !== (float) $next['price']) {
                $changes['price'] = $next['price'];
            }
        }

        if ((int) $draft['limit'] !== $orig['limit']) {
            $changes['limitDiscount'] = $next['limitDiscount'];
        }

        if (!CodeCatalogSupport::sameSet($draft['agents'], $orig['agents'])) {
            $changes['agent'] = $next['agent'];
        }

        if ($draft['first'] !== $orig['first']) {
            $changes['usefirst'] = $next['usefirst'];
        }

        if ($draft['once'] !== $orig['once']) {
            $changes['useuser'] = $next['useuser'];
        }

        if (!CodeCatalogSupport::sameSet($draft['sections'], $orig['sections'])) {
            $changes['section'] = $next['section'];
            $changes['type'] = $next['type'];
        }

        if ($draft['target'] !== $orig['target']) {
            $changes['target_user'] = $next['target_user'];
        }

        $targetingChanged = $draft['tmode'] !== $orig['tmode']
            || !CodeCatalogSupport::sameSet($draft['categories'], $orig['categories'])
            || !CodeCatalogSupport::sameSet($draft['panels'], $orig['panels']);
        if ($targetingChanged) {
            $changes['targeting_mode'] = $next['targeting_mode'];
            $changes['code_category'] = $next['code_category'];
            $changes['code_panel'] = $next['code_panel'];
            $changes['code_product'] = $next['code_product'];
        }

        if ($draft['exp_set'] && (int) $draft['exp'] !== $orig['exp']) {
            $changes['time'] = $next['time'];
            if (strtolower(trim((string) ($existing['status'] ?? ''))) === 'expired' && ((int) $draft['exp'] === 0 || (int) $draft['exp'] > time())) {
                $changes['status'] = 'active';
            }
        }

        return $changes;
    }

    private static function cascadeRename(PDO $pdo, string $oldCode, string $newCode): void
    {
        $sameNamedGift = $pdo->prepare('SELECT 1 FROM Discount WHERE code = ? LIMIT 1');
        $sameNamedGift->execute([$oldCode]);
        $ambiguous = $sameNamedGift->fetchColumn() !== false;
        $sql = $ambiguous
            ? "UPDATE Giftcodeconsumed SET code = ? WHERE code = ? AND kind = 'sell'"
            : "UPDATE Giftcodeconsumed SET code = ? WHERE code = ? AND (kind = 'sell' OR kind IS NULL OR kind = '')";
        $pdo->prepare($sql)->execute([$newCode, $oldCode]);
    }

    private static function containsComma(array $values): bool
    {
        foreach ($values as $value) {
            if (strpos((string) $value, ',') !== false) {
                return true;
            }
        }
        return false;
    }

    private static function abort(PDO $pdo, bool &$ownsTransaction, string $code, string $message, array $errors = []): array
    {
        if ($ownsTransaction && $pdo->inTransaction()) {
            try {
                $pdo->rollBack();
            } catch (Throwable $e) {
            }
        }
        $ownsTransaction = false;
        return CodeCatalogSupport::result(false, $code, $message, ['errors' => $errors]);
    }
}
