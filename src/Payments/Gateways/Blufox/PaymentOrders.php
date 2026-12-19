<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;
use Throwable;

final class PaymentOrders
{
    public static function available($runtimePdo): bool
    {
        return Settings::enabled($runtimePdo) && Settings::accountReady(Settings::account($runtimePdo)) && self::syncHealthy($runtimePdo);
    }

    public static function unavailableReason($runtimePdo): ?string
    {
        if (!Settings::enabled($runtimePdo) || !Settings::accountReady(Settings::account($runtimePdo))) {
            return 'disabled';
        }
        return self::syncHealthy($runtimePdo) ? null : 'paused';
    }

    public static function syncHealthy($runtimePdo): bool
    {
        $state = Settings::state($runtimePdo);
        if ($state['last_sync_ok_at'] <= 0 || time() - $state['last_sync_ok_at'] > Settings::SYNC_STALE_SECONDS) {
            return false;
        }
        return $state['last_sync_error'] === '' || $state['last_sync_error_at'] < $state['last_sync_ok_at'];
    }

    public static function lockName(string $userId): string
    {
        return 'faoxima_payment_init_' . $userId . '_blufox';
    }

    public static function create($runtimePdo, string $userId, int $amount, string $invoiceKey, array $context = []): array
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null) {
            return ['ok' => false, 'reason' => 'db_error'];
        }
        $blocked = self::unavailableReason($pdo);
        if ($blocked !== null) {
            return ['ok' => false, 'reason' => $blocked];
        }
        [$min, $max] = Settings::amountRange($pdo);
        if ($amount < $min || $amount > $max) {
            return ['ok' => false, 'reason' => 'amount_out_of_range', 'min' => $min, 'max' => $max];
        }
        $account = Settings::account($pdo);
        if (!\Faoxima\Payments\Receipts\CardDestination::ensureSchema($pdo)) {
            return ['ok' => false, 'reason' => 'db_error'];
        }
        $destination = \Faoxima\Payments\Receipts\CardDestination::encode('direct', [[
            'cardnumber' => $account['card_number'],
            'namecard' => $account['card_holder'],
        ]]);
        if ($destination === null) {
            return ['ok' => false, 'reason' => 'db_error'];
        }
        try {
            $orderId = bin2hex(random_bytes(5));
        } catch (Throwable $e) {
            return ['ok' => false, 'reason' => 'db_error'];
        }
        [$feeMin, $feeMax] = Settings::feeRange($pdo);
        $prep = \Faoxima\Payments\Receipts\ReceiptOrders::prepare($pdo, $orderId, $userId, $amount, [
            'scope' => $account['scope'],
            'lifetime_sec' => Settings::lifetimeMinutes($pdo) * 60,
            'receipt_delay_sec' => Settings::receiptDelayMinutes($pdo) * 60,
            'fee_min' => $feeMin,
            'fee_max' => $feeMax,
        ]);
        if (empty($prep['ok'])) {
            return $prep;
        }
        $cols = ['id_user', 'id_order', 'time', 'price', 'payment_Status', 'Payment_Method', 'id_invoice', 'card_destination'];
        $params = [$userId, $orderId, date('Y/m/d H:i:s'), $amount, 'Unpaid', Settings::METHOD, $invoiceKey, $destination];
        if (isset($context['source']) && $context['source'] !== '') {
            $cols[] = 'source';
            $params[] = (string) $context['source'];
        }
        if ((int) ($context['charge_bonus'] ?? 0) > 0) {
            $cols[] = 'charge_bonus';
            $params[] = (int) $context['charge_bonus'];
        }
        if (trim((string) ($context['discount_code'] ?? '')) !== '') {
            $cols[] = 'discount_code';
            $params[] = (string) $context['discount_code'];
            $cols[] = 'discount_amount';
            $params[] = (string) ($context['discount_amount'] ?? 0);
            $cols[] = 'price_before_discount';
            $params[] = (string) ($context['price_before_discount'] ?? 0);
        }
        try {
            $stmt = $pdo->prepare('INSERT INTO Payment_report (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
            $inserted = $stmt->execute($params) && $stmt->rowCount() === 1;
        } catch (Throwable $e) {
            Settings::log('REPORT_INSERT_FAILED', $e->getMessage(), ['id_order' => $orderId]);
            $inserted = false;
        }
        if (!$inserted) {
            \Faoxima\Payments\Receipts\ReceiptOrders::abandon($pdo, $orderId);
            return ['ok' => false, 'reason' => 'db_error'];
        }
        if (trim((string) ($context['checkout_id'] ?? '')) !== '') {
            \Faoxima\Orders\Checkout\Checkout::attachPayment($pdo, (string) $context['checkout_id'], $orderId, Settings::METHOD);
        }
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCache('Payment_report');
        }
        return ['ok' => true, 'order_id' => $orderId];
    }

    public static function report($runtimePdo, string $orderId): ?array
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $orderId)) {
            return null;
        }
        try {
            $stmt = $pdo->prepare("SELECT * FROM Payment_report WHERE id_order = ? AND Payment_Method = 'blufox' ORDER BY id ASC LIMIT 1");
            $stmt->execute([$orderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function findOpenForUser($runtimePdo, string $userId, string $invoiceKey, int $amount): ?array
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null || !\Faoxima\Payments\Receipts\Settings::hasSchema($pdo)) {
            return null;
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT pr.* FROM Payment_report pr JOIN card_sms_payment csp ON csp.id_order = pr.id_order
                  WHERE pr.id_user = ? AND pr.Payment_Method = 'blufox' AND pr.payment_Status = 'Unpaid'
                    AND pr.id_invoice = ? AND pr.price = ? AND COALESCE(pr.direct_payment_done, 0) = 0
                    AND csp.state = 'open' AND csp.deposit_id IS NULL AND csp.expires_at > ?
                  ORDER BY pr.id DESC LIMIT 1"
            );
            $stmt->execute([$userId, $invoiceKey, $amount, time() + 120]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function destination(array $report): array
    {
        $saved = json_decode((string) ($report['card_destination'] ?? ''), true);
        $card = is_array($saved) && is_array($saved['cards'][0] ?? null) ? $saved['cards'][0] : [];
        $number = preg_replace('/\D+/', '', (string) ($card['number'] ?? ''));
        return ['number' => $number, 'name' => (string) ($card['name'] ?? '')];
    }

    public static function view($runtimePdo, array $report): array
    {
        $orderId = (string) $report['id_order'];
        $csp = \Faoxima\Payments\Receipts\ReceiptOrders::get($runtimePdo, $orderId);
        $now = time();
        $status = (string) ($report['payment_Status'] ?? '');
        $done = (int) ($report['direct_payment_done'] ?? 0) === 1;
        $cspState = $csp !== null ? (string) $csp['state'] : '';
        $disabled = ($csp['resolution_note'] ?? null) === \Faoxima\Payments\Receipts\ReceiptOrders::GATEWAY_DISABLED;
        $expiresAt = $csp !== null ? (int) $csp['expires_at'] : 0;
        if ($done || $status === 'paid' || in_array($cspState, ['approved', 'credited'], true)) {
            $phase = 'paid';
        } elseif ($disabled) {
            $phase = 'canceled';
        } elseif (in_array($status, ['processing', 'reconciling'], true) || $cspState === 'matched') {
            $phase = 'confirming';
        } elseif ($cspState === 'review' || $status === 'manual_review') {
            $phase = 'under_review';
        } elseif ($status === 'expire') {
            $phase = 'expired';
        } elseif ($status === 'cancelled') {
            $phase = 'canceled';
        } elseif ($status === 'reject') {
            $phase = 'rejected';
        } elseif ($csp === null) {
            $phase = 'expired';
        } elseif (in_array($status, ['waiting', 'pending'], true)) {
            $phase = 'receipt_review';
        } elseif ($now < $expiresAt) {
            $phase = 'awaiting_payment';
        } else {
            $phase = 'deadline_check';
        }
        $dest = self::destination($report);
        $payableRial = $csp !== null ? (int) $csp['payable_rial'] : (int) $report['price'] * 10;
        $statusKeys = [
            'deadline_check' => 'status_deadline',
            'confirming' => 'status_confirming',
            'under_review' => 'status_under_review',
            'receipt_review' => 'status_receipt_review',
            'paid' => 'status_paid',
            'expired' => 'status_expired',
            'canceled' => 'status_canceled',
            'rejected' => 'status_rejected',
        ];
        $marker = trim((string) ($report['dec_not_confirmed'] ?? ''));
        $canCancel = $phase === 'awaiting_payment' && $csp !== null && $csp['deposit_id'] === null && $marker === '';
        $receiptAfter = $csp !== null ? (int) $csp['receipt_after'] : 0;
        $receiptEnabled = $phase === 'awaiting_payment' && $status === 'Unpaid' && $marker === '' && $csp !== null && $csp['deposit_id'] === null
            && Settings::receiptEnabled($runtimePdo);
        $receiptClock = $receiptAfter > 0 ? \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_clock($receiptAfter) : '';
        $labels = [
            'check' => Messages::plain('btn_check'),
            'receipt' => Messages::plain('btn_receipt'),
            'receipt_later' => Messages::plain('btn_receipt_later', ['receipt_after' => $receiptClock]),
            'cancel' => Messages::plain('btn_cancel'),
            'copy_amount' => Messages::plain('btn_copy_amount'),
            'copy_card' => Messages::plain('btn_copy_card'),
        ];
        return [
            'order_id' => $orderId,
            'tracking_code' => $orderId,
            'phase' => $phase,
            'gateway_title' => Settings::displayName($runtimePdo),
            'bank_name' => 'بلو بانک',
            'request_amount' => (int) ($csp !== null ? $csp['principal_toman'] : $report['price']),
            'fee_toman' => $csp !== null ? (int) $csp['fee_toman'] : 0,
            'payable_toman' => $csp !== null ? (int) $csp['payable_toman'] : (int) $report['price'],
            'payable_rial' => $payableRial,
            'amount_copy_value' => (string) $payableRial,
            'card_number' => $phase === 'awaiting_payment' ? $dest['number'] : '',
            'card_number_display' => $phase === 'awaiting_payment' ? Settings::formatCard($dest['number']) : '',
            'card_copy_value' => $phase === 'awaiting_payment' ? $dest['number'] : '',
            'card_name' => $dest['name'],
            'card_complete' => strlen($dest['number']) === 16,
            'created_at' => $csp !== null ? (int) $csp['created_at'] : 0,
            'deadline_at' => $expiresAt,
            'now' => $now,
            'remaining_sec' => max(0, $expiresAt - $now),
            'can_cancel' => $canCancel,
            'receipt' => [
                'enabled' => $receiptEnabled,
                'available' => $receiptEnabled && $now >= $receiptAfter && $now < $expiresAt,
                'available_at' => $receiptAfter,
                'available_clock' => $receiptClock,
                'submitted' => trim((string) ($report['card_photo_file_id'] ?? '')) !== '' || $marker === 'receipt-submitted',
            ],
            'messages' => [
                'status' => $disabled && $phase === 'canceled'
                    ? \Faoxima\Payments\Receipts\ReceiptOrders::GATEWAY_DISABLED_MESSAGE
                    : ($phase === 'awaiting_payment' ? Messages::plain('instructions') : Messages::plain($statusKeys[$phase] ?? 'status_expired')),
                'amount_warning' => Messages::plain('amount_warning'),
                'card_only_warning' => Messages::plain('card_only_warning'),
                'receipt_hint' => $receiptEnabled ? Messages::plain('receipt_hint', ['receipt_after' => $receiptClock]) : '',
                'cancel_confirm' => Messages::plain('cancel_confirm', ['order_id' => $orderId]),
            ],
            'labels' => $labels,
            'button_styles' => self::buttonStyles($labels),
        ];
    }

    private static function buttonStyles(array $labels): array
    {
        if (!function_exists('processKeyboardStyles')) {
            return [];
        }
        $buttons = [];
        foreach (['copy_card' => 'copy_card', 'copy_amount' => 'copy_amount', 'check_status' => 'check', 'send_receipt' => 'receipt', 'cancel_transaction' => 'cancel'] as $role => $label) {
            $buttons[] = rx_payment_button(Settings::METHOD, $role, ['text' => $labels[$label], 'callback_data' => $role]);
        }
        $keyboard = processKeyboardStyles(['inline_keyboard' => [$buttons]]);
        $styles = [];
        foreach ($keyboard['inline_keyboard'][0] as $button) {
            $styles[$button['callback_data']] = $button['style'] ?? 'none';
        }
        return $styles;
    }

    public static function cancel($runtimePdo, string $orderId, string $userId, bool $keepCheckout = false): array
    {
        $pdo = Settings::pdo($runtimePdo);
        $report = self::report($pdo, $orderId);
        if ($pdo === null || $report === null || (string) $report['id_user'] !== $userId) {
            return ['ok' => false, 'reason' => 'not_found', 'message' => Messages::plain('not_found')];
        }
        $res = \Faoxima\Payments\Receipts\Cancellation::cancelAbandonedCardPayment($pdo, $orderId, $userId, 'user_cancel', [
            'status' => 'cancelled',
            'methods' => [Settings::METHOD],
            'preserve_invoice_key' => $keepCheckout ? (string) $report['id_invoice'] : '',
        ]);
        if (empty($res['ok'])) {
            $reason = (string) ($res['reason'] ?? 'error');
            $message = Messages::plain($reason === 'verify_locked' ? 'cancel_locked' : 'cancel_unavailable');
            return ['ok' => false, 'reason' => $reason, 'message' => $message];
        }
        if (!$keepCheckout && method_exists(\Faoxima\Orders\Checkout\CheckoutRuntime::class, 'rx_ck_release_for_order')) {
            try {
                \Faoxima\Orders\Checkout\CheckoutRuntime::rx_ck_release_for_order($orderId, 'cancelled', 'payment_reset');
            } catch (Throwable $e) {
            }
        }
        return ['ok' => true, 'reason' => 'cancelled', 'message' => Messages::plain('cancel_done')];
    }

    public static function botText(array $v): string
    {
        if ($v['phase'] === 'awaiting_payment') {
            $receiptHint = !empty($v['receipt']['enabled'])
                ? Messages::html('receipt_hint', ['receipt_after' => (string) $v['receipt']['available_clock']])
                : '';
            return Messages::layout('invoice', [
                'bank_name' => (string) $v['bank_name'],
                'card_number' => (string) $v['card_number'],
                'card_holder' => (string) $v['card_name'],
                'payable_rial' => (string) $v['payable_rial'],
                'payable' => number_format((int) $v['payable_toman']),
                'order_amount' => number_format((int) $v['request_amount']),
                'fee' => number_format((int) $v['fee_toman']),
                'deadline' => \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_clock((int) $v['deadline_at']),
                'minutes' => (string) (int) ceil($v['remaining_sec'] / 60),
                'order_id' => (string) $v['tracking_code'],
            ], [
                'instructions' => Messages::html('instructions'),
                'amount_warning' => Messages::html('amount_warning'),
                'card_only_warning' => Messages::html('card_only_warning'),
                'receipt_hint' => $receiptHint,
            ]);
        }
        return Messages::layout('status_view', [
            'payable' => number_format((int) $v['payable_toman']),
            'order_id' => (string) $v['tracking_code'],
        ], [
            'status' => htmlspecialchars((string) $v['messages']['status'], ENT_QUOTES, 'UTF-8'),
        ]);
    }

    public static function botKeyboard(array $v): string
    {
        $buttons = [];
        if ($v['phase'] === 'awaiting_payment') {
            $card = (string) $v['card_copy_value'];
            if (preg_match('/\A[0-9]{16}\z/', $card)) {
                $buttons['copy_card'] = rx_payment_button(Settings::METHOD, 'copy_card', ['text' => $v['labels']['copy_card'], 'copy_text' => ['text' => $card]]);
            }
            $amount = (string) $v['amount_copy_value'];
            if (preg_match('/\A[1-9][0-9]*\z/', $amount)) {
                $buttons['copy_amount'] = rx_payment_button(Settings::METHOD, 'copy_amount', ['text' => $v['labels']['copy_amount'], 'copy_text' => ['text' => $amount]]);
            }
        }
        if (!in_array($v['phase'], ['paid', 'expired', 'canceled', 'rejected'], true)) {
            $buttons['check_status'] = rx_payment_button('blufox', 'check_status', ['text' => (string) $v['labels']['check'], 'callback_data' => 'bfx_chk_' . $v['order_id']]);
        }
        if (!empty($v['receipt']['enabled'])) {
            $label = !empty($v['receipt']['available']) ? $v['labels']['receipt'] : $v['labels']['receipt_later'];
            $buttons['send_receipt'] = rx_payment_button('blufox', 'send_receipt', ['text' => (string) $label, 'callback_data' => 'bfx_rcpt_' . $v['order_id']]);
        }
        if (!empty($v['can_cancel'])) {
            $buttons['cancel_transaction'] = rx_payment_button('blufox', 'cancel_transaction', ['text' => (string) $v['labels']['cancel'], 'callback_data' => 'bfx_cancel_' . $v['order_id']]);
        }
        $rows = \Faoxima\Telegram\Keyboard\ButtonLayouts::arrange('blufox_page', $buttons, [['copy_card', 'copy_amount'], ['check_status'], ['send_receipt'], ['cancel_transaction']]);
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }

    public static function notifyExpired(PDO $pdo, string $orderId, string $userId): void
    {
        if (!function_exists('sendmessage')) {
            return;
        }
        try {
            sendmessage($userId, Messages::html('expired_notice', ['order_id' => $orderId]), null, 'HTML');
        } catch (Throwable $e) {
        }
    }
}
