<?php

require_once __DIR__ . '/../src/bootstrap.php';

ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/lib/csrf.php';

\Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo);
\Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();

$sdOptions = \Faoxima\Admin\Web\Pages\SpecialDiscountsPage::options($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    \Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
    \Faoxima\Admin\Web\Pages\SpecialDiscountsPage::handlePost($pdo, $_POST, $sdOptions);
}
$sdRules = \Faoxima\Orders\Discounts\AutoDiscountRules::all($pdo);
$sdFlash = \Faoxima\Admin\Web\Pages\SpecialDiscountsPage::flash((string) ($_GET['r'] ?? ''));
$sdSections = ['all' => 'همه بخش‌ها'] + \Faoxima\Orders\Discounts\AutoDiscountRules::SECTIONS;
$sdEsc = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$sdFa = static fn ($value) => strtr((string) $value, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>تخفیف‌های ویژه | ربات فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=left94">
    <script src="js/theme.js?v=dark62" defer></script>
    <style>
        .sd-hint { color: var(--text-muted); font-size: var(--text-sm); line-height: 1.9; margin: 0; }
        .sd-table td { vertical-align: middle; }
        .sd-targets { display: flex; flex-direction: column; gap: 4px; font-size: var(--text-sm); color: var(--text-muted); }
        .sd-actions { display: flex; gap: 6px; flex-wrap: wrap; }
        .sd-chip-scroll { max-height: 220px; overflow-y: auto; padding: 2px; }
        .sd-filter { margin-bottom: 8px; }
        .sd-empty { padding: 28px 12px; text-align: center; color: var(--text-muted); }
        .sd-percent { font-weight: 800; font-variant-numeric: tabular-nums; }
        [data-sd-block][hidden] { display: none; }
    </style>
</head>
<body class="fx-special-discounts">

<section id="container">
    <?php include("header.php"); ?>

    <section id="main-content">
        <div class="wrapper fx-page-list">

            <div class="page-head">
                <div>
                    <div class="page-head__title">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('coins', 'svg-icon svg-lg'); ?>
                        تخفیف‌های ویژه
                    </div>
                    <div class="page-head__sub">تخفیف درصدی خودکار و بدون کد برای خرید، تمدید، حجم اضافه و زمان اضافه</div>
                </div>
                <div class="chip-row">
                    <button type="button" class="btn btn-primary btn-sm" onclick="sdOpen(null)">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('plus', 'svg-icon'); ?> افزودن تخفیف ویژه
                    </button>
                </div>
            </div>

            <?php if ($sdFlash !== null): ?>
                <div class="alert alert-<?php echo $sdEsc($sdFlash[0]); ?>" role="<?php echo $sdFlash[0] === 'success' ? 'status' : 'alert'; ?>"><?php echo $sdEsc($sdFlash[1]); ?></div>
            <?php endif; ?>

            <div class="alert alert-info">
                درصد روی مبلغ کل سفارش (پس از محاسبهٔ تعرفهٔ عادی) یا در صورت انتخاب، فقط روی هزینهٔ حجم سرویس دلخواه و حجم اضافه یک بار اعمال می‌شود؛ با تعیین حداقل حجم، تخفیف فقط برای سفارش‌هایی با حجم برابر یا بیشتر از آن اعمال می‌شود. اگر چند تخفیف شامل سفارش شود، فقط تخفیفی که کمترین مبلغ قابل پرداخت را می‌دهد اعمال می‌شود. تخفیف‌هایی که از «محصولات ← قیمت گروهی» روی محصولات ثبت شده‌اند همچنان فقط برای خرید پلن‌های کاتالوگ هستند؛ برای تمدید یا سایر بخش‌ها از همین صفحه تخفیف بسازید.
            </div>

            <div class="card">
                <div class="table-wrap">
                    <table class="app-table sd-table" style="width:100%">
                        <thead>
                            <tr>
                                <th>عنوان</th>
                                <th>درصد</th>
                                <th>بخش‌ها</th>
                                <th>هدف</th>
                                <th>وضعیت</th>
                                <th>عملیات</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$sdRules): ?>
                            <tr><td colspan="6" class="sd-empty">هنوز تخفیف ویژه‌ای ثبت نشده است.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($sdRules as $sdRule): ?>
                            <tr>
                                <td data-label="عنوان"><?php echo $sdRule['title'] !== '' ? $sdEsc($sdRule['title']) : '<span class="sd-hint">بدون عنوان</span>'; ?></td>
                                <td data-label="درصد"><span class="sd-percent"><?php echo $sdFa($sdRule['percent']); ?>٪</span></td>
                                <td data-label="بخش‌ها"><?php echo $sdEsc(\Faoxima\Admin\Web\Pages\SpecialDiscountsPage::sectionLabels($sdRule)); ?></td>
                                <td data-label="هدف">
                                    <div class="sd-targets">
                                        <?php foreach (\Faoxima\Admin\Web\Pages\SpecialDiscountsPage::targetSummary($sdRule, $sdOptions) as $sdLine): ?>
                                            <span><?php echo $sdEsc($sdLine); ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td data-label="وضعیت">
                                    <span class="badge <?php echo $sdRule['status'] ? 'badge-success' : 'badge-gray'; ?>"><?php echo $sdRule['status'] ? 'فعال' : 'غیرفعال'; ?></span>
                                </td>
                                <td data-label="عملیات">
                                    <div class="sd-actions">
                                        <button type="button" class="btn btn-sm btn-soft-info" title="ویرایش" onclick='sdOpen(<?php echo $sdEsc(json_encode($sdRule, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS)); ?>)'>
                                            <?php echo \Faoxima\Admin\Web\Support\Icons::icon('pen', 'svg-icon'); ?>
                                        </button>
                                        <form method="POST" action="special_discounts.php">
                                            <?php echo \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field(); ?>
                                            <input type="hidden" name="_action" value="toggle">
                                            <input type="hidden" name="id" value="<?php echo (int) $sdRule['id']; ?>">
                                            <input type="hidden" name="status" value="<?php echo $sdRule['status'] ? '0' : '1'; ?>">
                                            <button type="submit" class="btn btn-sm btn-soft-purple"><?php echo $sdRule['status'] ? 'غیرفعال‌سازی' : 'فعال‌سازی'; ?></button>
                                        </form>
                                        <form method="POST" action="special_discounts.php" onsubmit="return confirm('این تخفیف ویژه حذف شود؟');">
                                            <?php echo \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field(); ?>
                                            <input type="hidden" name="_action" value="delete">
                                            <input type="hidden" name="id" value="<?php echo (int) $sdRule['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-soft-danger" title="حذف"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('trash', 'svg-icon'); ?></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>
