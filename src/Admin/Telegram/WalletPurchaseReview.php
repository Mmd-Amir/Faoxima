<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Core\Database\Db;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Fulfillment\Purchase;
use Faoxima\Telegram\Support\Transport;
use PDO;
use Throwable;

final class WalletPurchaseReview
{
    public static function notify(PDO $pdo, string $invoice): void
    {
        try {
            $setting = Db::select('setting', '*');
            $channel = trim((string) ($setting['Channel_Report'] ?? ''));
            if ($channel === '' || $channel === '0') {
                error_log('Wallet purchase review report chat is not configured for ' . $invoice);
                return;
            }
            $order = Purchase::walletReviewOrder($pdo, $invoice);
            if (!self::isOpen($order)) {
                return;
            }
            $now = time();
            $claim = $pdo->prepare("UPDATE service_other SET output = JSON_SET(
                    CASE WHEN JSON_VALID(output) THEN output ELSE '{}' END, '$.review_notice_claimed_at', CAST(? AS UNSIGNED))
                WHERE id_user = ? AND value = ? AND type = 'wallet_purchase' AND status = ?
                  AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(output) THEN output ELSE '{}' END, '$.review_notice_at')), '0') = '0'
                  AND CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(output) THEN output ELSE '{}' END,
                      '$.review_notice_claimed_at')), '0') AS UNSIGNED) < CAST(? AS UNSIGNED)");
            $claim->execute([$now, $order['id_user'], $invoice, $order['operation_status'], $now - 300]);
            if ($claim->rowCount() !== 1) {
                return;
            }
            $sent = null;
            try {
                $sent = Transport::rx_sendTopicReport([
                    'chat_id' => $channel,
                    'message_thread_id' => self::topicId(),
                    'text' => self::content($invoice, $order),
                    'parse_mode' => 'HTML',
                    'reply_markup' => self::keyboard($invoice),
                ], ['flow' => 'wallet_purchase_review', 'order_id' => $invoice]);
            } finally {
                $claimed = "WHERE id_user = ? AND value = ? AND type = 'wallet_purchase'
                    AND JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(output) THEN output ELSE '{}' END, '$.review_notice_claimed_at')) = ?";
                $identity = [$order['id_user'], $invoice, (string) $now];
                $update = empty($sent['ok'])
                    ? "JSON_REMOVE(output, '$.review_notice_claimed_at')"
                    : "JSON_SET(JSON_REMOVE(output, '$.review_notice_claimed_at'), '$.review_notice_at', CAST(? AS UNSIGNED))";
                $pdo->prepare("UPDATE service_other SET output = $update $claimed")
                    ->execute(empty($sent['ok']) ? $identity : [$now, ...$identity]);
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
                    $result = 'پنل هنوز اطلاعات کافی برای تکمیل سفارش نداده است.';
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
            $reason = $order['operation_status'] === 'refundable'
                ? 'برگشت وجه هنوز در کیف پول ثبت نشده است.'
                : 'نتیجهٔ ساخت اشتراک برای خرید از کیف پول هنوز تأیید نشده است.';
            $text .= "\n<blockquote>✍️ دلیل بررسی\n" . $esc($reason) . "</blockquote>";
        }
        $text .= "\n<blockquote>🪪 نام کاربری سرویس <code>" . $esc($order['username']) . "</code></blockquote>"
            . "\n<blockquote>پنل " . $esc($order['Service_location']) . "</blockquote>"
            . "\n<blockquote>شناسهٔ مشتری <code>" . $esc($order['id_user']) . "</code></blockquote>"
            . "\n<blockquote>مبلغ " . number_format((float) $order['price']) . " تومان</blockquote>";
        if ($confirm && self::isOpen($order)) {
            $text .= "\n\nاگر در پنل بررسی کرده‌اید و مطمئنید اشتراکی برای این سفارش ساخته نشده، برگشت وجه را تأیید کنید.";
            if ($destination) {
                $text .= "\n<blockquote>💸 مبلغ " . number_format((float) $order['price']) . " تومان · مقصد کیف پول مشتری در ربات</blockquote>";
            }
        }
        return $result === '' ? $text : $text . "\n\n" . $esc($result);
    }
}
