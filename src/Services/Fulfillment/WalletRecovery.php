<?php

namespace Faoxima\Services\Fulfillment;

use PDO;
use Throwable;

final class WalletRecovery
{
    private const REVIEW_DELAY = 120;
    private const INTERRUPTED_REVIEW_DELAY = 180;
    private const CONFIRMED_REVIEW_DELAY = 600;

    public static function reviewKind(array $order): ?string
    {
        $plan = self::plan($order);
        $creating = $order['operation_status'] === 'applying';
        if ($creating && ($plan['verification']['state'] ?? '') === 'mismatch') {
            return empty($plan['mismatch_notice_at']) ? 'mismatch' : null;
        }
        if (!empty($plan['review_notice_at']) || ($creating && self::reviewDueAt($order, $plan) > time())) {
            return null;
        }
        return 'review';
    }

    private static function plan(array $order): array
    {
        $plan = json_decode((string) $order['output'], true);
        return is_array($plan) ? $plan : [];
    }

    private static function reviewDueAt(array $order, array $plan): int
    {
        if (!empty($plan['confirmed_username'])) {
            return (int) ($plan['confirmed_at'] ?? 0) + self::CONFIRMED_REVIEW_DELAY;
        }
        if (!empty($plan['uncertain_at'])) {
            return (int) $plan['uncertain_at'] + self::REVIEW_DELAY;
        }
        return max((int) ($plan['dispatched_at'] ?? 0), (int) strtotime((string) $order['time'])) + self::INTERRUPTED_REVIEW_DELAY;
    }

