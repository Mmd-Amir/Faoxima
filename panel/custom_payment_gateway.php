<?php

use Faoxima\Admin\Web\Pages\CustomPaymentGatewayRequest;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Payments\Gateways\CustomGateway\Definition;
use Faoxima\Payments\Gateways\CustomGateway\Templates;

require_once __DIR__ . '/../src/bootstrap.php';
defined('FAOXIMA_SKIP_BOTAPI_ROUTER') || define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
Csrf::fx_session_start();
header('Cache-Control: no-store');
require_once __DIR__ . '/../config.php';
if (!(@include_once __DIR__ . '/lib/ad_boot.php') || !isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(503);
    exit;
}
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
Csrf::fx_csrf_guard();

try {
    $page = CustomPaymentGatewayRequest::handle($pdo);
} catch (Throwable $exception) {
    error_log('[custom-payment-gateway] ' . get_class($exception) . ($exception instanceof PDOException ? ' SQLSTATE=' . (string) $exception->getCode() : ''));
    $page = ['available' => false, 'gateways' => [], 'editId' => 0, 'settings' => [], 'errors' => ['خواندن تنظیمات درگاه‌های سفارشی ممکن نشد. گزارش PHP همین درخواست را بررسی کنید.'],
        'notice' => '', 'check' => null, 'credentialState' => '', 'secondCredentialState' => '', 'secretState' => '', 'webhookUrl' => '', 'showForm' => false, 'importNotice' => false, 'secretStore' => false];
}
$esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$settings = is_array($page['settings']) ? $page['settings'] : [];
$val = static fn (string $path, string $default = ''): string => Definition::value($settings, $path, $default);
$checked = static fn (string $path): string => Definition::value($settings, $path) !== '' ? 'checked' : '';
$selected = static fn (string $path, string $option, string $default = ''): string => Definition::value($settings, $path, $default) === $option ? 'selected' : '';
$editing = (int) $page['editId'] > 0;
$current = null;
foreach ($page['gateways'] as $row) {
    if ($row['id'] === (int) $page['editId']) {
        $current = $row;
    }
}
$statusLabels = ['draft' => 'پیش‌نویس', 'enabled' => 'فعال', 'disabled' => 'غیرفعال'];
$purposes = Definition::listOf($settings['purposes'] ?? []);
$operationText = [
    'create' => 'درخواستی که پرداخت را در درگاه می‌سازد و آدرس صفحهٔ پرداخت را برمی‌گرداند.',
    'status' => 'درخواست خواندنی که وضعیت، مبلغ و شناسهٔ پرداخت را برمی‌گرداند. تأیید خودکار فقط با این پاسخ انجام می‌شود.',
    'verify' => 'فقط اگر مستندات درگاه بعد از پرداخت، فراخوانی تأیید نهایی (مثل verify یا capture) را الزامی کرده است.',
];
$bodyRows = static function (string $op) use ($settings, $esc): string {
    $html = '';
    for ($i = 0; $i < Definition::BODY_ROWS; $i++) {
        $prefix = 's[operations][' . $op . '][body][' . $i . ']';
        $field = Definition::value($settings, "operations.$op.body.$i.field");
        $source = Definition::value($settings, "operations.$op.body.$i.source", 'var');
        $value = Definition::value($settings, "operations.$op.body.$i.value");
        $options = '';
        foreach (Definition::SOURCES as $key => $label) {
            $options .= '<option value="' . $key . '"' . ($source === $key ? ' selected' : '') . '>' . $esc($label) . '</option>';
        }
        $html .= '<div class="cpg-row"><input class="form-control" dir="ltr" name="' . $prefix . '[field]" maxlength="200" placeholder="data.amount" value="' . $esc($field) . '" aria-label="نام فیلد ' . ($i + 1) . '">'
            . '<select class="form-control" name="' . $prefix . '[source]" aria-label="نوع مقدار ' . ($i + 1) . '">' . $options . '</select>'
            . '<input class="form-control" dir="ltr" name="' . $prefix . '[value]" maxlength="200" placeholder="amount" value="' . $esc($value) . '" aria-label="مقدار ' . ($i + 1) . '"></div>';
    }
    return $html;
};
$responseInputs = static function (string $op, array $fields) use ($settings, $esc): string {
    $html = '';
    foreach ($fields as $key => $label) {
        $html .= '<label>' . $esc($label) . '<input class="form-control" dir="ltr" name="s[operations][' . $op . '][response][' . $key . ']" maxlength="200" placeholder="data.' . $key . '" value="'
            . $esc(Definition::value($settings, "operations.$op.response.$key")) . '"></label>';
    }
    return $html;
};
$methodOptions = static function (string $op) use ($settings, $esc): string {
    $current = Definition::value($settings, "operations.$op.method", Definition::OPERATION_METHODS[$op][0]);
    $html = '';
    foreach (Definition::OPERATION_METHODS[$op] as $method) {
        $html .= '<option value="' . $method . '"' . ($current === $method ? ' selected' : '') . '>' . $method . '</option>';
    }
    return $html;
};
$encodingOptions = static function (string $op) use ($settings, $esc): string {
    $current = Definition::value($settings, "operations.$op.encoding", 'json');
    $html = '';
    foreach (Definition::ENCODINGS as $key => $label) {
        $html .= '<option value="' . $key . '"' . ($current === $key ? ' selected' : '') . '>' . $esc($label) . '</option>';
    }
    return $html;
};
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>درگاه سفارشی API | فاکسیما</title>
  <link rel="stylesheet" href="css/theme.css">
  <link rel="stylesheet" href="css/custom_panel_api.css?v=<?= filemtime(__DIR__ . '/css/custom_panel_api.css') ?>">
  <link rel="stylesheet" href="css/custom_payment_gateway.css?v=<?= filemtime(__DIR__ . '/css/custom_payment_gateway.css') ?>">
  <script src="js/theme.js" defer></script>
  <script src="js/custom_payment_gateway.js?v=<?= filemtime(__DIR__ . '/js/custom_payment_gateway.js') ?>" defer></script>
