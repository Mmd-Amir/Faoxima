<?php

namespace Faoxima\Payments\Crypto;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Gateways\CryptoQuotes;
use PDO;
use Throwable;

final class CryptoReview
{
    private const MAX_LISTED = 12;

    public static function publish(int $claimId): bool
    {
        $pdo = CryptoClaims::pdo();
        if ($pdo === null || !function_exists('telegram')) {
            return false;
        }
        $lockName = 'faoxima_cxr_' . $claimId;
        $locked = false;
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $stmt->execute([$lockName]);
            $locked = (int) $stmt->fetchColumn() === 1;
            if (!$locked) {
                return false;
            }
            $claim = CryptoClaims::claimById($claimId);
            if ($claim === null) {
                return false;
            }
            $candidates = CryptoClaims::candidates($claim);
            $submissions = CryptoClaims::submissionsForClaim($claim);
            $text = self::renderText($claim, $candidates, $submissions);
            $keyboard = self::renderKeyboard($claim, $candidates);
            $targets = json_decode((string) ($claim['report_targets'] ?? ''), true);
            if (is_array($targets) && !empty($targets)) {
                foreach ($targets as $target) {
                    if (!is_array($target) || empty($target['chat_id']) || empty($target['message_id'])) {
                        continue;
                    }
                    if (function_exists('Editmessagetext')) {
                        @Editmessagetext($target['chat_id'], (int) $target['message_id'], $text, $keyboard, 'HTML', !empty($target['thread_id']) ? (int) $target['thread_id'] : null);
                    }
                }
                return true;
            }
            $newTargets = self::send($text, $keyboard);
            if (empty($newTargets)) {
                return false;
            }
            $save = $pdo->prepare('UPDATE crypto_tx_claims SET report_targets = ?, updated_at = ? WHERE id = ?');
            $save->execute([json_encode($newTargets), time(), $claimId]);
            return true;
        } catch (Throwable $e) {
            error_log('[crypto] review publish: ' . $e->getMessage());
            return false;
        } finally {
            if ($locked) {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
                } catch (Throwable $e) {
                }
            }
        }
    }

    private static function send(string $text, ?string $keyboard): array
    {
        $setting = Db::runtimeReady() ? Db::select('setting', '*') : [];
        $chat = is_array($setting) ? trim((string) ($setting['Channel_Report'] ?? '')) : '';
        $targets = [];
        if ($chat !== '' && $chat !== '0') {
            $threadRow = Db::runtimeReady() ? Db::select('topicid', 'idreport', 'report', 'paymentreport', 'select') : null;
            $thread = is_array($threadRow) ? (int) ($threadRow['idreport'] ?? 0) : 0;
            $payload = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
            if ($keyboard !== null) {
                $payload['reply_markup'] = $keyboard;
            }
            if ($thread > 0) {
                $payload['message_thread_id'] = $thread;
            }
            $res = telegram('sendmessage', $payload);
            $messageId = is_array($res) ? (int) ($res['result']['message_id'] ?? 0) : 0;
            if ($messageId > 0) {
                $targets[] = ['chat_id' => $chat, 'message_id' => $messageId, 'thread_id' => $thread];
            }
            return $targets;
        }
        $pdo = CryptoClaims::pdo();
        if ($pdo === null) {
            return [];
        }
        try {
            $ids = $pdo->query("SELECT id_admin FROM admin WHERE rule IN ('administrator','Seller')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (Throwable $e) {
            $ids = [];
        }
        foreach ($ids as $adminId) {
            if (!is_numeric($adminId)) {
                continue;
            }
            $payload = ['chat_id' => $adminId, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
            if ($keyboard !== null) {
                $payload['reply_markup'] = $keyboard;
            }
            $res = telegram('sendmessage', $payload);
            $messageId = is_array($res) ? (int) ($res['result']['message_id'] ?? 0) : 0;
            if ($messageId > 0) {
                $targets[] = ['chat_id' => (string) $adminId, 'message_id' => $messageId, 'thread_id' => 0];
            }
        }
        return $targets;
    }

    private static function renderKeyboard(array $claim, array $candidates): ?string
    {
        if ((string) $claim['state'] !== 'review') {
            return null;
        }
        $rows = [];
        $count = 0;
        foreach ($candidates as $candidate) {
            if (empty($candidate['payable'])) {
                continue;
            }
            if (++$count > self::MAX_LISTED) {
                break;
            }
            $rows[] = [['text' => '✅ تایید برای فاکتور ' . $candidate['id_order'], 'callback_data' => 'cxa_' . (int) $claim['id'] . '_' . $candidate['id_order']]];
        }
        $rows[] = [['text' => '🚫 بستن بررسی بدون تخصیص', 'callback_data' => 'cxd_' . (int) $claim['id']]];
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }

    private static function renderText(array $claim, array $candidates, array $submissions): string
    {
        $currency = (string) $claim['currency'];
        $decimals = CryptoPolicy::assetDecimals($currency);
        $hash = (string) $claim['tx_hash'];
        $txTime = (int) $claim['tx_time'];
        $explorer = CryptoQuotes::cryptoExplorerUrl($currency, $hash);
        $amount = CryptoPolicy::atomicToDecimal((string) $claim['amount_atomic'], $decimals);
        $state = (string) $claim['state'];

        $lines = [];
        $lines[] = '🔎 <b>بررسی دستی تراکنش کریپتو</b>';
        $adminTag = '<code>' . self::h($claim['decided_by'] ?? '-') . '</code>'
            . (trim((string) ($claim['decided_by_name'] ?? '')) !== '' ? ' (@' . self::h($claim['decided_by_name']) . ')' : '');
        $decidedAt = self::h(CryptoPolicy::tehranTime((int) ($claim['decided_at'] ?? time())));
        if ($state === 'settled') {
            $lines[] = '✅ <b>تایید شد</b> برای فاکتور <code>' . self::h($claim['order_id']) . '</code> — ادمین ' . $adminTag . ' — ' . $decidedAt;
        } elseif ($state === 'dismissed') {
            $lines[] = '🚫 <b>بسته شد بدون تخصیص</b> — ادمین ' . $adminTag . ' — ' . $decidedAt;
        } else {
            $lines[] = '⏳ در انتظار تصمیم ادمین';
        }
        $lines[] = '';
        $lines[] = '💎 ارز: <b>' . self::h($currency) . '</b> • شبکه: <b>' . self::h($claim['network']) . '</b>';
        $lines[] = '🪙 مبلغ روی شبکه: <code>' . self::h($amount) . '</code>';
        $lines[] = '📥 آدرس مقصد: <code>' . self::h($claim['wallet_to']) . '</code>';
        $lines[] = '📤 فرستنده: ' . (trim((string) ($claim['sender_address'] ?? '')) !== '' ? '<code>' . self::h($claim['sender_address']) . '</code>' : '—');
        $lines[] = '🕒 زمان تراکنش: ' . self::h(CryptoPolicy::tehranTime($txTime)) . ' | ' . self::h(CryptoPolicy::utcTime($txTime));
        $lines[] = '✅ وضعیت تایید: تایید‌شده روی شبکه';
        $lines[] = '🔗 هش: <code>' . self::h($hash) . '</code>' . ($explorer !== '' ? ' — <a href="' . self::h($explorer) . '">مشاهده در اکسپلورر</a>' : '');
        $lines[] = '';

        $byOrder = [];
        foreach ($submissions as $submission) {
            $byOrder[(string) $submission['order_id']][] = $submission;
        }

        $lines[] = '👥 <b>فاکتورهای منطبق (' . count($candidates) . ')</b>';
        $eligibleSubmitters = [];
        $shown = 0;
        foreach ($candidates as $candidate) {
            $orderId = (string) $candidate['id_order'];
            $subs = $byOrder[$orderId] ?? [];
            if (!empty($candidate['payable']) && !empty($subs)) {
                $eligibleSubmitters[$orderId] = true;
            }
            if (++$shown > self::MAX_LISTED) {
                continue;
            }
            $username = CryptoClaims::usernameFor((string) $candidate['id_user']);
            $lines[] = '';
            $lines[] = '🛒 فاکتور: <code>' . self::h($orderId) . '</code>';
            $lines[] = '👤 کاربر: <code>' . self::h($candidate['id_user']) . '</code>' . ($username !== '' ? ' (@' . self::h($username) . ')' : '');
            $lines[] = '🪙 مبلغ فاکتور: <code>' . self::h(CryptoPolicy::atomicToDecimal(CryptoPolicy::invoiceAtomic($candidate), $decimals)) . '</code>';
            $lines[] = '📅 ساخت: ' . self::h(CryptoPolicy::tehranTime((int) $candidate['crypto_created_at']));
            $lines[] = '⏱ بازه پرداخت: ' . self::h(CryptoPolicy::tehranTime((int) $candidate['crypto_created_at'])) . ' تا ' . self::h(CryptoPolicy::tehranTime((int) $candidate['crypto_expires_at']));
            $lines[] = '📌 وضعیت فاکتور: ' . self::h(self::invoiceStatusLabel($candidate));
            if (empty($subs)) {
                $lines[] = '📨 ارسال هش: خیر';
            } else {
                foreach ($subs as $submission) {
                    $lines[] = '📨 ارسال هش: بله — ' . self::h(CryptoPolicy::tehranTime((int) $submission['submitted_at'])) . ' — از ' . ((string) $submission['source'] === 'miniapp' ? 'مینی‌اپ' : 'ربات تلگرام');
                }
            }
        }
        if (count($candidates) > self::MAX_LISTED) {
            $lines[] = '';
            $lines[] = '… و ' . (count($candidates) - self::MAX_LISTED) . ' فاکتور دیگر';
        }
        $lines[] = '';
        if (count($eligibleSubmitters) === 1) {
            $lines[] = '🎯 <b>تطبیق محتمل:</b> فاکتور <code>' . self::h(array_key_first($eligibleSubmitters)) . '</code> (تنها مشتری واجد شرایطی که این هش را ارسال کرده). این فقط یک نشانه است و تایید نیازمند تصمیم صریح ادمین است.';
        } elseif (count($eligibleSubmitters) > 1) {
            $lines[] = '⚠️ چند مشتری این هش را ارسال کرده‌اند؛ تطبیق منفرد پیشنهادی وجود ندارد.';
        } else {
            $lines[] = 'ℹ️ هنوز هیچ مشتری واجد شرایطی این هش را ارسال نکرده است.';
        }
        return implode("\n", $lines);
    }

    private static function invoiceStatusLabel(array $candidate): string
    {
        if (!empty($candidate['payable'])) {
            return 'در انتظار پرداخت';
        }
        $status = (string) ($candidate['payment_Status'] ?? '');
        if ($status === 'paid') {
            return 'پرداخت‌شده (غیرقابل تخصیص)';
        }
        if ($status === 'cancelled') {
            return 'لغوشده پس از تراکنش (غیرقابل تخصیص)';
        }
        return 'منقضی/بسته‌شده (غیرقابل تخصیص)';
    }

    private static function h($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