    public static function dueReviews(PDO $pdo, int $now, int $limit): array
    {
        if (\Faoxima\Admin\Telegram\WalletPurchaseReview::reportChat() === '') {
            return [];
        }
        $query = $pdo->prepare("SELECT i.id_invoice, i.id_user, i.Service_location, i.Status AS invoice_status,
                o.status AS operation_status, o.output, o.time
            FROM invoice i JOIN service_other o ON o.value = i.id_invoice AND o.id_user = i.id_user
            WHERE i.Status IN ('processing', 'manual_review') AND o.type = 'wallet_purchase' AND o.status = 'applying'
              AND o.time > ?
              AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(o.output) THEN o.output ELSE '{}' END, '$.review_notice_at')), '0') = '0'
              AND JSON_EXTRACT(CASE WHEN JSON_VALID(o.output) THEN o.output ELSE '{}' END, '$.confirmed_username') IS NULL
            ORDER BY o.id LIMIT 50");
        $query->execute([date('Y/m/d H:i:s', $now - 86400)]);
        $due = array_filter($query->fetchAll(PDO::FETCH_ASSOC), static fn (array $order) => self::reviewKind($order) !== null);
        return array_slice(array_values($due), 0, $limit);
    }

    public static function escalateDue(PDO $pdo, $provider, callable $stop, callable $findPanel): void
    {
        $unreadable = [];
        foreach (self::dueReviews($pdo, time(), 20) as $order) {
            $invoice = (string) $order['id_invoice'];
            $panelName = (string) $order['Service_location'];
            $plan = self::plan($order);
            $checkedAt = (int) ($plan['verification']['checked_at'] ?? 0);
            if ($checkedAt < self::reviewDueAt($order, $plan) && !isset($unreadable[$panelName]) && !$stop()) {
                try {
                    $panel = $findPanel($panelName);
                    if (is_array($panel)) {
                        Purchase::recoverWalletInvoice($pdo, (string) $order['id_user'], $invoice, $provider, $panel);
                    }
                    $checked = self::plan(Purchase::walletReviewOrder($pdo, $invoice) ?? $order);
                    if (($checked['verification']['state'] ?? '') === 'unreadable') {
                        $unreadable[$panelName] = true;
                    }
                } catch (Throwable $error) {
                    $unreadable[$panelName] = true;
                    error_log('Wallet purchase escalation check ' . $invoice . ': ' . $error->getMessage());
                }
            }
            \Faoxima\Admin\Telegram\WalletPurchaseReview::notify($pdo, $invoice);
        }
    }

    public static function hasPurchaseWork(PDO $pdo, int $now): bool
    {
        $query = $pdo->prepare("SELECT 1 FROM invoice i JOIN service_other o ON o.value = i.id_invoice AND o.id_user = i.id_user
            WHERE i.Status IN ('processing', 'manual_review') AND o.type = 'wallet_purchase'
              AND o.status IN ('applying', 'pending', 'refundable') AND o.time <= ?
              AND CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(o.output) THEN o.output ELSE '{}' END,
                  '$.retry_after')), '0') AS UNSIGNED) <= ? LIMIT 1");
        $query->execute([date('Y/m/d H:i:s', $now - 300), $now]);
        if ($query->fetchColumn() !== false) {
            return true;
        }
        if (self::pendingRefundNotices($pdo, $now, 1) !== []) {
            return true;
        }
        $query = $pdo->prepare("SELECT 1 FROM service_other o JOIN invoice i ON o.value = i.id_invoice AND o.id_user = i.id_user
            WHERE o.id > (SELECT CAST(COALESCE(MAX(recent.id), 0) AS SIGNED) - 5000 FROM service_other recent)
              AND o.type = 'wallet_purchase_effect' AND o.status IN ('pending', 'sending') AND o.time <= ?
              AND ((o.username = 'refund' AND o.status = 'sending' AND i.Status = 'Unsuccessful')
                  OR (o.username <> 'refund' AND i.Status = 'active'))
              AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(o.output) THEN o.output ELSE '{}' END,
                  '$.recovery_state')), '') <> 'manual_review'
              AND CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(o.output) THEN o.output ELSE '{}' END,
                  '$.retry_after')), '0') AS UNSIGNED) <= ? LIMIT 1");
        $query->execute([date('Y/m/d H:i:s', $now - 300), $now]);
        return $query->fetchColumn() !== false;
    }

    private static function pendingRefundNotices(PDO $pdo, int $now, int $limit): array
    {
        $query = $pdo->prepare("SELECT o.*, i.bottype
            FROM service_other o JOIN invoice i ON o.value = i.id_invoice AND o.id_user = i.id_user
            WHERE o.type = 'wallet_purchase_effect' AND o.username = 'refund' AND o.status = 'pending'
              AND i.Status = 'Unsuccessful' AND o.time BETWEEN ? AND ?
              AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(o.output) THEN o.output ELSE '{}' END,
                  '$.recovery_state')), '') <> 'manual_review'
              AND CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(o.output) THEN o.output ELSE '{}' END,
                  '$.retry_after')), '0') AS UNSIGNED) <= ?
            ORDER BY o.id LIMIT " . $limit);
        $query->execute([date('Y/m/d H:i:s', $now - WalletPurchaseEffects::REFUND_NOTICE_TTL), date('Y/m/d H:i:s', $now), $now]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function scan(PDO $pdo, $provider, int $cursor, callable $stop, callable $findPanel, callable $notify): int
    {
        // Refund notices expire, so process them before work that can wait for the recovery cursor.
        foreach (self::pendingRefundNotices($pdo, time(), 12) as $row) {
            if ($stop()) {
                return $cursor;
            }
            $output = json_decode((string) $row['output'], true);
            try {
                self::recoverRow($pdo, $provider, $row, is_array($output) ? $output : [], $findPanel, $notify);
            } catch (Throwable $error) {
                error_log('Wallet refund notice row ' . $row['id'] . ': ' . $error->getMessage());
            }
        }

        $query = $pdo->prepare("SELECT o.*, i.Status AS invoice_status, i.Service_location AS panel, i.bottype
            FROM service_other o LEFT JOIN invoice i ON o.type IN ('wallet_purchase', 'wallet_purchase_effect')
                AND o.value = i.id_invoice AND o.id_user = i.id_user
            WHERE o.id > ? AND o.time <= ? AND (
                (o.type IN ('extra_user', 'extra_time_user', 'extra_not_user', 'wallet_renewal') AND o.status = 'pending')
                OR (o.type = 'wallet_purchase' AND o.status IN ('applying', 'pending', 'refundable')
                    AND i.Status IN ('processing', 'manual_review'))
                OR (o.type = 'wallet_purchase_effect' AND o.status IN ('pending', 'sending')
                    AND ((o.username = 'refund' AND o.status = 'sending' AND i.Status = 'Unsuccessful')
                        OR (o.username <> 'refund' AND i.Status = 'active'))))
            AND (NOT (JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(o.output) THEN o.output ELSE '{}' END,
                '$.recovery_state')) <=> 'manual_review')
                OR o.type = 'wallet_purchase')
            ORDER BY o.id LIMIT 12");
        $query->execute([$cursor, date('Y/m/d H:i:s', time() - 300)]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return 0;
        }
        foreach ($rows as $row) {
            if ($stop()) {
                break;
            }
            $cursor = (int) $row['id'];
            $output = json_decode((string) $row['output'], true);
            $output = is_array($output) ? $output : [];
            if ((int) ($output['retry_after'] ?? 0) > time()) {
                continue;
            }
            try {
                $done = self::recoverRow($pdo, $provider, $row, $output, $findPanel, $notify);
            } catch (Throwable $error) {
                error_log('Wallet recovery row ' . $cursor . ': ' . $error->getMessage());
                $done = false;
            }
            if (!$done) {
                if ($row['type'] === 'wallet_purchase') {
                    $stored = $pdo->prepare('SELECT output FROM service_other WHERE id = ?');
                    $stored->execute([$cursor]);
                    $current = $stored->fetchColumn();
                    $latest = json_decode((string) $current, true);
                    if (is_array($latest) && array_diff_key($latest, ['verification' => null]) == array_diff_key($output, ['verification' => null])) {
                        $output = $latest;
                        $row['output'] = $current;
                    }
                }
                $attempt = (int) ($output['recovery_attempts'] ?? 0) + 1;
                $output['recovery_attempts'] = $attempt;
                $output['retry_after'] = time() + min(3600, 300 * $attempt);
                if ($attempt === 12) {
                    $output['recovery_state'] = 'manual_review';
                    error_log('Wallet recovery exhausted for operation row ' . $cursor);
                }
                $update = $pdo->prepare('UPDATE service_other SET output = ? WHERE id = ? AND status = ? AND output <=> ?');
                $update->execute([json_encode($output, JSON_THROW_ON_ERROR), $cursor, $row['status'], $row['output']]);
                if ($attempt >= 12 && $update->rowCount() === 1 && $row['type'] !== 'wallet_purchase' && $row['type'] !== 'wallet_purchase_effect') {
                    \Faoxima\Payments\Recovery\WalletOperationReview::escalate($pdo, $row, 'recovery_attempts_exhausted');
                }
                if ($row['type'] === 'wallet_purchase'
                    && ($attempt >= 12 || $row['invoice_status'] === 'manual_review' || $row['status'] === 'applying')) {
                    \Faoxima\Admin\Telegram\WalletPurchaseReview::notify($pdo, (string) $row['value']);
                }
            }
        }
        return $cursor;
    }

    private static function recoverRow(PDO $pdo, $provider, array $row, array $output, callable $findPanel, callable $notify): bool
    {
        $user = (string) $row['id_user'];
        $invoice = (string) $row['value'];
        if ($row['type'] === 'wallet_purchase') {
            if ($row['status'] === 'pending' || $row['status'] === 'refundable') {
                return Purchase::refundInterruptedWalletInvoice($pdo, $user, $invoice, $row, $output);
            }
            $panel = $findPanel((string) $row['panel']);
            return is_array($panel) && Purchase::recoverWalletInvoice($pdo, $user, $invoice, $provider, $panel);
        }
        if ($row['type'] === 'wallet_renewal') {
            return \Faoxima\Services\Renewal\WalletRenewal::recover($pdo, $row);
        }
        if ($row['type'] !== 'wallet_purchase_effect') {
            return WalletExtensions::recoverPending($pdo, $row, $provider, $findPanel);
        }
        if ($row['status'] === 'sending') {
            $pdo->prepare("UPDATE service_other SET status = 'manual_review' WHERE id = ? AND status = 'sending'")
                ->execute([$row['id']]);
            return true;
        }
        if ($row['username'] === 'commission') {
            WalletPurchaseEffects::commission($pdo, $user, $invoice, 'پورسانت خرید زیرمجموعه');
            $check = $pdo->prepare("SELECT status FROM service_other WHERE id = ?");
            $check->execute([$row['id']]);
            return $check->fetchColumn() === 'done';
        }
        WalletPurchaseEffects::send($pdo, $user, $invoice, (string) $row['username'],
            static function () use ($pdo, $user, $invoice, $row, $output, $notify) {
                if ($row['username'] === 'refund') {
                    \Faoxima\Telegram\Media\EventMedia::notify(\Faoxima\Telegram\Media\EventMedia::DELIVERY_FAILED, $user, $invoice, $row['bottype'] ?? null);
                    try {
                        $amount = $pdo->prepare("SELECT price FROM service_other WHERE id_user = ? AND value = ? AND type = 'wallet_purchase' LIMIT 1");
                        $amount->execute([$user, $invoice]);
                        if ((float) $amount->fetchColumn() > 0) {
                            \Faoxima\Telegram\Media\EventMedia::notify(\Faoxima\Telegram\Media\EventMedia::REFUND, $user, $invoice, $row['bottype'] ?? null);
                        }
                    } catch (Throwable $error) {
                        error_log('Wallet recovery refund media ' . $invoice . ': ' . $error->getMessage());
                    }
                }
                return $notify($row, $output);
            }
        );
        return true;
    }
}
