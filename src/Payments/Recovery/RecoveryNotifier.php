<?php

namespace Faoxima\Payments\Recovery;

use Faoxima\Core\Database\Db;
use Faoxima\Telegram\Support\MessageTemplates;
use PDO;
use Throwable;

final class RecoveryNotifier
{
    private const OPERATIONS = [
        'getconfigafterpay' => 'خرید سرویس',
        'getextenduser' => 'تمدید سرویس',
        'getextravolumeuser' => 'حجم اضافه',
        'getextratimeuser' => 'زمان اضافه',
        'wallet' => 'شارژ کیف پول',
    ];

    private const METHODS = [
        'cart to cart' => 'کارت به کارت',
        'arze digital offline' => 'ارز دیجیتال آفلاین',
        'abangateway' => 'آبان گیت وی',
        'residesh' => 'رسیدش',
        'dornapal' => 'درناپال',
        'wallet' => 'کیف پول',
        'customgw' => 'درگاه سفارشی API',
    ];

    private const ERRORS = [
        'buy_panel_read_failed' => 'پنل پیش از ساخت سرویس در دسترس نبود.',
        'buy_panel_exception' => 'پنل پس از ارسال درخواست ساخت سرویس پاسخ نداد.',
        'buy_result_unknown' => 'نتیجهٔ ساخت سرویس از پنل قابل تشخیص نبود.',
        'buy_result_unverifiable' => 'نتیجهٔ ساخت سرویس قابل تأیید نبود.',
        'jovad_creation_result_unknown' => 'نتیجهٔ ساخت سرویس از پنل قابل تشخیص نبود.',
        'manage_panel_unavailable' => 'اتصال به پنل برقرار نشد.',
        'panel_not_found' => 'پنل سرویس پیدا نشد.',
        'invoice_not_found' => 'فاکتور سفارش پیدا نشد.',
        'invoice_lookup_error' => 'خواندن فاکتور سفارش ناموفق بود.',
        'max_attempts_exceeded' => 'تلاش‌های خودکار به حداکثر رسید.',
        'recovery_attempts_exhausted' => 'تلاش‌های خودکار به حداکثر رسید.',
        'cron_window_elapsed' => 'مهلت پیگیری خودکار به پایان رسید.',
        'wallet_credit_failed' => 'شارژ کیف پول ثبت نشد.',
        'create_failed' => 'ساخت سرویس ناموفق بود و بازگشت وجه ثبت نشد.',
        '_panel_exception' => 'پنل پس از ارسال درخواست پاسخ نداد.',
        '_result_unknown' => 'نتیجهٔ عملیات از پنل قابل تشخیص نبود.',
        '_panel_read_failed' => 'پنل در دسترس نبود.',
        '_panel_state_ambiguous' => 'وضعیت سرویس در پنل با نتیجهٔ مورد انتظار قابل تطبیق نبود.',
        '_result_unverifiable' => 'نتیجهٔ عملیات قابل تأیید نبود.',
        'finalize_failed_after_panel_success' => 'عملیات در پنل انجام شد اما ثبت نهایی آن ناموفق بود.',
    ];

    public static function operationLabel(string $operation): string
    {
        return self::OPERATIONS[$operation] ?? self::OPERATIONS['wallet'];
    }

    public static function methodLabel(string $method): string
    {
        return self::METHODS[strtolower(trim($method))] ?? $method;
    }

