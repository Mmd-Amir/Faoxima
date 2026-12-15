<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Payments\Gateways\CustomGateway\Checkout;
use Faoxima\Payments\Gateways\CustomGateway\Connector;
use Faoxima\Payments\Gateways\CustomGateway\Definition;
use Faoxima\Payments\Gateways\CustomGateway\Secrets;
use Faoxima\Payments\Gateways\CustomGateway\Store;
use PDO;
use RuntimeException;
use Throwable;

final class PaymentConnectorRequest
{
    private const PAGE = 'payment_connector.php';
    private const FLASH = 'payment_connector_notice';

    public static function handle(PDO $pdo): array
    {
        $view = [
            'available' => false,
            'connectors' => [],
            'editId' => 0,
            'form' => Connector::blankForm(),
            'errors' => [],
            'notice' => '',
            'check' => null,
            'keyState' => Secrets::mask(''),
            'secretState' => Secrets::mask(''),
            'callbackUrl' => '',
            'capabilities' => null,
            'showForm' => false,
            'secretStore' => Secrets::available(),
        ];
        if (!Store::ensureSchema($pdo)) {
            $view['errors'][] = 'جدول‌های درگاه پرداخت آماده نیستند. دسترسی ساخت جدول در دیتابیس را بررسی کنید.';
            return $view;
        }
        $view['available'] = true;
        $flash = $_SESSION[self::FLASH] ?? '';
        unset($_SESSION[self::FLASH]);
        if (is_string($flash) && $flash !== '') {
            $view['notice'] = $flash;
        }

        $editId = (int) ($_POST['edit_id'] ?? $_GET['edit'] ?? 0);
        $existing = $editId > 0 ? Store::gateway($pdo, $editId) : null;
        if ($existing !== null && !Connector::isRow($existing)) {
            $view['errors'][] = 'این مورد یک درگاه سفارشی API است؛ آن را از صفحهٔ «درگاه سفارشی API» ویرایش کنید.';
            $existing = null;
        } elseif ($editId > 0 && $existing === null) {
            $view['errors'][] = 'کانکتور موردنظر پیدا نشد.';
        }
        $view['editId'] = $existing !== null ? (int) $existing['id'] : 0;
        if ($existing !== null) {
            $definition = Store::definition($existing) ?? [];
            $secrets = Store::secrets($existing);
            $view['form'] = Connector::formFromDefinition($definition);
            $view['keyState'] = Secrets::mask((string) ($secrets['credential'] ?? ''));
            $view['secretState'] = Secrets::mask((string) ($secrets['webhook_secret'] ?? ''));
            $view['callbackUrl'] = Checkout::webhookUrl((string) $existing['gateway_key']);
            $view['capabilities'] = is_array($definition['connector']['capabilities'] ?? null) ? $definition['connector']['capabilities'] : null;
            $view['showForm'] = true;
        }

        $intent = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_string($_POST['intent'] ?? null) ? $_POST['intent'] : '';
        if ($intent !== '') {
            self::post($pdo, $intent, $existing, $view);
        } elseif (isset($_GET['new'])) {
            $view['showForm'] = true;
        }
        $view['connectors'] = self::listing($pdo);
        return $view;
    }

