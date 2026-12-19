<?php

use Faoxima\Admin\Web\Pages\PaymentConnectorRequest;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Payments\Gateways\CustomGateway\Connector;
use Faoxima\Payments\Gateways\CustomGateway\Definition;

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
    $page = PaymentConnectorRequest::handle($pdo);
} catch (Throwable $exception) {
    error_log('[payment-connector] ' . get_class($exception) . ($exception instanceof PDOException ? ' SQLSTATE=' . (string) $exception->getCode() : ''));
    $page = ['available' => false, 'connectors' => [], 'editId' => 0, 'form' => Connector::blankForm(), 'errors' => ['خواندن تنظیمات کانکتورها ممکن نشد. گزارش PHP همین درخواست را بررسی کنید.'],
        'notice' => '', 'check' => null, 'keyState' => '', 'secretState' => '', 'callbackUrl' => '', 'capabilities' => null, 'showForm' => false, 'secretStore' => false];
}
$esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$form = $page['form'];
$editing = (int) $page['editId'] > 0;
$current = null;
foreach ($page['connectors'] as $row) {
    if ($row['id'] === (int) $page['editId']) {
        $current = $row;
    }
}
$capabilities = is_array($page['check']['capabilities'] ?? null) ? $page['check']['capabilities'] : (is_array($page['capabilities']) ? $page['capabilities'] : null);
$statusLabels = ['draft' => 'پیش‌نویس', 'enabled' => 'فعال', 'disabled' => 'غیرفعال'];
$currencyLabels = ['IRT' => 'IRT — تومان، بدون تبدیل', 'IRR' => 'IRR — ریال، مبلغ تومان × ۱۰'];
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>کانکتور پرداخت | فاکسیما</title>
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
      <h1 class="page-head__title"><?= \Faoxima\Admin\Web\Support\Icons::icon('link', 'svg-icon svg-lg') ?> کانکتور پرداخت</h1>
      <p class="page-head__sub">اتصال درگاه از طریق یک آداپتر جداگانه، با آدرس HTTPS و کلید API</p>
    </div></div>
    <?php if ($page['errors'] !== []): ?>
      <div class="alert alert-error" role="alert"><ul class="cpg-errors"><?php foreach ($page['errors'] as $error): ?><li><?= $esc($error) ?></li><?php endforeach ?></ul></div>
    <?php endif ?>
    <?php if ($page['notice'] !== ''): ?><p class="alert alert-success" role="status"><?= $esc($page['notice']) ?></p><?php endif ?>
    <?php if (is_array($page['check'])): ?>
      <p class="alert <?= !empty($page['check']['ok']) ? 'alert-success' : 'alert-error' ?>" role="status"><?= $esc($page['check']['message']) ?></p>
    <?php endif ?>
    <?php if (!$page['secretStore'] && $page['available']): ?>
      <p class="alert alert-error" role="alert">ذخیرهٔ رمزشدهٔ کلیدها روی این سرور در دسترس نیست. تا فعال شدن OpenSSL و تنظیم کلید رمزنگاری، ذخیرهٔ کانکتور ممکن نیست.</p>
    <?php endif ?>
    <?php if ($page['available']): ?>
    <section class="card custom-api-form" aria-labelledby="pcnListTitle">
      <div class="card__head"><h2 class="card__title" id="pcnListTitle">کانکتورهای ثبت‌شده</h2></div>
      <p class="cpg-hint">کانکتور را برای درگاه‌هایی به کار ببرید که SDK، ورود چندمرحله‌ای، امضای اختصاصی یا چند درخواست وابسته دارند. برای درگاهی که با چند درخواست ساده کار می‌کند، «درگاه سفارشی API» کافی است.</p>
      <?php if ($page['connectors'] === []): ?>
        <p>هنوز کانکتوری ثبت نشده است.</p>
      <?php else: ?>
        <ul class="cpg-list">
          <?php foreach ($page['connectors'] as $row): ?>
            <li class="cpg-item<?= $row['id'] === (int) $page['editId'] ? ' is-current' : '' ?>">
              <div class="cpg-item__head">
                <strong><?= $esc($row['name']) ?></strong>
                <span class="cpg-badge cpg-badge--<?= $esc($row['status']) ?>"><?= $esc($statusLabels[$row['status']] ?? $row['status']) ?></span>
                <?php if ($row['mode'] === 'test'): ?><span class="cpg-badge">آزمایشی</span><?php endif ?>
              </div>
              <div class="cpg-item__meta"><code dir="ltr"><?= $esc($row['key']) ?></code> · <span dir="ltr"><?= $esc($row['url']) ?></span></div>
              <div class="cpg-item__meta">
                <?= $row['provider'] !== '' ? $esc($row['provider']) . ' · ' : '' ?>ارز <?= $esc($row['currency']) ?> · <?= $row['notifications'] ? 'با اعلان وضعیت' : 'بدون اعلان؛ پیگیری زمان‌بندی‌شده' ?>
              </div>
              <div class="cpg-item__meta">
                <?php if ($row['last_check_at'] > 0): ?>
                  آخرین تست اتصال (<?= $esc(date('Y/m/d H:i', $row['last_check_at'])) ?>): <?= $row['last_check_ok'] ? 'موفق' : 'ناموفق' ?> — <?= $esc($row['last_check_message']) ?>
                <?php else: ?>
                  تست اتصال هنوز انجام نشده است.
                <?php endif ?>
              </div>
              <div class="custom-api-buttons">
                <a class="btn btn-outline" href="payment_connector.php?edit=<?= (int) $row['id'] ?>#pcnEditor">ویرایش و وضعیت</a>
                <a class="btn btn-outline" href="payment_connector.php?edit=<?= (int) $row['id'] ?>#gatewayTelegram">ظاهر پرداخت در تلگرام</a>
              </div>
            </li>
          <?php endforeach ?>
        </ul>
      <?php endif ?>
      <div class="custom-api-buttons">
        <a class="btn" href="payment_connector.php?new=1#pcnEditor">افزودن کانکتور جدید</a>
      </div>
    </section>

    <?php if ($editing && $current !== null && isset($page['telegram'])): ?>
      <?php require __DIR__ . '/lib/custom_gateway_telegram_form.php'; ?>
    <?php endif ?>

    <?php if ($page['showForm']): ?>
    <form class="card custom-api-form cpg-editor" id="pcnEditor" method="post" action="payment_connector.php#pcnEditor" autocomplete="off">
      <?= Csrf::fx_csrf_field() ?>
      <input type="hidden" name="edit_id" value="<?= (int) $page['editId'] ?>">

      <fieldset><legend>اتصال به کانکتور</legend>
        <div class="custom-api-grid">
          <label>نام نمایشی برای مشتری <input class="form-control" name="c[name]" maxlength="60" required value="<?= $esc($form['name']) ?>"></label>
          <label>شناسهٔ ثابت <input class="form-control" dir="ltr" name="c[gateway_key]" maxlength="32" pattern="[a-z][a-z0-9_]{2,31}" required <?= $editing ? 'readonly' : '' ?> placeholder="myconnector" value="<?= $esc($form['gateway_key']) ?>"></label>
          <label>آدرس HTTPS کانکتور <input class="form-control" type="url" dir="ltr" name="c[url]" maxlength="200" required placeholder="https://pay-adapter.example.test" value="<?= $esc($form['url']) ?>"></label>
          <label>کلید API کانکتور
            <input class="form-control" type="password" dir="ltr" name="api_key" maxlength="500" autocomplete="new-password" placeholder="<?= $editing ? 'خالی = مقدار فعلی' : 'فقط روی سرور ذخیره می‌شود' ?>">
            <small><?= $esc($page['keyState']) ?></small>
          </label>
        </div>
        <label class="custom-api-check"><input type="checkbox" name="c[test]" value="1" <?= !empty($form['test']) ? 'checked' : '' ?>> این کانکتور به محیط آزمایشی (sandbox) درگاه وصل است</label>
        <p class="cpg-hint">کلید API کانکتور کلید خودِ درگاه نیست؛ کلیدی است که آداپتر برای پذیرش درخواست‌های فاکسیما تعریف کرده است. کلیدها و تنظیمات درگاه اصلی فقط داخل آداپتر نگه داشته می‌شوند. کانکتور آزمایشی تا وقتی فعال نشده، فقط برای ادمین‌های ربات نمایش داده می‌شود.</p>
      </fieldset>

      <?php if (is_array($capabilities)): ?>
      <fieldset><legend>قابلیت‌های اعلام‌شده</legend>
        <ul class="cpg-steps">
          <li>قرارداد: <code dir="ltr"><?= $esc(Connector::CONTRACT) ?></code> نسخهٔ <?= (int) ($capabilities['version'] ?? 0) ?></li>
          <?php if (($capabilities['provider'] ?? '') !== ''): ?><li>درگاه: <?= $esc($capabilities['provider']) ?></li><?php endif ?>
          <li>ارزها: <span dir="ltr"><?= $esc(implode(', ', (array) ($capabilities['currencies'] ?? []))) ?></span></li>
          <li>دامنه‌های صفحهٔ پرداخت: <span dir="ltr"><?= $esc(implode(', ', (array) ($capabilities['checkout_hosts'] ?? []))) ?></span></li>
          <li>اعلان وضعیت: <?= !empty($capabilities['notifications']) ? 'پشتیبانی می‌شود' : 'پشتیبانی نمی‌شود؛ وضعیت با پیگیری زمان‌بندی‌شده بررسی می‌شود' ?></li>
          <?php if (($capabilities['environment'] ?? '') !== ''): ?><li>محیط: <?= $capabilities['environment'] === 'test' ? 'آزمایشی' : 'اصلی' ?></li><?php endif ?>
        </ul>
      </fieldset>
      <?php endif ?>

      <fieldset><legend>مبلغ و کاربرد</legend>
        <div class="custom-api-grid">
          <label>حداقل مبلغ (تومان) <input class="form-control" type="number" dir="ltr" name="c[min]" min="1000" step="1" required value="<?= $esc($form['min']) ?>"></label>
          <label>حداکثر مبلغ (تومان) <input class="form-control" type="number" dir="ltr" name="c[max]" min="1000" step="1" required value="<?= $esc($form['max']) ?>"></label>
          <label>ارز ارسالی به کانکتور
            <select class="form-control" name="c[currency]" required>
              <option value="">انتخاب کنید</option>
              <?php foreach ($currencyLabels as $code => $label): ?><option value="<?= $code ?>" <?= $form['currency'] === $code ? 'selected' : '' ?>><?= $esc($label) ?></option><?php endforeach ?>
            </select>
          </label>
          <label>اعتبار لینک پرداخت (دقیقه) <input class="form-control" type="number" dir="ltr" name="c[ttl]" min="5" max="1440" required value="<?= $esc($form['ttl']) ?>"></label>
        </div>
        <p class="cpg-hint">قیمت‌های فاکسیما به تومان است. با IRR، سفارش ۵۰٬۰۰۰ تومانی با مبلغ ۵۰۰٬۰۰۰ به کانکتور فرستاده می‌شود و پاسخ کانکتور هم باید دقیقاً همین مبلغ و ارز باشد.</p>
        <div class="cpg-checks" role="group" aria-label="کاربردهای مجاز">
          <?php foreach (Definition::PURPOSES as $key => $label): ?>
            <label class="custom-api-check"><input type="checkbox" name="c[purposes][]" value="<?= $key ?>" <?= in_array($key, (array) $form['purposes'], true) ? 'checked' : '' ?>> <?= $esc($label) ?></label>
          <?php endforeach ?>
        </div>
      </fieldset>

      <fieldset class="pcn-notify"><legend>اعلان وضعیت</legend>
        <label class="custom-api-check"><input type="checkbox" name="c[notifications]" value="1" <?= !empty($form['notifications']) ? 'checked' : '' ?>> کانکتور تغییر وضعیت پرداخت را به فاکسیما اعلام کند</label>
        <div class="cpg-webhook-body">
          <?php if ($page['callbackUrl'] !== ''): ?>
            <div class="cpg-copy">
              <code dir="ltr" id="pcnCallbackUrl"><?= $esc($page['callbackUrl']) ?></code>
              <button class="btn btn-outline" type="button" data-copy="pcnCallbackUrl">کپی آدرس</button>
            </div>
            <p class="cpg-hint">کانکتور همین آدرس را در هر درخواست ساخت پرداخت با نام <code dir="ltr">notify_url</code> دریافت می‌کند. اگر آداپتر آدرس ثابت می‌خواهد، همین را در تنظیمات آن ثبت کنید.</p>
          <?php else: ?>
            <p class="cpg-hint">آدرس اعلان پس از اولین ذخیره نمایش داده می‌شود.</p>
          <?php endif ?>
          <div class="custom-api-grid">
            <label>رمز امضای مشترک
              <input class="form-control" type="password" dir="ltr" name="webhook_secret" maxlength="500" autocomplete="new-password" placeholder="<?= $editing ? 'خالی = مقدار فعلی' : 'فقط روی سرور ذخیره می‌شود' ?>">
              <small><?= $esc($page['secretState']) ?></small>
            </label>
          </div>
          <p class="cpg-hint">کانکتور بدنهٔ اعلان را با HMAC-SHA256 روی «timestamp.body» و همین رمز امضا می‌کند (هدرهای <code dir="ltr"><?= $esc(Connector::TIMESTAMP_HEADER) ?></code> و <code dir="ltr"><?= $esc(Connector::SIGNATURE_HEADER) ?></code>). اعلان معتبر فقط استعلام وضعیت از کانکتور را شروع می‌کند و هرگز به‌تنهایی پرداخت را تأیید نمی‌کند. بدون اعلان، فاکسیما وضعیت را با پیگیری زمان‌بندی‌شده و بازگشت مشتری بررسی می‌کند.</p>
        </div>
      </fieldset>

      <div class="custom-api-buttons">
        <button class="btn" type="submit" name="intent" value="save"><?= $editing ? 'تست اتصال و ذخیرهٔ تغییرات' : 'تست اتصال و ذخیره به‌عنوان پیش‌نویس' ?></button>
        <button class="btn btn-outline" type="submit" name="intent" value="check">فقط تست اتصال</button>
      </div>
      <p class="cpg-hint">تست اتصال فقط مسیر <code dir="ltr"><?= $esc(Connector::HEALTH_PATH) ?></code> را با کلید API می‌خواند و پرداختی نمی‌سازد. موفقیت آن به معنی درستی ساخت و تأیید پرداخت نیست؛ پیش از فعال‌سازی یک پرداخت آزمایشی کامل انجام دهید.</p>
    </form>

    <?php if ($editing && $current !== null): ?>
    <section class="card custom-api-form" aria-labelledby="pcnStatusTitle">
      <div class="card__head"><h2 class="card__title" id="pcnStatusTitle">وضعیت کانکتور: <?= $esc($statusLabels[$current['status']] ?? $current['status']) ?></h2></div>
      <?php if ($current['status'] === 'enabled'): ?>
        <p>این کانکتور برای مشتریان نمایش داده می‌شود. با غیرفعال‌سازی، از پرداخت‌های جدید حذف می‌شود اما پرداخت‌های قبلی همچنان پیگیری و تکمیل می‌شوند.</p>
        <form method="post" action="payment_connector.php">
          <?= Csrf::fx_csrf_field() ?>
          <input type="hidden" name="edit_id" value="<?= (int) $current['id'] ?>">
          <button class="btn btn-outline" type="submit" name="intent" value="disable">غیرفعال‌سازی</button>
        </form>
      <?php else: ?>
        <ol class="cpg-steps">
          <li>کانکتور را به محیط آزمایشی درگاه وصل کنید و گزینهٔ «محیط آزمایشی» را روشن و ذخیره کنید. پیش‌نویسِ آزمایشی فقط برای ادمین‌های ربات نمایش داده می‌شود.</li>
          <li>با حساب ادمین یک پرداخت کامل و یک پرداخت ناموفق یا لغوشده انجام دهید.</li>
          <li>بررسی کنید پرداخت موفق یک بار تأیید و تحویل می‌شود و پرداخت ناموفق تأیید نمی‌شود.</li>
          <li>سپس کانکتور را به محیط اصلی وصل کنید، گزینهٔ آزمایشی را خاموش و ذخیره کنید و آن را فعال کنید.</li>
        </ol>
        <form method="post" action="payment_connector.php">
          <?= Csrf::fx_csrf_field() ?>
          <input type="hidden" name="edit_id" value="<?= (int) $current['id'] ?>">
          <label class="custom-api-check"><input type="checkbox" name="confirm_sandbox" value="1" required> پرداخت آزمایشی و تأیید خودکار آن را بررسی کرده‌ام</label>
          <div class="custom-api-buttons">
            <button class="btn" type="submit" name="intent" value="enable">تست اتصال و فعال‌سازی</button>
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
