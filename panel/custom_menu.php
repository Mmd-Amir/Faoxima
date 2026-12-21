<?php

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'custom_menu.php';

if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}

ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../function.php';

if (\Faoxima\Admin\Web\Pages\CustomMenuRequest::handle(
        pdo: $pdo ?? null,
        config: $cmConfig,
        catalog: $cmCatalog,
        entryLabel: $cmEntryLabel,
        entryStyle: $cmEntryStyle,
        inLayout: $cmInLayout,
        errors: $cmErrors,
        saved: $cmSaved,
        csrfToken: $cmCsrf,
        discountRules: $cmDiscountRules,
        discountPanels: $cmDiscountPanels,
        discountDraft: $cmDiscount
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
$cmEsc = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$cmStyles = ['none' => 'بدون رنگ', 'primary' => 'اصلی (آبی)', 'success' => 'موفقیت (سبز)', 'danger' => 'خطر (قرمز)'];
$cmPanels = $pdo->query("SELECT id, name_panel, code_panel, maintime, maxtime, mainvolume, maxvolume, custom_duration_pricing FROM marzban_panel WHERE status = 'active' AND type <> 'Manualsale' ORDER BY (position = 0), position, id")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
$cmDiscountPost = ($_POST['action'] ?? '') === 'save_volume_discount';
$cmPreviewConfig = $cmConfig;
$cmPreviewDays = array_fill_keys($cmConfig['day_presets'], true);
$cmPreviewGb = array_fill_keys($cmConfig['gb_presets'], true);
foreach ($cmPanels as $cmPanel) {
    foreach (['f', 'n', 'n2'] as $cmAgent) {
        $cmBounds = \Faoxima\Orders\Pricing\CustomServiceQuote::bounds($cmPanel, $cmAgent);
        if ($cmBounds === null) {
            continue;
        }
        $cmPreviewDays += array_fill_keys(\Faoxima\Orders\Pricing\CustomServiceQuote::dayPresets($cmBounds, $cmConfig['day_presets']), true);
        $cmPreviewGb += array_fill_keys(\Faoxima\Orders\Pricing\CustomServiceQuote::presets($cmConfig['gb_presets'], $cmBounds['min_gb'], $cmBounds['max_gb']), true);
    }
}
$cmPreviewConfig['day_presets'] = array_keys($cmPreviewDays);
$cmPreviewConfig['gb_presets'] = array_keys($cmPreviewGb);
sort($cmPreviewConfig['day_presets'], SORT_NUMERIC);
sort($cmPreviewConfig['gb_presets'], SORT_NUMERIC);
$cmPreviewRows = \Faoxima\Telegram\Handlers\CustomMenu::previewRows($cmPreviewConfig, $cmPanels);
$cmPreviewKeys = array_column(array_merge(...$cmPreviewRows), 'key');
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>منوی سفارشی | پنل فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=toman75">
    <link rel="stylesheet" href="css/admin-extra.css?v=flat39">
    <script src="js/theme.js?v=dark62" defer></script>
    <style>
        .cm-card { max-width: 820px; margin: 0 auto 18px; padding: 22px; border: 1px solid var(--border-soft); border-radius: 20px; background: var(--surface-1); }
        .cm-card h2 { margin: 0 0 6px; font-size: 15px; }
        .cm-card > p { margin: 0 0 12px; color: var(--text-muted); font-size: 11px; line-height: 1.9; }
        .cm-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 14px 0; border-bottom: 1px solid var(--border-soft); }
        .cm-row:last-child { border-bottom: 0; }
        .cm-row__label { font-size: 13px; line-height: 1.8; }
        .cm-row__label small { display: block; color: var(--text-muted); font-size: 11px; }
        .cm-row__control { flex: 0 0 auto; min-width: 0; }
        .cm-row__control input[type="text"], .cm-row__control select, .cm-option input[type="text"], .cm-option select { box-sizing: border-box; min-height: 40px; padding: 8px 12px; color: var(--text-main); background: var(--surface-2); border: 1px solid var(--border-soft); border-radius: 10px; font: inherit; font-size: 13px; }
        .cm-row__control input[type="text"] { width: 280px; max-width: 100%; }
        .cm-options { display: flex; flex-direction: column; gap: 8px; }
        .cm-option { display: grid; grid-template-columns: auto minmax(0, 1fr) minmax(130px, 180px); align-items: center; gap: 10px; padding: 10px 12px; border: 1px solid var(--border-soft); border-radius: 14px; background: var(--surface-2); }
        .cm-option.is-off { opacity: .6; }
        .cm-option input[type="text"] { width: 100%; }
        .cm-option__title { grid-column: 2 / 4; color: var(--text-muted); font-size: 11px; }
        .cm-savebar { max-width: 820px; margin: 0 auto; display: flex; justify-content: flex-end; gap: 8px; padding: 6px 0 24px; }
        .cm-note { max-width: 820px; margin: 0 auto 14px; }
        .cm-preview { display: grid; gap: 4px; max-width: 620px; padding: 12px; margin: 0 auto; border-radius: 14px; background: #13171c; color: #fff; }
        .cm-preview p { margin: 0 0 4px; padding: 12px; background: #1b2027; border-radius: 8px; font-size: 13px; }
        .cm-preview-row { display: flex; gap: 4px; direction: ltr; }
        .cm-preview-button { position: relative; flex: 1; min-width: 0; display: grid; place-items: center; min-height: 40px; padding: 5px; border-radius: 7px; background: #22272f; font-size: 13px; text-align: center; overflow-wrap: anywhere; }
        .cm-preview-button[data-color="primary"] { background: #27637b; }
        .cm-preview-button[data-color="success"] { background: #356e2b; }
        .cm-preview-button[data-color="danger"] { background: #883c30; }
        .cm-preview-button:focus-within { outline: 2px solid #fff; outline-offset: -2px; }
        .cm-preview-button select { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; }
        .cm-options-card .cm-options { margin-top: 12px; }
        .cm-discounts-form { display: grid; gap: 12px; }
        .cm-discounts-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(165px, 1fr)); gap: 12px; }
        .cm-discounts-fields > label { display: grid; gap: 6px; align-content: start; }
        .cm-panel-picker { grid-column: 1 / -1; min-width: 0; margin: 0; padding: 12px; border: 1px solid var(--border-soft); border-radius: 14px; }
        .cm-panel-picker legend { padding-inline: 6px; font-weight: 700; }
        .cm-panel-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 175px), 1fr)); gap: 8px; max-height: 16rem; overflow: auto; padding: 3px; }
        .cm-panel-choice { display: flex; margin: 0; align-items: center; gap: 9px; min-height: 42px; padding: 8px 10px; border: 1px solid var(--border-soft); border-radius: 10px; background: var(--surface-2); cursor: pointer; overflow-wrap: anywhere; }
        .cm-panel-choice:has(input:checked) { border-color: var(--accent); }
        .cm-panel-choice:focus-within { outline: 2px solid var(--accent); outline-offset: -2px; }
        .cm-panel-choice input { appearance: auto; accent-color: var(--accent); width: 17px; height: 17px; flex: 0 0 17px; margin: 0; }
        .cm-panel-choice--all { margin: 0 3px 6px; }
        .cm-panel-picker small { display: block; margin: 6px 3px 0; color: var(--text-muted); }
        .cm-discounts-list { display: grid; gap: 6px; margin: 16px 0 0; padding: 0; list-style: none; }
        .cm-discounts-list li { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; padding: 8px 0; border-top: 1px solid var(--border-soft); }
        @media (max-width: 640px) {
            .cm-row { flex-direction: column; align-items: stretch; }
            .cm-row__control input[type="text"] { width: 100%; }
            .cm-option { grid-template-columns: auto minmax(0, 1fr); }
            .cm-option select, .cm-option__title { grid-column: 1 / -1; }
        }
    </style>
</head>
<body>

<section id="container">
    <?php include("header.php"); ?>

    <section id="main-content">
        <div class="wrapper fx-page-settings">

            <div class="page-head">
                <div>
                    <div class="page-head__title">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('custom-menu', 'svg-icon svg-lg'); ?>
                        منوی سفارشی
                    </div>
                    <div class="page-head__sub">دکمهٔ منوی سفارشی، گزینه‌های آن و صفحهٔ خرید سرویس دلخواه در ربات تلگرام</div>
                </div>
            </div>

            <?php if ($cmSaved): ?>
                <div class="alert alert-success cm-note" role="status">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-check', 'svg-icon'); ?>
                    <span>تنظیمات منوی سفارشی ذخیره شد.</span>
                </div>
            <?php endif; ?>

            <?php if (!$cmDiscountPost && !empty($cmErrors)): ?>
                <div class="alert alert-danger cm-note" role="alert">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-exclamation', 'svg-icon'); ?>
                    <span><?php echo implode('<br>', array_map($cmEsc, $cmErrors)); ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="custom_menu.php" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?php echo $cmEsc($cmCsrf); ?>">

                <section class="cm-card" aria-labelledby="cm-general">
                    <h2 id="cm-general">دکمهٔ ورود به منو</h2>
                    <p>
                        قیمت‌ها، حجم و زمان مجاز همیشه از «مدیریت پنل و سرور» در ربات خوانده می‌شود؛ این صفحه فقط نمایش و دسترسی را تنظیم می‌کند.
                        <?php if (!$cmInLayout): ?>
                            برای افزودن دکمه، ابتدا منو را اینجا فعال و ذخیره کنید و سپس به <a href="keyboard.php">چیدمان کیبورد</a> بروید.
                        <?php endif; ?>
                    </p>
                    <div class="cm-row">
                        <label class="cm-row__label" for="cm-enabled">فعال‌سازی منوی سفارشی<small>دکمه فقط وقتی نمایش داده می‌شود که حداقل یک گزینهٔ در دسترس داشته باشد.</small></label>
                        <div class="cm-row__control">
                            <label class="switch"><input type="checkbox" id="cm-enabled" name="enabled" value="1"<?php echo !empty($cmConfig['enabled']) ? ' checked' : ''; ?>><span class="switch__slot"></span></label>
                        </div>
                    </div>
                    <div class="cm-row">
                        <label class="cm-row__label" for="cm-entry-label">نام دکمه</label>
                        <div class="cm-row__control">
                            <input type="text" id="cm-entry-label" name="entry_label" maxlength="<?php echo (int) \Faoxima\Telegram\Keyboard\CustomMenuSettings::MAX_LABEL; ?>" value="<?php echo $cmEsc($cmEntryLabel); ?>" required>
                        </div>
                    </div>
                    <div class="cm-row">
                        <label class="cm-row__label" for="cm-entry-style">رنگ دکمه</label>
                        <div class="cm-row__control">
                            <select id="cm-entry-style" name="entry_style">
                                <?php foreach ($cmStyles as $cmValue => $cmTitle): ?>
                                    <option value="<?php echo $cmEsc($cmValue); ?>"<?php echo $cmEntryStyle === $cmValue ? ' selected' : ''; ?>><?php echo $cmEsc($cmTitle); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </section>

                <section class="cm-card" aria-labelledby="cm-buy">
                    <h2 id="cm-buy">صفحهٔ خرید سرویس دلخواه</h2>
                    <p>مقادیر پیش‌فرض فقط در محدودهٔ حداقل و حداکثر هر پنل نمایش داده می‌شوند. برای پنل‌هایی که تعرفهٔ مدت‌دار دارند، فقط مدت‌های تعریف‌شده نمایش داده می‌شود.</p>
                    <div class="cm-row">
                        <label class="cm-row__label" for="cm-show-panels">نمایش انتخاب نوع سرویس (پنل فروش)<small>در حالت خاموش، اولین پنل واجد شرایط به ترتیب پنل‌ها استفاده می‌شود.</small></label>
                        <div class="cm-row__control"><label class="switch"><input type="checkbox" id="cm-show-panels" name="show_panels" value="1"<?php echo !empty($cmConfig['show_panels']) ? ' checked' : ''; ?>><span class="switch__slot"></span></label></div>
                    </div>
                    <div class="cm-row">
                        <label class="cm-row__label" for="cm-auto-panel-colors">رنگ خودکار پنل‌های فروش<small>برای پنل‌هایی که رنگشان روی «پیش‌فرض» است از آبی، سبز یا قرمز استفاده می‌شود.</small></label>
                        <div class="cm-row__control"><label class="switch"><input type="checkbox" id="cm-auto-panel-colors" name="auto_panel_colors" value="1"<?php echo !empty($cmConfig['auto_panel_colors']) ? ' checked' : ''; ?>><span class="switch__slot"></span></label></div>
                    </div>
                    <div class="cm-row">
                        <label class="cm-row__label" for="cm-show-advanced">نمای پیشرفته (تنظیم روز و حجم با ۱۰−، ۱−، ۱+ و ۱۰+)</label>
                        <div class="cm-row__control"><label class="switch"><input type="checkbox" id="cm-show-advanced" name="show_advanced" value="1"<?php echo !empty($cmConfig['show_advanced']) ? ' checked' : ''; ?>><span class="switch__slot"></span></label></div>
                    </div>
                    <div class="cm-row">
                        <label class="cm-row__label" for="cm-show-savings">نمایش سطر صرفه‌جویی<small>این گزینه فقط نمایش سطر را تنظیم می‌کند. درصد و حداقل گیگ در بخش <a href="#cm-volume-discounts">تخفیف حجمی</a> تعیین می‌شوند.</small></label>
                        <div class="cm-row__control"><label class="switch"><input type="checkbox" id="cm-show-savings" name="show_savings" value="1"<?php echo !empty($cmConfig['show_savings']) ? ' checked' : ''; ?>><span class="switch__slot"></span></label></div>
                    </div>
                    <div class="cm-row">
                        <label class="cm-row__label" for="cm-day-presets">مقادیر پیش‌فرض روز<small>اعداد را با کاما جدا کنید. صفر یعنی «نامحدود» و وقتی نمایش داده می‌شود که کف زمان پنل صفر باشد. در قیمت‌گذاری مدت‌دار، برای صفر هم تعرفه ثبت کنید.</small></label>
                        <div class="cm-row__control"><input type="text" id="cm-day-presets" name="day_presets" dir="ltr" inputmode="numeric" value="<?php echo $cmEsc(implode(', ', $cmConfig['day_presets'])); ?>"></div>
                    </div>
                    <div class="cm-row">
                        <label class="cm-row__label" for="cm-gb-presets">مقادیر پیش‌فرض حجم (گیگ)<small>اعداد را با کاما جدا کنید.</small></label>
                        <div class="cm-row__control"><input type="text" id="cm-gb-presets" name="gb_presets" dir="ltr" inputmode="numeric" value="<?php echo $cmEsc(implode(', ', $cmConfig['gb_presets'])); ?>"></div>
                    </div>
                </section>

                <section class="cm-card" aria-labelledby="cm-preview-title">
                    <h2 id="cm-preview-title">پیش‌نمایش و رنگ دکمه‌های خرید در ربات</h2>
                    <p>روی هر دکمه بزنید تا رنگ آن را عوض کنید. مبلغ‌ها نمونه‌اند و همهٔ گزینه‌ها برای ویرایش دیده می‌شوند. مقادیر پیش‌فرض جدید پس از ذخیره در پیش‌نمایش می‌آیند.</p>
                    <?php foreach (array_diff_key($cmConfig['buy_styles'], array_fill_keys($cmPreviewKeys, true)) as $cmKey => $cmStyle): ?>
                        <input type="hidden" name="buy_styles[<?php echo $cmEsc($cmKey); ?>]" value="<?php echo $cmEsc($cmStyle); ?>">
                    <?php endforeach; ?>
                    <div class="cm-preview">
                        <p><?php echo $cmEsc(\Faoxima\Telegram\Support\MessageTemplates::plain('custom_buy_title')); ?></p>
                        <?php foreach ($cmPreviewRows as $cmRow): ?>
                            <div class="cm-preview-row">
                                <?php foreach ($cmRow as $cmButton): ?>
                                    <label class="cm-preview-button" dir="rtl" data-color="<?php echo $cmEsc($cmButton['style']); ?>">
                                        <span><?php echo $cmEsc($cmButton['text']); ?></span>
                                        <select name="buy_styles[<?php echo $cmEsc($cmButton['key']); ?>]" data-default="<?php echo $cmEsc($cmButton['default']); ?>" data-automatic="<?php echo $cmEsc($cmButton['automatic']); ?>" aria-label="<?php echo $cmEsc('رنگ دکمهٔ ' . $cmButton['text']); ?>">
                                            <option value="">پیش‌فرض</option>
                                            <?php foreach ($cmStyles as $cmValue => $cmTitle): ?>
                                                <option value="<?php echo $cmEsc($cmValue); ?>"<?php echo ($cmConfig['buy_styles'][$cmButton['key']] ?? '') === $cmValue ? ' selected' : ''; ?>><?php echo $cmEsc($cmTitle); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section class="cm-card cm-options-card">
                    <h2>گزینهٔ منوی ورودی</h2>
                    <p>با فعال‌کردن «خرید سرویس دلخواه» در این منو، مشتری می‌تواند از همهٔ پنل‌های واجد شرایط خرید کند؛ نیازی به روشن‌کردن «سرویس دلخواه» برای گروه‌ها در تنظیمات تک‌تک پنل‌ها نیست.</p>
                    <div class="cm-options" id="cm-option-list">
                        <?php foreach ($cmConfig['options'] as $cmOption):
                            $cmId = (string) $cmOption['id'];
                            $cmField = 'cm-opt-' . $cmEsc($cmId);
                        ?>
                            <div class="cm-option<?php echo empty($cmOption['enabled']) ? ' is-off' : ''; ?>" data-option>
                                <input type="hidden" name="opt_id[]" value="<?php echo $cmEsc($cmId); ?>">
                                <label class="switch" title="فعال"><input type="checkbox" name="opt_enabled[<?php echo $cmEsc($cmId); ?>]" value="1" aria-label="فعال بودن <?php echo $cmEsc($cmCatalog[$cmId]['title'] ?? $cmId); ?>"<?php echo !empty($cmOption['enabled']) ? ' checked' : ''; ?>><span class="switch__slot"></span></label>
                                <input type="text" id="<?php echo $cmField; ?>" name="opt_label[<?php echo $cmEsc($cmId); ?>]" maxlength="<?php echo (int) \Faoxima\Telegram\Keyboard\CustomMenuSettings::MAX_LABEL; ?>" value="<?php echo $cmEsc($cmOption['label']); ?>" aria-label="نام <?php echo $cmEsc($cmCatalog[$cmId]['title'] ?? $cmId); ?>">
                                <select name="opt_style[<?php echo $cmEsc($cmId); ?>]" aria-label="رنگ <?php echo $cmEsc($cmCatalog[$cmId]['title'] ?? $cmId); ?>">
                                    <?php foreach ($cmStyles as $cmValue => $cmTitle): ?>
                                        <option value="<?php echo $cmEsc($cmValue); ?>"<?php echo ($cmOption['style'] ?? 'none') === $cmValue ? ' selected' : ''; ?>><?php echo $cmEsc($cmTitle); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="cm-option__title"><?php echo $cmEsc($cmCatalog[$cmId]['title'] ?? $cmId); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <div class="cm-savebar">
                    <a class="btn btn-outline" href="custom_menu.php">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('rotate-left', 'svg-icon svg-sm'); ?>
                        <span>بازنشانی</span>
                    </a>
                    <button type="submit" class="btn btn-primary">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('check', 'svg-icon svg-sm'); ?>
                        <span>ذخیره تغییرات</span>
                    </button>
                </div>
            </form>

            <section class="cm-card" id="cm-volume-discounts" aria-labelledby="cm-volume-discounts-title">
                <h2 id="cm-volume-discounts-title">تخفیف حجمی خرید سرویس دلخواه</h2>
                <p>از حجم تعیین‌شده به بالا، درصد تخفیف فقط روی هزینهٔ حجم اعمال می‌شود. اگر چند پله شامل خرید شود، بیشترین صرفه‌جویی اعمال می‌شود.</p>
                <?php if ($cmDiscountPost && $cmErrors !== []): ?>
                    <div class="alert alert-danger" role="alert"><?php echo implode('<br>', array_map($cmEsc, $cmErrors)); ?></div>
                <?php elseif (($_GET['volume_saved'] ?? '') === '1'): ?>
                    <div class="alert alert-success" role="status">پلهٔ تخفیف ذخیره شد.</div>
                <?php endif; ?>
                <form class="cm-discounts-form" method="post" action="custom_menu.php#cm-volume-discounts">
                    <input type="hidden" name="_csrf" value="<?php echo $cmEsc($cmCsrf); ?>">
                    <input type="hidden" name="action" value="save_volume_discount">
                    <input type="hidden" name="discount_id" value="<?php echo $cmEsc($cmDiscount['id']); ?>">
                    <div class="cm-discounts-fields">
                        <label>از چند گیگ؟
                            <input name="discount_volume" class="form-control" type="text" inputmode="numeric" maxlength="10" list="cm-discount-volumes" placeholder="مثلاً ۱۰۰" value="<?php echo $cmEsc($cmDiscount['min_volume']); ?>" required>
                            <datalist id="cm-discount-volumes">
                                <?php foreach ($cmPreviewConfig['gb_presets'] as $cmGb): ?>
                                    <option value="<?php echo $cmEsc($cmGb); ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                        </label>
                        <label>درصد تخفیف هزینهٔ حجم
                            <input name="discount_percent" class="form-control" type="text" inputmode="numeric" maxlength="2" placeholder="مثلاً ۱۴" value="<?php echo $cmEsc($cmDiscount['percent']); ?>" required>
                        </label>
                        <fieldset class="cm-panel-picker">
                            <legend>پنل‌های فروش</legend>
                            <label class="cm-panel-choice cm-panel-choice--all">
                                <input type="checkbox" id="cm-all-panels" aria-describedby="cm-panel-help"<?php echo $cmDiscount['panels'] === [] ? ' checked' : ''; ?>>
                                <strong>همهٔ پنل‌ها</strong>
                            </label>
                            <div class="cm-panel-grid">
                                <?php foreach ($cmDiscountPanels as $cmCode => $cmName): ?>
                                    <label class="cm-panel-choice">
                                        <input type="checkbox" name="discount_panels[]" value="<?php echo $cmEsc($cmCode); ?>"<?php echo in_array((string) $cmCode, $cmDiscount['panels'], true) ? ' checked' : ''; ?>>
                                        <span><?php echo $cmEsc($cmName); ?></span>
                                    </label>
                                <?php endforeach; ?>
                                <?php foreach (array_diff($cmDiscount['panels'], array_keys($cmDiscountPanels)) as $cmMissingCode): ?>
                                    <label class="cm-panel-choice">
                                        <input type="checkbox" name="discount_panels[]" value="<?php echo $cmEsc($cmMissingCode); ?>" checked>
                                        <span>پنل حذف‌شده (<?php echo $cmEsc($cmMissingCode); ?>)</span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <small id="cm-panel-help">«همهٔ پنل‌ها» یا یک یا چند پنل مشخص را انتخاب کن.</small>
                        </fieldset>
                    </div>
                    <label><input type="checkbox" name="discount_enabled" value="1"<?php echo $cmDiscount['status'] ? ' checked' : ''; ?>> پلهٔ تخفیف فعال باشد</label>
                    <div>
                        <button type="submit" class="btn btn-primary"><?php echo $cmDiscount['id'] ? 'ذخیرهٔ پلهٔ تخفیف' : 'افزودن پلهٔ تخفیف'; ?></button>
                        <?php if ($cmDiscount['id']): ?>
                            <a class="btn btn-outline" href="custom_menu.php#cm-volume-discounts">انصراف از ویرایش</a>
                        <?php endif; ?>
                    </div>
                </form>
                <?php if ($cmDiscountRules !== []): ?>
                    <ul class="cm-discounts-list">
                        <?php foreach ($cmDiscountRules as $cmRule): ?>
                            <?php $cmTargets = array_map(static fn ($code) => $cmDiscountPanels[$code] ?? $code, $cmRule['panels']); ?>
                            <li>
                                <span>از <?php echo $cmEsc(number_format($cmRule['min_volume'])); ?> گیگ · <?php echo $cmEsc($cmRule['percent']); ?>٪ · <?php echo $cmEsc($cmRule['panel_scope'] === 'all' ? 'همهٔ پنل‌ها' : implode('، ', $cmTargets)); ?> · <?php echo $cmRule['status'] ? 'فعال' : 'غیرفعال'; ?></span>
                                <a class="btn btn-outline btn-sm" href="custom_menu.php?discount=<?php echo $cmEsc($cmRule['id']); ?>#cm-volume-discounts">ویرایش</a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

        </div>
    </section>
</section>

<script>
(function () {
    var preview = document.querySelector('.cm-preview');
    var autoPanelColors = document.getElementById('cm-auto-panel-colors');
    function paintButtonColor(select) {
        var fallback = autoPanelColors.checked && select.dataset.automatic
            ? select.dataset.automatic : select.dataset.default;
        select.closest('.cm-preview-button').dataset.color = select.value || fallback;
    }
    preview.addEventListener('change', function (ev) {
        if (ev.target.matches('select[data-default]')) {
            paintButtonColor(ev.target);
        }
    });
    autoPanelColors.addEventListener('change', function () {
        preview.querySelectorAll('select[data-automatic]:not([data-automatic=""])').forEach(paintButtonColor);
    });
    document.getElementById('cm-option-list').addEventListener('change', function (ev) {
        if (ev.target.type !== 'checkbox') return;
        var item = ev.target.closest('[data-option]');
        if (item) item.classList.toggle('is-off', !ev.target.checked);
    });
    var allPanels = document.getElementById('cm-all-panels');
    var discountForm = allPanels.form;
    var panelChoices = Array.from(discountForm.querySelectorAll('input[name="discount_panels[]"]'));
    discountForm.querySelector('.cm-panel-picker').addEventListener('change', function (ev) {
        allPanels.setCustomValidity('');
        if (ev.target === allPanels && allPanels.checked) {
            panelChoices.forEach(function (choice) { choice.checked = false; });
        } else if (ev.target !== allPanels && ev.target.checked) {
            allPanels.checked = false;
        }
    });
    discountForm.addEventListener('submit', function (ev) {
        if (allPanels.checked || panelChoices.some(function (choice) { return choice.checked; })) return;
        ev.preventDefault();
        allPanels.setCustomValidity('«همهٔ پنل‌ها» یا حداقل یک پنل را انتخاب کنید.');
        allPanels.reportValidity();
    });
})();
</script>
</body>
</html>
