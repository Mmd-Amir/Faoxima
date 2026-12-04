<?php

namespace Faoxima\Telegram\Media;

use PDO;
use Throwable;

final class EventMedia
{
    public const SERVICE_DELIVERED = 'ev_service_delivered';
    public const WALLET_TOPUP = 'ev_wallet_topup';
    public const RENEWAL = 'ev_renewal';
    public const TEST_DELIVERED = 'ev_test_delivered';
    public const EXTRA_TRAFFIC = 'ev_extra_traffic';
    public const EXTRA_TIME = 'ev_extra_time';
    public const EXPIRY_WARNING = 'ev_expiry_warning';
    public const TRAFFIC_WARNING = 'ev_traffic_warning';
    public const ORDER_FINALIZING = 'ev_order_finalizing';
    public const PAYMENT_FAILED = 'ev_payment_failed';
    public const DELIVERY_FAILED = 'ev_delivery_failed';
    public const REFUND = 'ev_refund';
    public const SUPPORT_REPLY = 'ev_support_reply';

    private const CARD_SECTION = 'cart';
    private const RETENTION = 7776000;
    private const PRUNE_CHANCE = 200;
    private const PRUNE_BATCH = 500;
    private const MEDIA_TIMEOUT = 5;

    public static function sections(): array
    {
        return [
            self::SERVICE_DELIVERED => '✅ تحویل موفق سرویس',
            self::WALLET_TOPUP => '💰 شارژ موفق کیف پول',
            self::RENEWAL => '♻️ تمدید موفق سرویس',
            self::TEST_DELIVERED => '🔑 تحویل موفق اکانت تست',
            self::EXTRA_TRAFFIC => '➕ خرید موفق حجم اضافه',
            self::EXTRA_TIME => '⏳ خرید موفق زمان اضافه',
            self::EXPIRY_WARNING => '⏰ هشدار زمان باقی‌مانده',
            self::TRAFFIC_WARNING => '🚨 هشدار حجم باقی‌مانده',
            self::ORDER_FINALIZING => '🧾 تأیید پرداخت و تکمیل سفارش',
            self::PAYMENT_FAILED => '❌ پرداخت ناموفق یا ردشده',
            self::DELIVERY_FAILED => '⚠️ خطا در تحویل سرویس',
            self::REFUND => '↩️ بازگشت وجه به کیف پول',
            self::SUPPORT_REPLY => '📩 دریافت پاسخ پشتیبانی',
        ];
    }

    public static function notify(string $event, $chatId, $reference = null, $botToken = null, array $options = []): bool
    {
        try {
            if (!array_key_exists($event, self::sections())) {
                return false;
            }
            $chat = trim((string) $chatId);
            if ($chat === '' || (int) $chat === 0) {
                return false;
            }
            $config = SectionMedia::rx_section_media_active_config($event);
            if ($config === null) {
                return false;
            }
            $reference = trim((string) $reference);
            if ($reference !== '' && !self::claim($event, $chat, $reference)) {
                return false;
            }
            $token = trim((string) $botToken);
            $result = SectionMedia::rx_start_media_dispatch($chat, $config, $token === '' || $token === '0' ? null : $token, $options + ['_rx_curl_timeout' => self::MEDIA_TIMEOUT, '_rx_no_network_retry' => true]);
            if (is_array($result) && !empty($result['ok'])) {
                return true;
            }
            SectionMedia::rx_start_media_log($event . ' send ' . $config['type'] . ' failed: ' . (is_array($result) ? (string) ($result['description'] ?? 'unknown error') : 'no response'));
        } catch (Throwable $error) {
            self::report($event . ' event failed: ' . $error->getMessage());
        }
        return false;
    }

    public static function leadDelivery($chatId, $reference, string $caption, $botToken = null): string
    {
        self::notify(self::SERVICE_DELIVERED, $chatId, $reference, $botToken);
        return $caption;
    }

    public static function finalizingStatus(array $report): bool
    {
        if (strtolower((string) ($report['payment_Status'] ?? '')) !== 'paid' || !empty($report['direct_payment_done'])) {
            return false;
        }
        return self::notify(self::ORDER_FINALIZING, $report['id_user'] ?? '', $report['id_order'] ?? '');
    }

    public static function finalizingPhase($phase, $chatId, $orderId): bool
    {
        if ((string) $phase !== 'confirming') {
            return false;
        }
        return self::notify(self::ORDER_FINALIZING, $chatId, $orderId);
    }

    public static function cardInstructions($chatId, $orderId): bool
    {
        try {
            $chat = trim((string) $chatId);
            $reference = trim((string) $orderId);
            if ($chat === '' || $reference === '' || SectionMedia::rx_section_media_active_config(self::CARD_SECTION) === null) {
                return false;
            }
            if (!self::claim(self::CARD_SECTION, $chat, $reference)) {
                return false;
            }
            return SectionMedia::rx_section_media_send(self::CARD_SECTION, $chat);
        } catch (Throwable $error) {
            self::report('card instruction media failed: ' . $error->getMessage());
        }
        return false;
    }

    public static function ensureTable(PDO $pdo): bool
    {
        if ($pdo->inTransaction()) {
            return false;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS event_media_claim (
            claim_key CHAR(64) NOT NULL PRIMARY KEY,
            event_id VARCHAR(32) NOT NULL,
            created_at INT UNSIGNED NOT NULL,
            KEY idx_event_media_claim_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        return true;
    }

    private static function claim(string $event, string $chat, string $reference): bool
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!$pdo instanceof PDO) {
            return false;
        }
        $key = hash('sha256', $event . '|' . $chat . '|' . $reference);
        try {
            return self::insertClaim($pdo, $key, $event);
        } catch (Throwable $missing) {
            try {
                return self::ensureTable($pdo) && self::insertClaim($pdo, $key, $event);
            } catch (Throwable $error) {
                self::report($event . ' claim failed: ' . $error->getMessage());
            }
        }
        return false;
    }

    private static function insertClaim(PDO $pdo, string $key, string $event): bool
    {
        $now = time();
        $statement = $pdo->prepare('INSERT IGNORE INTO event_media_claim (claim_key, event_id, created_at) VALUES (?, ?, ?)');
        $statement->execute([$key, $event, $now]);
        $claimed = $statement->rowCount() === 1;
        if ($claimed && random_int(1, self::PRUNE_CHANCE) === 1) {
            $pdo->prepare('DELETE FROM event_media_claim WHERE created_at < ? LIMIT ' . self::PRUNE_BATCH)->execute([$now - self::RETENTION]);
        }
        return $claimed;
    }

    private static function report(string $message): void
    {
        try {
            SectionMedia::rx_start_media_log($message);
        } catch (Throwable $ignored) {
            error_log('[event_media] ' . $message);
        }
    }
}