    public static function errorLabel(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            return 'ثبت نشده';
        }
        foreach (self::ERRORS as $prefix => $label) {
            if (strpos($reason, $prefix) !== false) {
                return $label;
            }
        }
        return $reason;
    }

    public static function pendingTemplate(string $operation): string
    {
        if ($operation === 'getconfigafterpay') {
            return 'payment_recovery_purchase_pending';
        }
        if ($operation === 'getextenduser') {
            return 'payment_recovery_renewal_pending';
        }
        if ($operation === 'wallet') {
            return 'payment_recovery_topup_pending';
        }
        return 'payment_recovery_extension_pending';
    }

    public static function publicMessage(string $state, array $row, array $payment): string
    {
        $vars = ['order_id' => (string) $payment['id_order']];
        if ($state === 'pending') {
            return MessageTemplates::plain(self::pendingTemplate((string) $row['operation']), $vars);
        }
        if ($state === 'manual_review') {
            return MessageTemplates::plain('payment_recovery_manual_review', $vars);
        }
        if ($state === 'refunded' && (int) ($row['refund_amount'] ?? 0) > 0) {
            return MessageTemplates::plain('payment_recovery_refunded_wallet', $vars + ['amount' => \Faoxima\Core\Support\Formatting::rxFormatToman((int) $row['refund_amount'])]);
        }
        return '';
    }

    public static function customer(PDO $pdo, array $row, string $column, string $template, array $vars = []): bool
    {
        if (!function_exists('sendmessage') || !RecoveryStore::claimFlag($pdo, (int) $row['id'], $column)) {
            return false;
        }
        try {
            $result = sendmessage((string) $row['id_user'], MessageTemplates::get($template, $vars + ['order_id' => (string) $row['id_order']]), null, 'HTML');
            return is_array($result) && !empty($result['ok']);
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_CUSTOMER_NOTICE_FAILED', $e->getMessage(), ['id_order' => (string) $row['id_order']]);
            return false;
        }
    }

    public static function topicId(): int
    {
        $topic = Db::select('topicid', 'idreport', 'report', 'errorreport', 'select');
        return (int) ($topic['idreport'] ?? 0);
    }

    public static function reportChat(): string
    {
        $setting = Db::select('setting', '*');
        $chat = is_array($setting) ? trim((string) ($setting['Channel_Report'] ?? '')) : '';
        return $chat === '0' ? '' : $chat;
    }

    public static function alert(PDO $pdo, array $row, array $payment, string $note = ''): void
    {
        if (!function_exists('telegram')) {
            return;
        }
        try {
            if (!empty($row['alert_message_id'])) {
                self::editAlert($row, $payment, $note);
                return;
            }
            $chat = self::reportChat();
            if ($chat === '') {
                \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_ALERT_UNCONFIGURED', 'report chat is not configured', ['id_order' => (string) $row['id_order']]);
                return;
            }
            $claimedAt = RecoveryStore::claimAlert($pdo, (int) $row['id']);
            if ($claimedAt === null) {
                return;
            }
            $messageId = null;
            try {
                $topic = self::topicId();
                $params = [
                    'chat_id' => $chat,
                    'text' => self::content($pdo, $row, $payment, $note),
                    'parse_mode' => 'HTML',
                    'reply_markup' => self::keyboard($row, $payment),
                ];
                if ($topic > 0) {
                    $params['message_thread_id'] = $topic;
                }
                $sent = \Faoxima\Telegram\Support\Transport::rx_sendTopicReport($params, ['flow' => 'fulfillment_recovery', 'order_id' => (string) $row['id_order']]);
                if (is_array($sent) && !empty($sent['ok'])) {
                    $messageId = (int) ($sent['result']['message_id'] ?? 0);
                }
            } finally {
                RecoveryStore::storeAlert($pdo, (int) $row['id'], $claimedAt, $messageId !== null ? $chat : null, $messageId);
            }
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_ALERT_FAILED', $e->getMessage(), ['id_order' => (string) $row['id_order']]);
        }
    }

    public static function editAlert(array $row, array $payment, string $note = '', bool $confirm = false): void
    {
        if (empty($row['alert_message_id']) || !function_exists('telegram')) {
            return;
        }
        $pdo = RecoveryStore::pdo();
        if ($pdo === null) {
            return;
        }
        try {
            telegram('editMessageText', [
                'chat_id' => (string) $row['alert_chat_id'],
                'message_id' => (int) $row['alert_message_id'],
                'text' => self::content($pdo, $row, $payment, $note, $confirm),
                'parse_mode' => 'HTML',
                'reply_markup' => self::keyboard($row, $payment, $confirm),
            ]);
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_ALERT_EDIT_FAILED', $e->getMessage(), ['id_order' => (string) $row['id_order']]);
        }
    }

    public static function keyboard(array $row, array $payment, bool $confirm = false): string
    {
        if ((string) $row['state'] !== 'manual_review') {
            return json_encode(['inline_keyboard' => []]);
        }
        $id = (string) (int) $row['id'];
        if ($confirm) {
            $buttons = [
                ['text' => '✅ تأیید بازگشت وجه', 'callback_data' => 'pfr_confirm_' . $id],
                ['text' => 'انصراف', 'callback_data' => 'pfr_cancel_' . $id],
            ];
        } else {
            $buttons = [['text' => '🔎 بررسی وضعیت', 'callback_data' => 'pfr_check_' . $id]];
            if ((string) $row['operation'] !== 'wallet') {
                $buttons[] = ['text' => '💳 بازگشت وجه', 'callback_data' => 'pfr_refund_' . $id];
            }
        }
        return json_encode(['inline_keyboard' => [$buttons]], JSON_UNESCAPED_UNICODE);
    }

    public static function content(PDO $pdo, array $row, array $payment, string $note = '', bool $confirm = false): string
    {
        $esc = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $operation = (string) $row['operation'];
        $state = (string) $row['state'];
        if (str_starts_with($state, 'post_')) {
            $result = match ($state) {
                'post_refunded' => 'بازگشت وجه ثبت شد',
                'post_wallet_credit' => 'مبلغ به کیف پول اضافه شد',
                default => 'عملیات سفارش انجام شد',
            };
            $title = $result . ($row['next_attempt_at'] === null
                ? '؛ ثبت رسید یا کش‌بک نیاز به بررسی دارد.'
                : '؛ ثبت رسید یا کش‌بک در حال پیگیری است.');
        } elseif ($state === 'delivered') {
            $title = '✅ سفارش تحویل شد و پرونده بسته شد.';
        } elseif ($state === 'wallet_credit') {
            $title = '✅ مبلغ سفارش به کیف پول مشتری واریز شد و پرونده بسته شد.';
        } elseif ($state === 'refunded') {
            $title = '↩️ مبلغ سفارش به کیف پول مشتری برگشت داده شد.';
        } elseif ($state === 'closed') {
            $title = 'پرونده بسته شد.';
        } else {
            $title = ((string) ($payment['Payment_Method'] ?? '') === 'wallet' ? '⚠️ برداشت از کیف پول ثبت شده است؛ نتیجهٔ ' : '⚠️ پرداخت تأیید شده است؛ نتیجهٔ ')
                . self::operationLabel($operation) . ' نیاز به بررسی دارد.';
        }
        $user = null;
        try {
            $stmt = $pdo->prepare("SELECT username FROM user WHERE id = ? LIMIT 1");
            $stmt->execute([(string) $row['id_user']]);
            $user = $stmt->fetchColumn();
        } catch (Throwable $e) {
            $user = null;
        }
        $customer = is_string($user) && $user !== '' ? '@' . $esc($user) . ' (<code>' . $esc($row['id_user']) . '</code>)' : '<code>' . $esc($row['id_user']) . '</code>';
        $invoice = $operation === 'wallet' ? null : RecoveryProbe::serviceInvoice($pdo, $payment);
        $text = '<b>' . $esc($title) . "</b>\n\n"
            . '<blockquote>🛒 سفارش <code>' . $esc($payment['display_order'] ?? $row['id_order']) . '</code> · روش پرداخت ' . $esc(self::methodLabel((string) ($payment['Payment_Method'] ?? ''))) . "</blockquote>\n"
            . '<blockquote>👤 مشتری ' . $customer . ' · مبلغ ' . $esc(\Faoxima\Core\Support\Formatting::rxFormatToman((int) ($payment['price'] ?? 0))) . " تومان</blockquote>\n"
            . '<blockquote>⚙️ عملیات ' . $esc(self::operationLabel($operation));
        if ($operation !== 'wallet') {
            $service = RecoveryProbe::serviceUsername($payment);
            if ($service !== '') {
                $text .= ' · سرویس <code>' . $esc($service) . '</code>';
            }
            if (is_array($invoice) && trim((string) ($invoice['Service_location'] ?? '')) !== '') {
                $text .= ' · پنل ' . $esc($invoice['Service_location']);
            }
        }
        $text .= "</blockquote>\n";
        if ($state === 'manual_review' || (str_starts_with($state, 'post_') && !empty($row['last_error']))) {
            $text .= '<blockquote>✍️ آخرین خطا: ' . $esc(self::errorLabel((string) ($row['last_error'] ?? ''))) . "</blockquote>\n";
        }
        if ($state === 'refunded' && (int) ($row['refund_amount'] ?? 0) > 0) {
            $text .= '<blockquote>💳 مبلغ بازگشتی ' . $esc(\Faoxima\Core\Support\Formatting::rxFormatToman((int) $row['refund_amount'])) . " تومان · مقصد کیف پول مشتری</blockquote>\n";
        }
        if ($confirm && $state === 'manual_review') {
            $quote = RecoveryFlow::refundQuote($pdo, $payment);
            $text .= "\n<b>تأیید بازگشت وجه</b>\n"
                . '<blockquote>💸 مبلغ ' . $esc(\Faoxima\Core\Support\Formatting::rxFormatToman($quote['total'])) . " تومان\n"
                . '🏦 مقصد: کیف پول مشتری در ربات';
            if ($quote['wallet_share'] > 0) {
                $text .= "\nشامل " . $esc(\Faoxima\Core\Support\Formatting::rxFormatToman($quote['external'])) . ' تومان پرداخت خارجی و '
                    . $esc(\Faoxima\Core\Support\Formatting::rxFormatToman($quote['wallet_share'])) . ' تومان سهم کیف پول';
            }
            $text .= "</blockquote>\nپیش از ثبت، وضعیت سفارش و پنل دوباره بررسی می‌شود.";
        }
        if ($note !== '') {
            $text .= "\n\n" . $esc($note);
        }
        return $text;
    }
}
