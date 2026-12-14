<?php

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'keyboard.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}


if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}

ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../function.php';

if (\Faoxima\Admin\Web\Pages\KeyboardRequest::handle(
        action: $action,
        btn: $btn,
        csrfToken: $csrfToken,
        currentJson: $currentJson,
        keyboard: $keyboard,
        method: $method,
        payload: $payload,
        pdo: $pdo ?? null,
        primaryKeys: $primaryKeys,
        query: $query,
        routeData: $routeData,
        row: $row,
        settingRow: $settingRow,
        textbotMap: $textbotMap
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark" data-color="blue">
<head>
    <script>
    (function(){try{document.documentElement.setAttribute('data-theme','dark'); localStorage.setItem('faoxima_theme','dark');
    var c=localStorage.getItem('faoxima_color');
    if(c)document.documentElement.setAttribute('data-color',c);}catch(e){}})();
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>چیدمان کیبورد — پنل فاکسیما</title>
    <meta name="csrf-token" content="<?php echo htmlspecialchars((string) $csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="stylesheet" href="css/theme.css?v=toman75">
    <link rel="stylesheet" href="css/seasonal.css?v=xmas5">
    <script src="js/seasonal.js?v=xmas5" defer></script>
    <script src="js/theme.js?v=dark62" defer>

</script>
    <script src="js/keyboard_editor.js?v=custom-menu8" defer>

</script>
    <style>
        body { padding-top: 0 !important; }
        .kb-topbar {
            position: fixed;
            top: 0; left: 0; right: 0;
            z-index: 1000;
            display: flex; align-items: center; gap: 10px 16px; justify-content: space-between;
            padding: 11px 22px;
            background: var(--surface-1);
            border-bottom: 1px solid var(--border-soft);
            box-shadow: var(--shadow-1);
            flex-wrap: wrap;
        }
        .kb-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; justify-content: flex-end; }
        [data-theme="light"] .kb-topbar { background: var(--surface-1); border-bottom-color: var(--border-soft); box-shadow: var(--shadow-1); }
        .kb-topbar .btn { border-radius: 100px; gap: 7px; }
        .kb-topbar .btn:hover { border-color: color-mix(in srgb, var(--accent) 55%, transparent); transform: none; }
        .kb-topbar__brand {
            display: flex; align-items: center; gap: 10px;
            font-weight: 800; color: var(--accent); font-size: 16px; letter-spacing: -.2px;
        }
        .kb-topbar__brand .logo-mark {
            width: 30px; height: 30px;
            display: grid; place-items: center;
            background: #fff;
            border-radius: 50%;
            overflow: hidden;
            flex-shrink: 0;
            box-shadow: 0 1px 3px rgba(20, 20, 30, 0.18), 0 3px 8px rgba(20, 20, 30, 0.14);
        }
        [data-theme="dark"] .kb-topbar__brand .logo-mark,
        :root:not([data-theme="light"]) .kb-topbar__brand .logo-mark {
            box-shadow: none;
        }
        .kb-topbar__brand .logo-mark img {
            width: 100%; height: 100%;
            object-fit: contain; object-position: center;
            transform: scale(1.35);
            display: block;
        }
        .kb-topbar__grow { flex: 1 1 auto; }
        @media (max-width: 600px) {
            .kb-topbar { padding: 10px 13px; gap: 10px; flex-wrap: nowrap; }
            .kb-topbar__brand { min-width: 0; }
            .kb-topbar__brand span:not(.logo-mark) { font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .kb-actions { gap: 7px; flex-shrink: 0; }
            .kb-topbar .btn span { display: none; }
            .kb-topbar .btn { padding: 8px 10px; }
        }
        .kb-kind { display: flex; gap: 8px; margin-bottom: 18px; }
        .kb-kind label { flex: 1; cursor: pointer; position: relative; }
        .kb-kind input { position: absolute; opacity: 0; pointer-events: none; }
        .kb-kind span { display: block; text-align: center; padding: 10px 12px; border: 1px solid var(--border-soft); border-radius: var(--radius-sm); background: var(--surface-3); font-weight: 700; font-size: 13px; }
        .kb-kind input:checked + span { border-color: var(--accent); color: var(--accent); background: var(--accent-soft); }
        .kb-kind input:focus-visible + span { box-shadow: 0 0 0 3px var(--accent-glow); }
        .kb-ltr { direction: ltr; text-align: left; }
        .kb-link-error { color: #ef4444; font-size: 12px; min-height: 16px; margin-top: 6px; }
        .kb-btn[data-kind="link"] { gap: 6px; }
        .kb-save-bar { display: none; position: fixed; bottom: 16px; left: 50%; transform: translateX(-50%); z-index: 1100; max-width: min(720px, 94vw); align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 16px; border-radius: var(--radius-sm); border: 1px solid #ef4444; background: var(--surface-1); color: var(--text-main); box-shadow: var(--shadow-1); font-size: 13px; }
        .kb-save-bar.show { display: flex; }
        #kb-routes-modal .kb-routes-box {
            display: flex;
            flex-direction: column;
            max-width: 1080px;
            height: min(770px, calc(100vh - 40px));
            height: min(770px, calc(100dvh - 40px));
        }
        .kb-routes-header {
            display: flex;
            align-items: center;
            flex: 0 0 auto;
            gap: 12px;
            padding: 18px 22px;
            border-bottom: 1px solid var(--border-mid);
            background: radial-gradient(ellipse at 100% 0%, var(--accent-soft), transparent 65%), var(--surface-1);
        }
        .kb-routes-header__mark {
            display: grid;
            place-items: center;
            inline-size: 44px;
            block-size: 44px;
            flex: 0 0 44px;
            color: var(--accent-text);
            border: 1px solid var(--accent-mid);
            background: var(--accent-soft);
            border-radius: var(--radius-md);
        }
        .kb-routes-header__mark .svg-icon { width: 21px; height: 21px; }
        .kb-routes-header__title { min-width: 0; }
        .kb-routes-header h2 { margin: 0; color: var(--text-main); font-size: clamp(16px, 3vw, 20px); line-height: 1.4; }
        .kb-routes-header__bot { display: block; margin-top: 3px; font-size: 12px; color: var(--text-muted); overflow-wrap: anywhere; }
        .kb-routes-header__bot:empty { display: none; }
        .kb-routes-close {
            display: grid;
            place-items: center;
            width: 40px;
            height: 40px;
            margin-inline-start: auto;
            flex: 0 0 40px;
            color: var(--text-main);
            background: var(--surface-3);
            border: 1px solid var(--border-mid);
            border-radius: var(--control-radius);
            cursor: pointer;
        }
        .kb-routes-close:hover { border-color: var(--accent-mid); color: var(--accent-text); }
        .kb-routes-close .svg-icon { width: 17px; height: 17px; }
        .kb-routes-layout { display: grid; grid-template-columns: 194px minmax(0, 1fr); flex: 1; min-height: 0; }
        .kb-routes-nav {
            display: flex;
            flex-direction: column;
            gap: 5px;
            padding: 20px 13px;
            overflow: auto;
            border-inline-end: 1px solid var(--border-mid);
            background: var(--surface-1);
        }
        .kb-routes-nav__item {
            display: flex;
            align-items: center;
            text-align: start;
            gap: 10px;
            min-height: 41px;
            padding: 8px 10px;
            color: var(--text-muted);
            background: transparent;
            font: inherit;
            font-size: 13px;
            font-weight: 650;
            border: 1px solid transparent;
            border-radius: var(--control-radius);
            cursor: pointer;
        }
        .kb-routes-nav__item .svg-icon { flex: 0 0 17px; width: 17px; height: 17px; }
        .kb-routes-nav__item:hover { background: var(--surface-3); color: var(--text-main); }
        .kb-routes-nav__item[aria-pressed="true"] { color: var(--accent-text); background: var(--accent-soft); border-color: var(--accent-mid); }
        .kb-routes-main { display: flex; flex-direction: column; min-width: 0; min-height: 0; }
        .kb-routes-toolbar { padding: 17px 22px 11px; }
        .kb-routes-searchbox {
            display: flex;
            align-items: center;
            gap: 11px;
            min-height: 44px;
            padding-inline: 13px;
            border: 1px solid var(--border-strong);
            border-radius: var(--control-radius);
            background: var(--surface-3);
            color: var(--text-muted);
        }
        .kb-routes-searchbox .svg-icon { width: 18px; height: 18px; flex-shrink: 0; color: var(--accent-text); }
        .kb-routes-search {
            width: 100%;
            min-width: 0;
            min-height: 42px;
            padding: 0;
            border: 0;
            outline: 0;
            background: transparent;
            color: var(--text-main);
            font: inherit;
            font-size: 13px;
        }
        .kb-routes-search::placeholder, .kb-route__field::placeholder { color: var(--text-placeholder); }
        .kb-routes-searchbox:focus-within { border-color: var(--accent-ink); box-shadow: var(--shadow-focus); }
        .kb-routes-count { margin: 9px 2px 0; font-size: 12px; color: var(--text-muted); }
        .kb-routes-count:empty { display: none; }
        .kb-routes-body { flex: 1; min-height: 0; overflow: auto; overscroll-behavior: contain; scrollbar-color: var(--text-dim) var(--surface-2); padding: 1px 22px 22px; }
        .kb-routes-warn { display: none; margin-bottom: 12px; padding: 10px 12px; border: 1px solid var(--border-mid); border-radius: var(--radius-sm); background: var(--sem-warning-bg); color: var(--sem-warning-fg); font-size: 13px; }
        .kb-route-group + .kb-route-group { margin-top: 18px; }
        .kb-route-group__title {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 8px;
            color: var(--accent-text);
            font-size: 12px;
            font-weight: 750;
        }
        .kb-route-group__title::after { content: ""; flex: 1; height: 1px; background: var(--border-mid); }
        .kb-route {
            display: grid;
            gap: 9px;
            padding: 12px 14px;
            border: 1px solid var(--border-mid);
            border-radius: var(--radius-md);
            background: var(--surface-3);
        }
        .kb-route + .kb-route { margin-top: 8px; }
        .kb-route:hover, .kb-route:focus-within { border-color: var(--accent-mid); }
        .kb-route__head { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; min-width: 0; }
        .kb-route__name { flex: 1 1 150px; margin: 0; font-size: 14px; line-height: 1.5; font-weight: 750; }
        .kb-route__badge { font-size: 11px; color: var(--sem-warning-fg); background: var(--sem-warning-bg); border-radius: var(--radius-sm); padding: 3px 7px; }
        .kb-route__line, .kb-route__command {
            display: flex;
            align-items: center;
            min-width: 0;
            gap: 6px;
            border: 1px solid var(--border-mid);
            border-radius: var(--control-radius);
            background: var(--surface-2);
        }
        .kb-route__line { flex: 1 1 230px; padding-inline-start: 8px; }
        .kb-route__line > .svg-icon { width: 14px; height: 14px; flex-shrink: 0; color: var(--accent-text); }
        .kb-route__line code, .kb-route__command code {
            direction: ltr;
            unicode-bidi: isolate;
            min-width: 0;
            color: var(--text-main);
            font: 12px/1.45 ui-monospace, SFMono-Regular, Consolas, monospace;
            overflow-wrap: anywhere;
            user-select: all;
        }
        .kb-route__line code { flex: 1; text-align: left; padding: 6px 0; }
        .kb-route__command { padding-inline-start: 8px; }
        .kb-route__placeholder { flex: 1; font-size: 12px; color: var(--text-muted); }
        .kb-route__actions { display: flex; align-items: stretch; flex-wrap: wrap; gap: 8px; }
        .kb-route__copy, .kb-route__more {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            min-height: 34px;
            padding: 5px 9px;
            border: 1px solid transparent;
            border-radius: var(--control-radius);
            font: inherit;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
            cursor: pointer;
        }
        .kb-route__copy, .kb-route__more { color: var(--accent-text); background: transparent; }
        .kb-route__copy:hover:not(:disabled), .kb-route__more:hover { background: var(--accent-soft); }
        .kb-route__more { border-color: var(--border-strong); }
        .kb-route__add { white-space: nowrap; }
        .kb-route__copy:disabled, .kb-route__add:disabled { opacity: .42; cursor: not-allowed; }
        .kb-route__copy .svg-icon, .kb-route__add .svg-icon { width: 15px; height: 15px; }
        .kb-route__picker { display: flex; flex-wrap: wrap; gap: 7px; }
        .kb-route__field {
            flex: 1 1 168px;
            min-width: 0;
            max-width: 100%;
            min-height: 36px;
            padding: 5px 9px;
            border: 1px solid var(--border-strong);
            border-radius: var(--control-radius);
            color: var(--text-main);
            background: var(--surface-2);
            font: inherit;
            font-size: 12px;
        }
        .kb-routes-empty { display: grid; justify-items: center; gap: 9px; padding: 45px 12px; text-align: center; color: var(--text-muted); }
        .kb-routes-empty .svg-icon { width: 26px; height: 26px; color: var(--accent-text); }
        #kb-routes-modal :is(button, select, .kb-route__field):focus-visible { outline: 2px solid var(--accent-ink); outline-offset: 2px; }
        @media (max-width: 590px), (orientation: portrait) and (max-width: 820px) {
            #kb-routes-modal .kb-routes-box { height: min(770px, calc(100vh - 20px)); height: min(770px, calc(100dvh - 20px)); }
            .kb-routes-header { padding: 14px 15px; gap: 11px; }
            .kb-routes-header__mark { inline-size: 38px; block-size: 38px; flex-basis: 38px; }
            .kb-routes-layout { grid-template-columns: minmax(0, 1fr); grid-template-rows: auto minmax(0, 1fr); }
            .kb-routes-nav { flex-direction: row; padding: 8px 11px; border-inline-end: 0; border-bottom: 1px solid var(--border-mid); }
            .kb-routes-nav__item { flex: 0 0 auto; min-height: 40px; gap: 6px; white-space: nowrap; }
            .kb-routes-toolbar { padding: 10px 12px 7px; }
            .kb-routes-body { padding: 2px 12px 14px; }
            .kb-route { padding: 10px; }
        }
        @media (max-height: 560px) and (orientation: landscape) {
            #kb-routes-modal { padding: 8px; padding-inline: max(8px, env(safe-area-inset-left), env(safe-area-inset-right)); }
            #kb-routes-modal .kb-routes-box { height: calc(100vh - 16px); height: calc(100dvh - 16px); }
            .kb-routes-header { padding: 7px 14px; gap: 9px; }
            .kb-routes-header__mark { inline-size: 34px; block-size: 34px; flex-basis: 34px; }
            .kb-routes-header__bot { margin: 0; }
            .kb-routes-close { width: 36px; height: 36px; flex-basis: 36px; }
            .kb-routes-nav { padding: 9px; }
            .kb-routes-toolbar { padding: 7px 12px 5px; }
            .kb-routes-searchbox { min-height: 36px; }
            .kb-routes-search { min-height: 34px; }
            .kb-routes-count { margin-top: 3px; }
            .kb-routes-body { padding: 1px 12px 12px; }
        }
        @media (orientation: landscape) and (min-width: 591px) and (max-width: 920px) {
            .kb-routes-layout { grid-template-columns: 148px minmax(0, 1fr); }
            .kb-routes-nav__item { min-height: 36px; gap: 6px; }
        }
        @media (max-width: 480px) {
            .kb-route__line { flex-basis: 100%; }
            .kb-route__add { width: 100%; }
        }
        @media (prefers-reduced-motion: reduce) {
            #kb-routes-modal, #kb-routes-modal .kb-routes-box { transition: none; }
        }
        .fx-keyboard-editor .kb-page > .kb-hero,
        .fx-keyboard-editor .kb-page > .card {
            background: radial-gradient(ellipse at 0% 0%, var(--accent-soft), transparent 65%), var(--surface-1);
            border-color: var(--border-soft);
        }
        .fx-keyboard-editor .kb-page > .kb-preview-wrap {
            background: radial-gradient(ellipse at 100% 0%, var(--accent-soft), transparent 65%), var(--surface-1);
            border-color: var(--border-soft);
        }
    </style>
</head>
<body class="fx-keyboard-editor">


<script type="application/json" id="kb-initial"
    data-custom-menu-enabled="<?php echo !empty(\Faoxima\Telegram\Keyboard\CustomMenuSettings::loadFrom($pdo)['enabled']) ? '1' : '0'; ?>"
    data-custom-menu-error="<?php echo htmlspecialchars(\Faoxima\Telegram\Keyboard\CustomMenuSettings::PLACEMENT_ERROR, ENT_QUOTES, 'UTF-8'); ?>">
<?php echo $currentJson; ?>
</script>
<script type="application/json" id="kb-textbot">
<?php echo \Faoxima\Admin\Web\Pages\KeyboardRequest::safeJson($textbotMap); ?>
</script>
<script type="application/json" id="kb-routes">
<?php echo \Faoxima\Admin\Web\Pages\KeyboardRequest::safeJson($routeData); ?>
</script>
<script type="application/json" id="kb-primary-keys">
<?php echo json_encode($primaryKeys); ?>
</script>

<div class="kb-topbar">
    <div class="kb-topbar__brand">
        <span class="logo-mark"><img src="logo/faoxima.jpg" alt="faoxima" loading="lazy" width="30" height="30"></span>
        <span>چیدمان کیبورد</span>
    </div>
    <div class="kb-actions">
    <a class="btn btn-outline btn-sm" href="index.php">
        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('arrow-right', 'svg-icon svg-sm'); ?>
        <span>بازگشت</span>
    </a>
    <button type="button" class="btn btn-outline btn-sm" id="kb-routes-open">
        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('link', 'svg-icon svg-sm'); ?>
        <span>مسیرها و لینک‌ها</span>
    </button>
    <form method="post" action="keyboard.php" style="display:inline;margin:0;"
          onsubmit="return confirm('چیدمان فعلی به حالت پیش‌فرض بازمی‌گردد. ادامه می‌دهید؟');">
        <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars((string) $csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="action" value="reset">
        <button type="submit" class="btn btn-soft-warning btn-sm">
            <?php echo \Faoxima\Admin\Web\Support\Icons::icon('rotate-left', 'svg-icon svg-sm'); ?>
            <span>بازگرداندن پیش‌فرض</span>
        </button>
    </form>
    </div>
</div>

<div class="kb-page">

    <div class="kb-hero">
        <div class="kb-hero__text">
            <h1>
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('keyboard', 'svg-icon svg-lg'); ?>
                چیدمان کیبورد ربات
            </h1>
            <p>
                دکمه‌های کیبورد ربات تلگرام شما را اینجا بسازید، مرتب کنید و رنگ‌بندی کنید. تغییرات به‌طور خودکار ذخیره می‌شوند.
            </p>
        </div>
    </div>

    <div class="kb-preview-wrap">
        <div class="kb-preview-head">
            <span><span class="dot"></span> پیش‌نمایش زنده — همینطور که می‌سازید</span>
            <span>~/ربات/کیبورد</span>
        </div>

        <div id="kb-rows" class="kb-rows" aria-live="polite">
            
        </div>

        <button id="kb-add-row" class="kb-add-row" type="button">
            <?php echo \Faoxima\Admin\Web\Support\Icons::icon('plus', 'svg-icon'); ?>
            <span>افزودن ردیف جدید</span>
        </button>
    </div>

    <div class="card">
        <div class="card__head">
            <div class="card__title">
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-info', 'svg-icon svg-md'); ?>
                <span>راهنمای رنگ‌بندی دکمه‌ها</span>
            </div>
        </div>
        <div>
            <p>
                می‌توانید برای هر دکمه یکی از چهار حالت رنگی را انتخاب کنید. این رنگ‌ها برای دکمه‌های inline-keyboard ربات تلگرام اعمال می‌شوند:
            </p>
            <ul>
                <li><b>پیش‌فرض (Default)</b> — رنگ خودکار با توجه به تم کاربر در تلگرام</li>
                <li><b>اصلی (Primary)</b> — رنگ تم پنل</li>
                <li><b>موفقیت (Success)</b> — سبز برای خرید، فعال‌سازی</li>
                <li><b>خطر (Danger)</b> — قرمز برای لغو، حذف</li>
            </ul>
            <p>دکمه «<b>text_miniapp_button</b>» (مینی‌اپ) در هر دو حالت کیبورد شیشه‌ای و معمولی نمایش داده می‌شود.</p>
        </div>
    </div>
</div>


<div id="kb-toast" class="kb-toast" role="status" aria-live="polite"></div>

<div id="kb-save-bar" class="kb-save-bar" role="alert">
    <span id="kb-save-bar-text"></span>
    <button type="button" id="kb-save-retry" class="btn btn-primary btn-sm"><span>تلاش مجدد</span></button>
    <a class="btn btn-outline btn-sm" href="login.php" target="_blank" rel="noopener"><span>ورود مجدد</span></a>
</div>


<div id="kb-routes-modal" class="kb-modal" role="dialog" aria-modal="true" aria-labelledby="kb-routes-title">
    <div class="kb-modal__box kb-routes-box">
        <div class="kb-routes-header">
            <span class="kb-routes-header__mark"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('link'); ?></span>
            <div class="kb-routes-header__title">
                <h2 id="kb-routes-title">مسیرها و لینک‌ها</h2>
                <bdi id="kb-routes-bot" class="kb-routes-header__bot" dir="ltr"></bdi>
            </div>
            <button type="button" id="kb-routes-close" class="kb-routes-close" aria-label="بستن">
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('xmark', 'svg-icon svg-sm'); ?>
            </button>
        </div>
        <div class="kb-routes-layout">
            <nav id="kb-routes-nav" class="kb-routes-nav" aria-label="دسته‌بندی مسیرها"></nav>
            <div class="kb-routes-main">
                <div class="kb-routes-toolbar">
                    <label class="kb-routes-searchbox">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('search'); ?>
                        <input id="kb-routes-search" class="kb-routes-search" type="search" aria-label="جستجوی مسیرها" placeholder="جستجوی نام، دستور یا لینک…" autocomplete="off">
                    </label>
                    <div id="kb-routes-count" class="kb-routes-count" aria-live="polite"></div>
                </div>
                <div class="kb-routes-body">
                    <div id="kb-routes-warn" class="kb-routes-warn">نام کاربری ربات تنظیم نشده است؛ لینک‌ها تا تنظیم آن ساخته نمی‌شوند.</div>
                    <div id="kb-routes-list"></div>
                </div>
            </div>
        </div>
    </div>
</div>


<div id="kb-modal" class="kb-modal" role="dialog" aria-modal="true" aria-labelledby="kb-modal-title">
    <div class="kb-modal__box">
        <form id="kb-edit-form">
            <div class="kb-modal__head" id="kb-modal-title">
                <?php echo \Faoxima\Admin\Web\Support\Icons::icon('pen-to-square'); ?>
                <span id="kb-modal-title-text">ویرایش دکمه</span>
            </div>
            <div class="kb-modal__body">

                <div class="kb-kind" role="radiogroup" aria-label="نوع دکمه">
                    <label>
                        <input type="radio" name="kb-kind" value="builtin" checked>
                        <span>دکمه موجود ربات</span>
                    </label>
                    <label>
                        <input type="radio" name="kb-kind" value="link">
                        <span>دکمه لینک سفارشی</span>
                    </label>
                </div>

                <div class="kb-field" id="kb-row-wrap" style="display:none;">
                    <label>ردیف</label>
                    <select id="kb-row-select" class="kb-select"></select>
                </div>

                <div id="kb-builtin-wrap">
                    <div class="kb-field">
                        <label>دکمه</label>
                        <select id="kb-edit-select" class="kb-select">

                        </select>
                        <div id="kb-builtin-error" class="kb-link-error" role="alert"></div>
                    </div>
                </div>

                <div id="kb-link-wrap" style="display:none;">
                    <div class="kb-field">
                        <label for="kb-link-label">نام دکمه</label>
                        <input id="kb-link-label" type="text" maxlength="64" placeholder="مثلاً: کانال ما" autocomplete="off">
                    </div>
                    <div class="kb-field">
                        <label for="kb-link-url">آدرس مقصد</label>
                        <input id="kb-link-url" class="kb-ltr" type="text" maxlength="512" dir="ltr" placeholder="https://t.me/..." autocomplete="off" spellcheck="false">
                        <div id="kb-link-error" class="kb-link-error" role="alert"></div>
                    </div>
                </div>

                <div class="kb-field" id="kb-custom-wrap" style="display:none;">
                    <label>متن دستی</label>
                    <input id="kb-edit-text" type="text" maxlength="80" placeholder="متن دلخواه..." autocomplete="off">
                </div>

                <div class="kb-field">
                    <label>رنگ دکمه</label>
                    <div class="kb-color-picker">
                        <label class="kb-color-opt" data-color="none">
                            <input type="radio" name="kb-color" value="none" checked>
                            <div class="kb-color-opt__card">
                                <div class="kb-color-opt__swatch"></div>
                                <div class="kb-color-opt__name">بدون رنگ</div>
                                <div class="kb-color-opt__hint">بدون رنگ خودکار</div>
                            </div>
                        </label>
                        <label class="kb-color-opt" data-color="primary">
                            <input type="radio" name="kb-color" value="primary">
                            <div class="kb-color-opt__card">
                                <div class="kb-color-opt__swatch"></div>
                                <div class="kb-color-opt__name">اصلی</div>
                                <div class="kb-color-opt__hint">primary</div>
                            </div>
                        </label>
                        <label class="kb-color-opt" data-color="success">
                            <input type="radio" name="kb-color" value="success">
                            <div class="kb-color-opt__card">
                                <div class="kb-color-opt__swatch"></div>
                                <div class="kb-color-opt__name">موفقیت</div>
                                <div class="kb-color-opt__hint">success — سبز</div>
                            </div>
                        </label>
                        <label class="kb-color-opt" data-color="danger">
                            <input type="radio" name="kb-color" value="danger">
                            <div class="kb-color-opt__card">
                                <div class="kb-color-opt__swatch"></div>
                                <div class="kb-color-opt__name">خطر</div>
                                <div class="kb-color-opt__hint">danger — قرمز</div>
                            </div>
                        </label>
                    </div>
                </div>
            </div>
            <div class="kb-modal__foot">
                <button type="button" id="kb-cancel" class="btn btn-outline btn-sm">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('xmark', 'svg-icon svg-sm'); ?>
                    <span>انصراف</span>
                </button>
                <button type="submit" id="kb-save" class="btn btn-primary btn-sm">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('check', 'svg-icon svg-sm'); ?>
                    <span>ذخیره دکمه</span>
                </button>
            </div>
        </form>
    </div>
</div>

</body>
</html>


