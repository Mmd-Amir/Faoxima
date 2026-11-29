<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Orders\Discounts\CodeCatalogSupport;
use Faoxima\Orders\Discounts\DiscountCodeCatalog;
use Faoxima\Orders\Discounts\DiscountRules;
use Faoxima\Wallet\Gifts\GiftCodeCatalog;

final class CodeManagerView
{
    public const PAGE_SIZE = 8;
    public const PICKER_SIZE = 8;
    public const LIMIT_PRESETS = [1, 10, 50, 100, 500, 1000];
    public const EXPIRY_PRESETS = [7, 30, 90, 180, 365];
    public const FILTER_PRESETS = ['24h' => '۲۴ ساعت اخیر', '1w' => '۱ هفته اخیر', '1m' => '۱ ماه اخیر', '3m' => '۳ ماه اخیر'];

    public static function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function isDiscount(array $state): bool
    {
        return ($state['kind'] ?? 'discount') === 'discount';
    }

    public static function titles(array $state): array
    {
        return self::isDiscount($state)
            ? ['menu' => '🏷 مدیریت کد تخفیف', 'noun' => 'کد تخفیف', 'plural' => 'کدهای تخفیف', 'icon' => '🏷']
            : ['menu' => '🎁 مدیریت کد هدیه', 'noun' => 'کد هدیه', 'plural' => 'کدهای هدیه', 'icon' => '🎁'];
    }

    public static function btn(array $state, string $label, string $action): array
    {
        return ['text' => $label, 'callback_data' => 'cm:' . $state['tok'] . ':' . $action];
    }

    public static function backToShop(): array
    {
        return [['text' => '⬅️ بازگشت به تنظیمات فروشگاه', 'callback_data' => 'admin_shop']];
    }

    public static function hub(array $state, int $total, string $banner = ''): array
    {
        $t = self::titles($state);
        return [
            'text' => ($banner !== '' ? $banner . "\n\n" : '') . '<b>' . $t['menu'] . "</b>\n\nتعداد " . $t['plural'] . ' ثبت‌شده: <b>' . $total . "</b>\n\nیک گزینه را انتخاب کنید.",
            'rows' => [
                [self::btn($state, '➕ ایجاد ' . $t['noun'], 'nw'), self::btn($state, '📋 مشاهده کدها', 'ls:1')],
                self::backToShop(),
            ],
        ];
    }

    public static function criteriaText(array $list): string
    {
        $parts = [];
        $query = CodeCatalogSupport::normalizeText($list['q'] ?? '');
        if ($query !== '') {
            $parts[] = 'جستجو: «' . self::e($query) . '»';
        }
        if (!empty($list['flabel'])) {
            $parts[] = 'انقضا: ' . self::e($list['flabel']);
        }
        return implode(' | ', $parts);
    }

