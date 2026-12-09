<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;
use Throwable;

final class ReviewReports
{
    public const HELD_NOTES = ['blufox_manual_confirm', 'auto_apply_failed', \Faoxima\Payments\Receipts\TransferGuard::NOTE_SHARED, \Faoxima\Payments\Receipts\TransferGuard::NOTE_DUPLICATE];

    public static function reviewable(array $deposit): bool
    {
        $state = (string) ($deposit['state'] ?? '');
        if (in_array($state, ['unmatched', 'ambiguous', 'late'], true)) {
            return true;
        }
        return $state === 'linked' && in_array(explode(':', (string) ($deposit['note'] ?? ''), 2)[0], self::HELD_NOTES, true);
    }

    public static function compose(PDO $pdo, array $deposit): array
    {
        $h = static function ($value): string {
            return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $depositId = (int) $deposit['id'];
        $amountRial = $deposit['amount_rial'] !== null ? (int) $deposit['amount_rial'] : null;
        $bankMs = $deposit['received_at_ms'] !== null ? (int) $deposit['received_at_ms'] : 0;
        $reference = trim((string) ($deposit['code'] ?? ''));
        $held = (string) $deposit['state'] === 'linked';
        $orderId = trim((string) ($deposit['id_order'] ?? ''));
        $text = "🦊 <b>" . $h(Settings::displayName($pdo)) . " — واریز نیازمند بررسی</b>\n\n"
            . "<blockquote>🆔 شناسه واریز: <code>" . $depositId . "</code>\n"
            . "💵 مبلغ: " . $h(\Faoxima\Admin\Telegram\ReceiptVerificationAdmin::rx_sbv_toman_from_rial($amountRial)) . "\n"
            . "🕒 زمان بانکی: " . $h($bankMs > 0 ? \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_clock(intdiv($bankMs, 1000), true) : 'در دسترس نیست') . "\n"
            . ($reference !== '' ? "🔢 مرجع تراکنش: <code>" . $h($reference) . "</code>\n" : '')
            . "🧩 دلیل بررسی: " . $h(\Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_match_failure_label((string) $deposit['state'], (string) ($deposit['note'] ?? ''))) . "</blockquote>\n";
        $keyboard = [[['text' => '🔎 بررسی واریز', 'callback_data' => 'sbv_d_' . $depositId]]];
        if ($held && $orderId !== '') {
            $summary = \Faoxima\Payments\Receipts\Approval::orderSummary($pdo, $orderId);
            if ($summary !== null) {
                $csp = $summary['csp'];
                $text .= "\n🧾 <b>فاکتور تطبیق‌یافته</b>\n"
                    . "🛒 سفارش: <code>" . $h($orderId) . "</code> | 👤 <code>" . $h($csp['id_user']) . "</code>\n"
                    . "✅ مبلغ مورد انتظار: " . $h(\Faoxima\Admin\Telegram\ReceiptVerificationAdmin::rx_sbv_toman_from_rial((int) $csp['payable_rial'])) . "\n"
                    . "➖ اختلاف: " . $h(\Faoxima\Admin\Telegram\ReceiptVerificationAdmin::rx_sbv_admin_diff_label($summary['diff_rial'])) . "\n";
                $keyboard[] = [['text' => '🧾 بررسی فاکتور', 'callback_data' => 'sbv_o_' . $orderId]];
            }
        } elseif ($amountRial === null || $amountRial <= 0) {
            $text .= "\n🔍 مبلغ این تراکنش قابل خواندن نیست و پیشنهادی برای آن وجود ندارد.";
        } else {
            $found = \Faoxima\Payments\Receipts\ReviewQueries::reportCandidates($pdo, $depositId, 30);
            $active = (array) ($found['active'] ?? []);
            $expired = (array) ($found['expired'] ?? []);
            if (empty($found['ok'])) {
                $text .= "\n🔍 جست‌وجوی فاکتورهای پیشنهادی با خطا مواجه شد؛ بررسی دستی لازم است.";
            } elseif ($active === [] && $expired === []) {
                $text .= "\n🔍 هیچ فاکتور واجد شرایطی در محدوده مبلغ و زمان این واریز پیدا نشد.";
            } else {
                $text .= "\n🔍 <b>فاکتورهای پیشنهادی</b>\n";
                $shown = 0;
                foreach (array_merge(array_slice($active, 0, 3), array_slice($expired, 0, 2)) as $candidate) {
                    $shown++;
                    $text .= "\n" . \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_candidate_line($candidate, $shown, $amountRial) . "\n";
                }
                $text .= "\n⚠️ این موارد فقط پیشنهاد هستند و تصمیم با ادمین است.";
            }
            $keyboard[] = [['text' => '🔗 اتصال به پرداخت', 'callback_data' => 'sbv_dl_' . $depositId]];
            $keyboard[] = [['text' => '🔍 فاکتورهای پیشنهادی', 'callback_data' => 'sbv_ds_' . $depositId]];
        }
        return ['text' => $text, 'keyboard' => json_encode(['inline_keyboard' => $keyboard], JSON_UNESCAPED_UNICODE)];
    }

    public static function dispatch($runtimePdo, int $limit = 10): int
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null || !Deposits::ensureSchema($pdo)) {
            return 0;
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT d.id FROM card_sms_deposit d
                  WHERE d.scope LIKE 'bf%' AND d.stored_at >= ?
                    AND (d.state IN ('unmatched', 'ambiguous', 'late') OR (d.state = 'linked' AND SUBSTRING_INDEX(d.note, ':', 1) IN ('blufox_manual_confirm', 'auto_apply_failed', 'shared_receiving_account', 'possible_duplicate_transfer')))
                    AND NOT EXISTS (SELECT 1 FROM card_sms_audit a WHERE a.deposit_id = d.id AND a.action = 'deposit_review_report' AND a.outcome IN ('sent', 'sending', 'uncertain'))
                    AND NOT EXISTS (SELECT 1 FROM card_sms_audit n WHERE n.deposit_id = d.id AND n.action = 'blufox_review_notice')
                  ORDER BY d.id ASC LIMIT " . max(1, min(50, $limit))
            );
            $stmt->execute([time() - Settings::RECOVERY_WINDOW_SECONDS]);
            $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            Settings::log('REVIEW_SCAN_FAILED', $e->getMessage());
            return 0;
        }
        $sent = 0;
        foreach ($ids as $id) {
            try {
                if (\Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_report_unmatched_deposit((int) $id)) {
                    $sent++;
                }
            } catch (Throwable $e) {
                Settings::log('REVIEW_REPORT_FAILED', $e->getMessage(), ['deposit_id' => (int) $id]);
            }
        }
        return $sent;
    }
}