    private static function post(PDO $pdo, string $intent, ?array $existing, array &$view): void
    {
        $view['showForm'] = true;
        if ($intent === 'enable' || $intent === 'disable') {
            self::changeStatus($pdo, $intent, $existing, $view);
            return;
        }
        if ($intent !== 'save' && $intent !== 'check') {
            $view['errors'][] = 'درخواست نامعتبر است.';
            return;
        }
        $form = Connector::form(is_array($_POST['c'] ?? null) ? $_POST['c'] : []);
        if ($existing !== null) {
            $form['gateway_key'] = (string) $existing['gateway_key'];
        }
        $view['form'] = $form;
        $apiKey = is_string($_POST['api_key'] ?? null) ? trim($_POST['api_key']) : '';
        $signingSecret = is_string($_POST['webhook_secret'] ?? null) ? trim($_POST['webhook_secret']) : '';
        if ($apiKey !== '' && !Secrets::validCredential($apiKey)) {
            $view['errors'][] = 'کلید API کانکتور باید بدون فاصله و حداکثر ۵۰۰ نویسهٔ انگلیسی باشد.';
            return;
        }
        if ($signingSecret !== '' && !Secrets::validSigningSecret($signingSecret)) {
            $view['errors'][] = 'رمز امضای اعلان‌ها باید ۸ تا ۵۰۰ نویسهٔ انگلیسی باشد.';
            return;
        }
        $saved = $existing !== null ? Store::secrets($existing) : [];
        $credential = $apiKey !== '' ? $apiKey : (string) ($saved['credential'] ?? '');
        if ($credential === '') {
            $view['errors'][] = 'کلید API کانکتور را وارد کنید. این کلید فقط روی سرور و به‌صورت رمزشده ذخیره می‌شود.';
            return;
        }
        $probe = Connector::probe($form['url'], $credential);
        $view['check'] = $probe;
        $storedDefinition = $existing !== null ? Store::definition($existing) : null;
        $sameTarget = $storedDefinition !== null && $apiKey === '' && (string) ($storedDefinition['connector']['url'] ?? '') === $form['url'];
        if ($sameTarget) {
            Store::recordCheck($pdo, (int) $existing['id'], !empty($probe['ok']), (string) $probe['message']);
        }
        if ($intent === 'check') {
            if (!empty($probe['ok']) && $sameTarget && is_array($view['capabilities'])) {
                $changed = Connector::differences($view['capabilities'], (array) $probe['capabilities']);
                if ($changed !== []) {
                    $view['errors'][] = 'قابلیت‌های اعلام‌شدهٔ کانکتور تغییر کرده است (' . implode('، ', $changed) . '). برای اعمال روی پرداخت‌های جدید، فرم را دوباره ذخیره کنید.';
                }
            }
            return;
        }
        if (empty($probe['ok'])) {
            $view['errors'][] = 'تنظیمات ذخیره نشد؛ ذخیره فقط پس از اتصال موفق به کانکتور انجام می‌شود.';
            return;
        }
        $built = Connector::build($form, (array) $probe['capabilities']);
        if ($built['definition'] === null) {
            $view['errors'] = array_merge($view['errors'], $built['errors']);
            return;
        }
        $definition = $built['definition'];
        $webhookSecret = $signingSecret !== '' ? $signingSecret : (string) ($saved['webhook_secret'] ?? '');
        if (!empty($definition['webhook']['enabled']) && $webhookSecret === '') {
            $view['errors'][] = 'برای اعلان وضعیت، رمز امضای مشترک را وارد کنید؛ همین رمز باید در تنظیمات کانکتور هم ثبت شود.';
            return;
        }
        if (!Secrets::available()) {
            $view['errors'][] = 'ذخیرهٔ امن کلیدها روی این سرور در دسترس نیست (افزونهٔ OpenSSL یا کلید رمزنگاری). چیزی ذخیره نشد.';
            return;
        }
        if ($existing === null && Store::gatewayByKey($pdo, (string) $definition['gateway_key']) !== null) {
            $view['errors'][] = 'این شناسهٔ ثابت قبلاً برای درگاه یا کانکتور دیگری استفاده شده است.';
            return;
        }
        try {
            $id = Store::saveGateway($pdo, $existing !== null ? (int) $existing['id'] : null, $definition, [
                'credential' => $apiKey !== '' ? $apiKey : null,
                'webhook_secret' => $signingSecret !== '' ? $signingSecret : null,
            ]);
            Store::recordCheck($pdo, $id, true, (string) $probe['message']);
        } catch (RuntimeException $e) {
            $messages = [
                'gateway_key_changed' => 'شناسهٔ ثابت کانکتور پس از ذخیره قابل تغییر نیست.',
                'secret_store_unavailable' => 'رمزنگاری کلیدها ممکن نشد و تنظیمات ذخیره نشد.',
                'gateway_missing' => 'کانکتور موردنظر پیدا نشد.',
            ];
            $view['errors'][] = $messages[$e->getMessage()] ?? 'ذخیرهٔ تنظیمات ممکن نشد.';
            return;
        } catch (Throwable $e) {
            error_log('[payment-connector] save: ' . get_class($e));
            $view['errors'][] = 'ذخیرهٔ تنظیمات ممکن نشد. گزارش PHP همین درخواست را بررسی کنید.';
            return;
        }
        $_SESSION[self::FLASH] = $existing === null
            ? 'کانکتور به‌صورت پیش‌نویس ذخیره شد و هنوز به مشتری نمایش داده نمی‌شود. یک پرداخت آزمایشی انجام دهید و سپس آن را فعال کنید.'
            : 'تغییرات ذخیره شد. پرداخت‌های در جریان با همان تنظیمات زمان ساخت خود پیگیری می‌شوند.';
        header('Location: ' . self::PAGE . '?edit=' . $id, true, 303);
        exit;
    }

