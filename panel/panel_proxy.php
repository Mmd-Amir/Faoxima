<?php

require_once __DIR__ . '/../src/bootstrap.php';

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
require_once __DIR__ . '/lib/csrf.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(503);
    header('Retry-After: 60');
    exit;
}

\Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo);
$ppCsrf = \Faoxima\Admin\Web\Support\Csrf::fx_csrf_token();
$ppIcon = static function (string $name, string $class = 'svg-icon'): string {
    return \Faoxima\Admin\Web\Support\Icons::icon($name, $class);
};
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex,nofollow">
    <title>تنظیمات پروکسی | پنل فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=toman75">
    <link rel="stylesheet" href="css/admin-extra.css?v=flat39">
    <link rel="stylesheet" href="css/panel_proxy.css?v=pp1">
    <script src="js/theme.js?v=dark62" defer></script>
    <script src="js/panel_proxy.js?v=pp1" defer></script>
</head>
<body>
<section id="container">
    <?php include 'header.php'; ?>
    <section id="main-content">
        <div class="wrapper pp-page" id="ppPage" data-api="panel_proxy_api.php" data-csrf="<?php echo htmlspecialchars($ppCsrf, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="page-head">
                <div>
                    <div class="page-head__title">
                        <?php echo $ppIcon('server', 'svg-icon svg-lg'); ?>
                        تنظیمات پروکسی
                    </div>
                    <div class="page-head__sub">اتصال فاکسیما به API پنل‌های سرویس از طریق پروکسی SOCKS5</div>
                </div>
            </div>

            <div class="card pp-intro">
                <ol class="pp-path" aria-label="مسیر اتصال">
                    <li>فاکسیما</li>
                    <li>پروکسی SOCKS5</li>
                    <li>آدرس API پنل</li>
                </ol>
                <p>پروکسی به پنل تعلق دارد و فقط برای درخواست‌هایی استفاده می‌شود که فاکسیما به API پنل ارسال می‌کند. آدرس فعلی پنل (دامنه، IP یا آدرس تونل) مقصد می‌ماند و نام میزبان آن توسط پروکسی resolve می‌شود. پنل‌های بدون پروکسی مثل قبل مستقیم متصل می‌شوند. وب‌هوک‌هایی که پنل به فاکسیما می‌فرستد و درخواست‌های ربات به تلگرام از این تنظیم تأثیر نمی‌گیرند.</p>
            </div>

            <div class="card pp-list-card">
                <div class="card__head">
                    <div class="card__title">
                        <?php echo $ppIcon('list', 'svg-icon svg-md'); ?>
                        <span>پروکسی‌های ذخیره‌شده</span>
                    </div>
                    <button type="button" class="btn btn-primary btn-sm" id="ppAdd" aria-haspopup="dialog">
                        <?php echo $ppIcon('plus', 'svg-icon svg-sm'); ?>
                        <span>افزودن پروکسی</span>
                    </button>
                </div>
                <div class="pp-state" id="ppState" role="status" aria-live="polite"></div>
                <div class="pp-list" id="ppList"></div>
                <div class="pp-foot" id="ppFoot" hidden>
                    <span class="pp-foot__info" id="ppInfo" aria-live="polite"></span>
                    <nav class="pp-pager" aria-label="صفحه‌بندی پروکسی‌ها">
                        <button type="button" class="btn btn-outline btn-sm" id="ppPrev">
                            <?php echo $ppIcon('chevron-right', 'svg-icon svg-sm'); ?>
                            <span>قبلی</span>
                        </button>
                        <button type="button" class="btn btn-outline btn-sm" id="ppNext">
                            <span>بعدی</span>
                            <?php echo $ppIcon('chevron-left', 'svg-icon svg-sm'); ?>
                        </button>
                    </nav>
                </div>
            </div>

            <div class="pp-modal" id="ppModal" hidden>
                <div class="pp-modal__backdrop" data-pp-close="1"></div>
                <div class="pp-modal__sheet" role="dialog" aria-modal="true" aria-labelledby="ppModalTitle">
                    <div class="pp-modal__head">
                        <div class="pp-modal__title" id="ppModalTitle">افزودن پروکسی</div>
                        <button type="button" class="btn-icon pp-modal__close" data-pp-close="1" aria-label="بستن">
                            <?php echo $ppIcon('xmark', 'svg-icon svg-md'); ?>
                        </button>
                    </div>
                    <form class="pp-form" id="ppForm" autocomplete="off" novalidate>
                        <div class="pp-section">
                            <label class="pp-field" for="ppName">
                                <span class="pp-field__label">نام پروکسی</span>
                                <input type="text" class="form-control" id="ppName" name="name" maxlength="64" required aria-describedby="ppNameError" placeholder="مثلاً پروکسی آلمان">
                                <span class="pp-field__error" id="ppNameError"></span>
                            </label>
                        </div>

                        <div class="pp-section">
                            <div class="pp-section__title"><?php echo $ppIcon('link', 'svg-icon svg-sm'); ?><span>وارد کردن از لینک</span></div>
                            <label class="pp-field" for="ppLink">
                                <span class="pp-field__label">لینک SOCKS5 را بچسبانید</span>
                                <span class="pp-field__hint" id="ppLinkHint">قالب‌های پشتیبانی‌شده: <code dir="ltr">https://t.me/socks?server=…&amp;port=…&amp;user=…&amp;pass=…</code> و <code dir="ltr">socks5://user:pass@host:port</code>. لینک فقط در همین صفحه خوانده می‌شود و باز یا دریافت نمی‌شود.</span>
                                <div class="pp-link-row">
                                    <input type="text" class="form-control pp-ltr" id="ppLink" inputmode="url" autocapitalize="off" spellcheck="false" autocomplete="off" aria-describedby="ppLinkHint ppLinkStatus">
                                    <button type="button" class="btn btn-outline btn-sm" id="ppLinkApply">اعمال لینک</button>
                                </div>
                                <span class="pp-link-status" id="ppLinkStatus" role="status" aria-live="polite"></span>
                            </label>
                        </div>

                        <div class="pp-section">
                            <div class="pp-section__title"><?php echo $ppIcon('server', 'svg-icon svg-sm'); ?><span>مشخصات SOCKS5</span></div>
                            <div class="pp-grid">
                                <label class="pp-field" for="ppHost">
                                    <span class="pp-field__label">نام میزبان یا IP</span>
                                    <input type="text" class="form-control pp-ltr" id="ppHost" name="host" maxlength="255" autocapitalize="off" spellcheck="false" required aria-describedby="ppHostError" placeholder="proxy.example.com">
                                    <span class="pp-field__error" id="ppHostError"></span>
                                </label>
                                <label class="pp-field" for="ppPort">
                                    <span class="pp-field__label">پورت</span>
                                    <input type="text" class="form-control pp-ltr" id="ppPort" name="port" maxlength="5" inputmode="numeric" required aria-describedby="ppPortError" placeholder="1080">
                                    <span class="pp-field__error" id="ppPortError"></span>
                                </label>
                            </div>
                            <div class="pp-grid pp-grid--pair">
                                <label class="pp-field" for="ppUser">
                                    <span class="pp-field__label">نام کاربری (اختیاری)</span>
                                    <input type="text" class="form-control pp-ltr" id="ppUser" name="username" maxlength="255" autocapitalize="off" spellcheck="false" data-lpignore="true" aria-describedby="ppUserError">
                                    <span class="pp-field__error" id="ppUserError"></span>
                                </label>
                                <div class="pp-field">
                                    <label class="pp-field__label" for="ppPass">رمز عبور (اختیاری)</label>
                                    <div class="pp-pass-row">
                                        <input type="password" class="form-control pp-ltr" id="ppPass" name="password" maxlength="255" autocomplete="new-password" spellcheck="false" data-lpignore="true" aria-describedby="ppPassHint ppPassError">
                                        <button type="button" class="btn-icon pp-pass-toggle" id="ppPassToggle" aria-pressed="false" aria-controls="ppPass" aria-label="نمایش رمز عبور">
                                            <?php echo $ppIcon('eye', 'svg-icon svg-sm'); ?>
                                        </button>
                                    </div>
                                    <span class="pp-field__hint" id="ppPassHint">رمز ذخیره‌شده هرگز نمایش داده نمی‌شود.</span>
                                    <span class="pp-field__error" id="ppPassError"></span>
                                    <label class="pp-check" id="ppClearWrap" hidden>
                                        <input type="checkbox" id="ppClear">
                                        <span>حذف رمز ذخیره‌شده</span>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="pp-section">
                            <div class="pp-section__title"><?php echo $ppIcon('server-stack', 'svg-icon svg-sm'); ?><span>پنل‌های متصل</span></div>
                            <span class="pp-field__hint" id="ppPanelsHint">هر پنل در هر زمان فقط یک پروکسی دارد. پنل‌هایی که به پروکسی دیگری متصل‌اند علامت‌گذاری شده‌اند و انتقال آن‌ها نیاز به تأیید دارد.</span>
                            <input type="search" class="form-control pp-panel-filter" id="ppPanelFilter" placeholder="جستجوی پنل…" aria-label="جستجوی پنل" aria-controls="ppPanels">
                            <fieldset class="pp-panels" id="ppPanels" aria-describedby="ppPanelsHint ppPanelsError">
                                <legend class="pp-sr">انتخاب پنل‌ها</legend>
                            </fieldset>
                            <span class="pp-field__error" id="ppPanelsError"></span>
                            <div class="pp-conflict" id="ppConflict" role="alert" hidden>
                                <div class="pp-conflict__title">این پنل‌ها اکنون به پروکسی دیگری متصل‌اند:</div>
                                <ul class="pp-conflict__list" id="ppConflictList"></ul>
                                <div class="pp-conflict__actions">
                                    <button type="button" class="btn btn-primary btn-sm" id="ppConflictConfirm">انتقال به این پروکسی و ذخیره</button>
                                    <button type="button" class="btn btn-outline btn-sm" id="ppConflictCancel">انصراف</button>
                                </div>
                            </div>
                        </div>

                        <div class="pp-section">
                            <div class="pp-section__title"><?php echo $ppIcon('bolt', 'svg-icon svg-sm'); ?><span>تست اتصال</span></div>
                            <span class="pp-field__hint">برای هر پنل انتخاب‌شده، یک درخواست فقط‌خواندنی و زمان‌دار از سرور فاکسیما و از طریق همین مقادیر پروکسی (حتی ذخیره‌نشده) به API همان پنل ارسال می‌شود. تست، پروفایل و اتصال‌های ذخیره‌شده را تغییر نمی‌دهد.</span>
                            <div class="pp-test-bar">
                                <button type="button" class="btn btn-outline btn-sm" id="ppTest">
                                    <?php echo $ppIcon('bolt', 'svg-icon svg-sm'); ?>
                                    <span>تست اتصال</span>
                                </button>
                                <span class="pp-test-summary" id="ppTestSummary" role="status" aria-live="polite"></span>
                            </div>
                            <ul class="pp-results" id="ppResults" aria-label="نتیجهٔ تست هر پنل"></ul>
                        </div>

                        <div class="pp-form-error" id="ppFormError" role="alert" hidden></div>

                        <div class="pp-modal__foot">
                            <button type="button" class="btn btn-outline" data-pp-close="1">انصراف</button>
                            <button type="submit" class="btn btn-primary" id="ppSave">
                                <?php echo $ppIcon('check', 'svg-icon svg-sm'); ?>
                                <span>ذخیره</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="pp-modal" id="ppDelete" hidden>
                <div class="pp-modal__backdrop" data-pp-delete-close="1"></div>
                <div class="pp-modal__sheet pp-modal__sheet--sm" role="alertdialog" aria-modal="true" aria-labelledby="ppDeleteTitle" aria-describedby="ppDeleteBody">
                    <div class="pp-modal__head">
                        <div class="pp-modal__title" id="ppDeleteTitle">حذف پروکسی</div>
                        <button type="button" class="btn-icon pp-modal__close" data-pp-delete-close="1" aria-label="بستن">
                            <?php echo $ppIcon('xmark', 'svg-icon svg-md'); ?>
                        </button>
                    </div>
                    <div id="ppDeleteBody">
                        <p class="pp-delete__lead" id="ppDeleteLead"></p>
                        <ul class="pp-delete__list" id="ppDeleteList"></ul>
                        <p class="pp-field__hint">پنل‌ها و تنظیمات API آن‌ها حذف نمی‌شوند؛ فقط از این پس مستقیم متصل خواهند شد.</p>
                    </div>
                    <div class="pp-form-error" id="ppDeleteError" role="alert" hidden></div>
                    <div class="pp-modal__foot">
                        <button type="button" class="btn btn-outline" data-pp-delete-close="1">انصراف</button>
                        <button type="button" class="btn btn-danger" id="ppDeleteConfirm">
                            <?php echo $ppIcon('trash', 'svg-icon svg-sm'); ?>
                            <span>حذف پروکسی</span>
                        </button>
                    </div>
                </div>
            </div>

            <template id="ppIconEdit"><?php echo $ppIcon('pen', 'svg-icon svg-sm'); ?></template>
            <template id="ppIconDelete"><?php echo $ppIcon('trash', 'svg-icon svg-sm'); ?></template>
            <template id="ppIconOk"><?php echo $ppIcon('circle-check', 'svg-icon svg-sm'); ?></template>
            <template id="ppIconFail"><?php echo $ppIcon('circle-exclamation', 'svg-icon svg-sm'); ?></template>
            <template id="ppIconEmpty"><?php echo $ppIcon('server', 'svg-icon svg-lg'); ?></template>
        </div>
    </section>
</section>
</body>
</html>
