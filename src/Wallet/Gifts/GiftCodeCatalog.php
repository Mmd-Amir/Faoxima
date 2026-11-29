<?php

namespace Faoxima\Wallet\Gifts;

use Faoxima\Orders\Discounts\CodeCatalogSupport;
use PDO;
use Throwable;

final class GiftCodeCatalog
{
    public const TABLE = 'Discount';
    public const AMOUNT_MAX = 1000000000;
    public const OWNED_COLUMNS = ['code', 'price', 'limituse', 'target_user', 'expire_at'];

    public static function defaults(): array
    {
        return [
            'code' => '',
            'price' => '',
            'limit' => 0,
            'exp' => 0,
            'exp_set' => false,
            'target' => '',
        ];
    }

    public static function draftFromRow(array $row): array
    {
        $amount = trim((string) ($row['price'] ?? ''));
        return [
            'code' => (string) ($row['code'] ?? ''),
            'price' => $amount,
            'limit' => CodeCatalogSupport::counter($row['limituse'] ?? '0'),
            'exp' => CodeCatalogSupport::storedTimestamp($row['expire_at'] ?? '0'),
            'exp_set' => false,
            'target' => trim((string) ($row['target_user'] ?? '')),
        ];
    }

    public static function normalizeDraft(array $draft): array
    {
        $draft = array_merge(self::defaults(), $draft);
        $draft['code'] = CodeCatalogSupport::normalizeText($draft['code']);
        $draft['price'] = (string) $draft['price'];
        $draft['limit'] = (int) $draft['limit'];
        $draft['exp'] = max(0, (int) $draft['exp']);
        $draft['exp_set'] = (bool) $draft['exp_set'];
        $draft['target'] = trim((string) $draft['target']);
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
        return CodeCatalogSupport::countWhere($pdo, self::TABLE, 'code', 'expire_at', $criteria);
    }

    public static function rows(PDO $pdo, array $criteria, int $limit, int $offset): array
    {
        return CodeCatalogSupport::rows($pdo, self::TABLE, 'code', 'expire_at', $criteria, $limit, $offset);
    }

    public static function page(PDO $pdo, array $criteria, int $page, int $perPage): array
    {
        return CodeCatalogSupport::page($pdo, self::TABLE, 'code', 'expire_at', $criteria, $page, $perPage);
    }

    public static function usageOf(array $row): array
    {
        return CodeCatalogSupport::usage($row['limitused'] ?? '0', $row['limituse'] ?? '0');
    }

    public static function stateOf(array $row, ?int $now = null): string
    {
        return CodeCatalogSupport::statusOf($row['status'] ?? '', CodeCatalogSupport::storedTimestamp($row['expire_at'] ?? '0'), $now);
    }

    public static function amountOf(array $row): int
    {
        return (int) round((float) ($row['price'] ?? 0));
    }

    public static function validate(PDO $pdo, array $draft, ?int $id = null): array
    {
        $draft = self::normalizeDraft($draft);
        $errors = [];
        $add = static function (string $field, string $message) use (&$errors): void {
            $errors[] = CodeCatalogSupport::error($field, $message);
        };

        if ($draft['code'] === '' || !preg_match(CodeCatalogSupport::CODE_PATTERN, $draft['code'])) {
            $add('code', 'کد هدیه نامعتبر است (۲ تا ۴۰ کاراکتر، حروف/عدد/-/_).');
        } else {
            try {
                if (CodeCatalogSupport::codeTaken($pdo, self::TABLE, 'code', $draft['code'], (int) $id)) {
                    $add('code', 'این کد هدیه از قبل ثبت شده است.');
                }
            } catch (Throwable $e) {
            }
        }

        $amount = CodeCatalogSupport::parseInteger($draft['price'], 1, self::AMOUNT_MAX);
        if ($amount === null) {
            $add('price', 'مبلغ کد هدیه باید یک عدد صحیح بزرگ‌تر از صفر (به تومان) و حداکثر ' . number_format(self::AMOUNT_MAX) . ' باشد.');
        }

        if ($draft['limit'] < 0) {
            $add('limit', 'سقف استفاده نمی‌تواند منفی باشد.');
        } elseif ($draft['limit'] > CodeCatalogSupport::LIMIT_MAX) {
            $add('limit', 'سقف استفاده بیش از حد بزرگ است.');
        }

        if ($draft['exp_set'] && $draft['exp'] !== 0 && $draft['exp'] <= time()) {
            $add('exp', 'زمان انقضا باید در آینده باشد.');
        }

        if ($draft['target'] !== '' && CodeCatalogSupport::parseUserId($draft['target']) === null) {
            $add('target', 'آیدی عددی کاربر هدف نامعتبر است.');
        }

        return $errors;
    }

