<?php

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'trust_channel.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.cookie_httponly', '1');
    session_start();
}

require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }

if (\Faoxima\Admin\Web\Pages\TrustChannelRequest::handle(
        FIELDS: $FIELDS,
        _csrf: $_csrf,
        cur: $cur,
        fieldErrors: $fieldErrors,
        footerError: $footerError,
        f: $f,
        new: $new ?? null,
        pdo: $pdo ?? null,
        row: $row,
        savedNum: $savedNum,
        settingRow: $settingRow,
        showSaved: $showSaved,
        stmt: $stmt
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>تنظیم کانال اعتماد | پنل فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=toman75">
    <link rel="stylesheet" href="css/admin-extra.css?v=flat39">
    <script src="js/theme.js?v=dark62" defer></script>
    <style>
        .tc-card { max-width: 720px; margin: 0 auto; }
        .tc-savebar { max-width: 720px; margin: 0 auto; justify-content: flex-end; }
        #main-content .tc-card { padding: 24px; border: 1px solid var(--border-soft); border-radius: 22px; background: radial-gradient(ellipse at 100% 0%, var(--accent-soft), transparent 65%), var(--surface-1); }
        .tc-heading { display: flex; align-items: center; gap: 12px; padding-bottom: 20px; margin-bottom: 6px; border-bottom: 1px solid var(--border-soft); }
        .tc-heading__icon { display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; flex-shrink: 0; border-radius: 13px; color: var(--accent-ink); background: var(--accent-soft); }
        .tc-heading__icon .svg-icon { width: 24px; height: 24px; }
        .tc-heading strong { display: block; font-size: 15px; }
        .tc-heading p { margin: 5px 0 0; color: var(--text-muted); font-size: 11px; line-height: 1.8; }
        #main-content .tc-card .setting-row { display: flex; align-items: center; justify-content: space-between; gap: 18px; padding: 17px 0; margin: 0; border-bottom: 1px solid var(--border-soft); }
        #main-content .tc-card .setting-row:last-child { border-bottom: 0; padding-bottom: 0; }
        #main-content .tc-card .setting-row__label { font-size: 13px; line-height: 1.8; cursor: pointer; }
        #main-content .tc-card .setting-row__control { flex: 0 0 auto; }
        #main-content .wrapper.fx-page-settings .tc-card .tc-row--channel { box-sizing: border-box; flex-direction: column; align-items: stretch; gap: 10px; padding: 16px; margin: 8px 0; border: 1px solid var(--border-soft); border-radius: 14px; background: var(--surface-2); }
        #main-content .wrapper.fx-page-settings .tc-card .tc-row--channel .setting-row__label { flex: 0 0 auto; margin: 0; font-size: 12px; line-height: 1.8; text-align: center; }
        #main-content .wrapper.fx-page-settings .tc-card .setting-row.tc-row--channel .setting-row__control { display: flex; flex-direction: column; align-items: stretch; gap: 10px; width: calc(100% - 32px); max-width: 560px; min-width: 0; margin: 0 auto; flex: 0 0 auto; }
        #main-content .wrapper.fx-page-settings .tc-card .tc-row--channel input[type="text"] { flex: 0 0 auto; width: 100%; height: 42px; min-height: 42px; margin: 0; padding: 10px 12px; font-size: 13px; }
        #main-content .tc-card input[type="text"] { box-sizing: border-box; width: 100%; min-height: 44px; padding: 11px 13px; color: var(--text-main); background: var(--surface-1); border: 1px solid var(--border-soft); border-radius: 10px; font-size: 13px; }
        #main-content .tc-card input[type="text"]:focus { border-color: var(--accent); outline: 2px solid var(--accent-soft); outline-offset: 2px; }
        #main-content .tc-card .tc-channel-hint { display: block; width: 100%; margin: 0; color: var(--text-muted); font-size: 10px; line-height: 1.8; text-align: center; overflow-wrap: anywhere; }
        #main-content .tc-card input[type="text"][aria-invalid="true"] { border-color: #e5484d; }
        .tc-field-error { display: block; width: 100%; margin: 0; color: #e5484d; font-size: 11px; line-height: 1.8; text-align: center; overflow-wrap: anywhere; }
        .tc-dest-formats { display: flex; flex-direction: column; gap: 6px; width: 100%; margin: 0; padding: 0; list-style: none; }
        .tc-dest-formats li { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 4px 10px; padding: 6px 10px; border: 1px solid var(--border-soft); border-radius: 8px; background: var(--surface-1); color: var(--text-muted); font-size: 10px; line-height: 1.8; }
        .tc-dest-formats code { max-width: 100%; color: var(--text-main); font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 11px; overflow-wrap: anywhere; }
        #main-content .tc-card .switch:focus-within { outline: 2px solid var(--accent); outline-offset: 4px; border-radius: 30px; }
        #main-content .tc-savebar { padding: 18px 0; gap: 8px; }
        #main-content .tc-savebar .btn { min-height: 38px; border-radius: 10px; font-size: 12px; }
        #main-content .tc-card .tc-footer { box-sizing: border-box; padding: 16px; margin: 8px 0 0; border: 1px solid var(--border-soft); border-radius: 14px; background: var(--surface-2); min-width: 0; }
        .tc-footer__head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; }
        .tc-footer__titles { flex: 1 1 220px; min-width: 0; }
        .tc-footer__titles strong { display: block; font-size: 13px; line-height: 1.8; }
        .tc-footer__titles p { margin: 2px 0 0; color: var(--text-muted); font-size: 11px; line-height: 1.8; }
        .tc-footer__body { margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--border-soft); }
        .tc-fmt-bar { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; }
        .tc-fmt { display: inline-flex; align-items: center; justify-content: center; min-width: 44px; min-height: 40px; padding: 8px 14px; color: var(--text-main); background: var(--surface-1); border: 1px solid var(--border-soft); border-radius: 10px; font: inherit; font-size: 12px; line-height: 1.4; cursor: pointer; }
        .tc-fmt:hover { border-color: var(--accent); }
        .tc-fmt:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .tc-fmt--bold { font-weight: 800; }
        .tc-fmt--code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
        .tc-linkbar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 10px; padding: 10px; border: 1px dashed var(--border-soft); border-radius: 10px; background: var(--surface-1); }
        .tc-linkbar[hidden] { display: none; }
        #main-content .tc-card .tc-linkbar input[type="text"] { flex: 1 1 220px; width: auto; min-width: 0; direction: ltr; text-align: left; }
        #main-content .tc-card .tc-footer textarea { box-sizing: border-box; display: block; width: 100%; min-height: 130px; padding: 11px 13px; color: var(--text-main); background: var(--surface-1); border: 1px solid var(--border-soft); border-radius: 10px; font: inherit; font-size: 13px; line-height: 1.9; resize: vertical; }
        #main-content .tc-card .tc-footer textarea:focus { border-color: var(--accent); outline: 2px solid var(--accent-soft); outline-offset: 2px; }
        .tc-footer__meta { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px 12px; margin-top: 6px; color: var(--text-muted); font-size: 10px; line-height: 1.8; }
        .tc-footer__count.is-over { color: #e5484d; font-weight: 700; }
        .tc-footer__msg { margin-top: 8px; font-size: 11px; line-height: 1.8; color: #e5484d; overflow-wrap: anywhere; }
        .tc-footer__msg:empty { display: none; }
        .tc-footer__msg.is-hint { color: var(--text-muted); }
        .tc-pv { margin-top: 16px; }
        .tc-pv__label { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 4px 12px; color: var(--text-muted); font-size: 11px; line-height: 1.8; }
        .tc-pv__bubble { margin-top: 8px; padding: 12px 14px; border: 1px solid var(--border-soft); border-radius: 14px; background: var(--surface-1); font-size: 13px; line-height: 1.9; overflow-wrap: anywhere; word-break: break-word; }
        .tc-pv__quote { margin: 4px 0; padding: 2px 10px; border-inline-start: 3px solid var(--accent); border-radius: 6px; background: var(--accent-soft); }
        .tc-pv__gap { height: 1em; }
        .tc-pv__footer { white-space: pre-wrap; transition: opacity .15s; }
        .tc-pv__footer.is-empty { color: var(--text-muted); font-style: italic; }
        .tc-footer.is-off .tc-pv__footer { opacity: .4; }
        .tc-pv__footer code { padding: 1px 5px; border-radius: 5px; background: var(--surface-2); font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
        .tc-pv__spoiler { border-radius: 4px; background: var(--text-muted); color: transparent; cursor: pointer; user-select: none; }
        .tc-pv__spoiler.is-open { background: transparent; color: inherit; user-select: auto; }
        .tc-pv__link { color: var(--accent-ink); text-decoration: underline; }
        @media (max-width: 600px) {
            #main-content .tc-card { padding: 18px; border-radius: 18px; }
            #main-content .tc-card .setting-row__label { font-size: 12px; }
            #main-content .wrapper.fx-page-settings .tc-card .tc-row--channel { padding: 12px; }
            #main-content .tc-card .tc-footer { padding: 12px; }
            .tc-fmt { flex: 1 1 calc(50% - 6px); }
            .tc-heading strong { font-size: 14px; }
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
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('shield', 'svg-icon svg-lg'); ?>
                        تنظیم کانال اعتماد
                    </div>
                    <div class="page-head__sub">گزارش عمومی خریدهای موفق را به یک کانال، گروه یا سوپرگروه تلگرامی ارسال کنید</div>
                </div>
            </div>

            <?php if ($showSaved): ?>
                <div class="alert alert-success">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-check', 'svg-icon'); ?>
                    <span>
                        <?php if ($savedNum > 0): ?>
                            تغییرات ذخیره شد. (<?php echo $savedNum; ?> فیلد به‌روزرسانی شد)
                        <?php else: ?>
                            هیچ تغییری انجام نشد.
                        <?php endif; ?>
                    </span>
                </div>
            <?php endif; ?>

            <?php if (!empty($footerError) || !empty($fieldErrors)): ?>
                <div class="alert alert-danger" role="alert">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-exclamation', 'svg-icon'); ?>
                    <span>تغییرات ذخیره نشد: <?php echo !empty($footerError) ? htmlspecialchars((string)$footerError, ENT_QUOTES, 'UTF-8') : 'خطاهای مشخص‌شده را اصلاح کنید.'; ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="trust_channel.php" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="_save" value="1">

                <div class="card tc-card">
                    <div class="tc-heading">
                        <span class="tc-heading__icon" aria-hidden="true"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('shield', 'svg-icon'); ?></span>
                        <div><strong>گزارش خرید در کانال اعتماد</strong><p>مقصد گزارش و رویدادهایی را که می‌خواهید منتشر شوند انتخاب کنید.</p></div>
                    </div>
                    <?php foreach ($FIELDS as $f):
                        $col = $f['col'];
                        $val = $settingRow[$col] ?? null;
                        $idAttr = 'f_' . htmlspecialchars($col, ENT_QUOTES);
                    ?>
                        <div class="setting-row<?php echo $f['type'] === 'text' ? ' tc-row--channel' : ''; ?>">
                            <label for="<?php echo $idAttr; ?>" class="setting-row__label">
                                <?php echo htmlspecialchars($f['label'], ENT_QUOTES, 'UTF-8'); ?>
                            </label>
                            <div class="setting-row__control">
                                <?php if ($f['type'] === 'toggle'): ?>
                                    <label class="switch" title="<?php echo htmlspecialchars($col); ?>">
                                        <input type="checkbox" id="<?php echo $idAttr; ?>" name="<?php echo $idAttr; ?>"
                                            <?php echo \Faoxima\Admin\Web\Pages\TrustChannelRequestHelpers::faoxima_trust_toggle_on($val, $f['on'], $f['off']) ? 'checked' : ''; ?>>
                                        <span class="switch__slot"></span>
                                    </label>
                                <?php else: ?>
                                    <?php $fieldError = (string)($fieldErrors[$col] ?? ''); ?>
                                    <input type="text" id="<?php echo $idAttr; ?>" name="<?php echo $idAttr; ?>"
                                        value="<?php echo htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8'); ?>"
                                        placeholder="<?php echo htmlspecialchars($f['placeholder'] ?? '', ENT_QUOTES); ?>"
                                        autocapitalize="off" spellcheck="false"
                                        <?php echo $fieldError !== '' ? 'aria-invalid="true" aria-describedby="' . $idAttr . '_error"' : ''; ?>
                                        style="direction:ltr; text-align:left;">
                                    <?php if ($fieldError !== ''): ?>
                                        <small class="tc-field-error" id="<?php echo $idAttr; ?>_error" role="alert"><?php echo htmlspecialchars($fieldError, ENT_QUOTES, 'UTF-8'); ?></small>
                                    <?php endif; ?>
                                    <small class="tc-channel-hint">نام کاربری عمومی گروه یا کانال را با @، یا شناسهٔ عددی کامل آن را وارد کنید. برای گروه خصوصی از شناسهٔ عددی استفاده کنید. ربات باید در مقصد اجازهٔ ارسال پیام داشته باشد.</small>
                                    <ul class="tc-dest-formats">
                                        <li><span>کانال یا سوپرگروه عمومی</span><code dir="ltr">@my_reports</code></li>
                                        <li><span>گروه معمولی</span><code dir="ltr">-123456789</code></li>
                                        <li><span>سوپرگروه یا کانال (شناسهٔ کامل)</span><code dir="ltr">-1001234567890</code></li>
                                    </ul>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <?php
                        $footerOn = \Faoxima\Admin\Web\Pages\TrustChannelRequestHelpers::faoxima_trust_toggle_on($settingRow['PublicLog_Footer_Status'] ?? null, '1', '0');
                        $footerText = (string)($settingRow['PublicLog_Footer_Text'] ?? '');
                    ?>
                    <section class="tc-footer<?php echo $footerOn ? '' : ' is-off'; ?>" id="tcFooter" aria-labelledby="tcFooterTitle" data-max="<?php echo (int)\Faoxima\Telegram\Support\PublicLogFooter::MAX_FOOTER_LENGTH; ?>">
                        <div class="tc-footer__head">
                            <div class="tc-footer__titles">
                                <strong id="tcFooterTitle">پیام پایانی گزارش</strong>
                                <p>متن اختیاری که زیر گزارش همهٔ رویدادهای فعال، در همان پیام اضافه می‌شود.</p>
                            </div>
                            <label class="switch" title="فعال‌سازی پیام پایانی">
                                <input type="checkbox" id="f_PublicLog_Footer_Status" name="f_PublicLog_Footer_Status" aria-labelledby="tcFooterTitle"<?php echo $footerOn ? ' checked' : ''; ?>>
                                <span class="switch__slot"></span>
                            </label>
                        </div>

                        <div class="tc-footer__body">
                            <div class="tc-fmt-bar" role="toolbar" aria-label="قالب‌بندی پیام پایانی">
                                <button type="button" class="tc-fmt tc-fmt--bold" data-fmt="b" title="ضخیم کردن متن انتخاب‌شده">ضخیم</button>
                                <button type="button" class="tc-fmt tc-fmt--code" data-fmt="code" title="نمایش متن انتخاب‌شده با فونت تک‌فاصله">کد</button>
                                <button type="button" class="tc-fmt" data-fmt="tg-spoiler" title="مخفی کردن متن انتخاب‌شده با اسپویلر">اسپویلر</button>
                                <button type="button" class="tc-fmt" data-fmt="link" title="افزودن پیوند به متن انتخاب‌شده">پیوند</button>
                            </div>
                            <div class="tc-linkbar" id="tcLinkBar" hidden>
                                <input type="text" id="tcLinkUrl" inputmode="url" autocomplete="off" placeholder="https://example.com" aria-label="نشانی پیوند">
                                <button type="button" class="btn btn-primary btn-sm" id="tcLinkApply">اعمال</button>
                                <button type="button" class="btn btn-outline btn-sm" id="tcLinkCancel">لغو</button>
                            </div>
                            <textarea id="f_PublicLog_Footer_Text" name="f_PublicLog_Footer_Text" rows="5" dir="auto" aria-label="متن پیام پایانی" placeholder="مثلاً: برای جزئیات بیشتر راهنمای خرید را بخوانید."><?php echo htmlspecialchars($footerText, ENT_QUOTES, 'UTF-8'); ?></textarea>
                            <div class="tc-footer__meta">
                                <span>برای افزودن پیوند، بخشی از متن را انتخاب و روی «پیوند» بزنید.</span>
                                <span class="tc-footer__count" id="tcFooterCount" dir="ltr"></span>
                            </div>
                            <div class="tc-footer__msg" id="tcFooterMsg" role="alert"></div>

                            <div class="tc-pv">
                                <div class="tc-pv__label"><strong>پیش‌نمایش</strong><span id="tcPvState"></span></div>
                                <div class="tc-pv__bubble" dir="rtl">
                                    <div>✅ گزارش خرید #سفارش_جدید</div>
                                    <div class="tc-pv__gap"></div>
                                    <div class="tc-pv__quote">👤 آیدی کاربر : ‎12345****</div>
                                    <div class="tc-pv__quote">🖥️ پنل : نمونه</div>
                                    <div class="tc-pv__quote">📦 سرویس : ۳۰ گیگ</div>
                                    <div class="tc-pv__quote">💰 مبلغ پرداختی : ۱۵۰٬۰۰۰ تومان</div>
                                    <div class="tc-pv__gap"></div>
                                    <div>📅 : ۱۴۰۵/۰۹/۱۰ - ⏰ : ۱۲:۳۰:۰۰</div>
                                    <div class="tc-pv__gap"></div>
                                    <div class="tc-pv__footer" id="tcPvFooter" dir="auto"></div>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>

                <div class="save-bar tc-savebar">
                    <button type="reset" class="btn btn-outline">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('rotate-left', 'svg-icon svg-sm'); ?>
                        <span>بازنشانی</span>
                    </button>
                    <button type="submit" class="btn btn-primary">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('check', 'svg-icon svg-sm'); ?>
                        <span>ذخیره تغییرات</span>
                    </button>
                </div>
            </form>

        </div>
    </section>
</section>

<script>
(function () {
    var box = document.getElementById('tcFooter');
    var ta = document.getElementById('f_PublicLog_Footer_Text');
    var sw = document.getElementById('f_PublicLog_Footer_Status');
    if (!box || !ta || !sw) return;

    var MAX = parseInt(box.getAttribute('data-max'), 10) || 1000;
    var ALLOWED = ['b', 'code', 'tg-spoiler', 'a', 'tg-emoji'];
    var linkBar = document.getElementById('tcLinkBar');
    var linkUrl = document.getElementById('tcLinkUrl');
    var countEl = document.getElementById('tcFooterCount');
    var msgEl = document.getElementById('tcFooterMsg');
    var pvFooter = document.getElementById('tcPvFooter');
    var pvState = document.getElementById('tcPvState');
    var linkRange = null;

    function setMsg(text, hint) {
        msgEl.textContent = text || '';
        msgEl.className = 'tc-footer__msg' + (hint ? ' is-hint' : '');
    }

    function decode(s) {
        return s
            .replace(/&#(\d{1,7});/g, function (m, n) { try { return String.fromCodePoint(parseInt(n, 10)); } catch (e) { return m; } })
            .replace(/&(lt|gt|amp|quot|nbsp);/g, function (m, n) { return { lt: '<', gt: '>', amp: '&', quot: '"', nbsp: ' ' }[n]; });
    }

    function validUrl(u) {
        if (!u || u.length > 2000 || /[\s"<>\\]/.test(u)) return false;
        return /^https?:\/\/(?:(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z][A-Za-z0-9-]{1,62}|\d{1,3}(?:\.\d{1,3}){3})(?::\d+)?(?:[\/?#]\S*)?$/.test(u);
    }

    function parseFooter(src) {
        var root = document.createElement('div');
        var stack = [root];
        var names = [];
        var text = '';
        var error = '';
        var emojiMark = 0;
        src.replace(/\r\n?/g, '\n').split(/(<[^<>]*>)/).forEach(function (part, i) {
            if (error || part === '') return;
            var m = i % 2 === 1 ? part.match(/^<(\/)?\s*([A-Za-z][A-Za-z0-9-]*)(\s[^<>]*)?>$/) : null;
            if (!m) {
                var t = decode(part);
                text += t;
                stack[stack.length - 1].appendChild(document.createTextNode(t));
                return;
            }
            var closing = m[1] === '/';
            var name = m[2].toLowerCase();
            var attrs = m[3] || '';
            if (ALLOWED.indexOf(name) < 0) { error = 'تگ «' + name + '» پشتیبانی نمی‌شود؛ فقط ضخیم، کد، اسپویلر، پیوند و ایموجی اختصاصی مجاز است.'; return; }
            if (closing) {
                if (attrs.trim() !== '' || !names.length || names[names.length - 1] !== name) { error = 'تگ‌های قالب‌بندی درست بسته نشده‌اند.'; return; }
                names.pop();
                stack.pop();
                if (name === 'tg-emoji' && text.length === emojiMark) { error = 'داخل تگ ایموجی اختصاصی باید یک ایموجی قرار بگیرد.'; }
                return;
            }
            if (names.indexOf('code') >= 0) { error = 'داخل بخش کد نمی‌توان قالب‌بندی دیگری استفاده کرد.'; return; }
            if (names.indexOf('tg-emoji') >= 0) { error = 'داخل ایموجی اختصاصی نمی‌توان تگ دیگری قرار داد.'; return; }
            var el;
            if (name === 'a') {
                if (names.indexOf('a') >= 0) { error = 'پیوند نمی‌تواند داخل پیوند دیگر قرار بگیرد.'; return; }
                var am = attrs.match(/^\s+href\s*=\s*(?:"([^"]*)"|'([^']*)')\s*$/);
                var url = am ? decode(am[1] !== undefined && am[1] !== '' ? am[1] : (am[2] || '')).trim() : '';
                if (!am || !validUrl(url)) { error = 'نشانی پیوند معتبر نیست؛ باید با http:// یا https:// شروع شود و دامنهٔ معتبر داشته باشد.'; return; }
                el = document.createElement('span');
                el.className = 'tc-pv__link';
                el.title = url;
            } else if (name === 'tg-emoji') {
                if (!/^\s+emoji-id\s*=\s*(?:"[0-9]{1,19}"|'[0-9]{1,19}')\s*$/.test(attrs)) { error = 'تگ ایموجی اختصاصی باید فقط شامل emoji-id عددی باشد.'; return; }
                el = document.createElement('span');
                emojiMark = text.length;
            } else if (name === 'tg-spoiler') {
                if (attrs.trim() !== '') { error = 'تگ «' + name + '» نباید ویژگی داشته باشد.'; return; }
                el = document.createElement('span');
                el.className = 'tc-pv__spoiler';
                el.addEventListener('click', function () { el.classList.toggle('is-open'); });
            } else {
                if (attrs.trim() !== '') { error = 'تگ «' + name + '» نباید ویژگی داشته باشد.'; return; }
                el = document.createElement(name === 'b' ? 'strong' : 'code');
            }
            stack[stack.length - 1].appendChild(el);
            stack.push(el);
            names.push(name);
        });
        if (!error && names.length) error = 'تگ‌های قالب‌بندی درست بسته نشده‌اند.';
        return { node: root, text: text, error: error };
    }

    function refresh() {
        var on = sw.checked;
        var result = parseFooter(ta.value);
        var length = result.text.length;
        var empty = result.text.trim() === '';
        box.classList.toggle('is-off', !on);
        countEl.textContent = length + ' / ' + MAX;
        countEl.classList.toggle('is-over', length > MAX);

        if (result.error) setMsg(result.error);
        else if (length > MAX) setMsg('متن پیام پایانی حداکثر ' + MAX + ' نویسه می‌تواند باشد.');
        else if (on && empty) setMsg('وقتی پیام پایانی فعال است، متن آن نمی‌تواند خالی باشد.');
        else setMsg('');

        pvFooter.textContent = '';
        pvFooter.classList.remove('is-empty');
        if (empty) {
            pvFooter.classList.add('is-empty');
            pvFooter.textContent = 'متن پیام پایانی اینجا نمایش داده می‌شود.';
        } else if (result.error) {
            pvFooter.textContent = ta.value;
        } else {
            while (result.node.firstChild) pvFooter.appendChild(result.node.firstChild);
        }
        pvState.textContent = on ? 'فعال — به گزارش‌ها اضافه می‌شود' : 'خاموش — به گزارش‌ها اضافه نمی‌شود';
    }

    function hideLinkBar() {
        linkBar.hidden = true;
        linkRange = null;
        linkUrl.value = '';
    }

    function wrapRange(start, end, openTag, closeTag, placeholder) {
        var value = ta.value;
        var inner = end > start ? value.slice(start, end) : placeholder;
        ta.value = value.slice(0, start) + openTag + inner + closeTag + value.slice(end);
        var caretStart = start + openTag.length;
        ta.focus();
        ta.setSelectionRange(caretStart, caretStart + inner.length);
        refresh();
    }

    var PLACEHOLDERS = { 'b': 'متن ضخیم', 'code': 'متن کد', 'tg-spoiler': 'متن مخفی' };

    Array.prototype.forEach.call(box.querySelectorAll('.tc-fmt[data-fmt]'), function (btn) {
        btn.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
        btn.addEventListener('click', function () {
            var fmt = btn.getAttribute('data-fmt');
            if (fmt === 'link') {
                var s = ta.selectionStart;
                var e = ta.selectionEnd;
                if (e <= s) {
                    setMsg('برای ساخت پیوند، ابتدا بخشی از متن را انتخاب کنید.', true);
                    return;
                }
                linkRange = { start: s, end: e };
                linkBar.hidden = false;
                linkUrl.value = '';
                setMsg('', false);
                linkUrl.focus();
                return;
            }
            hideLinkBar();
            wrapRange(ta.selectionStart, ta.selectionEnd, '<' + fmt + '>', '</' + fmt + '>', PLACEHOLDERS[fmt] || '');
        });
    });

    function applyLink() {
        if (!linkRange) return;
        var url = linkUrl.value.trim();
        if (!validUrl(url)) {
            setMsg('نشانی پیوند معتبر نیست؛ باید با http:// یا https:// شروع شود و دامنهٔ معتبر داشته باشد.');
            linkUrl.focus();
            return;
        }
        var range = linkRange;
        var safe = url.replace(/&/g, '&amp;');
        hideLinkBar();
        wrapRange(range.start, range.end, '<a href="' + safe + '">', '</a>', '');
    }

    document.getElementById('tcLinkApply').addEventListener('click', applyLink);
    document.getElementById('tcLinkCancel').addEventListener('click', function () { hideLinkBar(); refresh(); ta.focus(); });
    linkUrl.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); applyLink(); }
        else if (ev.key === 'Escape') { ev.preventDefault(); hideLinkBar(); refresh(); ta.focus(); }
    });

    ta.addEventListener('input', function () {
        if (!linkBar.hidden) hideLinkBar();
        refresh();
    });
    sw.addEventListener('change', refresh);
    if (ta.form) {
        ta.form.addEventListener('reset', function () {
            hideLinkBar();
            window.setTimeout(refresh, 0);
        });
    }
    refresh();
})();
</script>

</body>
</html>
