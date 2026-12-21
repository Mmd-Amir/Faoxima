<?php

namespace Faoxima\Admin\Telegram;

final class ProductWizardView
{
    public const PAGE_SIZE = 8;
    public const LIMIT_PRESETS = [1, 2, 3, 5];
    public const BW_PRESETS = [1, 5, 10, 100];
    public const SYMBOLIC_PRESETS = [1, 2, 3, 5, 10];

    public static function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function groupLabel(string $group): string
    {
        $labels = ['f' => 'کاربر عادی', 'n' => 'نماینده', 'n2' => 'نماینده پیشرفته', 'all' => 'همه گروه‌ها'];
        return $labels[strtolower(trim($group))] ?? $group;
    }

    public static function pendingCategories(array $selected, array $categoryRows): array
    {
        $pending = [];
        foreach ($selected as $name) {
            $matched = false;
            foreach ($categoryRows as $row) {
                if (\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals((string) $row['remark'], (string) $name)) {
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                continue;
            }
            foreach ($pending as $known) {
                if (\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals($known, (string) $name)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $pending[] = (string) $name;
            }
        }
        return $pending;
    }

    public static function review(array $state, array $panelRows, array $categoryRows, array $errors, bool $changed, string $banner = ''): array
    {
        $draft = $state['draft'];
        $orig = isset($state['orig']) && is_array($state['orig']) ? $state['orig'] : null;
        $edit = ($state['mode'] ?? 'create') === 'edit';
        $mark = function (string $key) use ($draft, $orig, $edit) {
            return ($edit && $orig !== null && ($draft[$key] ?? null) !== ($orig[$key] ?? null)) ? ' ✏️' : '';
        };

        $lines = [];
        $lines[] = $edit
            ? '✏️ <b>ویرایش محصول #' . (int) ($state['pid'] ?? 0) . '</b>'
            : '🛍 <b>محصول جدید — بررسی نهایی</b>';
        $lines[] = '';
        if ($banner !== '') {
            $lines[] = $banner;
            $lines[] = '';
        }
        $lines[] = '📛 نام: <b>' . ($draft['name'] === '' ? '—' : self::e($draft['name'])) . '</b>' . $mark('name');
        $lines[] = '📦 حجم: <b>' . self::volumeText($draft['volume']) . '</b>' . $mark('volume');
        $lines[] = '⏳ مدت: <b>' . self::durationText($draft['duration']) . '</b>' . $mark('duration');
        $lines[] = '💰 قیمت: <b>' . self::priceText($draft['price']) . '</b>' . $mark('price');
        $lines[] = '🌐 پنل‌ها: <b>' . self::panelsText($draft['panels']) . '</b>' . $mark('panels');
        $lines[] = '👥 گروه کاربری: <b>' . self::e(self::groupLabel((string) $draft['group'])) . '</b>' . $mark('group');
        $lines[] = '🗂 دسته‌بندی: <b>' . self::categoriesText($draft['categories'], $categoryRows) . '</b>' . $mark('categories');
        $lines[] = '🔢 محدودیت IP: <b>' . self::limitText((int) $draft['ip']) . '</b>' . $mark('ip');
        $lines[] = '📱 محدودیت HWID: <b>' . self::limitText((int) $draft['hwid']) . '</b>' . $mark('hwid');
        $lines[] = '📶 پهنای باند: <b>' . self::bandwidthText($draft) . '</b>' . $mark('bw_down') . $mark('bw_up');
        $lines[] = '👁 Limiet (نمایشی): <b>' . self::symbolicText($draft) . '</b>' . ($mark('sym_on') !== '' || $mark('sym_users') !== '' ? ' ✏️' : '');
        $lines[] = '📝 یادداشت: <b>' . self::noteText($draft['note']) . '</b>' . $mark('note');

        $support = \Faoxima\Orders\Catalog\ProductCatalog::limitSupport($panelRows, $draft['panels']);
        $notes = [];
        if ((int) $draft['ip'] > 0 && $support['ip']['skip']) {
            $notes[] = '• محدودیت IP روی این پنل‌ها اعمال نمی‌شود: ' . self::namesText($support['ip']['skip']);
        }
        if ((int) $draft['hwid'] > 0 && $support['hwid']['skip']) {
            $notes[] = '• محدودیت HWID روی این پنل‌ها اعمال نمی‌شود: ' . self::namesText($support['hwid']['skip']);
        }
        if (((int) ($draft['bw_down'] ?? 0) > 0 || (int) ($draft['bw_up'] ?? 0) > 0) && !empty($support['bw']['skip'])) {
            $notes[] = '• محدودیت پهنای باند روی این پنل‌ها اعمال نمی‌شود: ' . self::namesText($support['bw']['skip']);
        }
        if ($notes) {
            $lines[] = '';
            $lines[] = 'ℹ️ <b>توضیح محدودیت‌ها</b>';
            foreach ($notes as $note) {
                $lines[] = $note;
            }
        }
        $pending = self::pendingCategories($draft['categories'], $categoryRows);
        if ($pending) {
            $lines[] = '';
            $lines[] = '🆕 این دسته‌بندی‌ها هنگام ذخیره ساخته می‌شوند: ' . self::namesText($pending);
        }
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

        $rows = [
            [self::btn($state, '📛 نام', 'en'), self::btn($state, '📦 حجم', 'ev')],
            [self::btn($state, '⏳ مدت', 'ed'), self::btn($state, '💰 قیمت', 'ep')],
            [self::btn($state, '🌐 پنل‌ها', 'pl:1'), self::btn($state, '👥 گروه', 'gp')],
            [self::btn($state, '🗂 دسته‌بندی', 'cl:1'), self::btn($state, '📝 یادداشت', 'nt')],
            [self::btn($state, '🔢 محدودیت IP', 'lp:ip'), self::btn($state, '📱 محدودیت HWID', 'lp:hw')],
            [self::btn($state, '📶 محدودیت پهنای باند', 'lp:bw')],
            [self::btn($state, '👁 Limiet (نمایشی)', 'sy')],
        ];
        if (!$errors && (!$edit || $changed)) {
            $rows[] = [self::btn($state, $edit ? '💾 ذخیره تغییرات' : '✅ ایجاد محصول', 'sv')];
        }
        $rows[] = [self::btn($state, '❌ لغو', 'cx')];

        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    public static function prompt(array $state, string $field, string $error = ''): array
    {
        $draft = $state['draft'];
        $edit = ($state['mode'] ?? 'create') === 'edit';
        $quick = !empty($state['quick']);
        $titles = [
            'name' => "📛 <b>نام محصول</b>\n\nنام محصول را ارسال کنید (حداکثر " . \Faoxima\Orders\Catalog\ProductCatalog::NAME_MAX . " کاراکتر، بدون تکرار نام محصولات موجود).",
            'volume' => "📦 <b>حجم محصول (گیگابایت)</b>\n\nعدد را ارسال کنید یا دکمه «نامحدود» را بزنید. ارقام فارسی و عربی هم پذیرفته می‌شوند.",
            'duration' => "⏳ <b>مدت محصول (روز)</b>\n\nتعداد روز را به صورت عدد ارسال کنید.",
            'price' => "💰 <b>قیمت محصول (تومان)</b>\n\nمبلغ را به صورت عدد ارسال کنید.",
            'note' => "📝 <b>یادداشت محصول</b> (اختیاری)\n\nمتن یادداشت را ارسال کنید. این متن در پیش‌فاکتور به کاربر نمایش داده می‌شود.",
            'newcat' => "🆕 <b>دسته‌بندی جدید</b>\n\nنام دسته‌بندی را ارسال کنید. اگر از قبل وجود داشته باشد همان انتخاب می‌شود، در غیر این صورت هنگام ذخیره محصول ساخته می‌شود.",
            'ip' => "🔢 <b>محدودیت IP — عدد دلخواه</b>\n\nعددی بین ۰ تا " . \Faoxima\Orders\Catalog\ProductCatalog::LIMIT_MAX . " ارسال کنید (۰ = نامحدود).",
            'hwid' => "📱 <b>محدودیت HWID — عدد دلخواه</b>\n\nعددی بین ۰ تا " . \Faoxima\Orders\Catalog\ProductCatalog::LIMIT_MAX . " ارسال کنید (۰ = نامحدود).",
            'bwd' => "⬇ <b>محدودیت پهنای باند دانلود (Mbps)</b>\n\nعددی بین ۰ تا " . \Faoxima\Orders\Catalog\ProductCatalog::BW_MAX . " ارسال کنید (۰ = نامحدود).",
            'bwu' => "⬆ <b>محدودیت پهنای باند آپلود (Mbps)</b>\n\nعددی بین ۰ تا " . \Faoxima\Orders\Catalog\ProductCatalog::BW_MAX . " ارسال کنید (۰ = نامحدود).",
            'sym' => "👁 <b>Limiet — تعداد دلخواه</b>\n\nعددی بین ۱ تا " . \Faoxima\Orders\Catalog\ProductCatalog::LIMIT_MAX . " ارسال کنید.",
        ];
        $current = [
            'name' => $draft['name'] !== '' ? self::e($draft['name']) : '',
            'volume' => $draft['volume'] !== '' ? self::volumeText($draft['volume']) : '',
            'duration' => $draft['duration'] !== '' ? self::durationText($draft['duration']) : '',
            'price' => $draft['price'] !== '' ? self::priceText($draft['price']) : '',
            'note' => $draft['note'] !== '' ? self::noteText($draft['note']) : '',
        ];
        $text = $titles[$field] ?? 'مقدار را ارسال کنید.';
        if (($edit || $quick) && isset($current[$field]) && $current[$field] !== '') {
            $text .= "\n\nمقدار فعلی: <b>" . $current[$field] . '</b>';
        }
        if ($error !== '') {
            $text = '❌ ' . self::e($error) . "\n\n" . $text;
        }

        $rows = [];
        if ($field === 'volume') {
            $rows[] = [self::btn($state, '♾ نامحدود (۰)', 'vu')];
        }
        if ($field === 'note') {
            if (!$edit) {
                $rows[] = [self::btn($state, '⏭ رد کردن', 'nk')];
            } elseif ($draft['note'] !== '') {
                $rows[] = [self::btn($state, '🗑 حذف یادداشت', 'nd')];
            }
        }
        if ($field === 'newcat') {
            $rows[] = [self::btn($state, '⬅️ بازگشت به دسته‌بندی‌ها', 'cl:1')];
        } elseif ($field === 'ip') {
            $rows[] = [self::btn($state, '⬅️ بازگشت', 'lp:ip')];
        } elseif ($field === 'hwid') {
            $rows[] = [self::btn($state, '⬅️ بازگشت', 'lp:hw')];
        } elseif ($field === 'sym') {
            $rows[] = [self::btn($state, '⬅️ بازگشت', 'sy')];
        } elseif ($quick && $field === 'name') {
            $rows[] = [self::btn($state, '❌ لغو', 'cx')];
        } elseif ($quick) {
            $rows[] = [self::btn($state, '⬅️ مرحله قبل', 'bk'), self::btn($state, '❌ لغو', 'cx')];
        } else {
            $rows[] = [self::btn($state, '⬅️ بازگشت به بررسی', 'rv')];
        }
        return ['text' => $text, 'rows' => $rows];
    }

    public static function panels(array $state, array $panelRows, int $page): array
    {
        $selected = $state['draft']['panels'];
        $all = in_array('/all', $selected, true);
        $known = [];
        foreach ($panelRows as $panel) {
            $known[] = $panel['name_panel'];
        }
        $missing = [];
        foreach ($selected as $name) {
            if ($name !== '/all' && !in_array($name, $known, true)) {
                $missing[] = $name;
            }
        }
        $pages = max(1, (int) ceil(count($panelRows) / self::PAGE_SIZE));
        $page = min(max(1, $page), $pages);
        $slice = array_slice($panelRows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

        $rows = [[self::btn($state, ($all ? '✅ ' : '⬜️ ') . 'تمام پنل‌ها', 'pa:' . $page)]];
        foreach ($slice as $panel) {
            $on = !$all && in_array($panel['name_panel'], $selected, true);
            $rows[] = [self::btn($state, ($on ? '✅ ' : '⬜️ ') . $panel['name_panel'], 'pt:' . $panel['id'] . ':' . $page)];
        }
        if ($page === $pages) {
            foreach ($missing as $index => $name) {
                $rows[] = [self::btn($state, '✅ ⚠️ ' . $name . ' (حذف‌شده)', 'px:' . $index . ':' . $page)];
            }
        }
        $nav = self::navRow($state, $page, $pages, 'pl:');
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = [self::btn($state, '✔️ تأیید و بازگشت', 'rv')];

        $text = "🌐 <b>انتخاب پنل‌ها</b>\n\nانتخاب فعلی: <b>" . self::panelsText($selected) . "</b>\n\n"
            . 'می‌توانید چند پنل انتخاب کنید. انتخاب «تمام پنل‌ها» انتخاب‌های جداگانه را پاک می‌کند و انتخاب یک پنل، «تمام پنل‌ها» را برمی‌دارد.';
        if (!$panelRows) {
            $text .= "\n\n⚠️ هنوز هیچ پنلی ثبت نشده است.";
        }
        return ['text' => $text, 'rows' => $rows];
    }

    public static function group(array $state): array
    {
        $current = strtolower(trim((string) $state['draft']['group']));
        $rows = [];
        foreach (\Faoxima\Orders\Catalog\ProductCatalog::GROUPS as $code) {
            $rows[] = [self::btn($state, ($current === $code ? '✅ ' : '⬜️ ') . self::groupLabel($code), 'gs:' . $code)];
        }
        $orig = isset($state['orig']) && is_array($state['orig']) ? strtolower(trim((string) $state['orig']['group'])) : '';
        if ($orig !== '' && !in_array($orig, \Faoxima\Orders\Catalog\ProductCatalog::GROUPS, true)) {
            $rows[] = [self::btn($state, ($current === $orig ? '✅ ' : '⬜️ ') . 'مقدار فعلی: ' . self::groupLabel($orig), 'gs:k')];
        }
        $rows[] = [self::btn($state, '⬅️ بازگشت به بررسی', 'rv')];
        return [
            'text' => "👥 <b>گروه کاربری</b>\n\nانتخاب فعلی: <b>" . self::e(self::groupLabel($current)) . "</b>\n\nمحصول فقط برای گروه انتخاب‌شده نمایش داده می‌شود.",
            'rows' => $rows,
        ];
    }

    public static function categories(array $state, array $categoryRows, int $page): array
    {
        $selected = $state['draft']['categories'];
        $pending = self::pendingCategories($selected, $categoryRows);
        $pages = max(1, (int) ceil(count($categoryRows) / self::PAGE_SIZE));
        $page = min(max(1, $page), $pages);
        $slice = array_slice($categoryRows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

        $rows = [];
        foreach ($slice as $category) {
            $on = false;
            foreach ($selected as $name) {
                if (\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals((string) $category['remark'], (string) $name)) {
                    $on = true;
                    break;
                }
            }
            $rows[] = [self::btn($state, ($on ? '✅ ' : '⬜️ ') . $category['remark'], 'ct:' . $category['id'] . ':' . $page)];
        }
        if ($page === $pages) {
            foreach ($pending as $index => $name) {
                $rows[] = [self::btn($state, '✅ 🆕 ' . $name, 'cn:' . $index . ':' . $page)];
            }
        }
        $nav = self::navRow($state, $page, $pages, 'cl:');
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = [self::btn($state, '➕ افزودن دسته‌بندی جدید', 'ca')];
        $rows[] = [self::btn($state, '🧹 پاک کردن انتخاب‌ها', 'cc:' . $page), self::btn($state, '✔️ تأیید', 'rv')];

        $text = "🗂 <b>انتخاب دسته‌بندی</b> (اختیاری)\n\nانتخاب فعلی: <b>" . self::categoriesText($selected, $categoryRows) . "</b>\n\n"
            . 'می‌توانید چند دسته‌بندی انتخاب کنید یا هیچ‌کدام را انتخاب نکنید. 🆕 یعنی دسته‌بندی جدیدی که هنگام ذخیره ساخته می‌شود.';
        if (!$categoryRows && !$pending) {
            $text .= "\n\nℹ️ هنوز دسته‌بندی‌ای ثبت نشده است.";
        }
        return ['text' => $text, 'rows' => $rows];
    }

    public static function bandwidthText(array $draft): string
    {
        $down = (int) ($draft['bw_down'] ?? 0);
        $up = (int) ($draft['bw_up'] ?? 0);
        $fmt = static function (int $value): string {
            return $value > 0 ? $value . ' Mbps' : 'نامحدود';
        };
        return '⬇ ' . $fmt($down) . ' — ⬆ ' . $fmt($up);
    }

    public static function bandwidth(array $state, array $support): array
    {
        $draft = $state['draft'];
        $down = (int) ($draft['bw_down'] ?? 0);
        $up = (int) ($draft['bw_up'] ?? 0);
        $rows = [];
        $downRow = [self::btn($state, ($down === 0 ? '✅ ' : '') . '⬇ نامحدود', 'ls:bd:0')];
        foreach (self::BW_PRESETS as $value) {
            $downRow[] = self::btn($state, ($down === $value ? '✅ ' : '') . '⬇ ' . $value, 'ls:bd:' . $value);
        }
        $rows[] = $downRow;
        $upRow = [self::btn($state, ($up === 0 ? '✅ ' : '') . '⬆ نامحدود', 'ls:bu:0')];
        foreach (self::BW_PRESETS as $value) {
            $upRow[] = self::btn($state, ($up === $value ? '✅ ' : '') . '⬆ ' . $value, 'ls:bu:' . $value);
        }
        $rows[] = $upRow;
        $rows[] = [
            self::btn($state, '✏️ دانلود دلخواه', 'lc:bd'),
            self::btn($state, '✏️ آپلود دلخواه', 'lc:bu'),
        ];
        $rows[] = [self::btn($state, '⬅️ بازگشت به بررسی', 'rv')];

        $lines = [
            '📶 <b>محدودیت پهنای باند (سرعت اتصال)</b>',
            '',
            'مقدار فعلی: <b>' . self::bandwidthText($draft) . '</b>',
            'مقدار ۰ یعنی نامحدود. بازه مجاز: ۰ تا ' . \Faoxima\Orders\Catalog\ProductCatalog::BW_MAX . ' مگابیت بر ثانیه (Mbps). تغییر فقط روی خریدهای بعدی اعمال می‌شود.',
            '',
            'پنل‌های پشتیبان: Zagros.',
        ];
        $bucket = $support['bw'];
        if ($support['all']) {
            $lines[] = 'با انتخاب «تمام پنل‌ها» این محدودیت فقط روی پنل‌های پشتیبان اعمال می‌شود.';
        }
        if ($bucket['apply']) {
            $lines[] = '✅ اعمال می‌شود روی: ' . self::namesText($bucket['apply']);
        } else {
            $lines[] = '⛔️ هیچ‌یک از پنل‌های انتخاب‌شده این محدودیت را اعمال نمی‌کنند.';
        }
        if ($bucket['skip']) {
            $lines[] = '➖ اعمال نمی‌شود روی: ' . self::namesText($bucket['skip']);
        }
        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    public static function limit(array $state, string $code, array $support): array
    {
        $isIp = $code === 'ip';
        $key = $isIp ? 'ip' : 'hwid';
        $current = (int) $state['draft'][$key];
        $row = [self::btn($state, ($current === 0 ? '✅ ' : '') . '♾ نامحدود', 'ls:' . $code . ':0')];
        foreach (self::LIMIT_PRESETS as $value) {
            $row[] = self::btn($state, ($current === $value ? '✅ ' : '') . $value, 'ls:' . $code . ':' . $value);
        }
        $rows = [
            $row,
            [self::btn($state, '✏️ عدد دلخواه', 'lc:' . $code)],
            [self::btn($state, '⬅️ بازگشت به بررسی', 'rv')],
        ];

        $title = $isIp ? '🔢 <b>محدودیت IP</b>' : '📱 <b>محدودیت HWID (تعداد دستگاه)</b>';
        $lines = [$title, ''];
        $lines[] = 'مقدار فعلی: <b>' . self::limitText($current) . '</b>';
        $lines[] = 'مقدار ۰ یعنی نامحدود. بازه مجاز: ۰ تا ' . \Faoxima\Orders\Catalog\ProductCatalog::LIMIT_MAX . '. تغییر فقط روی خریدهای بعدی اعمال می‌شود.';
        $lines[] = '';
        $lines[] = $isIp
            ? 'پنل‌های پشتیبان: 3x-ui (حالت توکنی)، Rebecca و Zagros.'
            : 'پنل‌های پشتیبان: PasarGuard، Remnawave، 3x-ui (حالت توکنی) و Zagros.';
        $bucket = $support[$key];
        if ($support['all']) {
            $lines[] = 'با انتخاب «تمام پنل‌ها» این محدودیت فقط روی پنل‌های پشتیبان اعمال می‌شود.';
        }
        if ($bucket['apply']) {
            $lines[] = '✅ اعمال می‌شود روی: ' . self::namesText($bucket['apply']);
        } else {
            $lines[] = '⛔️ هیچ‌یک از پنل‌های انتخاب‌شده این محدودیت را اعمال نمی‌کنند.';
        }
        if ($bucket['skip']) {
            $lines[] = '➖ اعمال نمی‌شود روی: ' . self::namesText($bucket['skip']);
        }
        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    public static function symbolic(array $state): array
    {
        $draft = $state['draft'];
        $on = !empty($draft['sym_on']);
        $users = (int) $draft['sym_users'];
        $rows = [[
            self::btn($state, ($on ? '' : '✅ ') . '🔴 خاموش', 'so'),
            self::btn($state, ($on ? '✅ ' : '') . '🟢 روشن', 'sn'),
        ]];
        if ($on) {
            $row = [];
            foreach (self::SYMBOLIC_PRESETS as $value) {
                $row[] = self::btn($state, ($users === $value ? '✅ ' : '') . $value, 'ss:' . $value);
            }
            $rows[] = $row;
            $rows[] = [self::btn($state, '✏️ عدد دلخواه', 'sc')];
        }
        $rows[] = [self::btn($state, '⬅️ بازگشت به بررسی', 'rv')];

        $lines = [
            '👁 <b>Limiet (محدودیت نمایشی)</b>',
            '',
            'وضعیت فعلی: <b>' . self::symbolicText($draft) . '</b>',
            '',
            'این گزینه کاملاً نمایشی و مستقل از محدودیت واقعی IP و HWID است و برای هر نوع پنل قابل استفاده است. در صورت روشن بودن، فقط «تعداد کاربر» تعیین‌شده به کاربر نمایش داده می‌شود و هیچ اطلاعات IP یا دستگاه متصل نشان داده نمی‌شود.',
        ];
        if ($on && $users < 1) {
            $lines[] = '';
            $lines[] = '⚠️ تعداد کاربر را (۱ تا ' . \Faoxima\Orders\Catalog\ProductCatalog::LIMIT_MAX . ') انتخاب کنید.';
        }
        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    public static function cancelConfirm(array $state): array
    {
        $edit = ($state['mode'] ?? 'create') === 'edit';
        return [
            'text' => $edit
                ? "❌ <b>لغو ویرایش</b>\n\nتغییرات اعمال‌نشده حذف می‌شوند و محصول بدون تغییر می‌ماند."
                : "❌ <b>لغو ساخت محصول</b>\n\nپیش‌نویس حذف می‌شود و هیچ محصول یا دسته‌بندی‌ای ساخته نمی‌شود.",
            'rows' => [
                [self::btn($state, '✅ بله، لغو شود', 'cy')],
                [self::btn($state, '↩️ ادامه', 'rv')],
            ],
        ];
    }

    public static function picker(array $listing): array
    {
        $rows = [];
        foreach ($listing['rows'] as $product) {
            $label = '#' . (int) $product['id'] . ' • ' . (string) $product['name_product'];
            $rows[] = [['text' => $label, 'callback_data' => 'pwe:' . (int) $product['id']]];
        }
        $page = (int) $listing['page'];
        $pages = (int) $listing['pages'];
        if ($pages > 1) {
            $nav = [];
            if ($page > 1) {
                $nav[] = ['text' => '◀️', 'callback_data' => 'pwl:' . ($page - 1)];
            }
            $nav[] = ['text' => $page . '/' . $pages, 'callback_data' => 'pwl:' . $page];
            if ($page < $pages) {
                $nav[] = ['text' => '▶️', 'callback_data' => 'pwl:' . ($page + 1)];
            }
            $rows[] = $nav;
        }
        $rows[] = [['text' => '⬅️ بازگشت به مدیریت محصولات', 'callback_data' => 'shop_products']];
        $text = "✏️ <b>ویرایش محصول</b>\n\nمحصول مورد نظر را انتخاب کنید (" . (int) $listing['total'] . " محصول).";
        if (!$listing['rows']) {
            $text = "ℹ️ هنوز محصولی ثبت نشده است.";
        }
        return ['text' => $text, 'rows' => $rows];
    }

    public static function saved(array $state, int $productId, array $createdCategories): array
    {
        $edit = ($state['mode'] ?? 'create') === 'edit';
        $lines = [
            ($edit ? '✅ تغییرات محصول ذخیره شد.' : '✅ محصول با موفقیت ایجاد شد.'),
            '',
            '📛 ' . self::e($state['draft']['name']) . ' (#' . $productId . ')',
        ];
        if ($createdCategories) {
            $lines[] = '🆕 دسته‌بندی‌های ساخته‌شده: ' . self::namesText($createdCategories);
        }
        return [
            'text' => implode("\n", $lines),
            'rows' => [
                [['text' => '➕ افزودن محصول دیگر', 'callback_data' => 'shopitem_add'], ['text' => '✏️ ویرایش محصول', 'callback_data' => 'shopitem_edit']],
                [['text' => '⬅️ مدیریت محصولات', 'callback_data' => 'shop_products']],
            ],
        ];
    }

    public static function stale(array $state, string $message): array
    {
        $rows = [];
        if (($state['mode'] ?? '') === 'edit' && !empty($state['pid'])) {
            $rows[] = [['text' => '🔄 شروع دوباره ویرایش', 'callback_data' => 'pwe:' . (int) $state['pid']]];
        }
        $rows[] = [self::btn($state, '❌ لغو', 'cy')];
        return ['text' => '⚠️ ' . self::e($message), 'rows' => $rows];
    }

    public static function volumeText($value): string
    {
        $value = (string) $value;
        if ($value === '') {
            return '—';
        }
        return ((float) $value) == 0.0 ? 'نامحدود' : self::e($value) . ' گیگابایت';
    }

    public static function durationText($value): string
    {
        $value = (string) $value;
        return $value === '' ? '—' : self::e($value) . ' روز';
    }

    public static function priceText($value): string
    {
        $value = (string) $value;
        if ($value === '') {
            return '—';
        }
        $formatted = is_numeric($value) && method_exists(\Faoxima\Core\Support\Formatting::class, 'rxFormatToman')
            ? \Faoxima\Core\Support\Formatting::rxFormatToman($value)
            : $value;
        return self::e($formatted) . ' تومان';
    }

    public static function panelsText(array $panels): string
    {
        if (in_array('/all', $panels, true)) {
            return 'تمام پنل‌ها';
        }
        return $panels ? self::namesText($panels) : '—';
    }

    public static function categoriesText(array $categories, array $categoryRows): string
    {
        if (!$categories) {
            return 'بدون دسته‌بندی';
        }
        $pending = self::pendingCategories($categories, $categoryRows);
        $names = [];
        foreach ($categories as $name) {
            $isPending = false;
            foreach ($pending as $candidate) {
                if (\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals($candidate, (string) $name)) {
                    $isPending = true;
                    break;
                }
            }
            $names[] = ($isPending ? '🆕 ' : '') . (string) $name;
        }
        return self::namesText($names);
    }

    public static function limitText(int $value): string
    {
        return $value === 0 ? 'نامحدود' : (string) $value;
    }

    public static function symbolicText(array $draft): string
    {
        if (empty($draft['sym_on'])) {
            return 'خاموش';
        }
        $users = (int) $draft['sym_users'];
        return $users > 0 ? 'روشن — ' . $users . ' کاربر' : 'روشن — تعداد انتخاب نشده';
    }

    public static function noteText($note): string
    {
        $note = trim((string) $note);
        if ($note === '') {
            return '—';
        }
        if (mb_strlen($note, 'UTF-8') > 200) {
            $note = mb_substr($note, 0, 200, 'UTF-8') . '…';
        }
        return self::e($note);
    }

    public static function namesText(array $names): string
    {
        $escaped = [];
        foreach ($names as $name) {
            $escaped[] = self::e($name);
        }
        return implode('، ', $escaped);
    }

    private static function btn(array $state, string $label, string $action): array
    {
        return ['text' => $label, 'callback_data' => 'pw:' . $state['tok'] . ':' . $action];
    }

    private static function navRow(array $state, int $page, int $pages, string $prefix): array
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