    public static function create(PDO $pdo, array $draft): array
    {
        $draft = self::normalizeDraft($draft);
        $lock = CodeCatalogSupport::acquireLock($pdo, 'gift');
        if ($lock === null) {
            return CodeCatalogSupport::result(false, 'busy', 'عملیات دیگری روی کدهای هدیه در حال انجام است؛ چند لحظه بعد دوباره تلاش کنید.');
        }
        try {
            $errors = self::validate($pdo, $draft, null);
            if ($errors) {
                return CodeCatalogSupport::result(false, 'invalid', (string) $errors[0]['message'], ['errors' => $errors]);
            }
            $values = self::columnsFromDraft($draft);
            $pdo->prepare(
                "INSERT INTO Discount (code, price, limituse, limitused, target_user, expire_at, status)
                 VALUES (?, ?, ?, '0', ?, ?, 'active')"
            )->execute([$values['code'], $values['price'], $values['limituse'], $values['target_user'], $values['expire_at']]);
            $id = (int) $pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('[GiftCodeCatalog::create] ' . $e->getMessage());
            return CodeCatalogSupport::result(false, 'error', 'ثبت کد هدیه با خطا مواجه شد. لطفاً دوباره تلاش کنید.');
        } finally {
            CodeCatalogSupport::releaseLock($pdo, $lock);
        }
        CodeCatalogSupport::bustCaches([self::TABLE]);
        return CodeCatalogSupport::result(true, 'created', '', ['id' => $id]);
    }

