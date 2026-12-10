<?php

namespace Faoxima\Telegram\Keyboard;

final class CheckoutKeyboard
{
    public static function choice(array $preview, callable $button, callable $text): string
    {
        $id = (string) $preview['checkout_id'];
        $buttons = [];
        if (!empty($preview['can_use_wallet'])) {
            $buttons['ck_use_wallet'] = $button('ck_use_wallet', $text('dyn_ck_btn_use_wallet', '💼 استفاده از کیف پول'), 'ckw_pick_' . $id . '_use');
        }
        $buttons['ck_pay_external'] = $button('ck_pay_external', $text('dyn_ck_btn_no_wallet', '💳 پرداخت بدون کیف پول'), 'ckw_pick_' . $id . '_none');
        $buttons['ck_cancel'] = $button('ck_cancel', $text('dyn_ck_btn_cancel', '❌ لغو خرید'), 'ckw_cancel_' . $id);
        $rows = ButtonLayouts::arrange('checkout_choice', $buttons, [['ck_use_wallet'], ['ck_pay_external'], ['ck_cancel']]);
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }

    public static function summary(string $checkoutId, callable $button, callable $text): string
    {
        return json_encode(['inline_keyboard' => ButtonLayouts::arrange('checkout_summary', [
            'ck_confirm' => $button('ck_confirm', $text('dyn_ck_btn_confirm', '✅ تایید و ادامه'), 'ckw_ok_' . $checkoutId),
            'ck_change' => $button('ck_change', $text('dyn_ck_btn_change', '↩️ تغییر انتخاب'), 'ckw_menu_' . $checkoutId),
            'ck_cancel' => $button('ck_cancel', $text('dyn_ck_btn_cancel', '❌ لغو خرید'), 'ckw_cancel_' . $checkoutId),
        ], [['ck_confirm'], ['ck_change'], ['ck_cancel']])], JSON_UNESCAPED_UNICODE);
    }
}
