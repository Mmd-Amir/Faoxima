<?php

namespace Faoxima\Admin\Web\Pages;

final class TrustChannelRequestHelpers
{
    public static function faoxima_trust_toggle_on($cur, $on, $off) {
    if ($cur === null) return false;
    if ((string)$cur === (string)$on)  return true;
    if ((string)$cur === (string)$off) return false;
    return in_array(strtolower(trim((string)$cur)), ['1','on','true','yes'], true);
}

    public static function faoxima_trust_destination_normalize(string $raw): array
    {
        $value = preg_replace('/^[\s\x{200B}-\x{200F}\x{202A}-\x{202E}\x{FEFF}]+|[\s\x{200B}-\x{200F}\x{202A}-\x{202E}\x{FEFF}]+$/u', '', $raw);
        if (!is_string($value)) {
            return self::faoxima_trust_destination_fail('مقصد نامعتبر است. نمونه‌های مجاز: @my_reports ، -123456789 یا -1001234567890.');
        }
        if ($value === '') {
            return ['ok' => true, 'value' => '', 'error' => ''];
        }
        if (preg_match('~(?:^|[\s/])(?:https?://|tg://|(?:t|telegram)\.(?:me|dog)/)|joinchat/|^\+|/\+~i', $value)) {
            return self::faoxima_trust_destination_fail('لینک دعوت یا نشانی وب پذیرفته نمی‌شود؛ نام کاربری عمومی را با @ یا شناسهٔ عددی گروه یا کانال را وارد کنید.');
        }
        if (preg_match('/^\d+$/', $value)) {
            return self::faoxima_trust_destination_fail('شناسهٔ مثبت متعلق به یک کاربر است؛ شناسهٔ گروه یا کانال با علامت منفی شروع می‌شود، مثل -1001234567890.');
        }
        if (preg_match('/^@[A-Za-z][A-Za-z0-9_]{4,31}$/', $value)
            || preg_match('/^-[1-9][0-9]{0,11}$/', $value)
            || preg_match('/^-100[1-9][0-9]{0,12}$/', $value)) {
            return ['ok' => true, 'value' => $value, 'error' => ''];
        }
        return self::faoxima_trust_destination_fail('مقصد نامعتبر است. نمونه‌های مجاز: @my_reports ، -123456789 یا -1001234567890 (فقط ارقام انگلیسی و بدون فاصله).');
    }

    private static function faoxima_trust_destination_fail(string $error): array
    {
        return ['ok' => false, 'value' => '', 'error' => $error];
    }
}