    public static function update(PDO $pdo, int $id, array $draft, ?string $baseline = null): array
    {
        $draft = self::normalizeDraft($draft);
        $lock = CodeCatalogSupport::acquireLock($pdo, 'gift');
        if ($lock === null) {
            return CodeCatalogSupport::result(false, 'busy', 'عملیات دیگری روی کدهای هدیه در حال انجام است؛ چند لحظه بعد دوباره تلاش کنید.');
        }
        $ownsTransaction = false;
        $renamed = false;
        $changes = [];
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $ownsTransaction = true;
            }
            $stmt = $pdo->prepare('SELECT * FROM Discount WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($existing)) {
                return self::abort($pdo, $ownsTransaction, 'not_found', 'کد هدیه مورد نظر یافت نشد؛ ممکن است حذف شده باشد.');
            }
            if ($baseline !== null && !hash_equals($baseline, self::fingerprint($existing))) {
                return self::abort($pdo, $ownsTransaction, 'stale', 'این کد هدیه پس از شروع ویرایش تغییر کرده است. ویرایش را دوباره از ابتدا شروع کنید.');
            }
            $errors = self::validate($pdo, $draft, $id);
            if ($errors) {
                return self::abort($pdo, $ownsTransaction, 'invalid', (string) $errors[0]['message'], $errors);
            }
            $changes = self::changesFor($existing, $draft);
            if (isset($changes['code'])) {
                $renamed = true;
                self::cascadeRename($pdo, (string) ($existing['code'] ?? ''), (string) $changes['code']);
            }
            if ($changes) {
                $assignments = [];
                $params = [];
                foreach ($changes as $column => $value) {
                    $assignments[] = "`{$column}` = ?";
                    $params[] = $value;
                }
                $params[] = $id;
                $pdo->prepare('UPDATE Discount SET ' . implode(', ', $assignments) . ' WHERE id = ?')->execute($params);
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
            error_log('[GiftCodeCatalog::update] ' . $e->getMessage());
            return CodeCatalogSupport::result(false, 'error', 'ذخیره کد هدیه با خطا مواجه شد. لطفاً دوباره تلاش کنید.');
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
            $stmt = $pdo->prepare('SELECT * FROM Discount WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($existing)) {
                return self::abort($pdo, $ownsTransaction, 'not_found', 'کد هدیه مورد نظر یافت نشد؛ ممکن است قبلاً حذف شده باشد.');
            }
            if ($baseline !== null && !hash_equals($baseline, self::fingerprint($existing))) {
                return self::abort($pdo, $ownsTransaction, 'stale', 'این کد هدیه پس از نمایش تغییر کرده است. اطلاعات به‌روز را بررسی کنید.');
            }
            $pdo->prepare('DELETE FROM Discount WHERE id = ?')->execute([$id]);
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
            error_log('[GiftCodeCatalog::delete] ' . $e->getMessage());
            return CodeCatalogSupport::result(false, 'error', 'حذف کد هدیه با خطا مواجه شد. لطفاً دوباره تلاش کنید.');
        }
        CodeCatalogSupport::bustCaches([self::TABLE]);
        return CodeCatalogSupport::result(true, 'deleted', '', ['id' => $id, 'label' => (string) ($existing['code'] ?? '')]);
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
            $ids = CodeCatalogSupport::matchingIds($pdo, self::TABLE, 'code', 'expire_at', $criteria);
        } catch (Throwable $e) {
            error_log('[GiftCodeCatalog::deleteMatching] ' . $e->getMessage());
            return ['matched' => 0, 'deleted' => 0, 'failed' => true];
        }
        if (!$ids) {
            return ['matched' => 0, 'deleted' => 0, 'failed' => false];
        }
        $outcome = self::deleteMany($pdo, $ids);
        return ['matched' => count($ids), 'deleted' => $outcome['deleted'], 'failed' => $outcome['failed']];
    }

    private static function columnsFromDraft(array $draft): array
    {
        return [
            'code' => $draft['code'],
            'price' => (string) CodeCatalogSupport::parseInteger($draft['price'], 1, self::AMOUNT_MAX),
            'limituse' => (string) $draft['limit'],
            'target_user' => $draft['target'] === '' ? null : (string) CodeCatalogSupport::parseUserId($draft['target']),
            'expire_at' => $draft['exp'] > 0 ? (string) $draft['exp'] : null,
        ];
    }

    private static function changesFor(array $existing, array $draft): array
    {
        $next = self::columnsFromDraft($draft);
        $orig = self::draftFromRow($existing);
        $changes = [];

        if ($draft['code'] !== (string) ($existing['code'] ?? '')) {
            $changes['code'] = $next['code'];
        }
        if ((float) trim((string) ($existing['price'] ?? '0')) !== (float) $next['price']) {
            $changes['price'] = $next['price'];
        }
        if ((int) $draft['limit'] !== $orig['limit']) {
            $changes['limituse'] = $next['limituse'];
        }
        if ($draft['target'] !== $orig['target']) {
            $changes['target_user'] = $next['target_user'];
        }
        if ($draft['exp_set'] && (int) $draft['exp'] !== $orig['exp']) {
            $changes['expire_at'] = $next['expire_at'];
            if (strtolower(trim((string) ($existing['status'] ?? ''))) === 'expired' && ((int) $draft['exp'] === 0 || (int) $draft['exp'] > time())) {
                $changes['status'] = 'active';
            }
        }

        return $changes;
    }

    private static function cascadeRename(PDO $pdo, string $oldCode, string $newCode): void
    {
        $sameNamedDiscount = $pdo->prepare('SELECT 1 FROM DiscountSell WHERE codeDiscount = ? LIMIT 1');
        $sameNamedDiscount->execute([$oldCode]);
        $ambiguous = $sameNamedDiscount->fetchColumn() !== false;
        $sql = $ambiguous
            ? "UPDATE Giftcodeconsumed SET code = ? WHERE code = ? AND kind = 'gift'"
            : "UPDATE Giftcodeconsumed SET code = ? WHERE code = ? AND (kind = 'gift' OR kind IS NULL OR kind = '')";
        $pdo->prepare($sql)->execute([$newCode, $oldCode]);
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
