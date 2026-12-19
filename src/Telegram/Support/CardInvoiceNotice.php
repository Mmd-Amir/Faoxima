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
        } else {
            $buttons['resume'] = ['text' => MessageTemplates::plain('payment_open_status_btn'), 'callback_data' => 'payinv:view:' . $invoice['order_id'], '_rxsk' => 'pay_resume'];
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

    public static function handleCallback(string $action, string $orderId, $chatId, $messageId, $callbackQueryId, array $user, string $context = ''): void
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

        $invoice = CardInvoiceState::find($pdo, $chatId, $orderId);
        if ($action === 'back' || ($action === 'drop' && !empty($invoice['cancellable']))) {
            self::answer($callbackQueryId);
            if ($action === 'back' && $invoice !== null) {
                self::show($chatId, $messageId, $invoice);
            } elseif ($action === 'drop') {
                self::deliver($chatId, $messageId, MessageTemplates::get('payment_open_confirm_deposit'), [
                    [['text' => MessageTemplates::plain('payment_btn_cancel_confirm_yes'), 'callback_data' => 'ccyes_' . $orderId . ':' . OpenInvoiceNotice::context($user)]],
                    [['text' => MessageTemplates::plain('payment_btn_back'), 'callback_data' => 'ccback_' . $orderId]],
                ]);
            } else {
                self::deliver($chatId, $messageId, MessageTemplates::get('payment_open_finalized'), []);
            }
            return;
        }
        if ($action !== 'yes') {
            self::answer($callbackQueryId, MessageTemplates::plain($invoice === null ? 'payment_open_finalized' : 'payment_open_cancel_review'), true);
            return;
        }
        if ($invoice === null) {
            self::answer($callbackQueryId, MessageTemplates::plain('payment_open_finalized'), true);
            return;
        }
        $result = \Faoxima\Payments\Settlement\InvoiceActions::cancel($pdo, $GLOBALS['setting'] ?? null, (string) $chatId, $orderId);
        if ($result['kind'] !== 'cancelled') {
            \Faoxima\Telegram\Feedback\Reactions::rejected();
            self::answer($callbackQueryId, $result['message'], true);
            if (!self::showOrder($chatId, $messageId, $orderId)) {
                self::deliver($chatId, $messageId, htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), [[
                    ['text' => MessageTemplates::plain('payment_open_status_btn'), 'callback_data' => 'payinv:view:' . $orderId],
                ]]);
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
        if ($step === 'get_step_payment' && hash_equals(OpenInvoiceNotice::context($user), $context)) {
            $rows[] = [['text' => MessageTemplates::plain('payment_card_btn_invoice_new'), 'callback_data' => 'payretry:cart_to_offline:' . OpenInvoiceNotice::context($user)]];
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
