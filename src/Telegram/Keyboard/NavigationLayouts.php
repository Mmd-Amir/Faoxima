<?php

namespace Faoxima\Telegram\Keyboard;

final class NavigationLayouts
{
    public static function onboarding($backLabel, array $styles, callable $style): array
    {
        $rules = $style(['text' => \Faoxima\Telegram\Support\MessageTemplates::plain('common_btn_accept_rules'), 'callback_data' => 'acceptrule'], 'rules_accept', $styles);
        return [
            json_encode(['inline_keyboard' => [[$rules]]]),
            json_encode([
                'keyboard' => ButtonLayouts::arrange('phone_request', [
                    'send_phone' => $style(['text' => \Faoxima\Telegram\Support\MessageTemplates::plain('common_btn_send_phone'), 'request_contact' => true], 'contact_phone', $styles),
                    'back' => $style(['text' => $backLabel, 'callback_data' => 'contact_back'], 'contact_back', $styles),
                ], [['send_phone'], ['back']]),
                'resize_keyboard' => true,
            ]),
        ];
    }

    public static function username($backLabel, array $accountStyles, array $navigationStyles, callable $style): array
    {
        $back = $style(['text' => $backLabel, 'callback_data' => 'backuser'], 'backuser', $accountStyles);
        $random = $style(['text' => '🎲 ساخت رندوم خودکار', 'callback_data' => 'gen_random_uname'], 'gen_random_uname', $navigationStyles);
        return [
            json_encode(['inline_keyboard' => [[$back]]]),
            json_encode(['inline_keyboard' => ButtonLayouts::arrange('username_prompt', ['random' => $random, 'back' => $back], [['random'], ['back']])]),
        ];
    }

    public static function customUsername($backAdminLabel, $backMenuLabel): string|false
    {
        return json_encode([
            'keyboard' => [
                [['text' => '🎲 ساخت رندوم خودکار']],
                [['text' => $backAdminLabel], ['text' => $backMenuLabel, 'callback_data' => 'adm_backmenu']],
            ],
            'resize_keyboard' => true,
            'input_field_placeholder' => 'متن دلخواه را وارد کنید یا روی دکمه ساخت رندوم بزنید',
        ]);
    }
}
