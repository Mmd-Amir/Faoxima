<?php

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'banner.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.cookie_httponly', '1');
    session_start();
}

require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/../botapi.php';

if (\Faoxima\Admin\Web\Pages\BannerRequest::handle(
        SECTIONS: $SECTIONS,
        _csrf: $_csrf,
        formErrors: $formErrors,
        key: $key,
        meta: $meta,
        name: $name,
        page: $bannerPage,
        pageCount: $bannerPageCount,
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
    <title>تنظیم بنر | پنل فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=toman75">
    <link rel="stylesheet" href="css/admin-extra.css?v=flat39">
    <script src="js/theme.js?v=dark62" defer></script>
    <style>
        .bn-card { max-width: 720px; margin: 0 auto; }
        .bn-savebar { max-width: 720px; margin: 0 auto; justify-content: flex-end; flex-wrap: wrap; }
        .bn-card { min-width: 0; box-sizing: border-box; }
        .bn-pager { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--border-soft); }
        .bn-pager__side { display: flex; flex: 1 1 120px; min-width: 0; }
        .bn-pager__side--end { justify-content: flex-end; }
        .bn-pager__info { flex: 0 1 auto; order: 0; font-size: 12px; font-weight: 600; color: var(--text-muted); text-align: center; }
        .bn-pager__btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 42px; padding: 9px 16px; border-radius: 10px; font-size: 12px; text-decoration: none; white-space: normal; text-align: center; }
        .bn-pager__btn:focus-visible,
        .bn-savebar .btn:focus-visible,
        .bn-upload__clear:focus-visible { outline: 2px solid var(--accent); outline-offset: 3px; }
        .bn-section-title { font-weight: 600; margin: 0 0 4px; }

        .bn-upload { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .bn-upload input[type="file"] {
            position: absolute;
            width: 1px; height: 1px;
            padding: 0; margin: -1px;
            overflow: hidden;
            clip: rect(0,0,0,0);
            white-space: nowrap;
            border: 0;
        }
        .bn-upload__btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 16px;
            border-radius: var(--radius-md);
            border: 1px solid var(--border-mid);
            background: var(--surface-1);
            color: var(--text-main);
            font-family: inherit;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: background-color .15s ease, border-color .15s ease, color .15s ease;
            white-space: nowrap;
        }
        .bn-upload__btn:hover {
            border-color: var(--accent);
            color: var(--accent);
            background: var(--accent-soft);
            transform: none;
        }
        .bn-upload__btn svg { width: 16px; height: 16px; }
        .bn-upload__name {
            font-size: 12px;
            color: var(--text-dim);
            min-width: 0;
            max-width: 100%;
            overflow-wrap: anywhere;
            word-break: break-word;
            direction: ltr;
            unicode-bidi: plaintext;
            text-align: center;
        }
        .bn-upload__name.has-file { color: var(--accent); font-weight: 600; }
        .bn-upload__clear {
            display: none;
            align-items: center;
            justify-content: center;
            width: 26px; height: 26px;
            border-radius: var(--radius-sm);
            border: 1px solid var(--border-mid);
            background: var(--surface-1);
            color: var(--color-danger);
            cursor: pointer;
            transition: background-color .15s ease, border-color .15s ease, color .15s ease;
        }
        .bn-upload__clear:hover { background: var(--color-danger-soft); border-color: var(--color-danger); }
        .bn-upload__clear.show { display: inline-flex; }
        .bn-upload__clear svg { width: 14px; height: 14px; }
        #main-content .wrapper.fx-page-settings .bn-card { padding: 24px; border: 1px solid var(--border-soft); border-radius: 22px; background: radial-gradient(ellipse at 100% 0%, var(--accent-soft), transparent 65%), var(--surface-1); }
        .bn-heading { display: flex; align-items: center; gap: 12px; padding-bottom: 20px; margin-bottom: 6px; border-bottom: 1px solid var(--border-soft); }
        .bn-heading__icon { display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; flex-shrink: 0; border-radius: 13px; background: var(--accent-soft); color: var(--accent-ink); }
        .bn-heading__icon .svg-icon { width: 24px; height: 24px; }
        .bn-heading strong { display: block; font-size: 15px; }
        .bn-heading p { margin: 5px 0 0; font-size: 11px; line-height: 1.8; color: var(--text-muted); }
        .bn-section + .bn-section { padding-top: 8px; margin-top: 18px; border-top: 1px solid var(--border-soft); }
        #main-content .wrapper.fx-page-settings .bn-card .setting-row { margin: 0; padding: 17px 0; gap: 18px; }
        #main-content .wrapper.fx-page-settings .bn-card .bn-toggle-row { display: flex; align-items: center; justify-content: space-between; border: 0; }
        #main-content .wrapper.fx-page-settings .bn-card .setting-row__label { font-size: 13px; line-height: 1.8; cursor: pointer; }
        #main-content .wrapper.fx-page-settings .bn-card .bn-section-title { font-size: 13px; margin: 0; }
        .bn-fields { padding: 16px; border: 1px solid var(--border-soft); border-radius: 14px; background: var(--surface-2); }
        #main-content .wrapper.fx-page-settings .bn-card .setting-row.bn-field-row { display: flex; flex-direction: column; align-items: stretch; gap: 10px; padding: 0; border: 0; }
        #main-content .wrapper.fx-page-settings .bn-card .setting-row.bn-field-row .setting-row__label { flex: 0 0 auto; margin: 0; text-align: center; font-size: 12px; }
        #main-content .wrapper.fx-page-settings .bn-card .setting-row.bn-field-row .setting-row__control { display: flex; flex-direction: column; align-items: stretch; gap: 10px; flex: 0 0 auto; width: calc(100% - 32px); max-width: 560px; min-width: 0; margin: 0 auto; }
        #main-content .wrapper.fx-page-settings .bn-card .setting-row.bn-field-row input[type="text"] { box-sizing: border-box; width: 100%; min-width: 0; min-height: 42px; height: 42px; padding: 10px 12px; background: var(--surface-1); border: 1px solid var(--border-soft); border-radius: 10px; color: var(--text-main); font-size: 13px; }
        #main-content .wrapper.fx-page-settings .bn-card .setting-row.bn-field-row input[type="text"]:focus { border-color: var(--accent); box-shadow: none; outline: 2px solid var(--accent-soft); outline-offset: 2px; }
        #main-content .wrapper.fx-page-settings .bn-card .setting-row.bn-upload-row { padding-top: 16px; margin-top: 16px; border-top: 1px solid var(--border-soft); }
        .bn-card .bn-upload { justify-content: center; gap: 10px; min-width: 0; }
        .bn-card .bn-upload__btn { padding: 9px 14px; min-height: 38px; border-radius: 10px; font-size: 12px; }
        .bn-card .bn-upload__name { font-size: 11px; max-width: 100%; }
        .bn-card .bn-upload input:focus-visible + .bn-upload__btn { outline: 2px solid var(--accent); outline-offset: 3px; }
        .bn-card .switch:focus-within { outline: 2px solid var(--accent); outline-offset: 4px; border-radius: 30px; }
        #main-content .bn-savebar { padding: 18px 0; gap: 8px; }
        #main-content .bn-savebar .btn { min-height: 38px; border-radius: 10px; font-size: 12px; }
        @media (pointer: coarse) {
            .bn-upload__clear { width: 40px; height: 40px; }
            .bn-card .bn-upload__btn { min-height: 44px; }
            #main-content .bn-savebar .btn { min-height: 44px; }
        }
        @media (max-width: 600px) {
            .bn-pager { flex-direction: column; align-items: stretch; }
            .bn-pager__side, .bn-pager__side--end { flex: 0 0 auto; width: 100%; justify-content: stretch; }
            .bn-pager__btn { width: 100%; min-height: 44px; }
            .bn-pager__info { order: -1; }
            .bn-savebar { flex-direction: column-reverse; align-items: stretch; }
            #main-content .bn-savebar .btn { width: 100%; justify-content: center; min-height: 44px; }
            #main-content .wrapper.fx-page-settings .bn-card .setting-row.bn-field-row input[type="text"] { font-size: 16px; }
            #main-content .wrapper.fx-page-settings .bn-card .setting-row.bn-field-row .setting-row__control { width: 100%; }
            #main-content .wrapper.fx-page-settings .bn-card { padding: 18px; border-radius: 18px; }
            .bn-heading strong { font-size: 14px; }
            .bn-fields { padding: 12px; }
            #main-content .wrapper.fx-page-settings .bn-card .bn-section-title { font-size: 12px; }
            .bn-card .bn-upload { flex-direction: column; gap: 8px; }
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
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('image', 'svg-icon svg-lg'); ?>
                        تنظیم بنر
                    </div>
                    <div class="page-head__sub">برای استارت ربات، کارت به کارت و بخش‌های منوی اصلی، بنر تصویری اختصاصی تنظیم کنید</div>
                </div>
            </div>

            <?php if ($showSaved): ?>
                <div class="alert alert-success" role="status">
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

            <?php foreach ($formErrors as $err): ?>
                <div class="alert alert-error" role="alert">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-exclamation', 'svg-icon'); ?>
                    <span><?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endforeach; ?>

            <form method="POST" action="banner.php?page=<?php echo (int)$bannerPage; ?>" enctype="multipart/form-data" autocomplete="off" data-bn-form>
                <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars($_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="_save" value="1">
                <input type="hidden" name="_page" value="<?php echo (int)$bannerPage; ?>">

                <div class="card bn-card">
                    <div class="bn-heading">
                        <span class="bn-heading__icon" aria-hidden="true"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('image', 'svg-icon'); ?></span>
                        <div><strong>بنرهای تصویری ربات</strong><p>برای هر بخش، تصویر دلخواه را با لینک، شناسهٔ تلگرام یا آپلود فایل مشخص کنید.</p></div>
                    </div>
                    <?php foreach ($SECTIONS as $key => $meta):
                        $statusCol = "banner_{$key}_status";
                        $fileCol = "banner_{$key}_file_id";
                        $bannerCurrent = \Faoxima\Telegram\Media\BannerSections::current($key, $settingRow);
                        $statusVal = $bannerCurrent['status'];
                        $fileVal = $bannerCurrent['file_id'];
                        $isOn = $statusVal === '1';
                    ?>
                        <div class="bn-section">
                        <div class="setting-row bn-toggle-row">
                            <label class="setting-row__label" for="status_<?php echo $key; ?>">
                                <div class="bn-section-title"><?php echo htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </label>
                            <div class="setting-row__control">
                                <label class="switch" title="<?php echo htmlspecialchars($statusCol); ?>">
                                    <input type="checkbox" role="switch" id="status_<?php echo $key; ?>" name="f_<?php echo $statusCol; ?>" <?php echo $isOn ? 'checked' : ''; ?>>
                                    <span class="switch__slot"></span>
                                </label>
                            </div>
                        </div>
                        <div class="bn-fields">
                        <div class="setting-row bn-field-row">
                            <label for="f_<?php echo $fileCol; ?>" class="setting-row__label">لینک تصویر یا شناسه فایل تلگرام</label>
                            <div class="setting-row__control">
                                <input type="text" id="f_<?php echo $fileCol; ?>" name="f_<?php echo $fileCol; ?>"
                                    value="<?php echo htmlspecialchars($fileVal, ENT_QUOTES, 'UTF-8'); ?>"
                                    placeholder="https://... یا file_id"
                                    style="direction:ltr; text-align:left;">
                            </div>
                        </div>
                        <div class="setting-row bn-field-row bn-upload-row">
                            <label for="upload_<?php echo $key; ?>" class="setting-row__label">آپلود تصویر</label>
                            <div class="setting-row__control">
                                <div class="bn-upload" data-bn-upload>
                                    <input type="file" id="upload_<?php echo $key; ?>" name="upload_<?php echo $key; ?>" accept="image/*" data-bn-upload-input>
                                    <label for="upload_<?php echo $key; ?>" class="bn-upload__btn">
                                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('image', 'svg-icon'); ?>
                                        <span>انتخاب تصویر</span>
                                    </label>
                                    <span class="bn-upload__name" data-bn-upload-name aria-live="polite">
                                        <?php echo $fileVal !== '' ? 'تصویری قبلاً تنظیم شده است' : 'فایلی انتخاب نشده'; ?>
                                    </span>
                                    <button type="button" class="bn-upload__clear" data-bn-upload-clear title="لغو انتخاب" aria-label="لغو انتخاب تصویر <?php echo htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('xmark', 'svg-icon'); ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                        </div>
                        </div>
                    <?php endforeach; ?>

                    <?php if ($bannerPageCount > 1):
                        $faDigits = static function ($n) { return strtr((string)$n, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']); };
                    ?>
                        <nav class="bn-pager" aria-label="صفحه‌بندی تنظیمات بنر">
                            <div class="bn-pager__side">
                                <?php if ($bannerPage > 1): ?>
                                    <a class="btn btn-outline bn-pager__btn" href="banner.php?page=<?php echo (int)($bannerPage - 1); ?>" rel="prev" data-bn-nav>
                                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('chevron-right', 'svg-icon svg-sm'); ?>
                                        <span>صفحه قبل</span>
                                    </a>
                                <?php endif; ?>
                            </div>
                            <span class="bn-pager__info" aria-live="polite">صفحه <?php echo $faDigits($bannerPage); ?> از <?php echo $faDigits($bannerPageCount); ?></span>
                            <div class="bn-pager__side bn-pager__side--end">
                                <?php if ($bannerPage < $bannerPageCount): ?>
                                    <a class="btn btn-outline bn-pager__btn" href="banner.php?page=<?php echo (int)($bannerPage + 1); ?>" rel="next" data-bn-nav>
                                        <span>صفحه بعد</span>
                                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('chevron-left', 'svg-icon svg-sm'); ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </nav>
                    <?php endif; ?>
                </div>

                <div class="save-bar bn-savebar">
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
    var refreshers = [];

    document.querySelectorAll('[data-bn-upload]').forEach(function (wrap) {
        var input = wrap.querySelector('[data-bn-upload-input]');
        var name = wrap.querySelector('[data-bn-upload-name]');
        var clearBtn = wrap.querySelector('[data-bn-upload-clear]');
        var defaultText = name.textContent.trim();

        function refresh() {
            if (input.files && input.files.length > 0) {
                name.textContent = input.files[0].name;
                name.classList.add('has-file');
                clearBtn.classList.add('show');
            } else {
                name.textContent = defaultText;
                name.classList.remove('has-file');
                clearBtn.classList.remove('show');
            }
        }

        refreshers.push(refresh);
        input.addEventListener('change', refresh);

        clearBtn.addEventListener('click', function () {
            input.value = '';
            refresh();
        });
    });

    var form = document.querySelector('[data-bn-form]');
    if (!form) { return; }

    function snapshot() {
        var parts = [];
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || el.name.charAt(0) === '_') { return; }
            if (el.type === 'file') {
                parts.push(el.name + ':' + (el.files && el.files.length ? el.files[0].name + '/' + el.files[0].size : ''));
            } else if (el.type === 'checkbox') {
                parts.push(el.name + ':' + (el.checked ? '1' : '0'));
            } else {
                parts.push(el.name + ':' + el.value);
            }
        });
        return parts.join('\n');
    }

    var initial = snapshot();
    var leaving = false;

    function isDirty() {
        return !leaving && snapshot() !== initial;
    }

    form.addEventListener('submit', function () { leaving = true; });

    form.addEventListener('reset', function () {
        window.setTimeout(function () {
            refreshers.forEach(function (fn) { fn(); });
        }, 0);
    });

    window.addEventListener('beforeunload', function (event) {
        if (isDirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    document.querySelectorAll('[data-bn-nav]').forEach(function (link) {
        link.addEventListener('click', function (event) {
            if (!isDirty()) { return; }
            if (window.confirm('تغییرات ذخیره‌نشده یا فایل انتخاب‌شده از بین می‌رود. ادامه می‌دهید؟')) {
                leaving = true;
            } else {
                event.preventDefault();
            }
        });
    });
})();
</script>

</body>
</html>
