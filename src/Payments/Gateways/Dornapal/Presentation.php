<?php

namespace Faoxima\Payments\Gateways\Dornapal;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Settlement\PendingInvoices;
use Throwable;

final class Presentation
{
    public static function details(array $payment, int $amount): array
    {
        try {
            $details = Client::details($payment['authority']);
            $remote = $details['payment'] ?? [];
            if (($remote['authority'] ?? null) === $payment['authority']
                && ($remote['requestedAmount']['currency'] ?? null) === 'IRR'
                && ($remote['requestedAmount']['amount'] ?? null) === (string) ($amount * 10)) {
                return $details;
            }
        } catch (Throwable $e) {
            error_log('[dornapal] payment details unavailable');
        }
        return [];
    }

    public static function deadline(array $details, int $fallback): int
    {
        $raw = $details['payment']['deadlineAt'] ?? null;
        return is_string($raw) && preg_match('/T.*(?:Z|[+-]\d{2}:\d{2})$/D', $raw)
            ? (strtotime($raw) ?: $fallback) : $fallback;
    }

    public static function chatUrl(): string
    {
        global $usernamebot;
        $bot = ltrim(trim((string) $usernamebot), '@');
        return preg_match('/\A[A-Za-z0-9_]{5,32}\z/D', $bot) ? 'https://t.me/' . $bot : '';
    }

    public static function botUrl(string $order): string
    {
        $chatUrl = self::chatUrl();
        return $chatUrl === '' ? '' : $chatUrl . '?start=dp_' . rawurlencode($order);
    }

    public static function send(string $owner, string $order, array $payment, array $details, int $amount, bool $chatOnly = false, string $retryContext = ''): bool
    {
        $card = Db::getPaySettingValue('dornapal_display_mode', 'chat') === 'chat' ? self::card($details) : null;
        try {
            self::sendGuide($owner);
        } catch (Throwable $e) {
            error_log('[dornapal] payment guide delivery failed for order ' . $order);
        }
        if ($chatOnly && $card === null) {
            return false;
        }
        $cancelCallback = 'payinv:ask:' . $order . ($retryContext === '' ? '' : ':dornapal:' . $retryContext);
        $buttons = [
            [rx_payment_button('dornapal', 'pay_link', ['text' => 'باز کردن صفحهٔ پرداخت', 'url' => $payment['paymentUrl']])],
            [rx_payment_button('dornapal', 'check_status', ['text' => 'بررسی وضعیت پرداخت', 'callback_data' => 'dornapal_check:' . $order])],
            [rx_payment_button('dornapal', 'cancel_transaction', ['text' => 'انصراف از پرداخت', 'callback_data' => $cancelCallback])],
        ];
        $summary = "💳 <b>فاکتور درناپال</b>\nشماره فاکتور: <code>{$order}</code>\nمبلغ سفارش: " . number_format($amount) . ' تومان';
        $sent = $card === null ? null : sendmessage($owner, $summary . "\n\n" . $card['text'],
            json_encode(['inline_keyboard' => array_merge($card['buttons'], $buttons)], JSON_UNESCAPED_UNICODE), 'HTML');
        $sentCard = !empty($sent['ok']);
        if (!$sentCard && !$chatOnly) {
            $sent = sendmessage($owner, $summary . "\nمبلغ دقیق کارت‌به‌کارت و مهلت واریز در صفحهٔ پرداخت نمایش داده می‌شود.",
                json_encode(['inline_keyboard' => $buttons], JSON_UNESCAPED_UNICODE), 'HTML');
        }
        if (!empty($sent['ok']) && !empty($sent['result']['message_id'])) {
            PendingInvoices::updatePaymentMessageId($sent, $order);
        }
        return $chatOnly ? $sentCard : !empty($sent['ok']);
    }

    public static function checkMessage(string $state): string
    {
        return match ($state) {
            'paid' => '✅ پرداخت تأیید شد.',
            'delivery_pending' => '✅ پرداخت تأیید شد و در حال تکمیل است.',
            'unknown' => 'فاکتور پیدا نشد.',
            'mismatch' => 'پرداخت نیاز به بررسی پشتیبانی دارد.',
            'unavailable', 'busy' => 'بررسی موقتاً در دسترس نیست. کمی بعد دوباره تلاش کنید.',
            default => 'هنوز تأیید پرداخت از درناپال دریافت نشده است.',
        };
    }

    private static function card(array $details): ?array
    {
        $method = $details['paymentMethod'] ?? [];
        if (($method['type'] ?? '') !== 'CARD_TO_CARD'
            || !in_array($details['payment']['status'] ?? '', ['PENDING', 'PARTIALLY_PAID'], true)) {
            return null;
        }
        $deadline = self::deadline($details, 0);
        if ($deadline <= time()) {
            return null;
        }
        $cards = [];
        foreach ($method['destinations'] ?? [] as $destination) {
            $number = $destination['cardNumber'] ?? '';
            if (($destination['type'] ?? '') === 'BANK_CARD' && is_string($number) && preg_match('/\A[0-9]{16}\z/D', $number)) {
                $cards[$number] = htmlspecialchars((string) ($destination['holderName'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        $lines = [];
        $buttons = [];
        $transfers = $method['transfers'] ?? [];
        if ($cards === [] || count($transfers) < 1 || count($transfers) > 2) {
            return null;
        }
        foreach ($transfers as $transfer) {
            $value = filter_var($transfer['amount']['amount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $sequence = (int) ($transfer['sequence'] ?? 0);
            if ($value === false || $sequence < 1 || ($transfer['amount']['currency'] ?? null) !== 'IRR'
                || !array_key_exists('confirmedAt', $transfer)) {
                return null;
            }
            if ($transfer['confirmedAt'] === null) {
                $lines[] = 'مبلغ دقیق انتقال ' . $sequence . ': <code>' . number_format($value) . '</code> ریال';
                $buttons[] = [['text' => 'کپی مبلغ ریالی انتقال ' . $sequence, 'copy_text' => ['text' => (string) $value]]];
            }
        }
        if ($buttons === []) {
            return null;
        }
        foreach ($cards as $number => $holder) {
            $lines[] = 'کارت مقصد: <code>' . $number . '</code> ' . $holder;
            $buttons[] = [['text' => 'کپی کارت ' . $number, 'copy_text' => ['text' => (string) $number]]];
        }
        $tehran = (new \DateTimeImmutable('@' . $deadline))->setTimezone(new \DateTimeZone('Asia/Tehran'));
        $lines[] = 'مهلت واریز به وقت تهران: ' . $tehran->format('H:i');
        $lines[] = 'مبلغ هر انتقال را دقیق وارد کنید. تأیید خودکار است و نیازی به ارسال رسید نیست.';
        return ['text' => implode("\n", $lines), 'buttons' => $buttons];
    }

    private static function sendGuide(string $owner): void
    {
        $guide = json_decode((string) Db::getPaySettingValue('helpdornapal', '2'), true);
        match ($guide['type'] ?? '') {
            'text' => sendmessage($owner, $guide['text'], null, 'HTML'),
            'photo' => sendphoto($owner, $guide['photoid'], null),
            'video' => sendvideo($owner, $guide['videoid'], null),
            default => null,
        };
    }
}
