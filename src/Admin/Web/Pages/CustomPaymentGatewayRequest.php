<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Payments\Gateways\CustomGateway\Checkout;
use Faoxima\Payments\Gateways\CustomGateway\Connector;
use Faoxima\Payments\Gateways\CustomGateway\Definition;
use Faoxima\Payments\Gateways\CustomGateway\Diagnostics;
use Faoxima\Payments\Gateways\CustomGateway\Secrets;
use Faoxima\Payments\Gateways\CustomGateway\Store;
use Faoxima\Payments\Gateways\CustomGateway\Templates;
use PDO;
use RuntimeException;
use Throwable;

final class CustomPaymentGatewayRequest
{
    public static function handle(PDO $pdo): array
    {
        $view = [
            'available' => false,
            'gateways' => [],
            'editId' => 0,
            'settings' => Templates::blank(),
            'errors' => [],
            'notice' => '',
            'check' => null,
            'credentialState' => Secrets::mask(''),
            'secondCredentialState' => Secrets::mask(''),
            'secretState' => Secrets::mask(''),
            'webhookUrl' => '',
            'showForm' => false,
            'importNotice' => false,
            'secretStore' => Secrets::available(),
        ];
        if (!Store::ensureSchema($pdo)) {
            $view['errors'][] = 'جدول‌های درگاه سفارشی آماده نیستند. دسترسی ساخت جدول در دیتابیس را بررسی کنید.';
            return $view;
        }
        $view['available'] = true;
        $flash = $_SESSION['custom_gateway_notice'] ?? '';
        unset($_SESSION['custom_gateway_notice']);
        if (is_string($flash) && $flash !== '') {
            $view['notice'] = $flash;
        }

        $editId = (int) ($_POST['edit_id'] ?? $_GET['edit'] ?? 0);
        $existing = $editId > 0 ? Store::gateway($pdo, $editId) : null;
        if ($existing !== null && Connector::isRow($existing)) {
            $view['errors'][] = 'این مورد یک کانکتور پرداخت است؛ آن را از صفحهٔ «کانکتور پرداخت» ویرایش کنید.';
            $existing = null;
            $editId = 0;
        } elseif ($editId > 0 && $existing === null) {
            $view['errors'][] = 'درگاه موردنظر برای ویرایش پیدا نشد.';
            $editId = 0;
        }
        $view['editId'] = $editId;
        if ($existing !== null) {
            $saved = Store::definition($existing);
            $secrets = Store::secrets($existing);
            $view['settings'] = $saved ?? $view['settings'];
            $view['credentialState'] = Secrets::mask((string) ($secrets['credential'] ?? ''));
            $view['secondCredentialState'] = Secrets::mask((string) ($secrets['second_credential'] ?? ''));
            $view['secretState'] = Secrets::mask((string) ($secrets['webhook_secret'] ?? ''));
            $view['webhookUrl'] = Checkout::webhookUrl((string) $existing['gateway_key']);
            $view['showForm'] = true;
        }

        $intent = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_string($_POST['intent'] ?? null) ? $_POST['intent'] : '';
        if ($existing !== null) {
            $view['telegram'] = CustomGatewayTelegramRequest::handle($pdo, $existing, $intent, 'custom_payment_gateway.php');
        }
        if ($intent === CustomGatewayTelegramRequest::INTENT) {
            if ($existing === null) {
                $view['errors'][] = 'درگاه را پیش از تنظیم پیام تلگرام ثبت کنید.';
            }
        } elseif ($intent === '') {
            self::loadTemplate($pdo, $view);
        } else {
            self::post($pdo, $intent, $existing, $view);
        }
        $view['gateways'] = self::listing($pdo);
        return $view;
    }

    private static function loadTemplate(PDO $pdo, array &$view): void
    {
        if (isset($_GET['new'])) {
            $view['showForm'] = true;
            return;
        }
        $template = is_string($_GET['template'] ?? null) ? $_GET['template'] : '';
        if ($template === '') {
            return;
        }
        $view['editId'] = 0;
        $view['credentialState'] = Secrets::mask('');
        $view['secondCredentialState'] = Secrets::mask('');
        $view['secretState'] = Secrets::mask('');
        $view['webhookUrl'] = '';
        $view['showForm'] = true;
        if ($template === 'example') {
            $view['settings'] = Templates::example();
            $view['notice'] = 'قالب نمونهٔ فرضی بارگذاری شد. این قالب فقط برای آشنایی است و به هیچ درگاه واقعی وصل نمی‌شود.';
            return;
        }
        $source = ctype_digit($template) ? Store::gateway($pdo, (int) $template) : null;
        $definition = $source !== null ? Store::definition($source) : null;
        if ($definition === null || Connector::is($definition)) {
            $view['errors'][] = 'قالب انتخاب‌شده پیدا نشد.';
            return;
        }
        $definition['name'] = '';
        $definition['gateway_key'] = '';
        $view['settings'] = $definition;
        $view['notice'] = 'تنظیمات «' . (string) $source['display_name'] . '» به‌عنوان قالب بارگذاری شد. نام، شناسهٔ ثابت و کلیدهای حساب جدید را وارد کنید.';
    }

