<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Core\Database\Db;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Fulfillment\Purchase;
use Faoxima\Services\Fulfillment\WalletRecovery;
use Faoxima\Services\Renewal\RenewalText;
use Faoxima\Telegram\Support\Transport;
use PDO;
use Throwable;

final class WalletPurchaseReview
{
    public static function notify(PDO $pdo, string $invoice): void
    {
        try {
            $channel = self::reportChat();
            if ($channel === '') {
                error_log('Wallet purchase review report chat is not configured for ' . $invoice);
                return;
            }
            $order = Purchase::walletReviewOrder($pdo, $invoice);
            $kind = self::isOpen($order) ? WalletRecovery::reviewKind($order) : null;
            if ($kind === null) {
                return;
            }
            $noticeKey = $kind === 'mismatch' ? 'mismatch_notice_at' : 'review_notice_at';
            $now = time();
            $claim = $pdo->prepare("UPDATE service_other SET output = JSON_SET(
                    CASE WHEN JSON_VALID(output) THEN output ELSE '{}' END, '$.review_notice_claimed_at', CAST(? AS UNSIGNED))
                WHERE id_user = ? AND value = ? AND type = 'wallet_purchase' AND status = ?
                  AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(output) THEN output ELSE '{}' END, '$.$noticeKey')), '0') = '0'
                  AND CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(output) THEN output ELSE '{}' END,
                      '$.review_notice_claimed_at')), '0') AS UNSIGNED) < CAST(? AS UNSIGNED)");
            $user = $order['id_user'];
            $claim->execute([$now, $user, $invoice, $order['operation_status'], $now - 300]);
            if ($claim->rowCount() !== 1) {
                return;
            }
            $sent = null;
            $mismatch = false;
            try {
                $order = Purchase::walletReviewOrder($pdo, $invoice);
                if (self::isOpen($order)) {
                    $mismatch = self::verification($order)['state'] === 'mismatch';
                    $sent = Transport::rx_sendTopicReport([
                        'chat_id' => $channel,
                        'message_thread_id' => self::topicId(),
                        'text' => self::content($invoice, $order),
                        'parse_mode' => 'HTML',
                        'reply_markup' => self::keyboard($invoice),
                    ], ['flow' => 'wallet_purchase_review', 'order_id' => $invoice]);
                }
            } finally {
                $claimed = "WHERE id_user = ? AND value = ? AND type = 'wallet_purchase'
                    AND JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(output) THEN output ELSE '{}' END, '$.review_notice_claimed_at')) = ?";
                $identity = [$user, $invoice, (string) $now];
                $update = "JSON_REMOVE(output, '$.review_notice_claimed_at')";
                if (!empty($sent['ok'])) {
                    $update = "JSON_SET($update, '$.review_notice_at', CAST(? AS UNSIGNED)"
                        . ($mismatch ? ", '$.mismatch_notice_at', CAST(? AS UNSIGNED))" : ')');
                    $identity = [...array_fill(0, $mismatch ? 2 : 1, $now), ...$identity];
                }
                $pdo->prepare("UPDATE service_other SET output = $update $claimed")->execute($identity);
            }
        } catch (Throwable $error) {
            error_log('Wallet purchase review notification failed for ' . $invoice . ': ' . $error->getMessage());
        }
    }

    public static function handle(array $update, array $setting, $provider): bool
    {
        $callback = $update['callback_query'] ?? [];
        if (!preg_match('/^wpr_(check|refund|confirm|cancel)_([A-Za-z0-9_-]{8,40})$/D', (string) ($callback['data'] ?? ''), $match)) {
            return false;
        }
        [, $action, $invoice] = $match;
        $message = $callback['message'] ?? [];
        $chat = (string) ($message['chat']['id'] ?? '');
        $topic = self::topicId();
        $sender = (string) ($callback['from']['id'] ?? '');
        $admin = $sender === '' ? null : Db::select('admin', 'rule', 'id_admin', $sender, 'select', ['cache' => false]);
        if (($admin['rule'] ?? '') !== 'administrator' || $chat === '' || $chat !== trim((string) ($setting['Channel_Report'] ?? ''))
            || ($topic > 1 && $topic !== (int) ($message['message_thread_id'] ?? 0))) {
            telegram('answerCallbackQuery', ['callback_query_id' => $callback['id'], 'text' => 'این عملیات در تاپیک گزارش خطا برای مدیر ربات قابل انجام است.', 'show_alert' => true]);
            return true;
        }

        telegram('answerCallbackQuery', ['callback_query_id' => $callback['id']]);
        try {
            $pdo = Db::getDatabaseConnection();
            $order = Purchase::walletReviewOrder($pdo, $invoice);
            if ($order === null) {
                return true;
            }
            $result = '';
            $strict = \Faoxima\Payments\Recovery\RecoveryStore::walletEligible($pdo, (string) $order['id_user'], $invoice);
            if (self::isOpen($order) && in_array($action, ['check', 'confirm'], true)) {
                $panel = Db::select('marzban_panel', '*', 'name_panel', $order['Service_location'], 'select');
                if (is_array($panel)) {
                    Purchase::recoverWalletInvoice($pdo, (string) $order['id_user'], $invoice, $provider, $panel);
                    $order = Purchase::walletReviewOrder($pdo, $invoice) ?? $order;
                    $mismatch = self::isOpen($order) && self::verification($order)['state'] === 'mismatch';
                    if ($mismatch) {
                        $pdo->prepare("UPDATE service_other SET output = JSON_SET(output, '$.mismatch_notice_at', CAST(? AS UNSIGNED))
                            WHERE id_user = ? AND value = ? AND type = 'wallet_purchase' AND JSON_VALID(output)")
                            ->execute([time(), $order['id_user'], $invoice]);
                    }
                }
                if ($action === 'confirm' && self::isOpen($order)) {
                    $snapshot = is_array($panel)
                        ? ProviderState::panelSnapshot($provider, $order['Service_location'], $order['username'], (string) $panel['type']) : [];
                    if (!empty($snapshot['ok']) && !empty($snapshot['exists'])) {
                        $result = 'سرویس در پنل پیدا شد. مشخصات آن را با سفارش تطبیق دهید.';
                    } elseif ($strict && empty($snapshot['ok'])) {
                        $result = 'وضعیت سرویس در پنل قطعی نیست؛ بازگشت وجه انجام نشد و پرونده باز می‌ماند.';
                    } else {
                        $refund = Purchase::refundReviewedWalletInvoice($pdo, $invoice, $sender);
                        if ($refund === 'failed') {
                            $result = 'برگشت وجه ثبت نشد. سفارش هنوز قابل پیگیری است.';
                        } elseif ($refund === 'unavailable') {
                            $result = 'برگشت وجه فعلاً از این پیام انجام نمی‌شود. وضعیت سفارش و سوابق کیف پول را بررسی کنید.';
                        }
                        $order = Purchase::walletReviewOrder($pdo, $invoice) ?? $order;
                    }
                } elseif (self::isOpen($order)) {
                    $result = !empty($mismatch) ? 'سرویس در پنل پیدا شد. مشخصات آن را با سفارش تطبیق دهید.'
                        : 'پنل هنوز اطلاعات کافی برای تکمیل سفارش نداده است.';
                }
            }
            telegram('editMessageText', [
                'chat_id' => $chat,
                'message_id' => $message['message_id'],
                'text' => self::content($invoice, $order, $result, $action === 'refund', $strict),
                'parse_mode' => 'HTML',
                'reply_markup' => self::isOpen($order) ? self::keyboard($invoice, $action === 'refund') : json_encode(['inline_keyboard' => []]),
            ]);
        } catch (Throwable $error) {
            error_log('Wallet purchase review action failed for ' . $invoice . ': ' . $error->getMessage());
        }
        return true;
    }

    private static function isOpen(?array $order): bool
    {
        return in_array($order['invoice_status'] ?? '', ['processing', 'manual_review'], true)
            && in_array($order['operation_status'] ?? '', ['applying', 'refundable'], true);
    }

    public static function reportChat(): string
    {
        $setting = Db::select('setting', '*');
        $channel = trim((string) ($setting['Channel_Report'] ?? ''));
        return $channel === '0' ? '' : $channel;
    }

    private static function verification(array $order): array
    {
        $plan = json_decode((string) $order['output'], true);
        $plan = is_array($plan) ? $plan : [];
        $verification = is_array($plan['verification'] ?? null) ? $plan['verification'] : [];
        return [
            'state' => !empty($plan['confirmed_username']) ? 'confirmed' : (string) ($verification['state'] ?? 'unchecked'),
            'checked_at' => (int) ($verification['checked_at'] ?? 0),
            'differences' => is_array($verification['differences'] ?? null) ? $verification['differences'] : [],
        ];
    }

    private static function verificationText(array $verification): string
    {
        $text = match ($verification['state']) {
            'mismatch' => 'اشتراک در پنل پیدا شد، اما مشخصات آن با سفارش یکسان نیست.',
            'missing' => 'اشتراکی با این نام کاربری در پنل پیدا نشد. این نتیجه به‌تنهایی ساخته نشدن اشتراک را ثابت نمی‌کند.',
            'unreadable' => 'پنل پاسخ قابل استفاده‌ای به استعلام اشتراک نداد.',
            'preexisting' => 'این نام کاربری پیش از ساخت سفارش در پنل وجود داشت و تطبیق خودکار ممکن نیست.',
            'unsupported' => 'استعلام خودکار برای این پنل ممکن نیست.',
            'confirmed' => 'پنل ساخت اشتراک را تأیید کرده، اما تکمیل سفارش ثبت نشده است.',
            default => 'هنوز استعلامی از پنل ثبت نشده است.',
        };
        foreach ($verification['differences'] as $difference) {
            $field = $difference['field'] ?? '';
            $expected = $difference['expected'] ?? '';
            $actual = $difference['actual'] ?? '';
            [$label, $wanted, $found] = match ($field) {
                'data_limit' => ['حجم', RenewalText::rxRenewalFormatBytes($expected), RenewalText::rxRenewalFormatBytes($actual)],
                'expire' => ['انقضا', RenewalText::rxRenewalFormatExpire($expected), RenewalText::rxRenewalFormatExpire($actual)],
                default => ['نام کاربری', (string) $expected, (string) $actual],
            };
            if ($field === 'data_limit' && $wanted === $found) {
                $wanted = number_format((int) $expected) . ' بایت';
                $found = number_format((int) $actual) . ' بایت';
            }
            $text .= "\n▫️ " . $label . '، در سفارش: ' . $wanted . '، در پنل: ' . $found;
        }
        if ($verification['checked_at'] > 0) {
            $text .= "\nزمان استعلام: " . (function_exists('jdate')
                ? jdate('Y/m/d H:i:s', $verification['checked_at']) : date('Y/m/d H:i:s', $verification['checked_at']));
        }
        return $text;
    }

    private static function nextStep(string $state): string
    {
        return match ($state) {
            'mismatch' => 'مشخصات اشتراک را در پنل با سفارش مقایسه کنید. بازگشت پول تا وقتی این اشتراک در پنل وجود دارد انجام نمی‌شود.',
            'unreadable' => 'اتصال پنل را بررسی کنید، سپس «بررسی مجدد» را بزنید.',
            'confirmed' => 'سفارش و اشتراک این کاربر را در پنل بررسی کنید.',
            default => 'این نام کاربری را در پنل جست‌وجو کنید، سپس «بررسی مجدد» را بزنید. فقط اگر مطمئنید اشتراکی ساخته نشده، پول را برگردانید.',
        };
    }

    private static function topicId(): int
    {
        $topic = Db::select('topicid', 'idreport', 'report', 'errorreport', 'select');
        return (int) ($topic['idreport'] ?? 0);
    }

    private static function keyboard(string $invoice, bool $confirm = false): string
    {
        $buttons = $confirm
            ? [['text' => 'تأیید بازگشت پول', 'callback_data' => 'wpr_confirm_' . $invoice], ['text' => 'انصراف', 'callback_data' => 'wpr_cancel_' . $invoice]]
            : [['text' => 'بررسی مجدد', 'callback_data' => 'wpr_check_' . $invoice], ['text' => 'بازگشت پول', 'callback_data' => 'wpr_refund_' . $invoice]];
        return json_encode(['inline_keyboard' => [$buttons]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function content(string $invoice, array $order, string $result = '', bool $confirm = false, bool $destination = false): string
    {
        $esc = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $status = match ($order['invoice_status']) {
            'active', 'send_on_hold' => '✅ اشتراک تأیید و سفارش تکمیل شد.',
            'Unsuccessful' => ($order['operation_status'] === 'refunded' ? '✅ مبلغ به کیف پول برگشت.' : 'سفارش ناموفق بسته شد.'),
            'manual_review', 'processing' => '⚠️ پرداخت نیازمند بررسی دستی است',
            default => 'سفارش بسته شده است.',
        };
        $text = "<b>" . $esc($status) . "</b>"
            . "\n<blockquote>🛒 کد پیگیری سفارش <code>" . $esc($invoice) . "</code></blockquote>";
        if (self::isOpen($order)) {
            $creating = $order['operation_status'] === 'applying';
            $verification = self::verification($order);
            $reason = !$creating
                ? 'برگشت وجه هنوز در کیف پول ثبت نشده است.'
                : ($verification['state'] === 'mismatch'
                    ? 'مبلغ از کیف پول کسر شده، اما اشتراک موجود در پنل با سفارش یکسان نیست.'
                    : 'مبلغ از کیف پول کسر شده، اما نتیجهٔ ساخت اشتراک هنوز تأیید نشده است.');
            $text .= "\n<blockquote>✍️ دلیل بررسی\n" . $esc($reason) . "</blockquote>";
            if ($creating) {
                $text .= "\n<blockquote>🔎 آخرین نتیجهٔ استعلام پنل\n" . $esc(self::verificationText($verification)) . "</blockquote>";
            }
        }
        $text .= "\n<blockquote>🪪 نام کاربری سرویس <code>" . $esc($order['username']) . "</code></blockquote>"
            . "\n<blockquote>پنل " . $esc($order['Service_location']) . "</blockquote>"
            . "\n<blockquote>شناسهٔ مشتری <code>" . $esc($order['id_user']) . "</code></blockquote>"
            . "\n<blockquote>مبلغ " . number_format((float) $order['price']) . " تومان</blockquote>";
        if (!$confirm && $result === '' && self::isOpen($order) && $order['operation_status'] === 'applying') {
            $text .= "\n\n👈 " . $esc(self::nextStep(self::verification($order)['state']));
        }
        if ($confirm && self::isOpen($order)) {
            $text .= "\n\nاگر در پنل بررسی کرده‌اید و مطمئنید اشتراکی برای این سفارش ساخته نشده، برگشت وجه را تأیید کنید.";
            if ($destination) {
                $text .= "\n<blockquote>💸 مبلغ " . number_format((float) $order['price']) . " تومان · مقصد کیف پول مشتری در ربات</blockquote>";
            }
        }
        return $result === '' ? $text : $text . "\n\n" . $esc($result);
    }
}
