<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

use PDO;

final class Activation
{
    public static function problems(PDO $pdo, array $gateway): array
    {
        $definition = Store::definition($gateway);
        $secrets = Store::secrets($gateway);
        $problems = [];
        if ($definition === null || Definition::check($definition)['definition'] === null) {
            $problems[] = 'تنظیمات ذخیره‌شده معتبر نیست؛ فرم درگاه را دوباره ذخیره کنید.';
        }
        if (!Secrets::validCredential((string) ($secrets['credential'] ?? ''))) {
            $problems[] = 'کلید API را دوباره در پنل وب وارد و ذخیره کنید.';
        }
        if (($definition['auth']['type'] ?? '') === 'dual_header' && !Secrets::validCredential((string) ($secrets['second_credential'] ?? ''))) {
            $problems[] = 'اعتبارنامهٔ هدر دوم را در پنل وب وارد و ذخیره کنید.';
        }
        if (!empty($definition['webhook']['enabled']) && ($definition['webhook']['scheme'] ?? '') !== 'none'
            && !Secrets::validSigningSecret((string) ($secrets['webhook_secret'] ?? ''))) {
            $problems[] = 'رمز امضای وب‌هوک را در پنل وب وارد و ذخیره کنید.';
        }
        if (Checkout::baseUrl() === '') {
            $problems[] = 'دامنهٔ ربات در تنظیمات فاکسیما وارد نشده است.';
        }
        if ($problems !== [] || !Connector::is($definition)) {
            return $problems;
        }

        $connector = $definition['connector'];
        $probe = Connector::probe((string) $connector['url'], (string) $secrets['credential']);
        Store::recordCheck($pdo, (int) $gateway['id'], !empty($probe['ok']), (string) $probe['message']);
        if (empty($probe['ok'])) {
            return ['تست اتصال کانکتور ناموفق بود. ' . $probe['message']];
        }
        $changed = Connector::differences((array) ($connector['capabilities'] ?? []), (array) $probe['capabilities']);
        return $changed === [] ? [] : ['قابلیت‌های کانکتور تغییر کرده است. فرم کانکتور را دوباره ذخیره کنید.'];
    }

    public static function confirmation(array $gateway): string
    {
        return !empty((Store::definition($gateway) ?? [])['requires_delivery_report'])
            ? 'با فعال‌سازی، ثبت تحویل سفارش را دستی در درگاه انجام می‌دهید.'
            : 'پیش از فعال‌سازی، ساخت و تأیید پرداخت و رد وب‌هوک نامعتبر را بررسی کنید.';
    }
}
