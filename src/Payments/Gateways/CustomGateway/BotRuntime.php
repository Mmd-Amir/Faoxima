<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

use PDO;
use Throwable;

final class BotRuntime
{
    public static function view($pdo, string $orderId): ?array
    {
        if (!($pdo instanceof PDO)) {
            return null;
        }
        $attempt = Store::attempt($pdo, $orderId);
        $report = Store::report($pdo, $orderId);
        if ($attempt === null || $report === null) {
            return null;
        }
        $gateway = Store::gateway($pdo, (int) $attempt['gateway_id']);
        $presentation = Store::telegramPresentation($gateway ?? []);
        $displayName = (string) $attempt['display_name'];
        $name = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
        $amount = number_format((int) $attempt['amount_local']);
        $status = strtolower((string) $report['payment_Status']);
        $state = (string) $attempt['state'];
        $rows = [];
        $head = "💳 <b>پرداخت با {$name}</b>\n\n🛒 کد پیگیری: <code>" . htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8') . "</code>\n💸 مبلغ: <b>{$amount}</b> تومان\n";
        if ($status === 'paid' || $state === 'confirmed') {
            $delivered = (int) ($report['direct_payment_done'] ?? 0) === 1;
            $public = \Faoxima\Payments\Recovery\RecoveryFlow::publicState($pdo, $report);
            $text = $head . "\n✅ <b>پرداخت تأیید شد.</b>\n"
                . ($delivered ? '📦 سفارش شما ثبت و تحویل شد.' : '⏳ ' . (($public['message'] ?? '') !== '' ? htmlspecialchars((string) $public['message'], ENT_QUOTES, 'UTF-8') : 'تحویل سفارش در حال انجام است؛ نیازی به پرداخت دوباره نیست.'));
        } elseif ($state === 'review') {
            $text = $head . "\n🔎 " . Checkout::REVIEW_MESSAGE;
        } elseif ($state === 'creating' || $state === 'uncertain') {
            $text = $head . "\n⏳ " . Checkout::UNCERTAIN_MESSAGE;
            $rows[] = [TelegramPresentation::button($presentation, 'check_status', ['text' => '🔄 بررسی وضعیت', 'callback_data' => 'cgw_chk_' . $orderId])];
        } elseif (Checkout::linkAvailable($attempt, $report)) {
            $minutes = max(1, (int) ceil(((int) $attempt['expires_at'] - time()) / 60));
            $text = TelegramPresentation::message($presentation, [
                '{gateway}' => $displayName,
                '{order_id}' => $orderId,
                '{amount}' => $amount,
                '{minutes}' => (string) $minutes,
            ], $head . "\n🔗 برای پرداخت روی دکمهٔ زیر بزنید و در صفحهٔ درگاه پرداخت را کامل کنید. اطلاعات کارت را فقط در صفحهٔ درگاه وارد کنید.\n⏰ اعتبار لینک: حدود {$minutes} دقیقه");
            if ((string) $attempt['mode'] === 'test') {
                $text .= "\n🧪 این درگاه در حالت آزمایشی است.";
            }
            $rows[] = [TelegramPresentation::button($presentation, 'pay_link', ['text' => TelegramPresentation::BUTTONS['pay_link'], 'url' => (string) $attempt['checkout_url']])];
            $rows[] = [TelegramPresentation::button($presentation, 'check_status', ['text' => TelegramPresentation::BUTTONS['check_status'], 'callback_data' => 'cgw_chk_' . $orderId])];
            $rows[] = [rx_payment_button('customgw', 'cancel_transaction', ['text' => '❌ انصراف از پرداخت', 'callback_data' => 'cgw_can_' . $orderId])];
        } elseif ($state === 'pending' && in_array($status, ['unpaid', 'pending', 'waiting', 'expire'], true) && (int) $attempt['abandoned_at'] === 0) {
            $text = $head . "\n⏳ مهلت لینک پرداخت تمام شده است. اگر پرداخت کرده‌اید، نتیجه از درگاه پیگیری می‌شود و پس از تأیید ثبت خواهد شد.";
            $rows[] = [TelegramPresentation::button($presentation, 'check_status', ['text' => '🔄 بررسی وضعیت', 'callback_data' => 'cgw_chk_' . $orderId])];
        } elseif ((int) $attempt['abandoned_at'] > 0) {
            $text = $head . "\n🚫 از این پرداخت انصراف داده‌اید. " . self::latePaymentMessage($attempt);
        } else {
            $text = $head . "\n❌ این پرداخت انجام نشد یا منقضی شد. در صورت نیاز یک پرداخت جدید بسازید.";
        }
        return ['text' => $text, 'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
    }

    public static function cancel($pdo, $setting, string $orderId, string $userId): array
    {
        if (!($pdo instanceof PDO) || $pdo->inTransaction()) {
            return ['ok' => false, 'message' => 'ثبت انصراف ممکن نیست؛ دوباره تلاش کنید.'];
        }
        $attempt = Store::attempt($pdo, $orderId);
        if ($attempt === null || (string) $attempt['id_user'] !== $userId) {
            return ['ok' => false, 'message' => 'پرداخت پیدا نشد.'];
        }
        if ((string) $attempt['state'] === 'pending' && (int) $attempt['abandoned_at'] === 0) {
            $result = Verification::verify($pdo, $setting, $orderId, ['source' => 'cancel', 'lock_wait' => 3]);
            $state = (string) ($result['state'] ?? 'error');
            if ($state === 'paid') {
                return ['ok' => false, 'message' => 'پرداخت این سفارش در درگاه تأیید شده است و امکان انصراف ندارد.'];
            }
            if (in_array($state, ['retry', 'busy', 'error', 'auth_error', 'mismatch', 'review'], true)) {
                return ['ok' => false, 'message' => 'وضعیت پرداخت در درگاه هم‌اکنون قابل بررسی نیست. برای جلوگیری از انصراف یک پرداخت انجام‌شده، چند دقیقه بعد دوباره تلاش کنید.'];
            }
        } elseif (in_array((string) $attempt['state'], ['creating', 'uncertain', 'review', 'confirmed'], true)) {
            return ['ok' => false, 'message' => 'نتیجهٔ این پرداخت هنوز قطعی نیست و امکان انصراف ندارد.'];
        }
        $locks = [Checkout::userLockName($userId), 'cgw_verify_' . substr(md5($orderId), 0, 24)];
        $held = [];
        try {
            foreach ($locks as $name) {
                $stmt = $pdo->prepare('SELECT GET_LOCK(?, 2)');
                $stmt->execute([$name]);
                if ((int) $stmt->fetchColumn() !== 1) {
                    return ['ok' => false, 'message' => 'پرداخت در حال بررسی است؛ چند لحظه بعد دوباره تلاش کنید.'];
                }
                $held[] = $name;
            }
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? AND id_user = ? AND Payment_Method = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$orderId, $userId, Store::METHOD]);
            $report = $stmt->fetch(PDO::FETCH_ASSOC);
            $locked = Store::attempt($pdo, $orderId, true);
            if (!is_array($report) || $locked === null
                || !in_array(strtolower((string) $report['payment_Status']), ['unpaid', 'pending', 'waiting', 'expire'], true)
                || (int) ($report['direct_payment_done'] ?? 0) === 1
                || in_array((string) $locked['state'], ['confirmed', 'creating', 'uncertain', 'review'], true)) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'این پرداخت تأیید شده یا در حال تکمیل است و امکان انصراف ندارد.'];
            }
            $pdo->prepare("UPDATE Payment_report SET payment_Status = 'cancelled' WHERE id_order = ? AND id_user = ? AND Payment_Method = ?")
                ->execute([$orderId, $userId, Store::METHOD]);
            $pdo->prepare('UPDATE custom_payment_attempt SET abandoned_at = ?, updated_at = ? WHERE id_order = ? AND abandoned_at = 0')
                ->execute([time(), time(), $orderId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Http::log('CUSTOM_GATEWAY_CANCEL_FAILED', $e->getMessage(), ['order_id' => $orderId]);
            return ['ok' => false, 'message' => 'ثبت انصراف ناموفق بود؛ دوباره تلاش کنید.'];
        } finally {
            foreach (array_reverse($held) as $name) {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
                } catch (Throwable $e) {
                }
            }
        }
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCacheRow')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('Payment_report', 'id_order', $orderId);
        }
        if (method_exists(\Faoxima\Core\Cache\RedisCache::class, 'rx_redis_del')) {
            \Faoxima\Core\Cache\RedisCache::rx_redis_del(\Faoxima\Core\Cache\RedisCache::rx_payment_status_cache_key($orderId, $userId));
        }
        return ['ok' => true, 'message' => 'انصراف ثبت شد. لینک درگاه را دیگر استفاده نکنید. ' . self::latePaymentMessage($attempt)];
    }

    private static function latePaymentMessage(array $attempt): string
    {
        return !empty((Store::definition($attempt, 'definition_snapshot') ?? [])['requires_delivery_report'])
            ? 'پرداخت تأییدشدهٔ بعد از انصراف برای بررسی ارسال می‌شود.'
            : 'اگر پرداخت قبلی بعداً در درگاه تأیید شود، مبلغ آن به کیف پول شما اضافه می‌شود.';
    }
}
