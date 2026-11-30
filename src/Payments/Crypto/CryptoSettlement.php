<?php

namespace Faoxima\Payments\Crypto;

use Faoxima\Cashback\Credits;
use Faoxima\Core\Cache\RedisCache;
use Faoxima\Core\Database\Db;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Gateways\CryptoQuotes;
use Faoxima\Payments\Gateways\GatewayRuntime;
use PDO;
use Throwable;

final class CryptoSettlement
{
    private const SOURCE_LABELS = [
        'hash_user' => 'تایید با هش تراکنش',
        'auto_scan' => 'تشخیص خودکار واریز',
        'admin_review' => 'تایید دستی ادمین',
        'legacy_hash' => 'تایید خودکار هش',
    ];

    public static function settle(array $invoice, array $claim, string $source, array $actor = [], bool $fulfill = true): array
    {
        $pdo = CryptoClaims::pdo();
        if ($pdo === null) {
            return ['ok' => false, 'reason' => 'no-db'];
        }
        $orderId = (string) ($invoice['id_order'] ?? '');
        $claimId = (int) ($claim['id'] ?? 0);
        $hash = (string) ($claim['tx_hash'] ?? '');
        if ($orderId === '' || $claimId <= 0 || $hash === '') {
            return ['ok' => false, 'reason' => 'bad-input'];
        }
        $now = time();
        $sender = trim((string) ($claim['sender_address'] ?? ''));
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT state, order_id FROM crypto_tx_claims WHERE id = ? FOR UPDATE');
            $lock->execute([$claimId]);
            $current = $lock->fetch(PDO::FETCH_ASSOC);
            if (!is_array($current)) {
                $pdo->rollBack();
                return ['ok' => false, 'reason' => 'claim-missing'];
            }
            if ($current['state'] === 'settled') {
                $pdo->rollBack();
                $same = (string) $current['order_id'] === $orderId;
                return ['ok' => false, 'reason' => $same ? 'already-settled' : 'hash-already-used', 'already' => $same];
            }
            if ($current['state'] === 'dismissed' || $current['state'] === 'settling') {
                $pdo->rollBack();
                return ['ok' => false, 'reason' => 'claim-' . $current['state']];
            }
            $upd = $pdo->prepare(
                "UPDATE Payment_report
                    SET payment_Status = 'paid',
                        at_updated = ?,
                        crypto_tx_hash = ?,
                        crypto_hash_at = COALESCE(crypto_hash_at, ?),
                        crypto_sender_address = COALESCE(NULLIF(crypto_sender_address, ''), ?),
                        crypto_closed_at = ?,
                        crypto_last_error = NULL
                  WHERE id_order = ?
                    AND payment_Status = 'Unpaid'
                    AND crypto_closed_at IS NULL
                    AND crypto_verify_mode IS NOT NULL
                    AND crypto_expires_at >= ?"
            );
            $upd->execute([date('Y/m/d H:i:s'), $hash, $now, $sender !== '' ? $sender : null, $now, $orderId, $now - CryptoPolicy::SUBMIT_GRACE_SECONDS]);
            if ($upd->rowCount() !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'reason' => 'invoice-not-payable'];
            }
            $claimUpd = $pdo->prepare(
                "UPDATE crypto_tx_claims
                    SET state = 'settled', order_id = ?, decision = ?, decided_by = ?, decided_by_name = ?, decided_at = ?, updated_at = ?
                  WHERE id = ?"
            );
            $claimUpd->execute([
                $orderId,
                $source,
                isset($actor['id']) ? (string) $actor['id'] : null,
                isset($actor['username']) ? (string) $actor['username'] : null,
                $now,
                $now,
                $claimId,
            ]);
            $own = $pdo->prepare("UPDATE crypto_hash_submissions SET state = 'settled', last_reason = NULL WHERE order_id = ? AND (tx_hash = ? OR canonical_hash = ?)");
            $own->execute([$orderId, $hash, $hash]);
            $others = $pdo->prepare("UPDATE crypto_hash_submissions SET state = 'rejected', last_reason = 'assigned-elsewhere' WHERE order_id <> ? AND (tx_hash = ? OR canonical_hash = ?) AND state IN ('pending','review')");
            $others->execute([$orderId, $hash, $hash]);
            $rest = $pdo->prepare("UPDATE crypto_hash_submissions SET state = 'rejected', last_reason = 'order-paid' WHERE order_id = ? AND state IN ('pending','review')");
            $rest->execute([$orderId]);
            $pdo->commit();
        } catch (Throwable $e) {
            try {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable $r) {
            }
            $duplicate = stripos($e->getMessage(), 'Duplicate entry') !== false;
            error_log('[crypto] settle: ' . $e->getMessage());
            return ['ok' => false, 'reason' => $duplicate ? 'hash-already-used' : 'db-error'];
        }

        if (method_exists(SelectCache::class, 'clearSelectCache')) {
            SelectCache::clearSelectCache('Payment_report');
        }
        self::forgetStatusCache($orderId, (string) ($invoice['id_user'] ?? ''));
        ManualCrypto::crypto_record_verified_hash($orderId, $source);
        if ($fulfill) {
            self::fulfill($orderId, $source, CryptoPolicy::invoiceAtomic($invoice));
        }
        return ['ok' => true, 'order_id' => $orderId, 'claim_id' => $claimId];
    }

    public static function fulfill(string $orderId, string $source, string $verifiedAtomic = '', ?string $imagePath = null, ?array $setting = null, $reportThread = null): void
    {
        $row = CryptoClaims::orderRow($orderId);
        if ($row === null) {
            return;
        }
        self::runDirectPayment($orderId, $imagePath);
        self::activateInvoiceFallback($row, $orderId);
        $amountLabel = $verifiedAtomic !== ''
            ? CryptoPolicy::atomicToDecimal($verifiedAtomic, CryptoPolicy::assetDecimals((string) ($row['crypto_currency'] ?? '')))
            : '—';
        self::creditCashbackAndReport($row, $orderId, $amountLabel, $source, $setting, $reportThread);
    }

    public static function recoverFulfillment(string $orderId, ?string $imagePath = null): void
    {
        $row = CryptoClaims::orderRow($orderId);
        if ($row === null) {
            return;
        }
        self::runDirectPayment($orderId, $imagePath);
        self::activateInvoiceFallback($row, $orderId);
    }

    public static function markClosed(string $orderId): void
    {
        $pdo = CryptoClaims::pdo();
        if ($pdo === null || $orderId === '') {
            return;
        }
        try {
            $stmt = $pdo->prepare('UPDATE Payment_report SET crypto_closed_at = ? WHERE id_order = ? AND crypto_verify_mode IS NOT NULL AND crypto_closed_at IS NULL');
            $stmt->execute([time(), $orderId]);
        } catch (Throwable $e) {
            error_log('[crypto] mark_closed: ' . $e->getMessage());
        }
    }

    public static function forgetStatusCache(string $orderId, string $userId): void
    {
        if ($userId !== '' && method_exists(RedisCache::class, 'rx_redis_del')) {
            RedisCache::rx_redis_del(RedisCache::rx_payment_status_cache_key($orderId, $userId));
        }
    }

    private static function runDirectPayment(string $orderId, ?string $imagePath): void
    {
        @set_time_limit(90);
        try {
            if (method_exists(GatewayRuntime::class, 'DirectPayment')) {
                GatewayRuntime::DirectPayment($orderId, $imagePath ?? (dirname(__DIR__, 3) . '/images.jpeg'));
            }
        } catch (Throwable $e) {
            error_log('[crypto] DirectPayment threw for ' . $orderId . ': ' . $e->getMessage());
        }
    }

    private static function activateInvoiceFallback(array $row, string $orderId): void
    {
        $pdo = CryptoClaims::pdo();
        if ($pdo === null) {
            return;
        }
        try {
            $raw = (string) ($row['id_invoice'] ?? '');
            $parts = explode('|', $raw);
            $username = $parts[1] ?? '';
            if ($username === '' || strpos($raw, 'getconfigafterpay|') !== 0) {
                return;
            }
            $stmt = $pdo->prepare('SELECT id_invoice, Status, uuid FROM invoice WHERE username = ? LIMIT 1');
            $stmt->execute([$username]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($invoice && !empty($invoice['uuid']) && (string) $invoice['Status'] === 'unpaid') {
                $fix = $pdo->prepare("UPDATE invoice SET Status = 'active' WHERE id_invoice = ?");
                $fix->execute([$invoice['id_invoice']]);
                if (function_exists('sendmessage')) {
                    @sendmessage(
                        (string) $row['id_user'],
                        "✅ <b>پرداخت تایید شد و سرویس شما فعال است</b>\n\n"
                        . "🛒 کد فاکتور: <code>{$orderId}</code>\n"
                        . "👤 نام کاربری سرویس: <code>" . htmlspecialchars($username) . "</code>\n\n"
                        . "ℹ️ اگر پیام تحویل کانفیگ را دریافت نکردید، از بخش «🛍 سرویس‌های من» وارد سرویس شوید و کانفیگ را دریافت کنید.\n"
                        . "در صورت بروز مشکل با پشتیبانی در تماس باشید.",
                        null,
                        'HTML'
                    );
                }
            }
        } catch (Throwable $e) {
            error_log('[crypto] invoice fallback: ' . $e->getMessage());
        }
    }

    private static function creditCashbackAndReport(array $row, string $orderId, string $amountLabel, string $source, ?array $setting, $reportThread): void
    {
        $pdo = CryptoClaims::pdo();
        if ($pdo === null) {
            return;
        }
        try {
            $currency = (string) ($row['crypto_currency'] ?? '');
            $cashbackKey = 'cryptocheck_cashback_' . $currency;
            $percent = (float) ManualCrypto::crypto_pay_setting($cashbackKey, '0');
            $userStmt = $pdo->prepare('SELECT * FROM user WHERE id = ? LIMIT 1');
            $userStmt->execute([(string) $row['id_user']]);
            $user = $userStmt->fetch(PDO::FETCH_ASSOC) ?: ['id' => $row['id_user'], 'username' => '—', 'Balance' => 0];

            $bonus = $percent > 0 ? (int) floor(((float) $row['price'] * $percent) / 100.0) : 0;
            if ($bonus > 0 && Credits::creditOnce($pdo, $orderId, $user['id'], $bonus, $cashbackKey, 'هدیه بازگشت وجه کریپتو') === 'credited' && function_exists('sendmessage')) {
                @sendmessage((string) $user['id'], "🎁 کاربر عزیز، مبلغ " . number_format($bonus) . " تومان به عنوان هدیه به حساب شما واریز شد.", null, 'HTML');
            }

            if ($setting === null) {
                $setting = Db::runtimeReady() ? Db::select('setting', '*') : [];
            }
            if ($reportThread === null && Db::runtimeReady()) {
                $threadRow = Db::select('topicid', 'idreport', 'report', 'paymentreport', 'select');
                $reportThread = is_array($threadRow) ? ($threadRow['idreport'] ?? null) : null;
            }
            $chat = is_array($setting) ? (string) ($setting['Channel_Report'] ?? '') : '';
            if ($chat === '' || !function_exists('telegram')) {
                return;
            }
            $hash = (string) ($row['crypto_tx_hash'] ?? '');
            $explorerUrl = CryptoQuotes::cryptoExplorerUrl($currency, $hash);
            $username = !empty($user['username']) ? '@' . $user['username'] : '—';
            $report = "💵 پرداخت کریپتو جدید\n"
                . "<blockquote>- 👤 نام کاربری: " . htmlspecialchars($username) . "</blockquote>\n"
                . "<blockquote>- 👤 آیدی عددی: {$user['id']}</blockquote>\n"
                . "<blockquote>- 💸 مبلغ تراکنش (تومان): " . number_format((int) $row['price']) . "</blockquote>\n"
                . "<blockquote>- 💎 ارز: " . htmlspecialchars($currency) . "</blockquote>\n"
                . "<blockquote>- 📥 مبلغ روی شبکه: " . htmlspecialchars($amountLabel) . "</blockquote>\n"
                . ($explorerUrl !== '' ? "<blockquote>- 🔗 <a href=\"" . htmlspecialchars($explorerUrl, ENT_QUOTES) . "\">لینک تراکنش</a></blockquote>\n" : '')
                . "<blockquote>- 🛒 کد فاکتور: <code>{$orderId}</code></blockquote>\n"
                . "<blockquote>- 💳 روش پرداخت: ارز آفلاین (" . (self::SOURCE_LABELS[$source] ?? $source) . ")</blockquote>";
            $payload = ['chat_id' => $chat, 'text' => $report, 'parse_mode' => 'HTML'];
            if (!empty($reportThread)) {
                $payload['message_thread_id'] = $reportThread;
            }
            telegram('sendmessage', $payload);
        } catch (Throwable $e) {
            error_log('[crypto] post-paid report: ' . $e->getMessage());
        }
    }
}