    private static function changeStatus(PDO $pdo, string $intent, ?array $existing, array &$view): void
    {
        if ($existing === null) {
            $view['errors'][] = 'ابتدا کانکتور را ذخیره کنید.';
            return;
        }
        $id = (int) $existing['id'];
        if ($intent === 'disable') {
            Store::setStatus($pdo, $id, 'disabled');
            $_SESSION[self::FLASH] = 'کانکتور غیرفعال شد و در پرداخت‌های جدید نمایش داده نمی‌شود. پرداخت‌های قبلی همچنان پیگیری و تکمیل می‌شوند.';
            header('Location: ' . self::PAGE . '?edit=' . $id, true, 303);
            exit;
        }
        $definition = Store::definition($existing);
        $secrets = Store::secrets($existing);
        $problems = [];
        if (!Connector::is($definition) || Definition::check($definition)['definition'] === null) {
            $problems[] = 'تنظیمات ذخیره‌شده معتبر نیست؛ فرم را دوباره ذخیره کنید.';
        }
        if ((string) ($secrets['credential'] ?? '') === '') {
            $problems[] = 'کلید API کانکتور روی این سرور قابل بازکردن نیست؛ آن را دوباره وارد و ذخیره کنید.';
        }
        if (is_array($definition) && !empty($definition['webhook']['enabled']) && (string) ($secrets['webhook_secret'] ?? '') === '') {
            $problems[] = 'برای اعلان وضعیت، رمز امضا را وارد و ذخیره کنید.';
        }
        if (Checkout::baseUrl() === '') {
            $problems[] = 'دامنهٔ ربات در config.php تنظیم نشده است؛ آدرس بازگشت و اعلان ساخته نمی‌شود.';
        }
        if (empty($_POST['confirm_sandbox'])) {
            $problems[] = 'تأیید کنید که یک پرداخت آزمایشی کامل و تأیید خودکار آن را بررسی کرده‌اید.';
        }
        if ($problems === [] && is_array($definition)) {
            $probe = Connector::probe((string) $definition['connector']['url'], (string) $secrets['credential']);
            Store::recordCheck($pdo, $id, !empty($probe['ok']), (string) $probe['message']);
            if (empty($probe['ok'])) {
                $problems[] = 'تست اتصال پیش از فعال‌سازی ناموفق بود: ' . $probe['message'];
            } elseif (($changed = Connector::differences((array) ($definition['connector']['capabilities'] ?? []), (array) $probe['capabilities'])) !== []) {
                $problems[] = 'قابلیت‌های کانکتور از آخرین ذخیره تغییر کرده است (' . implode('، ', $changed) . '). فرم را دوباره ذخیره کنید.';
            }
        }
        if ($problems !== []) {
            $view['errors'] = $problems;
            return;
        }
        Store::setStatus($pdo, $id, 'enabled');
        $_SESSION[self::FLASH] = 'کانکتور فعال شد و در ربات و مینی‌اپ برای مبالغ و کاربردهای انتخاب‌شده نمایش داده می‌شود.';
        header('Location: ' . self::PAGE . '?edit=' . $id, true, 303);
        exit;
    }

    private static function listing(PDO $pdo): array
    {
        $rows = [];
        foreach (Store::gateways($pdo) as $row) {
            $definition = Store::definition($row);
            if (!Connector::is($definition)) {
                continue;
            }
            $capabilities = (array) ($definition['connector']['capabilities'] ?? []);
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['display_name'],
                'key' => (string) $row['gateway_key'],
                'status' => (string) $row['status'],
                'mode' => (string) ($definition['mode'] ?? 'live'),
                'url' => (string) ($definition['connector']['url'] ?? ''),
                'provider' => (string) ($capabilities['provider'] ?? ''),
                'notifications' => !empty($definition['webhook']['enabled']),
                'currency' => (string) ($definition['amount']['currency'] ?? ''),
                'last_check_at' => (int) $row['last_check_at'],
                'last_check_ok' => $row['last_check_ok'] === null ? null : (int) $row['last_check_ok'] === 1,
                'last_check_message' => (string) $row['last_check_message'],
            ];
        }
        return $rows;
    }
}
