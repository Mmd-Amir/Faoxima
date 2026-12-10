<?php

namespace Faoxima\Telegram\Support;

use Faoxima\Payments\Receipts\CardInvoiceState;
use Faoxima\Payments\Receipts\ReceiptRuntime;
use Throwable;

final class CardInvoiceNotice
{
    public static function show($chatId, $messageId, array $invoice): void
    {
        $key = 'payment_card_invoice_' . $invoice['state'];
        if ($invoice['state'] === CardInvoiceState::OPEN && !$invoice['receipt']) {
            $key = 'payment_card_invoice_open_auto';
        }
        $text = MessageTemplates::get('payment_card_invoice_notice', [
            'order_id' => $invoice['order_id'],
            'amount' => number_format($invoice['amount']),
        ], [
            'message' => MessageTemplates::get($key),
        ]);
        if ($invoice['csp'] !== null && $invoice['resumable']) {
            $text .= "\n" . MessageTemplates::get('payment_card_invoice_deadline', [
                'expires_at' => ReceiptRuntime::rx_sbv_clock((int) $invoice['csp']['expires_at']),
            ]);
        }
        $buttons = [];
        if ($invoice['resumable']) {
            $label = $invoice['receipt'] ? 'payment_card_btn_invoice_continue' : 'payment_forapp_btn_resume_previous';
            $buttons['resume'] = ['text' => MessageTemplates::plain($label), 'callback_data' => 'ccresume_' . $invoice['order_id'], '_rxsk' => 'pay_resume'];
        }
        if ($invoice['cancellable']) {
            $buttons['cancel'] = ReceiptRuntime::rx_sbv_cancel_button(MessageTemplates::plain('payment_card_btn_invoice_cancel'), $invoice['order_id'], 'pay_cancel_previous', 'ccdrop_');
        }
        $rows = \Faoxima\Telegram\Keyboard\ButtonLayouts::arrange('card_invoice_notice', $buttons, [['resume'], ['cancel']]);
        self::deliver($chatId, $messageId, $text, $rows);
    }

    public static function showOrder($chatId, $messageId, string $orderId): bool
    {
        global $pdo;
        $invoice = CardInvoiceState::find($pdo, $chatId, $orderId);
        if ($invoice === null) {
            return false;
        }
        self::show($chatId, $messageId, $invoice);
        return true;
    }

    public static function onStart($chatId): void
    {
        global $pdo;
        try {
            $invoice = CardInvoiceState::find($pdo, $chatId);
            if ($invoice !== null) {
                self::show($chatId, 0, $invoice);
            }
        } catch (Throwable $e) {
            if (function_exists('rx_log_event')) {
                rx_log_event('CARD_INVOICE_START_NOTICE_FAILED', $e->getMessage(), ['id_user' => (string) $chatId]);
            }
        }
    }

    public static function handleCallback(string $action, string $orderId, $chatId, $messageId, $callbackQueryId, array $user): void
    {
        global $pdo;
        if ($action === 'resume') {
            if (ReceiptRuntime::rx_sbv_bot_resume($chatId, $orderId, $user)) {
                self::answer($callbackQueryId);
                deletemessage($chatId, $messageId);
                return;
            }
            if (self::showOrder($chatId, $messageId, $orderId)) {
                self::answer($callbackQueryId);
                return;
            }
            self::answer($callbackQueryId, MessageTemplates::plain('payment_forapp_resume_unavailable_alert'), true);
            return;
        }

        $result = CardInvoiceState::cancel($pdo, $chatId, $orderId);
        if (!$result['ok']) {
            \Faoxima\Telegram\Feedback\Reactions::rejected();
            if ($result['code'] === 'not_active') {
                $text = MessageTemplates::plain('payment_forapp_cancel_not_active');
                self::answer($callbackQueryId, $text, true);
                self::deliver($chatId, $messageId, MessageTemplates::get('payment_forapp_cancel_not_active'), []);
                return;
            }
            self::answer($callbackQueryId, MessageTemplates::plain('payment_forapp_cancel_not_cancellable'), true);
            if ($result['invoice'] !== null) {
                self::show($chatId, $messageId, $result['invoice']);
            }
            return;
        }

        self::answer($callbackQueryId, MessageTemplates::plain('payment_card_invoice_cancel_done_alert'));
        $step = (string) ($user['step'] ?? '');
        if (in_array($step, ['card_select_step', 'card_photo_step', 'card_last4_step', 'cart_to_cart_user'], true)
            && (string) ($user['Processing_value'] ?? '') === $orderId) {
            \Faoxima\Telegram\Navigation\Steps::step('home', $chatId);
        }
        $rows = [];
        if ($step === 'get_step_payment') {
            $rows[] = [['text' => MessageTemplates::plain('payment_card_btn_invoice_new'), 'callback_data' => 'cart_to_offline']];
        }
        self::deliver($chatId, $messageId, MessageTemplates::get('payment_card_invoice_cancelled', ['order_id' => $orderId]), $rows);
    }

    private static function answer($callbackQueryId, string $text = '', bool $alert = false): void
    {
        $payload = ['callback_query_id' => $callbackQueryId, 'cache_time' => 0];
        if ($text !== '') {
            $payload['text'] = $text;
            $payload['show_alert'] = $alert;
        }
        telegram('answerCallbackQuery', $payload);
    }

    private static function deliver($chatId, $messageId, string $text, array $rows): void
    {
        $keyboard = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
        if ((int) $messageId > 0 && function_exists('Editmessagetext')) {
            $edited = Editmessagetext($chatId, $messageId, $text, $keyboard, 'HTML');
            if (is_array($edited) && !empty($edited['ok'])) {
                return;
            }
        }
        sendmessage($chatId, $text, $rows === [] ? null : $keyboard, 'HTML');
    }
}