    private static function post(PDO $pdo, string $intent, ?array $existing, array &$view): void
    {
        $input = is_array($_POST['s'] ?? null) ? $_POST['s'] : [];
        $view['showForm'] = true;
        if ($intent === 'import') {
            $parsed = Definition::parseImport(is_string($_POST['import_json'] ?? null) ? $_POST['import_json'] : '');
            if ($parsed['settings'] === null) {
                $view['errors'] = $parsed['errors'];
                return;
            }
            $view['settings'] = $parsed['settings'];
            $view['importNotice'] = true;
            $view['errors'] = $parsed['errors'];
            $view['notice'] = $parsed['errors'] === []
                ? 'فایل در فرم قرار گرفت و هنوز ذخیره نشده است. مقادیر را بررسی کنید، کلید API و رمز وب‌هوک را خودتان وارد کنید و سپس «ذخیره به‌عنوان پیش‌نویس» را بزنید.'
                : 'فایل در فرم قرار گرفت، اما موارد زیر باید پیش از ذخیره اصلاح شوند. هیچ تنظیمی ذخیره نشده است.';
            return;
        }
        if ($intent === 'enable' || $intent === 'disable') {
            self::changeStatus($pdo, $intent, $existing, $view);
            return;
        }
        $result = Definition::check($input);
        $view['settings'] = $result['draft'];
        if ($intent === 'export') {
            self::export($result['draft']);
            return;
        }
        if ($result['definition'] === null) {
            $view['errors'] = $result['errors'];
            return;
        }
        $definition = $result['definition'];
        $savedSecrets = $existing !== null ? Store::secrets($existing) : [];
        $credential = is_string($_POST['credential'] ?? null) ? trim($_POST['credential']) : '';
        $second = is_string($_POST['second_credential'] ?? null) ? trim($_POST['second_credential']) : '';
        $webhookSecret = is_string($_POST['webhook_secret'] ?? null) ? trim($_POST['webhook_secret']) : '';
        if ($credential !== '' && !Secrets::validCredential($credential)) {
            $view['errors'][] = 'کلید API یا شناسهٔ پذیرنده باید بدون فاصله و حداکثر ۵۰۰ نویسهٔ انگلیسی باشد.';
            return;
        }
        $dualHeader = ($definition['auth']['type'] ?? '') === 'dual_header';
        if ($dualHeader && $second !== '' && !Secrets::validCredential($second)) {
            $view['errors'][] = 'اعتبارنامهٔ هدر دوم باید بدون فاصله و حداکثر ۵۰۰ نویسهٔ انگلیسی باشد.';
            return;
        }
        if ($webhookSecret !== '' && !Secrets::validSigningSecret($webhookSecret)) {
            $view['errors'][] = 'رمز امضای وب‌هوک باید ۸ تا ۵۰۰ نویسهٔ انگلیسی باشد.';
            return;
        }
        $secrets = [
            'credential' => $credential !== '' ? $credential : (string) ($savedSecrets['credential'] ?? ''),
            'second_credential' => $second !== '' ? $second : (string) ($savedSecrets['second_credential'] ?? ''),
            'webhook_secret' => $webhookSecret !== '' ? $webhookSecret : (string) ($savedSecrets['webhook_secret'] ?? ''),
        ];
        if ($dualHeader && $secrets['second_credential'] === '') {
            $view['errors'][] = 'اعتبارنامهٔ هدر دوم را در فرم وارد کنید.';
            return;
        }
        if ($intent === 'check') {
            $check = Diagnostics::connection($definition, $secrets);
            $view['check'] = $check;
            if ($existing !== null && Store::definition($existing) === $definition && $credential === '' && $second === '') {
                Store::recordCheck($pdo, (int) $existing['id'], !empty($check['ok']), (string) $check['message']);
            }
            return;
        }
        if ($intent !== 'save') {
            $view['errors'][] = 'درخواست نامعتبر است.';
            return;
        }
        if ($secrets['credential'] === '') {
            $view['errors'][] = 'کلید API یا شناسهٔ پذیرنده را وارد کنید. این مقدار فقط روی سرور و به‌صورت رمزشده ذخیره می‌شود.';
            return;
        }
        if (!Secrets::available()) {
            $view['errors'][] = 'ذخیرهٔ امن کلیدها روی این سرور در دسترس نیست (افزونهٔ OpenSSL یا کلید رمزنگاری). کلیدی ذخیره نشد.';
            return;
        }
        if ($existing === null && Store::gatewayByKey($pdo, (string) $definition['gateway_key']) !== null) {
            $view['errors'][] = 'این شناسهٔ ثابت قبلاً برای درگاه دیگری استفاده شده است.';
            return;
        }
        try {
            $id = Store::saveGateway($pdo, $existing !== null ? (int) $existing['id'] : null, $definition, [
                'credential' => $credential !== '' ? $credential : null,
                'second_credential' => $dualHeader && $second !== '' ? $second : null,
                'webhook_secret' => $webhookSecret !== '' ? $webhookSecret : null,
            ]);
        } catch (RuntimeException $e) {
            $messages = [
                'gateway_key_changed' => 'شناسهٔ ثابت درگاه پس از ذخیره قابل تغییر نیست. برای شناسهٔ جدید، از این درگاه به‌عنوان قالب استفاده کنید.',
                'secret_store_unavailable' => 'رمزنگاری کلیدها ممکن نشد و تنظیمات ذخیره نشد.',
                'gateway_missing' => 'درگاه موردنظر پیدا نشد.',
            ];
            $view['errors'][] = $messages[$e->getMessage()] ?? 'ذخیرهٔ تنظیمات ممکن نشد.';
            return;
        } catch (Throwable $e) {
            error_log('[custom-payment-gateway] save: ' . get_class($e));
            $view['errors'][] = 'ذخیرهٔ تنظیمات ممکن نشد. گزارش PHP همین درخواست را بررسی کنید.';
            return;
        }
        $_SESSION['custom_gateway_notice'] = $existing === null
            ? 'درگاه به‌صورت پیش‌نویس ذخیره شد و هنوز به مشتری نمایش داده نمی‌شود. وب‌هوک را در پنل درگاه ثبت کنید، در sandbox یک پرداخت آزمایشی انجام دهید و سپس درگاه را فعال کنید.'
            : 'تغییرات ذخیره شد. پرداخت‌های در جریان با همان تنظیمات و حساب زمان ساخت خود بررسی می‌شوند؛ تغییرات فقط برای پرداخت‌های جدید اعمال می‌شود.';
        header('Location: custom_payment_gateway.php?edit=' . $id, true, 303);
        exit;
    }

