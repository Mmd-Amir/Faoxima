<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

final class TelegramPresentation
{
    public const MESSAGE_LIMIT = 2500;
    public const LABEL_LIMIT = 64;
    private const EXPANDED_MESSAGE_LIMIT = 3900;

    public const COLORS = [
        '' => 'پیش‌فرض',
        'none' => 'بدون رنگ',
        'primary' => 'آبی',
        'success' => 'سبز',
        'danger' => 'قرمز',
    ];

    public const BUTTONS = [
        'pay_link' => '💳 پرداخت',
        'check_status' => '🔄 بررسی وضعیت پرداخت',
    ];

    public const MESSAGE_EXAMPLE = "💳 پرداخت با {gateway}\n\n🛒 کد پیگیری: {order_id}\n💸 مبلغ: {amount} تومان\n\n🔗 برای پرداخت روی دکمهٔ زیر بزنید و در صفحهٔ درگاه پرداخت را کامل کنید. اطلاعات کارت را فقط در صفحهٔ درگاه وارد کنید.\n⏰ اعتبار لینک: حدود {minutes} دقیقه";

    public static function validate(array $input): array
    {
        $settings = [];
        $errors = [];
        foreach (array_keys(self::BUTTONS) as $role) {
            $button = $input[$role] ?? [];
            if (!is_array($button)) {
                $errors[] = 'تنظیمات دکمه نامعتبر است.';
                continue;
            }
            $label = $button['label'] ?? '';
            $color = $button['color'] ?? '';
            $label = is_string($label) ? trim($label) : null;
            if ($label === null || !mb_check_encoding($label, 'UTF-8')
                || mb_strlen($label) > self::LABEL_LIMIT || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $label)) {
                $errors[] = 'متن هر دکمه باید تک‌خطی و حداکثر ' . self::LABEL_LIMIT . ' نویسه باشد.';
            } elseif ($label !== '') {
                $settings[$role]['label'] = $label;
            }
            if (!is_string($color) || !array_key_exists($color, self::COLORS)) {
                $errors[] = 'رنگ دکمه نامعتبر است.';
            } elseif ($color !== '') {
                $settings[$role]['color'] = $color;
            }
        }
        $message = $input['message'] ?? '';
        $message = is_string($message) ? trim(str_replace(["\r\n", "\r"], "\n", $message)) : null;
        if ($message === null || !mb_check_encoding($message, 'UTF-8') || mb_strlen($message) > self::MESSAGE_LIMIT
            || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $message)) {
            $errors[] = 'متن پیام باید معتبر و حداکثر ' . self::MESSAGE_LIMIT . ' نویسه باشد.';
        } elseif ($message !== '') {
            $settings['message'] = $message;
            $expanded = strtr($message, [
                '{gateway}' => str_repeat('x', 120),
                '{order_id}' => str_repeat('x', 64),
                '{amount}' => str_repeat('x', 27),
                '{minutes}' => str_repeat('x', 4),
            ]);
            if (strlen(mb_convert_encoding($expanded, 'UTF-16LE', 'UTF-8')) / 2 > self::EXPANDED_MESSAGE_LIMIT) {
                $errors[] = 'متن پیام پس از جایگزینی متغیرها ممکن است از محدودیت تلگرام بیشتر شود. متن را کوتاه‌تر کنید.';
            }
        }
        return [$settings, array_values(array_unique($errors))];
    }

    public static function message(array $settings, array $variables, string $default): string
    {
        if (!isset($settings['message'])) {
            return $default;
        }
        return htmlspecialchars(strtr($settings['message'], $variables), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function button(array $settings, string $role, array $button): array
    {
        $button = \rx_payment_button('customgw', $role, $button);
        $button['text'] = $settings[$role]['label'] ?? $button['text'];
        if (isset($settings[$role]['color'])) {
            $button['style'] = $settings[$role]['color'];
            $button['_rxpref'] = true;
        }
        return $button;
    }
}