</section>

<div id="modal-special-discount" class="modal-overlay">
    <div class="modal-box" style="max-width:640px;">
        <div class="modal-head">
            <span class="modal-head__title" id="sd-title">افزودن تخفیف ویژه</span>
            <button type="button" class="modal-close" onclick="closeModal('modal-special-discount')">&times;</button>
        </div>
        <form method="POST" action="special_discounts.php" id="sd-form" onsubmit="return sdBeforeSubmit();">
            <?php echo \Faoxima\Admin\Web\Support\Csrf::fx_csrf_field(); ?>
            <input type="hidden" name="_action" value="save">
            <input type="hidden" name="id" id="sd-id" value="0">

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="sd-name">عنوان <small style="color:var(--text-muted)">(اختیاری، فقط برای مدیریت)</small></label>
                    <input type="text" name="title" id="sd-name" class="form-control" maxlength="190">
                </div>
                <div class="form-group">
                    <label class="form-label" for="sd-percent">درصد تخفیف (۱ تا ۹۹)</label>
                    <input type="text" name="percent" id="sd-percent" class="form-control" inputmode="numeric" maxlength="3" required placeholder="مثلاً 20">
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">بخش‌ها <small style="color:var(--text-muted)">(می‌توانید چند مورد انتخاب کنید)</small></label>
                <div class="chip-row" id="sd-sections">
                    <?php foreach ($sdSections as $sdValue => $sdLabel): ?>
                        <button type="button" class="chip" data-value="<?php echo $sdEsc($sdValue); ?>"><span><?php echo $sdEsc($sdLabel); ?></span></button>
                    <?php endforeach; ?>
                </div>
                <input type="hidden" name="sections" id="sd-sections-hidden" value="all">
            </div>

            <div class="form-group" data-sd-block="plans">
                <label class="form-label" for="sd-plan-scope">نوع سرویس در خرید و تمدید</label>
                <select name="plan_scope" id="sd-plan-scope" class="form-control">
                    <?php foreach (\Faoxima\Orders\Discounts\AutoDiscountRules::PLAN_SCOPES as $sdValue => $sdLabel): ?>
                        <option value="<?php echo $sdEsc($sdValue); ?>"><?php echo $sdEsc($sdLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group" data-sd-block="products">
                <label class="form-label" for="sd-product-scope">پلن‌های کاتالوگ</label>
                <select name="product_scope" id="sd-product-scope" class="form-control">
                    <option value="all">همه محصولات</option>
                    <option value="selected">محصولات انتخاب‌شده</option>
                </select>
                <div data-sd-block="product-list" style="margin-top:10px;">
                    <input type="search" class="form-control sd-filter" id="sd-product-filter" placeholder="جستجوی نام محصول…" autocomplete="off">
                    <div class="chip-row sd-chip-scroll" id="sd-products">
                        <?php foreach ($sdOptions['products'] as $sdProduct): ?>
                            <button type="button" class="chip" data-value="<?php echo (int) $sdProduct['id']; ?>" data-name="<?php echo $sdEsc($sdProduct['name_product']); ?>"><span>#<?php echo $sdFa((int) $sdProduct['id']); ?> <?php echo $sdEsc($sdProduct['name_product']); ?></span></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <input type="hidden" name="products" id="sd-products-hidden" value="">
            </div>

            <div class="form-group" data-sd-block="panels">
                <label class="form-label" for="sd-panel-scope" id="sd-panel-label">پنل‌ها</label>
                <select name="panel_scope" id="sd-panel-scope" class="form-control">
                    <option value="all">همه پنل‌ها</option>
                    <option value="selected">پنل‌های انتخاب‌شده</option>
                </select>
                <div class="chip-row" id="sd-panels" data-sd-block="panel-list" style="margin-top:10px;">
                    <?php foreach ($sdOptions['panels'] as $sdPanel): ?>
                        <button type="button" class="chip" data-value="<?php echo $sdEsc($sdPanel['code_panel']); ?>"><span><?php echo $sdEsc($sdPanel['name_panel']); ?></span></button>
                    <?php endforeach; ?>
                </div>
                <input type="hidden" name="panels" id="sd-panels-hidden" value="">
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="sd-min-volume">حداقل حجم سفارش (گیگ) <small style="color:var(--text-muted)">(۰ یعنی بدون حداقل)</small></label>
                    <input type="text" name="min_volume" id="sd-min-volume" class="form-control" inputmode="numeric" maxlength="7" placeholder="مثلاً 100">
                    <small>برای زمان اضافه و تمدید سرویس دلخواه در دسترس نیست.</small>
                </div>
                <div class="form-group">
                    <label class="form-label" for="sd-basis">مبنای محاسبهٔ تخفیف</label>
                    <select name="basis" id="sd-basis" class="form-control">
                        <?php foreach (\Faoxima\Orders\Discounts\AutoDiscountRules::BASES as $sdValue => $sdLabel): ?>
                            <option value="<?php echo $sdEsc($sdValue); ?>"><?php echo $sdEsc($sdLabel); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small>مبنای «فقط هزینهٔ حجم» برای خرید سرویس دلخواه و حجم اضافه قابل استفاده است.</small>
                </div>
            </div>

            <div class="form-group">
                <label style="display:flex; align-items:center; gap:10px; font-size:13px; cursor:pointer;">
                    <input type="checkbox" name="status" id="sd-status" value="1" checked>
                    فعال
                </label>
            </div>

            <div class="modal-foot">
                <button type="button" class="btn btn-outline btn-sm" onclick="closeModal('modal-special-discount')">لغو</button>
                <button type="submit" class="btn btn-primary btn-sm">ذخیره</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var sections = document.getElementById('sd-sections');
    var products = document.getElementById('sd-products');
    var panels = document.getElementById('sd-panels');

    function selected(root) {
        return Array.prototype.map.call(root.querySelectorAll('.chip.is-active'), function (chip) { return chip.getAttribute('data-value'); });
    }

    function setSelected(root, values) {
        var set = (values || []).map(String);
        root.querySelectorAll('.chip').forEach(function (chip) {
            chip.classList.toggle('is-active', set.indexOf(chip.getAttribute('data-value')) !== -1);
        });
    }

    function refresh() {
        var secs = selected(sections);
        if (!secs.length) {
            setSelected(sections, ['all']);
            secs = ['all'];
        }
        var all = secs.indexOf('all') !== -1;
        var plans = all || secs.indexOf('buy') !== -1 || secs.indexOf('extend') !== -1;
        var extras = all || secs.indexOf('volume') !== -1 || secs.indexOf('time') !== -1;
        var planScope = document.getElementById('sd-plan-scope').value;
        var showProducts = plans && planScope !== 'custom';
        var showPanels = extras || (plans && planScope !== 'catalog');
        document.querySelector('[data-sd-block="plans"]').hidden = !plans;
        document.querySelector('[data-sd-block="products"]').hidden = !showProducts;
        document.querySelector('[data-sd-block="product-list"]').hidden = document.getElementById('sd-product-scope').value !== 'selected';
        document.querySelector('[data-sd-block="panels"]').hidden = !showPanels;
        document.querySelector('[data-sd-block="panel-list"]').hidden = document.getElementById('sd-panel-scope').value !== 'selected';
        var label = plans && planScope !== 'catalog' ? (extras ? 'پنل‌ها (سرویس دلخواه، حجم و زمان اضافه)' : 'پنل‌ها (سرویس دلخواه)') : 'پنل‌ها (حجم و زمان اضافه)';
        document.getElementById('sd-panel-label').textContent = label;
        document.getElementById('sd-sections-hidden').value = secs.join(',');
        document.getElementById('sd-products-hidden').value = selected(products).join(',');
        document.getElementById('sd-panels-hidden').value = selected(panels).join(',');
    }

    sections.addEventListener('click', function (ev) {
        var chip = ev.target.closest('.chip');
        if (!chip) return;
        var value = chip.getAttribute('data-value');
        if (value === 'all') {
            setSelected(sections, ['all']);
        } else {
            sections.querySelector('.chip[data-value="all"]').classList.remove('is-active');
            chip.classList.toggle('is-active');
        }
        refresh();
    });
    [products, panels].forEach(function (root) {
        root.addEventListener('click', function (ev) {
            var chip = ev.target.closest('.chip');
            if (!chip) return;
            chip.classList.toggle('is-active');
            refresh();
        });
    });
    ['sd-plan-scope', 'sd-product-scope', 'sd-panel-scope'].forEach(function (id) {
        document.getElementById(id).addEventListener('change', refresh);
    });
    document.getElementById('sd-product-filter').addEventListener('input', function () {
        var q = this.value.trim().toLowerCase();
        products.querySelectorAll('.chip').forEach(function (chip) {
            var hay = (chip.getAttribute('data-name') || '').toLowerCase() + ' ' + chip.getAttribute('data-value');
            chip.hidden = q !== '' && hay.indexOf(q) === -1;
        });
    });

    window.sdOpen = function (rule) {
        document.getElementById('sd-title').textContent = rule ? 'ویرایش تخفیف ویژه' : 'افزودن تخفیف ویژه';
        document.getElementById('sd-id').value = rule ? String(rule.id) : '0';
        document.getElementById('sd-name').value = rule ? rule.title : '';
        document.getElementById('sd-percent').value = rule ? String(rule.percent) : '';
        document.getElementById('sd-plan-scope').value = rule ? rule.plan_scope : 'both';
        document.getElementById('sd-product-scope').value = rule ? rule.product_scope : 'all';
        document.getElementById('sd-panel-scope').value = rule ? rule.panel_scope : 'all';
        document.getElementById('sd-status').checked = rule ? !!rule.status : true;
        document.getElementById('sd-min-volume').value = rule && rule.min_volume ? String(rule.min_volume) : '';
        document.getElementById('sd-basis').value = rule && rule.basis === 'data' ? 'data' : 'total';
        document.getElementById('sd-product-filter').value = '';
        products.querySelectorAll('.chip').forEach(function (chip) { chip.hidden = false; });
        setSelected(sections, rule ? rule.sections : ['all']);
        setSelected(products, rule ? rule.products : []);
        setSelected(panels, rule ? rule.panels : []);
        refresh();
        if (window.openModal) window.openModal('modal-special-discount');
        else document.getElementById('modal-special-discount').classList.add('active');
    };

    window.sdBeforeSubmit = function () {
        refresh();
        return true;
    };
})();
</script>
</body>
</html>