    private static function changeStatus(PDO $pdo, string $intent, ?array $existing, array &$view): void
    {
        if ($existing === null) {
            $view['errors'][] = 'ابتدا درگاه را ذخیره کنید.';
            return;
        }
        if ($intent === 'disable') {
            Store::setStatus($pdo, (int) $existing['id'], 'disabled');
            $_SESSION['custom_gateway_notice'] = 'درگاه غیرفعال شد و در پرداخت‌های جدید نمایش داده نمی‌شود. پرداخت‌های قبلی همچنان بررسی و تکمیل می‌شوند.';
            header('Location: custom_payment_gateway.php?edit=' . (int) $existing['id'], true, 303);
            exit;
        }
        $manualDelivery = !empty((Store::definition($existing) ?? [])['requires_delivery_report']);
        $problems = \Faoxima\Payments\Gateways\CustomGateway\Activation::problems($pdo, $existing);
        if ($manualDelivery && empty($_POST['confirm_manual_delivery'])) {
            $problems[] = 'برای فعال‌سازی، ثبت دستی تحویل در درگاه را تأیید کنید.';
        } elseif (!$manualDelivery && empty($_POST['confirm_sandbox'])) {
            $problems[] = 'تأیید کنید که پرداخت آزمایشی، تأیید خودکار و رد وب‌هوک نامعتبر را بررسی کرده‌اید.';
        }
        if ($problems !== []) {
            $view['errors'] = $problems;
            return;
        }
        if (!Store::setStatus($pdo, (int) $existing['id'], 'enabled', $existing)) {
            $view['errors'][] = 'وضعیت یا تنظیمات درگاه عوض شده است. صفحه را تازه کنید.';
            return;
        }
        $_SESSION['custom_gateway_notice'] = $manualDelivery
            ? 'درگاه برای کاربردهای انتخاب‌شده فعال شد. بعد از شارژ موفق کیف پول یا تحویل سرویس، تحویل را در درگاه ثبت کنید.'
            : 'درگاه فعال شد و در ربات و مینی‌اپ برای مبالغ و کاربردهای انتخاب‌شده نمایش داده می‌شود.';
        header('Location: custom_payment_gateway.php?edit=' . (int) $existing['id'], true, 303);
        exit;
    }

    private static function export(array $draft): void
    {
        $file = json_encode(Definition::export($draft), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($file)) {
            return;
        }
        $name = Definition::validKey((string) ($draft['gateway_key'] ?? '')) ? (string) $draft['gateway_key'] : 'custom-payment-gateway';
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '.faoxima.json"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $file . "\n";
        exit;
    }

    private static function listing(PDO $pdo): array
    {
        $rows = [];
        foreach (Store::gateways($pdo) as $row) {
            $definition = Store::definition($row);
            if (Connector::is($definition)) {
                continue;
            }
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['display_name'],
                'key' => (string) $row['gateway_key'],
                'status' => (string) $row['status'],
                'mode' => (string) ($definition['mode'] ?? 'live'),
                'capabilities' => $definition !== null ? Definition::capabilities($definition) : [],
                'last_check_at' => (int) $row['last_check_at'],
                'last_check_ok' => $row['last_check_ok'] === null ? null : (int) $row['last_check_ok'] === 1,
                'last_check_message' => (string) $row['last_check_message'],
            ];
        }
        return $rows;
    }
}