    public static function listing(array $state, array $page, bool $filterActive): array
    {
        $t = self::titles($state);
        $list = $state['list'];
        $selecting = !empty($state['selmode']);
        $selected = array_map('intval', (array) ($state['sel'] ?? []));
        $discount = self::isDiscount($state);

        $lines = ['📋 <b>' . $t['plural'] . '</b>', ''];
        $lines[] = 'تعداد: <b>' . (int) $page['total'] . '</b> | صفحه ' . (int) $page['page'] . ' از ' . (int) $page['pages'];
        $criteria = self::criteriaText($list);
        if ($criteria !== '') {
            $lines[] = '🔎 فیلتر فعال — ' . $criteria;
        }
        if ($selecting) {
            $lines[] = '☑️ حالت انتخاب چندتایی — انتخاب‌شده: <b>' . count($selected) . '</b>';
        }
        if (!$page['rows']) {
            $lines[] = '';
            $lines[] = 'ℹ️ موردی یافت نشد.';
        } else {
            $lines[] = '';
            $lines[] = $selecting ? 'برای انتخاب یا لغو انتخاب، روی هر مورد بزنید.' : 'برای مشاهده جزئیات، روی هر مورد بزنید.';
        }

        $rows = [];
        foreach ($page['rows'] as $row) {
            $id = (int) $row['id'];
            if ($discount) {
                $code = (string) ($row['codeDiscount'] ?? '');
                $health = DiscountCodeCatalog::stateOf($row);
                $usage = DiscountCodeCatalog::usageOf($row);
                $summary = DiscountRules::describe($row) . ' · ' . CodeCatalogSupport::usageShort($usage);
            } else {
                $code = (string) ($row['code'] ?? '');
                $health = GiftCodeCatalog::stateOf($row);
                $usage = GiftCodeCatalog::usageOf($row);
                $summary = number_format(GiftCodeCatalog::amountOf($row)) . ' تومان · ' . CodeCatalogSupport::usageShort($usage);
            }
            $mark = $health === 'active' ? '' : ($health === 'expired' ? '🔴 ' : '⚫️ ');
            if ($selecting) {
                $mark = (in_array($id, $selected, true) ? '☑️ ' : '⬜️ ') . $mark;
                $rows[] = [self::btn($state, $mark . $code . ' · ' . $summary, 'sk:' . $id . ':' . (int) $page['page'])];
            } else {
                $rows[] = [self::btn($state, $mark . $code . ' · ' . $summary, 'op:' . $id)];
            }
        }
        if ($page['pages'] > 1) {
            $nav = [];
            if ($page['page'] > 1) {
                $nav[] = self::btn($state, '◀️', 'ls:' . ($page['page'] - 1));
            }
            $nav[] = self::btn($state, $page['page'] . '/' . $page['pages'], 'ls:' . $page['page']);
            if ($page['page'] < $page['pages']) {
                $nav[] = self::btn($state, '▶️', 'ls:' . ($page['page'] + 1));
            }
            $rows[] = $nav;
        }
        $rows[] = [self::btn($state, '🔎 جستجو', 'sq'), self::btn($state, '📅 فیلتر انقضا', 'fm')];
        if ($filterActive) {
            $rows[] = [self::btn($state, '❌ حذف فیلتر', 'fcl')];
        }
        if ($selecting) {
            $rows[] = [self::btn($state, '✅ انتخاب این صفحه', 'spg:' . (int) $page['page']), self::btn($state, '🧹 پاک‌کردن انتخاب', 'scl:' . (int) $page['page'])];
            if ($selected) {
                $rows[] = [self::btn($state, '🗑 حذف انتخاب‌شده‌ها (' . count($selected) . ')', 'bd')];
            }
            $rows[] = [self::btn($state, '✖️ پایان انتخاب چندتایی', 'sm:' . (int) $page['page'])];
        } else {
            $rows[] = [self::btn($state, '☑️ انتخاب چندتایی', 'sm:' . (int) $page['page'])];
        }
        if ($filterActive && (int) $page['total'] > 0) {
            $rows[] = [self::btn($state, '🗑 حذف همه نتایج فیلتر (' . (int) $page['total'] . ')', 'fdel')];
        }
        $rows[] = [self::btn($state, '➕ ایجاد ' . $t['noun'], 'nw')];
        $rows[] = [self::btn($state, '⬅️ بازگشت', 'hm')];
        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    public static function filterMenu(array $state): array
    {
        $rows = [];
        $line = [];
        foreach (self::FILTER_PRESETS as $key => $label) {
            $line[] = self::btn($state, $label, 'fp:' . $key);
            if (count($line) === 2) {
                $rows[] = $line;
                $line = [];
            }
        }
        if ($line) {
            $rows[] = $line;
        }
        $rows[] = [self::btn($state, '🔢 تعداد روز اخیر', 'fdd'), self::btn($state, '🗓 بازه تاریخ شمسی', 'fdr')];
        $rows[] = [self::btn($state, '⬅️ بازگشت به فهرست', 'ls:1')];
        return [
            'text' => "📅 <b>فیلتر بر اساس تاریخ انقضا</b>\n\nیکی از بازه‌ها را انتخاب کنید. این فیلتر همان روش پنل وب را دارد و کدهایی را نشان می‌دهد که زمان انقضای آن‌ها در بازه انتخابی قرار دارد.",
            'rows' => $rows,
        ];
    }

    public static function detail(array $state, array $row, array $panelNames): array
    {
        return self::isDiscount($state) ? self::discountDetail($state, $row, $panelNames) : self::giftDetail($state, $row);
    }

    private static function discountDetail(array $state, array $row, array $panelNames): array
    {
        $id = (int) $row['id'];
        $kind = DiscountCodeCatalog::kindOf($row);
        $kinds = DiscountCodeCatalog::valueTypeLabels();
        $usage = DiscountCodeCatalog::usageOf($row);
        $expiry = CodeCatalogSupport::storedTimestamp($row['time'] ?? '0');
        $targeting = DiscountCodeCatalog::targetingOf($row);
        $target = trim((string) ($row['target_user'] ?? ''));
        $useUser = CodeCatalogSupport::counter($row['useuser'] ?? '0');

        $lines = [];
        $lines[] = '🏷 <b>جزئیات کد تخفیف</b> #' . $id;
        $lines[] = '';
        $lines[] = '🔤 کد: <code>' . self::e($row['codeDiscount'] ?? '') . '</code>';
        $lines[] = '💠 نوع و مقدار: ' . self::e($kinds[$kind] ?? $kind) . ' — <b>' . self::e(DiscountRules::describe($row)) . '</b>';
        $lines[] = '📊 مصرف: <b>' . self::e(CodeCatalogSupport::usageText($usage)) . '</b>';
        $lines[] = '🚦 وضعیت: ' . CodeCatalogSupport::statusLabel(DiscountCodeCatalog::stateOf($row));
        $lines[] = '⏳ انقضا: ' . self::e(CodeCatalogSupport::expiryText($expiry));
        $lines[] = '🧮 سقف کل: ' . ($usage['unlimited'] ? 'نامحدود' : ($usage['reached'] ? '⛔️ تکمیل شده' : 'باز'));
        $lines[] = '🧩 بخش‌ها: ' . self::sectionsText(DiscountCodeCatalog::sectionsOf($row));
        $lines[] = '👥 گروه کاربری: ' . self::agentsText(DiscountCodeCatalog::agentsOf($row));
        $lines[] = '🎯 هدف‌گیری: ' . self::targetingText($targeting['mode'], $targeting['categories'], $targeting['panels'], $panelNames);
        if ($targeting['legacy_scope']) {
            $lines[] = '⚠️ این کد محدودیت محصول/پنل قدیمی دارد که تا زمان تغییر هدف‌گیری حفظ می‌شود.';
        }
        $lines[] = '👤 کاربر مشخص: ' . ($target !== '' ? '<code>' . self::e($target) . '</code>' : 'هر کاربر واجد شرایط');
        $lines[] = '🥇 فقط خرید اول: ' . ((string) ($row['usefirst'] ?? '') === '1' ? 'بله' : 'خیر');
        $lines[] = '♻️ یک‌بار برای هر کاربر: ' . ($useUser > 0 ? 'بله' . ($useUser > 1 ? ' (حداکثر ' . $useUser . ' بار)' : '') : 'خیر');

        $rows = [
            [self::btn($state, '🔄 بازخوانی', 'op:' . $id), self::btn($state, '✏️ ویرایش', 'ed:' . $id)],
            [self::btn($state, '♻️ بازنشانی شمارنده', 'rs:' . $id), self::btn($state, '🗑 حذف', 'dl:' . $id)],
            [self::btn($state, '⬅️ بازگشت به فهرست', 'ls:' . (int) ($state['list']['page'] ?? 1))],
        ];
        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    private static function giftDetail(array $state, array $row): array
    {
        $id = (int) $row['id'];
        $usage = GiftCodeCatalog::usageOf($row);
        $expiry = CodeCatalogSupport::storedTimestamp($row['expire_at'] ?? '0');
        $target = trim((string) ($row['target_user'] ?? ''));

        $lines = [];
        $lines[] = '🎁 <b>جزئیات کد هدیه</b> #' . $id;
        $lines[] = '';
        $lines[] = '🔤 کد: <code>' . self::e($row['code'] ?? '') . '</code>';
        $lines[] = '💰 اعتبار کیف پول: <b>' . number_format(GiftCodeCatalog::amountOf($row)) . ' تومان</b>';
        $lines[] = '📊 مصرف: <b>' . self::e(CodeCatalogSupport::usageText($usage)) . '</b>';
        $lines[] = '🚦 وضعیت: ' . CodeCatalogSupport::statusLabel(GiftCodeCatalog::stateOf($row));
        $lines[] = '⏳ انقضا: ' . self::e(CodeCatalogSupport::expiryText($expiry));
        $lines[] = '🧮 سقف کل: ' . ($usage['unlimited'] ? 'نامحدود' : ($usage['reached'] ? '⛔️ تکمیل شده' : 'باز'));
        $lines[] = '👤 دسترسی: ' . ($target !== '' ? 'کاربر مشخص — <code>' . self::e($target) . '</code>' : 'عمومی');
        $lines[] = '';
        $lines[] = 'ℹ️ اعتبار هدیه هنگام استفاده موفق کاربر از همان فرایند معمول کد هدیه به کیف پول او افزوده می‌شود.';

        $rows = [
            [self::btn($state, '🔄 بازخوانی', 'op:' . $id), self::btn($state, '✏️ ویرایش', 'ed:' . $id)],
            [self::btn($state, '🗑 حذف', 'dl:' . $id)],
            [self::btn($state, '⬅️ بازگشت به فهرست', 'ls:' . (int) ($state['list']['page'] ?? 1))],
        ];
        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    public static function confirmDelete(array $state, array $row): array
    {
        $t = self::titles($state);
        $id = (int) $row['id'];
        $discount = self::isDiscount($state);
        $code = (string) ($discount ? ($row['codeDiscount'] ?? '') : ($row['code'] ?? ''));
        $usage = $discount ? DiscountCodeCatalog::usageOf($row) : GiftCodeCatalog::usageOf($row);
        $text = '🗑 <b>حذف ' . $t['noun'] . "</b>\n\nکد: <code>" . self::e($code) . "</code>\nمصرف: " . self::e(CodeCatalogSupport::usageText($usage))
            . "\n\nآیا از حذف این " . $t['noun'] . ' مطمئن هستید؟ این عملیات قابل بازگشت نیست.'
            . ($discount ? "\nسابقه مصرف کاربران حذف نمی‌شود." : "\nاعتبارهای قبلاً واریزشده و سوابق کیف پول بدون تغییر می‌مانند.");
        return [
            'text' => $text,
            'rows' => [
                [self::btn($state, '✅ بله، حذف شود', 'dly:' . $id)],
                [self::btn($state, '↩️ انصراف', 'op:' . $id)],
            ],
        ];
    }

    public static function confirmReset(array $state, array $row): array
    {
        $id = (int) $row['id'];
        $usage = DiscountCodeCatalog::usageOf($row);
        $text = "♻️ <b>بازنشانی شمارنده استفاده</b>\n\nکد: <code>" . self::e($row['codeDiscount'] ?? '') . "</code>\nشمارنده فعلی: <b>" . $usage['used'] . "</b>"
            . "\n\nفقط شمارنده کل استفاده صفر می‌شود. سابقه مصرف هر کاربر و قوانین «یک‌بار برای هر کاربر» تغییر نمی‌کند.";
        return [
            'text' => $text,
            'rows' => [
                [self::btn($state, '✅ بله، صفر شود', 'rsy:' . $id)],
                [self::btn($state, '↩️ انصراف', 'op:' . $id)],
            ],
        ];
    }

    public static function confirmBulk(array $state, array $rows, int $count): array
    {
        $t = self::titles($state);
        $discount = self::isDiscount($state);
        $lines = ['🗑 <b>حذف گروهی ' . $t['plural'] . '</b>', '', 'تعداد انتخاب‌شده: <b>' . $count . '</b>', ''];
        $shown = 0;
        foreach ($rows as $row) {
            if ($shown >= 10) {
                $lines[] = '…';
                break;
            }
            $lines[] = '• <code>' . self::e($discount ? ($row['codeDiscount'] ?? '') : ($row['code'] ?? '')) . '</code>';
            $shown++;
        }
        $lines[] = '';
        $lines[] = 'آیا از حذف همه موارد انتخاب‌شده مطمئن هستید؟ این عملیات قابل بازگشت نیست.';
        return [
            'text' => implode("\n", $lines),
            'rows' => [
                [self::btn($state, '✅ بله، همه حذف شوند', 'bdy')],
                [self::btn($state, '↩️ انصراف', 'ls:' . (int) ($state['list']['page'] ?? 1))],
            ],
        ];
    }

    public static function confirmFilterDelete(array $state, int $count, string $criteria, string $banner = ''): array
    {
        $t = self::titles($state);
        $lines = ['🗑 <b>حذف همه نتایج فیلتر — ' . $t['plural'] . '</b>', ''];
        if ($banner !== '') {
            $lines[] = $banner;
            $lines[] = '';
        }
        $lines[] = 'معیارهای فعال: ' . ($criteria !== '' ? $criteria : '—');
        $lines[] = 'تعداد مواردی که حذف می‌شوند: <b>' . $count . '</b>';
        $lines[] = '';
        $lines[] = 'این عملیات شامل همه صفحات فهرست فیلترشده است و قابل بازگشت نیست.';
        return [
            'text' => implode("\n", $lines),
            'rows' => [
                [self::btn($state, '✅ بله، ' . $count . ' مورد حذف شود', 'fdy')],
                [self::btn($state, '↩️ انصراف', 'ls:' . (int) ($state['list']['page'] ?? 1))],
            ],
        ];
    }

    public static function notice(array $state, string $message, array $rows = []): array
    {
        if (!$rows) {
            $rows = [[self::btn($state, '⬅️ بازگشت به فهرست', 'ls:' . (int) ($state['list']['page'] ?? 1))], [self::btn($state, '🏠 منوی مدیریت', 'hm')]];
        }
        return ['text' => $message, 'rows' => $rows];
    }

    public static function review(array $state, array $errors, bool $changed, array $ctx, string $banner = ''): array
    {
        return self::isDiscount($state)
            ? self::discountReview($state, $errors, $changed, $ctx, $banner)
            : self::giftReview($state, $errors, $changed, $banner);
    }

    private static function mark(array $state, string $key): string
    {
        $edit = ($state['mode'] ?? 'create') === 'edit';
        $orig = isset($state['orig']) && is_array($state['orig']) ? $state['orig'] : null;
        if (!$edit || $orig === null) {
            return '';
        }
        $left = $state['draft'][$key] ?? null;
        $right = $orig[$key] ?? null;
        if (is_array($left) && is_array($right)) {
            return CodeCatalogSupport::sameSet($left, $right) ? '' : ' ✏️';
        }
        return $left === $right ? '' : ' ✏️';
    }

    private static function discountReview(array $state, array $errors, bool $changed, array $ctx, string $banner): array
    {
        $draft = $state['draft'];
        $edit = ($state['mode'] ?? 'create') === 'edit';
        $kinds = DiscountCodeCatalog::valueTypeLabels();
        $lines = [];
        $lines[] = $edit ? '✏️ <b>ویرایش کد تخفیف #' . (int) ($state['id'] ?? 0) . '</b>' : '🏷 <b>کد تخفیف جدید — بررسی نهایی</b>';
        $lines[] = '';
        if ($banner !== '') {
            $lines[] = $banner;
            $lines[] = '';
        }
        $lines[] = '🔤 کد: <b>' . ($draft['code'] === '' ? '—' : '<code>' . self::e($draft['code']) . '</code>') . '</b>' . self::mark($state, 'code');
        $lines[] = '💠 نوع: <b>' . self::e($kinds[$draft['vtype']] ?? $draft['vtype']) . '</b>' . self::mark($state, 'vtype');
        $lines[] = '🔢 مقدار: <b>' . self::valueText($draft) . '</b>' . self::mark($state, 'value');
        $lines[] = '📊 سقف کل استفاده: <b>' . ((int) $draft['limit'] === 0 ? 'نامحدود' : (int) $draft['limit']) . '</b>' . self::mark($state, 'limit');
        $lines[] = '⏳ انقضا: <b>' . self::e(CodeCatalogSupport::expiryText((int) $draft['exp'])) . '</b>' . self::mark($state, 'exp');
        $lines[] = '🧩 بخش‌ها: <b>' . self::sectionsText($draft['sections']) . '</b>' . self::mark($state, 'sections');
        $lines[] = '👥 گروه کاربری: <b>' . self::agentsText($draft['agents']) . '</b>' . self::mark($state, 'agents');
        $lines[] = '🎯 هدف‌گیری: <b>' . self::targetingText($draft['tmode'], $draft['categories'], $draft['panels'], $ctx['panelNames'] ?? []) . '</b>'
            . ((self::mark($state, 'tmode') !== '' || self::mark($state, 'categories') !== '' || self::mark($state, 'panels') !== '') ? ' ✏️' : '');
        if (!empty($state['legacy']) && $draft['tmode'] === 'none') {
            $lines[] = '⚠️ محدودیت محصول/پنل قدیمی این کد تا تغییر هدف‌گیری حفظ می‌شود.';
        }
        $lines[] = '👤 کاربر مشخص: <b>' . ($draft['target'] !== '' ? '<code>' . self::e($draft['target']) . '</code>' : 'هر کاربر واجد شرایط') . '</b>' . self::mark($state, 'target');
        $lines[] = '🥇 فقط خرید اول: <b>' . ($draft['first'] ? 'روشن' : 'خاموش') . '</b>' . self::mark($state, 'first');
        $lines[] = '♻️ یک‌بار برای هر کاربر: <b>' . ($draft['once'] ? 'روشن' : 'خاموش') . '</b>' . self::mark($state, 'once');
        $lines = array_merge($lines, self::errorLines($errors, $edit, $changed));

        $rows = [
            [self::btn($state, '🔤 کد', 'fc'), self::btn($state, '💠 نوع', 'fv')],
            [self::btn($state, '🔢 مقدار', 'fa'), self::btn($state, '📊 سقف استفاده', 'fl')],
            [self::btn($state, '⏳ انقضا', 'fx'), self::btn($state, '🧩 بخش‌ها', 'fsec')],
            [self::btn($state, '👥 گروه کاربری', 'fag'), self::btn($state, '🎯 هدف‌گیری', 'ftm')],
            [self::btn($state, '👤 کاربر مشخص', 'fus')],
            [self::btn($state, ($draft['first'] ? '✅ ' : '⬜️ ') . 'فقط خرید اول', 'ffr'), self::btn($state, ($draft['once'] ? '✅ ' : '⬜️ ') . 'یک‌بار/کاربر', 'fon')],
        ];
        if (!$errors && (!$edit || $changed)) {
            $rows[] = [self::btn($state, $edit ? '💾 ذخیره تغییرات' : '✅ ایجاد کد', 'sv')];
        }
        $rows[] = [self::btn($state, '❌ لغو', 'cx')];
        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    private static function giftReview(array $state, array $errors, bool $changed, string $banner): array
    {
        $draft = $state['draft'];
        $edit = ($state['mode'] ?? 'create') === 'edit';
        $lines = [];
        $lines[] = $edit ? '✏️ <b>ویرایش کد هدیه #' . (int) ($state['id'] ?? 0) . '</b>' : '🎁 <b>کد هدیه جدید — بررسی نهایی</b>';
        $lines[] = '';
        if ($banner !== '') {
            $lines[] = $banner;
            $lines[] = '';
        }
        $amount = CodeCatalogSupport::parseInteger($draft['price'], 1, GiftCodeCatalog::AMOUNT_MAX);
        $lines[] = '🔤 کد: <b>' . ($draft['code'] === '' ? '—' : '<code>' . self::e($draft['code']) . '</code>') . '</b>' . self::mark($state, 'code');
        $lines[] = '💰 مبلغ اعتبار: <b>' . ($amount !== null ? number_format($amount) . ' تومان' : '—') . '</b>' . self::mark($state, 'price');
        $lines[] = '📊 سقف کل استفاده: <b>' . ((int) $draft['limit'] === 0 ? 'نامحدود' : (int) $draft['limit']) . '</b>' . self::mark($state, 'limit');
        $lines[] = '⏳ انقضا: <b>' . self::e(CodeCatalogSupport::expiryText((int) $draft['exp'])) . '</b>' . self::mark($state, 'exp');
        $lines[] = '👤 دسترسی: <b>' . ($draft['target'] !== '' ? 'کاربر مشخص — <code>' . self::e($draft['target']) . '</code>' : 'عمومی') . '</b>' . self::mark($state, 'target');
        $lines = array_merge($lines, self::errorLines($errors, $edit, $changed));

        $rows = [
            [self::btn($state, '🔤 کد', 'fc'), self::btn($state, '💰 مبلغ', 'fpr')],
            [self::btn($state, '📊 سقف استفاده', 'fl'), self::btn($state, '⏳ انقضا', 'fx')],
            [self::btn($state, '👤 دسترسی', 'fus')],
        ];
        if (!$errors && (!$edit || $changed)) {
            $rows[] = [self::btn($state, $edit ? '💾 ذخیره تغییرات' : '✅ ایجاد کد', 'sv')];
        }
        $rows[] = [self::btn($state, '❌ لغو', 'cx')];
        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    private static function errorLines(array $errors, bool $edit, bool $changed): array
    {
        $lines = [];
        if ($errors) {
            $lines[] = '';
            $lines[] = '⚠️ <b>موارد نیازمند اصلاح:</b>';
            foreach ($errors as $error) {
                $lines[] = '• ' . self::e($error['message'] ?? '');
            }
        } elseif ($edit && !$changed) {
            $lines[] = '';
            $lines[] = 'ℹ️ هنوز تغییری اعمال نشده است.';
        }
        return $lines;
    }

    public static function prompt(array $state, string $field, string $error = ''): array
    {
        $t = self::titles($state);
        $discount = self::isDiscount($state);
        $quick = !empty($state['quick']);
        $draft = $state['draft'] ?? [];
        $vtype = (string) ($draft['vtype'] ?? 'percent');
        $valueTitle = $vtype === 'amount'
            ? "🔢 <b>مبلغ تخفیف (تومان)</b>\n\nمبلغ را به صورت عدد ارسال کنید. ارقام فارسی و عربی هم پذیرفته می‌شوند."
            : "🔢 <b>درصد تخفیف</b>\n\nعددی بین ۱ تا ۱۰۰ ارسال کنید.";
        $titles = [
            'code' => '🔤 <b>' . $t['noun'] . "</b>\n\nکد را ارسال کنید (۲ تا ۴۰ کاراکتر؛ فقط حروف انگلیسی، عدد، خط تیره و آندرلاین).",
            'value' => $valueTitle,
            'price' => "💰 <b>مبلغ اعتبار هدیه (تومان)</b>\n\nمبلغ را به صورت عدد صحیح ارسال کنید. ارقام فارسی و عربی هم پذیرفته می‌شوند.",
            'limit' => "📊 <b>سقف کل استفاده — عدد دلخواه</b>\n\nعدد را ارسال کنید (۰ = نامحدود).",
            'days' => "⏳ <b>انقضا — تعداد روز دلخواه</b>\n\nتعداد روز از همین لحظه را ارسال کنید (۱ تا " . CodeCatalogSupport::EXPIRY_DAYS_MAX . ').',
            'target' => "👤 <b>کاربر مشخص</b>\n\nآیدی عددی تلگرام کاربر را ارسال کنید.",
            'search' => "🔎 <b>جستجو</b>\n\nبخشی از کد یا آیدی عددی کاربر هدف را ارسال کنید.",
            'fdays' => "🔢 <b>فیلتر تعداد روز اخیر</b>\n\nتعداد روز را ارسال کنید.",
            'frange' => "🗓 <b>بازه تاریخ شمسی</b>\n\nتاریخ شروع و پایان را با فاصله ارسال کنید. مثال:\n<code>1404/02/10 1404/05/15</code>",
        ];
        $text = $titles[$field] ?? 'مقدار را ارسال کنید.';
        $current = '';
        if ($field === 'code' && ($draft['code'] ?? '') !== '') {
            $current = '<code>' . self::e($draft['code']) . '</code>';
        } elseif ($field === 'value' && ($draft['value'] ?? '') !== '') {
            $current = self::valueText($draft);
        } elseif ($field === 'price' && ($draft['price'] ?? '') !== '') {
            $current = self::e($draft['price']) . ' تومان';
        } elseif ($field === 'search' && CodeCatalogSupport::normalizeText($state['list']['q'] ?? '') !== '') {
            $current = self::e($state['list']['q']);
        }
        if ($current !== '') {
            $text .= "\n\nمقدار فعلی: <b>" . $current . '</b>';
        }
        if ($error !== '') {
            $text = '❌ ' . self::e($error) . "\n\n" . $text;
        }

        $rows = [];
        if ($field === 'search' || $field === 'fdays' || $field === 'frange') {
            $rows[] = [self::btn($state, '⬅️ بازگشت به فهرست', 'ls:1')];
        } elseif ($field === 'limit') {
            $rows[] = [self::btn($state, '⬅️ بازگشت', 'fl')];
        } elseif ($field === 'days') {
            $rows[] = [self::btn($state, '⬅️ بازگشت', 'fx')];
        } elseif ($field === 'target') {
            $rows[] = [self::btn($state, '⬅️ بازگشت', 'fus')];
        } elseif ($quick && $field === 'code') {
            $rows[] = [self::btn($state, '❌ لغو', 'cx')];
        } elseif ($quick) {
            $rows[] = [self::btn($state, '⬅️ مرحله قبل', 'bk'), self::btn($state, '❌ لغو', 'cx')];
        } else {
            $rows[] = [self::btn($state, '⬅️ بازگشت به بررسی', 'rv')];
        }
        if ($quick && $field !== 'code' && !in_array($field, ['search', 'fdays', 'frange'], true)) {
            $rows[] = [self::btn($state, '⏭ بررسی نهایی', 'rv')];
        }
        return ['text' => $text, 'rows' => $rows];
    }

    public static function vtype(array $state): array
    {
        $current = (string) ($state['draft']['vtype'] ?? 'percent');
        $labels = ['percent' => 'درصدی (٪)', 'amount' => 'مبلغی (تومان)', 'free' => 'رایگان'];
        $rows = [];
        foreach ($labels as $key => $label) {
            $rows[] = [self::btn($state, ($current === $key ? '✅ ' : '⬜️ ') . $label, 'fvs:' . $key)];
        }
        $rows[] = self::navRow($state);
        return [
            'text' => "💠 <b>نوع تخفیف</b>\n\nانتخاب فعلی: <b>" . self::e($labels[$current] ?? $current) . "</b>\n\nنوع «رایگان» نیازی به وارد کردن مقدار ندارد.",
            'rows' => $rows,
        ];
    }

    public static function limit(array $state): array
    {
        $current = (int) ($state['draft']['limit'] ?? 0);
        $row = [self::btn($state, ($current === 0 ? '✅ ' : '') . '♾ نامحدود', 'fls:0')];
        $rows = [];
        foreach (self::LIMIT_PRESETS as $value) {
            $row[] = self::btn($state, ($current === $value ? '✅ ' : '') . $value, 'fls:' . $value);
            if (count($row) === 3) {
                $rows[] = $row;
                $row = [];
            }
        }
        if ($row) {
            $rows[] = $row;
        }
        $rows[] = [self::btn($state, '✏️ عدد دلخواه', 'flc')];
        $rows[] = self::navRow($state);
        return [
            'text' => "📊 <b>سقف کل استفاده</b>\n\nمقدار فعلی: <b>" . ($current === 0 ? 'نامحدود' : $current) . "</b>\n\nمقدار ۰ یعنی نامحدود.",
            'rows' => $rows,
        ];
    }

    public static function expiry(array $state): array
    {
        $draft = $state['draft'];
        $exp = (int) $draft['exp'];
        $orig = isset($state['orig']) && is_array($state['orig']) ? (int) ($state['orig']['exp'] ?? 0) : null;
        $rows = [[self::btn($state, ($exp === 0 ? '✅ ' : '') . '♾ بدون انقضا', 'fxs:0')]];
        $line = [];
        foreach (self::EXPIRY_PRESETS as $days) {
            $line[] = self::btn($state, $days . ' روز', 'fxs:' . $days);
            if (count($line) === 3) {
                $rows[] = $line;
                $line = [];
            }
        }
        if ($line) {
            $rows[] = $line;
        }
        $rows[] = [self::btn($state, '✏️ عدد دلخواه (روز)', 'fxc')];
        if ($orig !== null && ($exp !== $orig || !empty($draft['exp_set']))) {
            $rows[] = [self::btn($state, '↩️ نگه‌داشتن انقضای فعلی', 'fxk')];
        }
        $rows[] = self::navRow($state);
        $text = "⏳ <b>انقضا</b>\n\nانقضای فعلی: <b>" . self::e(CodeCatalogSupport::expiryText($exp)) . '</b>';
        if ($orig !== null) {
            $text .= "\n\nانقضا فقط با انتخاب یکی از گزینه‌های زیر تغییر می‌کند و ویرایش سایر فیلدها آن را تغییر نمی‌دهد.";
        }
        return ['text' => $text, 'rows' => $rows];
    }

    public static function sections(array $state): array
    {
        $selected = $state['draft']['sections'];
        $rows = [];
        foreach (DiscountCodeCatalog::sectionOptions() as $key => $label) {
            $rows[] = [self::btn($state, (in_array($key, $selected, true) ? '✅ ' : '⬜️ ') . $label, 'fsek:' . $key)];
        }
        $rows[] = [self::btn($state, '✔️ تأیید و بازگشت', 'rv')];
        return [
            'text' => "🧩 <b>بخش‌های قابل استفاده</b>\n\nانتخاب فعلی: <b>" . self::sectionsText($selected) . "</b>\n\nمی‌توانید چند بخش را انتخاب کنید. انتخاب «همه بخش‌ها» انتخاب‌های دیگر را برمی‌دارد.",
            'rows' => $rows,
        ];
    }

    public static function agents(array $state): array
    {
        $selected = $state['draft']['agents'];
        $rows = [];
        foreach (DiscountCodeCatalog::agentOptions() as $key => $label) {
            $rows[] = [self::btn($state, (in_array($key, $selected, true) ? '✅ ' : '⬜️ ') . $label, 'fagk:' . $key)];
        }
        $rows[] = [self::btn($state, '✔️ تأیید و بازگشت', 'rv')];
        return [
            'text' => "👥 <b>گروه‌های کاربری</b>\n\nانتخاب فعلی: <b>" . self::agentsText($selected) . "</b>\n\nمی‌توانید چند گروه را انتخاب کنید. انتخاب «همه کاربران» انتخاب‌های دیگر را برمی‌دارد.",
            'rows' => $rows,
        ];
    }

    public static function targeting(array $state, array $ctx): array
    {
        $draft = $state['draft'];
        $mode = $draft['tmode'];
        $rows = [
            [self::btn($state, ($mode === 'none' ? '✅ ' : '⬜️ ') . 'همه محصولات و پنل‌ها', 'ftms:none')],
            [self::btn($state, ($mode === 'category' ? '✅ ' : '⬜️ ') . 'بر اساس دسته‌بندی', 'ftms:category')],
            [self::btn($state, ($mode === 'panel' ? '✅ ' : '⬜️ ') . 'بر اساس پنل', 'ftms:panel')],
        ];
        if ($mode === 'category') {
            $rows[] = [self::btn($state, '🗂 انتخاب دسته‌بندی‌ها (' . count($draft['categories']) . ')', 'fcat:1')];
        } elseif ($mode === 'panel') {
            $rows[] = [self::btn($state, '🌐 انتخاب پنل‌ها (' . count($draft['panels']) . ')', 'fpn:1')];
        }
        $rows[] = [self::btn($state, '✔️ تأیید و بازگشت', 'rv')];
        $text = "🎯 <b>نحوه هدف‌گیری</b>\n\nانتخاب فعلی: <b>" . self::targetingText($mode, $draft['categories'], $draft['panels'], $ctx['panelNames'] ?? []) . '</b>';
        if (!empty($state['legacy']) && $mode === 'none') {
            $text .= "\n\n⚠️ این کد محدودیت محصول/پنل قدیمی دارد که تا زمان تغییر هدف‌گیری حفظ می‌شود.";
        }
        return ['text' => $text, 'rows' => $rows];
    }

    public static function categories(array $state, array $categoryRows, int $page): array
    {
        $selected = $state['draft']['categories'];
        $known = [];
        foreach ($categoryRows as $row) {
            $known[] = (string) $row['remark'];
        }
        $missing = array_values(array_filter($selected, static function ($name) use ($known): bool {
            return !in_array($name, $known, true);
        }));
        $pages = max(1, (int) ceil(count($categoryRows) / self::PICKER_SIZE));
        $page = min(max(1, $page), $pages);
        $slice = array_slice($categoryRows, ($page - 1) * self::PICKER_SIZE, self::PICKER_SIZE);
        $rows = [];
        foreach ($slice as $row) {
            $on = in_array((string) $row['remark'], $selected, true);
            $rows[] = [self::btn($state, ($on ? '✅ ' : '⬜️ ') . $row['remark'], 'fcatk:' . (int) $row['id'] . ':' . $page)];
        }
        if ($page === $pages) {
            foreach ($missing as $index => $name) {
                $rows[] = [self::btn($state, '✅ ⚠️ ' . $name . ' (حذف‌شده)', 'fcatx:' . $index . ':' . $page)];
            }
        }
        $nav = self::pageRow($state, $page, $pages, 'fcat:');
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = [self::btn($state, '🧹 پاک کردن انتخاب‌ها', 'fcatc:' . $page), self::btn($state, '✔️ تأیید', 'ftm')];
        $text = "🗂 <b>انتخاب دسته‌بندی‌ها</b>\n\nانتخاب فعلی: <b>" . ($selected ? self::namesText($selected) : 'هیچ‌کدام') . "</b>\n\nانتخاب‌ها بین صفحه‌ها حفظ می‌شود.";
        if (!$categoryRows) {
            $text .= "\n\nℹ️ هنوز دسته‌بندی‌ای ثبت نشده است.";
        }
        return ['text' => $text, 'rows' => $rows];
    }

    public static function panels(array $state, array $panelRows, int $page): array
    {
        $selected = $state['draft']['panels'];
        $known = [];
        foreach ($panelRows as $row) {
            $known[] = (string) $row['code_panel'];
        }
        $missing = array_values(array_filter($selected, static function ($code) use ($known): bool {
            return !in_array($code, $known, true);
        }));
        $pages = max(1, (int) ceil(count($panelRows) / self::PICKER_SIZE));
        $page = min(max(1, $page), $pages);
        $slice = array_slice($panelRows, ($page - 1) * self::PICKER_SIZE, self::PICKER_SIZE);
        $rows = [];
        foreach ($slice as $row) {
            $on = in_array((string) $row['code_panel'], $selected, true);
            $rows[] = [self::btn($state, ($on ? '✅ ' : '⬜️ ') . $row['name_panel'], 'fpnk:' . (int) $row['id'] . ':' . $page)];
        }
        if ($page === $pages) {
            foreach ($missing as $index => $code) {
                $rows[] = [self::btn($state, '✅ ⚠️ ' . $code . ' (حذف‌شده)', 'fpnx:' . $index . ':' . $page)];
            }
        }
        $nav = self::pageRow($state, $page, $pages, 'fpn:');
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = [self::btn($state, '🧹 پاک کردن انتخاب‌ها', 'fpnc:' . $page), self::btn($state, '✔️ تأیید', 'ftm')];
        $panelNames = [];
        foreach ($panelRows as $row) {
            $panelNames[(string) $row['code_panel']] = (string) $row['name_panel'];
        }
        $names = [];
        foreach ($selected as $code) {
            $names[] = $panelNames[$code] ?? $code;
        }
        $text = "🌐 <b>انتخاب پنل‌ها</b>\n\nانتخاب فعلی: <b>" . ($names ? self::namesText($names) : 'هیچ‌کدام') . "</b>\n\nانتخاب‌ها بین صفحه‌ها حفظ می‌شود.";
        if (!$panelRows) {
            $text .= "\n\nℹ️ هنوز پنلی ثبت نشده است.";
        }
        return ['text' => $text, 'rows' => $rows];
    }

    public static function user(array $state): array
    {
        $draft = $state['draft'];
        $target = (string) $draft['target'];
        $discount = self::isDiscount($state);
        $anyLabel = $discount ? 'هر کاربر واجد شرایط' : 'عمومی';
        $rows = [
            [self::btn($state, ($target === '' ? '✅ ' : '⬜️ ') . $anyLabel, 'fuk')],
            [self::btn($state, ($target !== '' ? '✅ ' : '⬜️ ') . 'کاربر مشخص', 'fuc')],
        ];
        $rows[] = self::navRow($state);
        return [
            'text' => "👤 <b>" . ($discount ? 'کاربر مشخص' : 'دسترسی کد') . "</b>\n\nانتخاب فعلی: <b>" . ($target !== '' ? '<code>' . self::e($target) . '</code>' : $anyLabel) . "</b>\n\nبرای محدود کردن به یک کاربر، «کاربر مشخص» را بزنید و آیدی عددی او را ارسال کنید. انتخاب «" . $anyLabel . '» هدف قبلی را پاک می‌کند.',
            'rows' => $rows,
        ];
    }

    public static function cancelConfirm(array $state): array
    {
        $edit = ($state['mode'] ?? 'create') === 'edit';
        $t = self::titles($state);
        return [
            'text' => $edit
                ? "❌ <b>لغو ویرایش</b>\n\nتغییرات ذخیره‌نشده حذف می‌شوند و " . $t['noun'] . ' بدون تغییر می‌ماند.'
                : "❌ <b>لغو ساخت " . $t['noun'] . "</b>\n\nپیش‌نویس حذف می‌شود و چیزی ساخته نمی‌شود.",
            'rows' => [
                [self::btn($state, '✅ بله، لغو شود', 'cy')],
                [self::btn($state, '↩️ ادامه', 'rv')],
            ],
        ];
    }

    public static function saved(array $state, int $id, bool $renamed): array
    {
        $t = self::titles($state);
        $edit = ($state['mode'] ?? 'create') === 'edit';
        $code = (string) ($state['draft']['code'] ?? '');
        $lines = [$edit ? '✅ تغییرات ' . $t['noun'] . ' ذخیره شد.' : '✅ ' . $t['noun'] . ' با موفقیت ایجاد شد.', '', '🔤 <code>' . self::e($code) . '</code> (#' . $id . ')'];
        if ($renamed) {
            $lines[] = 'ℹ️ سابقه مصرف کاربران به نام جدید منتقل شد.';
        }
        return [
            'text' => implode("\n", $lines),
            'rows' => [
                [self::btn($state, '📄 مشاهده جزئیات', 'op:' . $id)],
                [self::btn($state, '➕ ایجاد ' . $t['noun'] . ' دیگر', 'nw'), self::btn($state, '📋 فهرست', 'ls:1')],
                [self::btn($state, '🏠 منوی مدیریت', 'hm')],
            ],
        ];
    }

    public static function stale(array $state, string $message): array
    {
        $rows = [];
        if (($state['mode'] ?? '') === 'edit' && !empty($state['id'])) {
            $rows[] = [self::btn($state, '🔄 شروع دوباره ویرایش', 'ed:' . (int) $state['id'])];
        }
        $rows[] = [self::btn($state, '❌ لغو', 'cy')];
        return ['text' => '⚠️ ' . self::e($message), 'rows' => $rows];
    }

    public static function valueText(array $draft): string
    {
        $type = (string) ($draft['vtype'] ?? 'percent');
        if ($type === 'free') {
            return 'رایگان (۱۰۰٪)';
        }
        $value = CodeCatalogSupport::parseDecimal($draft['value'] ?? '');
        if ($value === null) {
            return '—';
        }
        return $type === 'amount' ? number_format((float) $value) . ' تومان' : self::e($value) . '٪';
    }

    public static function sectionsText(array $sections): string
    {
        $labels = DiscountCodeCatalog::sectionOptions();
        $names = [];
        foreach ($sections as $key) {
            $names[] = $labels[$key] ?? $key;
        }
        return self::namesText($names);
    }

    public static function agentsText(array $agents): string
    {
        $labels = DiscountCodeCatalog::agentOptions();
        $names = [];
        foreach ($agents as $key) {
            $names[] = $labels[$key] ?? $key;
        }
        return self::namesText($names);
    }

    public static function targetingText(string $mode, array $categories, array $panels, array $panelNames): string
    {
        if ($mode === 'category') {
            return $categories ? 'دسته‌بندی: ' . self::namesText($categories) : 'دسته‌بندی (انتخاب نشده)';
        }
        if ($mode === 'panel') {
            $names = [];
            foreach ($panels as $code) {
                $names[] = $panelNames[$code] ?? ($code . ' (حذف‌شده)');
            }
            return $names ? 'پنل: ' . self::namesText($names) : 'پنل (انتخاب نشده)';
        }
        return 'همه محصولات و پنل‌ها';
    }

    public static function namesText(array $names): string
    {
        $escaped = [];
        foreach ($names as $name) {
            $escaped[] = self::e($name);
        }
        return $escaped ? implode('، ', $escaped) : '—';
    }

    private static function navRow(array $state): array
    {
        return [self::btn($state, '⬅️ بازگشت به بررسی', 'rv')];
    }

    private static function pageRow(array $state, int $page, int $pages, string $prefix): array
    {
        if ($pages <= 1) {
            return [];
        }
        $nav = [];
        if ($page > 1) {
            $nav[] = self::btn($state, '◀️', $prefix . ($page - 1));
        }
        $nav[] = self::btn($state, $page . '/' . $pages, $prefix . $page);
        if ($page < $pages) {
            $nav[] = self::btn($state, '▶️', $prefix . ($page + 1));
        }
        return $nav;
    }
}
