<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;
use Throwable;

final class BotRuntime
{
    public static function createReason(string $reason, array $res): string
    {
        if ($reason === 'amount_out_of_range') {
            return Messages::html('error_amount_range', [
                'min' => number_format((int) ($res['min'] ?? 0)),
                'max' => number_format((int) ($res['max'] ?? 0)),
            ]);
        }
        $known = ['disabled' => 'error_disabled', 'paused' => 'error_paused', 'exhausted' => 'error_exhausted', 'busy' => 'error_busy'];
        return Messages::html($known[$reason] ?? 'error_failed');
    }

    public static function startInvoice(PDO $pdo, $fromId, array $user, int $chargeBonus, $keyboard): ?string
    {
        $userId = (string) $fromId;
        $amount = (int) ($user['Processing_value'] ?? 0);
        $invoiceKey = (string) ($user['Processing_value_tow'] ?? '') . '|' . (string) ($user['Processing_value_one'] ?? '');
        $lock = PaymentOrders::lockName($userId);
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $stmt->execute([$lock]);
            if ((int) $stmt->fetchColumn() !== 1) {
                sendmessage($fromId, self::createReason('busy', []), null, 'HTML');
                return null;
            }
        } catch (Throwable $e) {
            sendmessage($fromId, self::createReason('error', []), $keyboard, 'HTML');
            return null;
        }
        try {
            $existing = PaymentOrders::findOpenForUser($pdo, $userId, $invoiceKey, $amount);
            if ($existing !== null) {
                \Faoxima\Telegram\Support\OpenInvoiceNotice::show($pdo, $fromId, 0, $existing, 'blufox', \Faoxima\Telegram\Support\OpenInvoiceNotice::context($user));
                return null;
            }
            $chargeParts = explode('|', (string) ($user['Processing_value_four'] ?? ''));
            $chargeCode = ($chargeParts[0] ?? '') === 'chg' ? (string) ($chargeParts[2] ?? '') : '';
            $checkout = method_exists(\Faoxima\Orders\Checkout\CheckoutRuntime::class, 'rx_ck_find_for_key') ? \Faoxima\Orders\Checkout\Checkout::findForKey($pdo, $fromId, $invoiceKey) : null;
            $res = PaymentOrders::create($pdo, $userId, $amount, $invoiceKey, [
                'checkout_id' => (string) ($checkout['checkout_id'] ?? ''),
                'charge_bonus' => $chargeBonus,
                'discount_code' => $chargeCode,
                'discount_amount' => $chargeCode !== '' ? $chargeBonus : 0,
                'price_before_discount' => $chargeCode !== '' ? (float) ($chargeParts[3] ?? 0) : 0,
            ]);
            if (empty($res['ok'])) {
                $reason = (string) ($res['reason'] ?? 'error');
                if ($reason === 'active_exists' && is_array($res['active'] ?? null)) {
                    $activeReport = PaymentOrders::report($pdo, (string) $res['active']['id_order']);
                    if ($activeReport !== null) {
                        \Faoxima\Telegram\Support\OpenInvoiceNotice::show($pdo, $fromId, 0, $activeReport, 'blufox', \Faoxima\Telegram\Support\OpenInvoiceNotice::context($user));
                        return null;
                    }
                    sendmessage($fromId, \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_bot_pending_message(), null, 'HTML');
                    return null;
                }
                sendmessage($fromId, self::createReason($reason, $res), $keyboard, 'HTML');
                return null;
            }
            $orderId = (string) $res['order_id'];
            $report = PaymentOrders::report($pdo, $orderId);
            if ($report === null) {
                sendmessage($fromId, self::createReason('error', []), $keyboard, 'HTML');
                return null;
            }
            self::sendView($fromId, PaymentOrders::view($pdo, $report), $orderId);
            return $orderId;
        } finally {
            try {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
            } catch (Throwable $e) {
            }
        }
    }

    public static function sendView($chatId, array $view, string $orderId): void
    {
        $messageId = sendmessage($chatId, PaymentOrders::botText($view), PaymentOrders::botKeyboard($view), 'HTML');
        if (method_exists(\Faoxima\Payments\Settlement\PendingInvoices::class, 'updatePaymentMessageId')) {
            \Faoxima\Payments\Settlement\PendingInvoices::updatePaymentMessageId($messageId, $orderId);
        }
    }

    public static function handleCallback(PDO $pdo, $fromId, $messageId, $callbackQueryId, string $datain): void
    {
        if (!preg_match('/^bfx_(view|chk|cancel|cny|rcpt)_([A-Za-z0-9_\-]{1,64})$/', $datain, $m)) {
            return;
        }
        $answered = false;
        $answer = static function (string $text, bool $alert = false) use ($callbackQueryId, &$answered): void {
            if ($answered) {
                return;
            }
            $answered = true;
            if (!empty($callbackQueryId)) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callbackQueryId, 'text' => $text, 'show_alert' => $alert]);
            }
        };
        $report = PaymentOrders::report($pdo, $m[2]);
        if ($report === null || (string) $report['id_user'] !== (string) $fromId) {
            $answer(Messages::plain('not_found'), true);
            return;
        }
        if ($m[1] === 'cancel') {
            $view = PaymentOrders::view($pdo, $report);
            if (empty($view['can_cancel'])) {
                $answer(Messages::plain('cancel_unavailable'), true);
                return;
            }
            $buttons = [
                'cancel_confirm_approve' => rx_payment_button('blufox', 'cancel_confirm_approve', ['text' => Messages::plain('btn_cancel_confirm'), 'callback_data' => 'bfx_cny_' . $m[2]]),
                'cancel_confirm_back' => rx_payment_button('blufox', 'cancel_confirm_back', ['text' => Messages::plain('btn_cancel_back'), 'callback_data' => 'bfx_view_' . $m[2]]),
            ];
            $rows = \Faoxima\Telegram\Keyboard\ButtonLayouts::arrange('blufox_cancel_confirm', $buttons, [['cancel_confirm_approve'], ['cancel_confirm_back']]);
            $keyboard = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
            $answer('');
            Editmessagetext($fromId, $messageId, Messages::html('cancel_confirm', ['order_id' => $m[2]]), $keyboard, 'HTML');
            return;
        }
        if ($m[1] === 'cny') {
            $res = \Faoxima\Payments\Settlement\InvoiceActions::cancel($pdo, $GLOBALS['setting'] ?? null, (string) $fromId, $m[2]);
            if ($res['kind'] === 'cancelled') {
                self::leaveReceiptStep((string) $fromId, $m[2]);
            }
            $answer((string) $res['message'], $res['kind'] !== 'cancelled');
            $fresh = PaymentOrders::report($pdo, $m[2]) ?? $report;
            $view = PaymentOrders::view($pdo, $fresh);
            Editmessagetext($fromId, $messageId, PaymentOrders::botText($view), PaymentOrders::botKeyboard($view), 'HTML');
            return;
        }
        if ($m[1] === 'chk') {
            $res = LiveCheck::check($pdo, $m[2], (string) $fromId, static function () use ($answer): void {
                $answer(Messages::plain('check_running'));
            });
            if (!is_array($res['view'] ?? null)) {
                $answer((string) $res['message'], true);
                return;
            }
            $answer((string) $res['message'], in_array($res['outcome'], ['rate_limited', 'busy'], true));
            $text = PaymentOrders::botText($res['view']) . "\n\n" . Messages::html('check_footer', [
                'checked_at' => \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_clock((int) $res['checked_at'], true),
            ], [
                'message' => htmlspecialchars((string) $res['message'], ENT_QUOTES, 'UTF-8'),
            ]);
            Editmessagetext($fromId, $messageId, $text, PaymentOrders::botKeyboard($res['view']), 'HTML');
            return;
        }
        if ($m[1] === 'rcpt') {
            self::askReceipt($pdo, $fromId, $m[2], $report, $answer);
            return;
        }
        $view = PaymentOrders::view($pdo, $report);
        $answer('');
        Editmessagetext($fromId, $messageId, PaymentOrders::botText($view), PaymentOrders::botKeyboard($view), 'HTML');
    }

    private static function askReceipt(PDO $pdo, $fromId, string $orderId, array $report, callable $answer): void
    {
        $gate = \Faoxima\Payments\Receipts\ReceiptOrders::receiptGate($pdo, $orderId);
        if (empty($gate['ok'])) {
            $answer((string) $gate['message'], true);
            return;
        }
        if ((string) ($report['payment_Status'] ?? '') !== 'Unpaid' || trim((string) ($report['dec_not_confirmed'] ?? '')) !== '') {
            $answer(Messages::plain('gate_submitted'), true);
            return;
        }
        $answer('');
        \Faoxima\Core\Database\Db::update('user', 'Processing_value', $orderId, 'id', $fromId);
        \Faoxima\Telegram\Navigation\Steps::step('cart_to_cart_user', $fromId);
        sendmessage($fromId, Messages::html('receipt_ask', ['order_id' => $orderId]), $GLOBALS['backuser'] ?? null, 'HTML');
    }

    private static function pendingItems($userId): array
    {
        global $pdo;
        if (!($pdo instanceof PDO)) {
            return [];
        }
        $stmt = $pdo->prepare("SELECT * FROM Payment_report WHERE id_user = ? AND Payment_Method = 'blufox' AND payment_Status IN ('Unpaid','processing','reconciling') ORDER BY id DESC LIMIT 5");
        $stmt->execute([(string) $userId]);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $report) {
            $item = PaymentOrders::view($pdo, $report);
            if (!in_array($item['phase'] ?? '', ['paid', 'expired', 'canceled', 'rejected'], true)) {
                $items[] = [$report, $item];
            }
        }
        return $items;
    }

    public static function blufoxUserHasPending($userId): bool
    {
        try {
            return !empty(self::pendingItems($userId));
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function blufoxBotListMerge($userId, array $view): array
    {
        global $pdo;
        if (!($pdo instanceof PDO)) {
            return $view;
        }
        try {
            $items = self::pendingItems($userId);
            if (empty($items)) {
                return $view;
            }
            $keyboard = json_decode((string) ($view['keyboard'] ?? ''), true);
            $rows = is_array($keyboard['inline_keyboard'] ?? null) ? $keyboard['inline_keyboard'] : [];
            if (!empty($rows) && ($rows[count($rows) - 1][0]['callback_data'] ?? '') === 'account') {
                array_pop($rows);
            }
            $text = str_replace(\Faoxima\Telegram\Support\MessageTemplates::get('payment_pending_list_empty_note'), '', (string) ($view['text'] ?? ''));
            foreach ($items as [$report, $item]) {
                $orderId = (string) $report['id_order'];
                $label = mb_substr((string) $item['gateway_title'], 0, 16) . ' · '
                    . number_format((int) $item['request_amount']) . ' تومان · ' . mb_substr($orderId, -12);
                $rows[] = [rx_payment_button('blufox', 'list_view', ['text' => $label, 'callback_data' => 'bfx_view_' . $orderId])];
            }
            $rows[] = [rx_payment_button('blufox', 'back_account', ['text' => \Faoxima\Telegram\Support\MessageTemplates::plain('payment_btn_back'), 'callback_data' => 'account'])];
            return ['text' => $text, 'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
        } catch (Throwable $e) {
            error_log('[blufox_pending_list] ' . $e->getMessage());
            return $view;
        }
    }

    private static function leaveReceiptStep(string $userId, string $orderId): void
    {
        $user = \Faoxima\Core\Database\Db::select('user', '*', 'id', $userId, 'select', ['cache' => false]);
        if (is_array($user) && (string) ($user['step'] ?? '') === 'cart_to_cart_user' && (string) ($user['Processing_value'] ?? '') === $orderId) {
            \Faoxima\Telegram\Navigation\Steps::step('home', $userId);
        }
    }
}
