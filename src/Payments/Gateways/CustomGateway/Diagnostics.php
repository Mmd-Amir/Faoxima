<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

final class Diagnostics
{
    public static function connection(array $definition, array $secrets): array
    {
        if (empty($definition['operations']['check']['enabled'])) {
            return ['ok' => false, 'available' => false, 'message' => 'برای این درگاه مسیر خواندنی تست اتصال تعریف نشده است. درستی تنظیمات را فقط با یک پرداخت آزمایشی در sandbox درگاه بررسی کنید.'];
        }
        $origin = ($definition['mode'] ?? 'live') === 'test' ? (string) $definition['test_api_origin'] : (string) $definition['api_origin'];
        if (($definition['auth']['type'] ?? '') !== 'body' && (string) ($secrets['credential'] ?? '') === '') {
            return ['ok' => false, 'available' => true, 'message' => 'کلید API را وارد کنید تا تست اتصال انجام شود.'];
        }
        $request = Mapper::request($definition, 'check', [], $secrets);
        if ($request === null) {
            return ['ok' => false, 'available' => true, 'message' => 'ساخت درخواست تست اتصال ممکن نشد. کلید و مسیر را بررسی کنید.'];
        }
        $response = Http::request($origin, 'GET', $request['path'], $request['headers'], null, 10000, true);
        $status = (int) $response['status'];
        if (!$response['ok']) {
            $messages = [
                'dns_failed' => 'نام دامنهٔ API پیدا نشد.',
                'blocked_destination' => 'دامنهٔ API به نشانی خصوصی یا محلی اشاره می‌کند و مسدود است.',
                'timeout' => 'درگاه در زمان مجاز پاسخ نداد.',
                'response_too_large' => 'پاسخ درگاه بیش از اندازهٔ مجاز بود.',
            ];
            return ['ok' => false, 'available' => true, 'message' => $messages[(string) $response['error']] ?? 'اتصال HTTPS به API درگاه برقرار نشد. گواهی TLS و دسترسی عمومی دامنه را بررسی کنید.'];
        }
        if ($status === 401 || $status === 403) {
            return ['ok' => false, 'available' => true, 'message' => 'درگاه کلید API را نپذیرفت (HTTP ' . $status . ').'];
        }
        if ($status < 200 || $status >= 300) {
            return ['ok' => false, 'available' => true, 'message' => 'مسیر تست اتصال پاسخ موفق نداد (HTTP ' . $status . ').'];
        }
        $note = ($definition['auth']['type'] ?? '') === 'body' ? ' این تست بدون کلید اجرا شد و فقط دسترسی به دامنه را نشان می‌دهد.' : '';
        return ['ok' => true, 'available' => true, 'message' => 'مسیر خواندنی درگاه پاسخ داد (HTTP ' . $status . ').' . $note . ' این نتیجه درستی ساخت و تأیید پرداخت را ثابت نمی‌کند؛ یک پرداخت آزمایشی در sandbox انجام دهید.'];
    }
}