</head>
<body>
<section id="container">
  <?php include __DIR__ . '/header.php'; ?>
  <section id="main-content"><main class="wrapper custom-api cpg">
    <div class="page-head"><div>
      <h1 class="page-head__title"><?= \Faoxima\Admin\Web\Support\Icons::icon('credit-card', 'svg-icon svg-lg') ?> درگاه سفارشی API</h1>
      <p class="page-head__sub">اتصال مستقیم به درگاه‌های پرداخت میزبانی‌شده، بدون نوشتن کد</p>
    </div></div>
    <?php if ($page['errors'] !== []): ?>
      <div class="alert alert-error" role="alert"><ul class="cpg-errors"><?php foreach ($page['errors'] as $error): ?><li><?= $esc($error) ?></li><?php endforeach ?></ul></div>
    <?php endif ?>
    <?php if ($page['notice'] !== ''): ?><p class="alert alert-success" role="status"><?= $esc($page['notice']) ?></p><?php endif ?>
    <?php if (is_array($page['check'])): ?>
      <p class="alert <?= !empty($page['check']['ok']) ? 'alert-success' : 'alert-error' ?>" role="status"><?= $esc($page['check']['message']) ?></p>
    <?php endif ?>
    <?php if (!$page['secretStore'] && $page['available']): ?>
      <p class="alert alert-error" role="alert">ذخیرهٔ رمزشدهٔ کلیدها روی این سرور در دسترس نیست. تا فعال شدن OpenSSL و تنظیم کلید رمزنگاری، ذخیرهٔ درگاه ممکن نیست.</p>
    <?php endif ?>
    <?php if ($page['available']): ?>
    <section class="card custom-api-form" aria-labelledby="cpgListTitle">
      <div class="card__head"><h2 class="card__title" id="cpgListTitle">درگاه‌های ثبت‌شده</h2></div>
      <?php if ($page['gateways'] === []): ?>
        <p>هنوز درگاهی ثبت نشده است. یک درگاه جدید بسازید یا قالب نمونهٔ فرضی را برای آشنایی بارگذاری کنید.</p>
      <?php else: ?>
        <ul class="cpg-list">
          <?php foreach ($page['gateways'] as $row): ?>
            <li class="cpg-item<?= $row['id'] === (int) $page['editId'] ? ' is-current' : '' ?>">
              <div class="cpg-item__head">
                <strong><?= $esc($row['name']) ?></strong>
                <span class="cpg-badge cpg-badge--<?= $esc($row['status']) ?>"><?= $esc($statusLabels[$row['status']] ?? $row['status']) ?></span>
                <?php if ($row['mode'] === 'test'): ?><span class="cpg-badge">آزمایشی</span><?php endif ?>
              </div>
              <div class="cpg-item__meta"><code dir="ltr"><?= $esc($row['key']) ?></code> · <?= $esc(implode('، ', $row['capabilities'])) ?></div>
              <div class="cpg-item__meta">
                <?php if ($row['last_check_at'] > 0): ?>
                  آخرین تست اتصال: <?= $row['last_check_ok'] ? 'موفق' : 'ناموفق' ?> — <?= $esc($row['last_check_message']) ?>
                <?php else: ?>
                  تست اتصال هنوز انجام نشده است.
                <?php endif ?>
              </div>
              <div class="custom-api-buttons">
                <a class="btn btn-outline" href="custom_payment_gateway.php?edit=<?= (int) $row['id'] ?>">ویرایش و وضعیت</a>
                <a class="btn btn-outline" href="custom_payment_gateway.php?edit=<?= (int) $row['id'] ?>#gatewayTelegram">ظاهر پرداخت در تلگرام</a>
                <a class="btn btn-outline" href="custom_payment_gateway.php?template=<?= (int) $row['id'] ?>">استفاده به‌عنوان قالب</a>
              </div>
            </li>
          <?php endforeach ?>
        </ul>
      <?php endif ?>
      <div class="custom-api-buttons">
        <a class="btn" href="custom_payment_gateway.php?new=1#cpgEditor">افزودن درگاه جدید</a>
        <a class="btn btn-outline" href="custom_payment_gateway.php?template=example#cpgEditor">بارگذاری قالب نمونه</a>
      </div>
      <p class="cpg-hint">قالب نمونه: <?= $esc(Templates::EXAMPLE_LABEL) ?>. فاکسیما فقط قالبی را به‌عنوان قالب آمادهٔ یک درگاه واقعی ارائه می‌کند که با مستندات همان درگاه بررسی شده باشد.</p>
    </section>

    <?php if ($editing && $current !== null && isset($page['telegram'])): ?>
      <?php require __DIR__ . '/lib/custom_gateway_telegram_form.php'; ?>
    <?php endif ?>

    <section class="card custom-api-form custom-api-import" aria-labelledby="cpgImportTitle">
      <div class="card__head"><h2 class="card__title" id="cpgImportTitle">ورود فایل تنظیمات</h2></div>
      <p>فایل <b dir="ltr">.faoxima.json</b> با قالب <code dir="ltr"><?= $esc(Definition::FORMAT) ?></code> را انتخاب کنید. فایل روی سرور بررسی و فقط در فرم قرار می‌گیرد؛ چیزی ذخیره یا فعال نمی‌شود. برای خروجی گرفتن، در پایین فرم «دانلود JSON فرم» را بزنید.</p>
      <form method="post" id="cpgImportForm" action="custom_payment_gateway.php#cpgEditor">
        <?= Csrf::fx_csrf_field() ?>
        <input type="hidden" name="intent" value="import">
        <input type="hidden" name="edit_id" value="<?= (int) $page['editId'] ?>">
        <textarea name="import_json" id="cpgImportJson" hidden></textarea>
        <div class="custom-api-buttons">
          <label class="btn btn-outline custom-api-file-button">انتخاب فایل JSON
            <input type="file" id="cpgImportFile" accept=".json,application/json">
          </label>
        </div>
        <p id="cpgImportStatus" role="status" aria-live="polite" hidden></p>
      </form>
    </section>

    <?php if ($page['showForm']): ?>
    <form class="card custom-api-form cpg-editor" id="cpgEditor" method="post" action="custom_payment_gateway.php#cpgEditor" autocomplete="off">
      <?= Csrf::fx_csrf_field() ?>
      <input type="hidden" name="edit_id" value="<?= (int) $page['editId'] ?>">
      <?php if ($page['importNotice']): ?><p class="alert alert-info">پیش‌نمایش فایل واردشده؛ ذخیره نشده است.</p><?php endif ?>

      <fieldset><legend>مشخصات درگاه</legend>
        <div class="custom-api-grid">
          <label>نام نمایشی برای مشتری <input class="form-control" name="s[name]" maxlength="60" required value="<?= $esc($val('name')) ?>"></label>
          <label>شناسهٔ ثابت درگاه <input class="form-control" dir="ltr" name="s[gateway_key]" maxlength="32" pattern="[a-z][a-z0-9_]{2,31}" required <?= $editing ? 'readonly' : '' ?> placeholder="mygateway" value="<?= $esc($val('gateway_key')) ?>"></label>
          <label>حالت
            <select class="form-control" name="s[mode]">
              <option value="live" <?= $selected('mode', 'live', 'live') ?>>اصلی (live)</option>
              <option value="test" <?= $selected('mode', 'test') ?>>آزمایشی (sandbox)</option>
            </select>
          </label>
          <label>قالب شناسهٔ سفارش ارسالی
            <select class="form-control" name="s[order_ref_format]">
              <?php foreach (Definition::REF_FORMATS as $key => $label): ?><option value="<?= $key ?>" <?= $selected('order_ref_format', $key, 'alnum') ?>><?= $esc($label) ?></option><?php endforeach ?>
            </select>
          </label>
          <label>آدرس API اصلی <input class="form-control" type="url" dir="ltr" name="s[api_origin]" required placeholder="https://api.example.test" value="<?= $esc($val('api_origin')) ?>"></label>
          <label>آدرس API آزمایشی (اختیاری) <input class="form-control" type="url" dir="ltr" name="s[test_api_origin]" placeholder="https://sandbox.example.test" value="<?= $esc($val('test_api_origin')) ?>"></label>
        </div>
        <p class="cpg-hint">فقط دامنهٔ HTTPS عمومی را بنویسید. مسیرها را جداگانه در هر عملیات وارد کنید. درخواست به نشانی‌های خصوصی، محلی یا با ریدایرکت ارسال نمی‌شود.</p>
      </fieldset>

      <fieldset><legend>مبلغ و کاربرد</legend>
        <div class="custom-api-grid">
          <label>حداقل مبلغ (تومان) <input class="form-control" type="number" dir="ltr" name="s[amount][min]" min="1000" step="1" required value="<?= $esc($val('amount.min')) ?>"></label>
          <label>حداکثر مبلغ (تومان) <input class="form-control" type="number" dir="ltr" name="s[amount][max]" min="1000" step="1" required value="<?= $esc($val('amount.max')) ?>"></label>
          <label>واحد مبلغ در API درگاه
            <select class="form-control" name="s[amount][provider_unit]" required>
              <option value="">انتخاب کنید</option>
              <?php foreach (Definition::UNITS as $key => $label): ?><option value="<?= $key ?>" <?= $selected('amount.provider_unit', $key) ?>><?= $esc($label) ?></option><?php endforeach ?>
            </select>
          </label>
          <label>کد ارز (اختیاری) <input class="form-control" dir="ltr" name="s[amount][currency]" maxlength="5" placeholder="IRR" value="<?= $esc($val('amount.currency')) ?>"></label>
        </div>
        <p class="cpg-hint">قیمت‌های فاکسیما به تومان است. مثال: با واحد «ریال»، سفارش ۵۰٬۰۰۰ تومانی با مبلغ ۵۰۰٬۰۰۰ به درگاه فرستاده می‌شود و پاسخ درگاه هم باید دقیقاً ۵۰۰٬۰۰۰ باشد.</p>
        <div class="cpg-checks" role="group" aria-label="کاربردهای مجاز">
          <?php foreach (Definition::PURPOSES as $key => $label): ?>
            <label class="custom-api-check"><input type="checkbox" name="s[purposes][]" value="<?= $key ?>" <?= in_array($key, $purposes, true) ? 'checked' : '' ?>> <?= $esc($label) ?></label>
          <?php endforeach ?>
        </div>
      </fieldset>

      <fieldset class="cpg-auth"><legend>احراز هویت</legend>
        <div class="custom-api-grid">
          <label>روش احراز هویت
            <select class="form-control" name="s[auth][type]">
              <?php foreach (Definition::AUTH_TYPES as $key => $label): ?><option value="<?= $key ?>" <?= $selected('auth.type', $key, 'bearer') ?>><?= $esc($label) ?></option><?php endforeach ?>
            </select>
          </label>
          <label class="cpg-auth-header">نام هدر کلید <input class="form-control" dir="ltr" name="s[auth][header_name]" maxlength="64" placeholder="X-API-Key" value="<?= $esc($val('auth.header_name')) ?>"></label>
          <label class="cpg-auth-second">نام هدر دوم <input class="form-control" dir="ltr" name="s[auth][second_header_name]" maxlength="64" placeholder="X-API-Secret" value="<?= $esc($val('auth.second_header_name')) ?>"></label>
          <label class="cpg-auth-body">نام فیلد شناسهٔ پذیرنده در بدنه <input class="form-control" dir="ltr" name="s[auth][body_field]" maxlength="200" placeholder="merchant_id" value="<?= $esc($val('auth.body_field')) ?>"></label>
          <label>کلید API یا شناسهٔ پذیرنده
            <input class="form-control" type="password" dir="ltr" name="credential" maxlength="500" autocomplete="new-password" placeholder="<?= $editing ? 'خالی = مقدار فعلی' : 'فقط روی سرور ذخیره می‌شود' ?>">
            <small><?= $esc($page['credentialState']) ?></small>
          </label>
          <label class="cpg-auth-second">اعتبارنامهٔ هدر دوم
            <input class="form-control" type="password" dir="ltr" name="second_credential" maxlength="500" autocomplete="new-password">
            <small><?= $esc($page['secondCredentialState']) ?></small>
          </label>
        </div>
        <p class="cpg-hint">کلید فقط روی سرور و به‌صورت رمزشده نگه داشته می‌شود و پس از ذخیره در مرورگر نمایش داده نمی‌شود. با احراز هویت در بدنه، استعلام باید POST باشد تا کلید در آدرس قرار نگیرد.</p>
      </fieldset>

      <?php foreach (['create' => Definition::CREATE_RESPONSE, 'status' => Definition::STATUS_RESPONSE, 'verify' => Definition::STATUS_RESPONSE] as $op => $responseFields): ?>
      <fieldset class="cpg-op cpg-op--<?= $op ?>"><legend><?= $esc(Definition::operationLabel($op)) ?><?= $op === 'verify' ? ' (اختیاری)' : '' ?></legend>
        <p class="cpg-hint"><?= $esc($operationText[$op]) ?></p>
        <?php if ($op === 'verify'): ?>
          <label class="custom-api-check"><input type="checkbox" name="s[operations][verify][enabled]" value="1" <?= $checked('operations.verify.enabled') ?>> درگاه پس از پرداخت به فراخوانی تأیید نهایی نیاز دارد</label>
        <?php endif ?>
        <div class="cpg-op-body">
          <div class="custom-api-grid">
            <label>متد <select class="form-control" name="s[operations][<?= $op ?>][method]"><?= $methodOptions($op) ?></select></label>
            <label>مسیر نسبی <input class="form-control" dir="ltr" name="s[operations][<?= $op ?>][path]" maxlength="300" placeholder="<?= $op === 'create' ? '/v1/payments' : '/v1/payments/{payment_id}' ?>" value="<?= $esc($val("operations.$op.path")) ?>"></label>
            <label>قالب بدنه <select class="form-control" name="s[operations][<?= $op ?>][encoding]"><?= $encodingOptions($op) ?></select></label>
            <?php if ($op === 'create'): ?>
              <label>هدر تکرارناپذیری (اختیاری) <input class="form-control" dir="ltr" name="s[operations][create][idempotency_header]" maxlength="64" placeholder="Idempotency-Key" value="<?= $esc($val('operations.create.idempotency_header')) ?>"></label>
              <label>اعتبار کلید تکرارناپذیری به ساعت <input class="form-control" dir="ltr" type="number" min="0" max="720" name="s[operations][create][idempotency_ttl_hours]" placeholder="0 = بدون تلاش مجدد" value="<?= $esc($val('operations.create.idempotency_header') === '' ? '' : $val('operations.create.idempotency_ttl_hours')) ?>"></label>
            <?php endif ?>
          </div>
          <h3 class="cpg-subtitle">فیلدهای درخواست</h3>
          <p class="cpg-hint">برای فیلد تودرتو از نقطه استفاده کنید، مثل <code dir="ltr">payer.order</code>. در درخواست GET فیلدها به پارامتر آدرس تبدیل می‌شوند. ردیف خالی نادیده گرفته می‌شود.</p>
          <div class="cpg-rows"><div class="cpg-row cpg-row--head"><span>نام فیلد</span><span>نوع</span><span>مقدار یا نام متغیر</span></div><?= $bodyRows($op) ?></div>
          <h3 class="cpg-subtitle">نگاشت پاسخ</h3>
          <div class="custom-api-grid"><?= $responseInputs($op, $responseFields) ?></div>
        </div>
      </fieldset>
      <?php endforeach ?>

      <fieldset><legend>استعلام دومرحله‌ای (اختیاری)</legend>
        <p class="cpg-hint">اگر درگاه ابتدا فهرست تراکنش‌ها را برمی‌گرداند، در مسیر استعلام اصلی از <code dir="ltr">{transaction_id}</code> استفاده کنید.</p>
        <div class="custom-api-grid">
          <label>مسیر GET فهرست <input class="form-control" dir="ltr" name="s[operations][status][lookup][path]" maxlength="300" placeholder="/v1/payments/{payment_id}" value="<?= $esc($val('operations.status.lookup.path')) ?>"></label>
          <label>فیلد فهرست در پاسخ <input class="form-control" dir="ltr" name="s[operations][status][lookup][list_field]" maxlength="200" placeholder="transactions" value="<?= $esc($val('operations.status.lookup.list_field')) ?>"></label>
          <label>فیلد شناسه در هر تراکنش <input class="form-control" dir="ltr" name="s[operations][status][lookup][id_field]" maxlength="200" placeholder="transaction_id" value="<?= $esc($val('operations.status.lookup.id_field')) ?>"></label>
          <label>فیلد وضعیت در هر تراکنش <input class="form-control" dir="ltr" name="s[operations][status][lookup][status_field]" maxlength="200" placeholder="status" value="<?= $esc($val('operations.status.lookup.status_field')) ?>"></label>
        </div>
      </fieldset>

      <fieldset class="cpg-op cpg-op--check"><legend>تست اتصال (اختیاری)</legend>
        <label class="custom-api-check"><input type="checkbox" name="s[operations][check][enabled]" value="1" <?= $checked('operations.check.enabled') ?>> درگاه یک مسیر GET خواندنی بدون اثر جانبی دارد</label>
        <div class="cpg-op-body custom-api-grid">
          <input type="hidden" name="s[operations][check][method]" value="GET">
          <label>مسیر خواندنی <input class="form-control" dir="ltr" name="s[operations][check][path]" maxlength="300" placeholder="/v1/account" value="<?= $esc($val('operations.check.path')) ?>"></label>
        </div>
        <p class="cpg-hint">اگر درگاه چنین مسیری ندارد، این گزینه را خاموش بگذارید و درستی تنظیمات را با یک پرداخت آزمایشی در sandbox بررسی کنید. موفقیت تست اتصال به معنی درستی ساخت و تأیید پرداخت نیست.</p>
      </fieldset>

      <fieldset><legend>نگاشت وضعیت‌ها</legend>
        <p class="cpg-hint">مقدارهای دقیق وضعیت در پاسخ درگاه را با کاما جدا کنید. هر مقدار فقط به یک وضعیت فاکسیما نگاشت می‌شود. وضعیت ناشناخته «در انتظار» در نظر گرفته می‌شود و هرگز پرداخت تأییدشده را برنمی‌گرداند.</p>
        <div class="custom-api-grid">
          <?php foreach (Definition::STATUSES as $key => $label): ?>
            <label><?= $esc($label) ?> <input class="form-control" dir="ltr" name="s[status_map][<?= $key ?>]" maxlength="400" value="<?= $esc($val("status_map.$key")) ?>"></label>
          <?php endforeach ?>
        </div>
      </fieldset>

      <fieldset><legend>صفحهٔ پرداخت مشتری</legend>
        <div class="custom-api-grid">
          <label>دامنه‌های مجاز صفحهٔ پرداخت <input class="form-control" dir="ltr" name="s[checkout][allowed_hosts]" maxlength="600" placeholder="pay.example.test" value="<?= $esc($val('checkout.allowed_hosts')) ?>"></label>
          <label>اعتبار لینک (دقیقه) <input class="form-control" type="number" dir="ltr" name="s[checkout][ttl_minutes]" min="1" max="1440" value="<?= $esc($val('checkout.ttl_minutes', '30')) ?>"></label>
        </div>
        <label class="custom-api-check"><input type="checkbox" name="s[requires_delivery_report]" value="1" <?= $checked('requires_delivery_report') ?>> درگاه به ثبت تحویل کالا یا سرویس نیاز دارد</label>
        <p class="cpg-hint">بعد از شارژ موفق کیف پول یا تحویل سرویس، تحویل را دستی در درگاه ثبت کنید.</p>
        <p class="cpg-hint">مشتری فقط به آدرس HTTPS روی همین دامنه‌ها فرستاده می‌شود. این فرم شمارهٔ کارت، CVV2، رمز یا کد یک‌بارمصرف دریافت نمی‌کند.</p>
      </fieldset>

      <fieldset class="cpg-webhook"><legend>وب‌هوک</legend>
        <label class="custom-api-check"><input type="checkbox" name="s[webhook][enabled]" value="1" <?= $checked('webhook.enabled') ?>> فعال‌سازی وب‌هوک</label>
        <div class="cpg-webhook-body">
          <?php if ($page['webhookUrl'] !== ''): ?>
            <div class="cpg-copy">
              <code dir="ltr" id="cpgWebhookUrl"><?= $esc($page['webhookUrl']) ?></code>
              <button class="btn btn-outline" type="button" data-copy="cpgWebhookUrl">کپی آدرس</button>
            </div>
            <p class="cpg-hint">این آدرس را در بخش Webhook یا Callback پنل درگاه ثبت کنید و رمز امضای همان پنل را در فیلد زیر وارد کنید. فاکسیما وب‌هوک را خودکار در درگاه ثبت نمی‌کند.</p>
          <?php else: ?>
            <p class="cpg-hint">آدرس وب‌هوک پس از اولین ذخیره نمایش داده می‌شود.</p>
          <?php endif ?>
          <div class="custom-api-grid">
            <label>روش امضا
              <select class="form-control" name="s[webhook][scheme]">
                <?php foreach (Definition::SIGNATURES as $key => $label): ?><option value="<?= $key ?>" <?= $selected('webhook.scheme', $key, 'hmac_sha256_hex') ?>><?= $esc($label) ?></option><?php endforeach ?>
              </select>
            </label>
            <label>هدر امضا <input class="form-control" dir="ltr" name="s[webhook][signature_header]" maxlength="64" placeholder="X-Signature" value="<?= $esc($val('webhook.signature_header')) ?>"></label>
            <label>پیشوند امضا (اختیاری) <input class="form-control" dir="ltr" name="s[webhook][signature_prefix]" maxlength="16" placeholder="sha256=" value="<?= $esc($val('webhook.signature_prefix')) ?>"></label>
            <label>هدر زمان امضا (اختیاری) <input class="form-control" dir="ltr" name="s[webhook][timestamp_header]" maxlength="64" placeholder="X-Timestamp" value="<?= $esc($val('webhook.timestamp_header')) ?>"></label>
            <label>اختلاف زمان مجاز (ثانیه) <input class="form-control" type="number" dir="ltr" name="s[webhook][tolerance]" min="30" max="3600" value="<?= $esc($val('webhook.tolerance', '300')) ?>"></label>
            <label>رمز امضای وب‌هوک
              <input class="form-control" type="password" dir="ltr" name="webhook_secret" maxlength="500" autocomplete="new-password" placeholder="<?= $editing ? 'خالی = مقدار فعلی' : 'فقط روی سرور ذخیره می‌شود' ?>">
              <small><?= $esc($page['secretState']) ?></small>
            </label>
            <?php foreach (Definition::WEBHOOK_FIELDS as $key => $label): ?>
              <label>مسیر <?= $esc($label) ?> <input class="form-control" dir="ltr" name="s[webhook][<?= $key ?>]" maxlength="200" placeholder="data.<?= $key ?>" value="<?= $esc($val("webhook.$key")) ?>"></label>
            <?php endforeach ?>
            <label>رویدادهای پذیرفته‌شده (اختیاری) <input class="form-control" dir="ltr" name="s[webhook][accepted_events]" maxlength="600" placeholder="payment.succeeded, payment.failed" value="<?= $esc($val('webhook.accepted_events')) ?>"></label>
          </div>
          <p class="cpg-hint">وب‌هوک معتبر فقط بررسی مستقیم وضعیت از API درگاه را شروع می‌کند و هرگز به‌تنهایی پرداخت را تأییدشده ثبت نمی‌کند. امضا روی بدنهٔ خام بررسی می‌شود و رویداد تکراری یکبار پردازش می‌شود. در حالت «بدون امضا» فراخوانی فقط استعلامِ محدودشده‌ای را برای پرداختِ موجود شروع می‌کند.</p>
        </div>
      </fieldset>

      <details class="cpg-vars">
        <summary>متغیرهای قابل استفاده در فیلدهای درخواست</summary>
        <ul>
          <?php foreach (Definition::VARIABLES as $key => $label): ?><li><code dir="ltr"><?= $esc($key) ?></code> — <?= $esc($label) ?></li><?php endforeach ?>
        </ul>
        <p>در مسیرها از <code dir="ltr">{payment_id}</code> و <code dir="ltr">{merchant_ref}</code> استفاده کنید. <code dir="ltr">payment_id</code> فقط در استعلام و تأیید نهایی موجود است. برای بازیابی ساخت نامشخص، مسیر استعلام باید با <code dir="ltr">{merchant_ref}</code> کار کند یا هدر تکرارناپذیری تنظیم شده باشد.</p>
      </details>

      <label>یادداشت (اختیاری) <textarea class="form-control" name="s[notes]" rows="2" maxlength="600"><?= $esc($val('notes')) ?></textarea></label>

      <div class="custom-api-buttons">
        <button class="btn" type="submit" name="intent" value="save"><?= $editing ? 'ذخیرهٔ تغییرات' : 'ذخیره به‌عنوان پیش‌نویس' ?></button>
        <button class="btn btn-outline" type="submit" name="intent" value="check">تست اتصال</button>
        <button class="btn btn-outline" type="submit" name="intent" value="export" formnovalidate>دانلود JSON فرم</button>
      </div>
      <p class="cpg-hint">فایل خروجی کلید API، رمز وب‌هوک، اطلاعات تراکنش‌ها و وضعیت فعال بودن را ندارد.</p>
    </form>

    <?php if ($editing && $current !== null): ?>
    <?php $manualDelivery = !empty($settings['requires_delivery_report']); ?>
    <section class="card custom-api-form" aria-labelledby="cpgStatusTitle">
      <div class="card__head"><h2 class="card__title" id="cpgStatusTitle">وضعیت درگاه: <?= $esc($statusLabels[$current['status']] ?? $current['status']) ?></h2></div>
      <?php if ($current['status'] === 'enabled'): ?>
        <?php if ($manualDelivery): ?>
          <p>درگاه در حالت اصلی برای کاربردهای انتخاب‌شده به مشتریان نمایش داده می‌شود. بعد از شارژ موفق کیف پول یا تحویل سرویس، تحویل را در درگاه ثبت کنید.</p>
        <?php else: ?>
          <p>این درگاه برای مشتریان نمایش داده می‌شود. با غیرفعال‌سازی، از پرداخت‌های جدید حذف می‌شود اما پرداخت‌های قبلی همچنان پیگیری و تکمیل می‌شوند.</p>
        <?php endif ?>
        <form method="post" action="custom_payment_gateway.php">
          <?= Csrf::fx_csrf_field() ?>
          <input type="hidden" name="edit_id" value="<?= (int) $current['id'] ?>">
          <button class="btn btn-outline" type="submit" name="intent" value="disable">غیرفعال‌سازی</button>
        </form>
      <?php else: ?>
        <?php if ($manualDelivery): ?>
          <p>با فعال‌سازی در حالت اصلی، درگاه برای کاربردهای انتخاب‌شده به مشتریان نمایش داده می‌شود.</p>
        <?php else: ?>
        <ol class="cpg-steps">
          <li>وب‌هوک (در صورت پشتیبانی) را در پنل درگاه ثبت کنید.</li>
          <li>حالت «آزمایشی» را با آدرس و کلید sandbox ذخیره کنید. پیش‌نویسِ آزمایشی فقط برای ادمین‌های ربات در ربات و مینی‌اپ نمایش داده می‌شود و مشتریان آن را نمی‌بینند.</li>
          <li>با حساب ادمین یک پرداخت کامل و یک پرداخت ناموفق یا لغوشده در sandbox انجام دهید.</li>
          <li>بررسی کنید پرداخت موفق خودکار تأیید می‌شود، وب‌هوک با امضای نادرست رد می‌شود و پرداخت ناموفق تأیید نمی‌شود.</li>
          <li>سپس حالت را به اصلی تغییر دهید، کلید اصلی را وارد و ذخیره کنید و درگاه را فعال کنید.</li>
        </ol>
        <?php endif ?>
        <form method="post" action="custom_payment_gateway.php">
          <?= Csrf::fx_csrf_field() ?>
          <input type="hidden" name="edit_id" value="<?= (int) $current['id'] ?>">
          <?php if ($manualDelivery): ?>
            <label class="custom-api-check"><input type="checkbox" name="confirm_manual_delivery" value="1" required> بعد از شارژ موفق کیف پول یا تحویل سرویس، تحویل را دستی در درگاه ثبت می‌کنم</label>
          <?php else: ?>
            <label class="custom-api-check"><input type="checkbox" name="confirm_sandbox" value="1" required> پرداخت آزمایشی، تأیید خودکار و رد وب‌هوک نامعتبر را بررسی کرده‌ام</label>
          <?php endif ?>
          <div class="custom-api-buttons">
            <button class="btn" type="submit" name="intent" value="enable">فعال‌سازی درگاه</button>
            <?php if ($current['status'] === 'draft'): ?><span class="cpg-hint">پیش‌نویس‌ها به مشتری نمایش داده نمی‌شوند.</span><?php endif ?>
          </div>
        </form>
      <?php endif ?>
    </section>
    <?php endif ?>
    <?php endif ?>
    <?php endif ?>
  </main></section>
</section>
</body>
</html>
