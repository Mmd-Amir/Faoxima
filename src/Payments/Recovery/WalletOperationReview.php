<?php

namespace Faoxima\Payments\Recovery;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Fulfillment\Delivery;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Fulfillment\WalletExtensions;
use PDO;
use RuntimeException;
use Throwable;

final class WalletOperationReview
{
    public const PREFIX = 'wop:';

    private const TYPES = [
        'extra_user' => 'getextravolumeuser',
        'extra_not_user' => 'getextravolumeuser',
        'extra_time_user' => 'getextratimeuser',
        'wallet_renewal' => 'getextenduser',
    ];

    public static function owns(array $case): bool
    {
        return strpos((string) $case['id_order'], self::PREFIX) === 0;
    }

    private static function operation(PDO $pdo, array $case): ?array
    {
        $id = (int) substr((string) $case['id_order'], strlen(self::PREFIX));
        $stmt = $pdo->prepare("SELECT * FROM service_other WHERE id = ? AND id_user = ? LIMIT 1");
        $stmt->execute([$id, (string) $case['id_user']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false || !isset(self::TYPES[(string) $row['type']]) ? null : $row;
    }

    public static function payment(array $row): array
    {
        $order = json_decode((string) $row['value'], true);
        $order = is_array($order) ? $order : [];
        return [
            'id_order' => self::PREFIX . (int) $row['id'],
            'display_order' => (string) ($order['operation_id'] ?? $row['id']),
            'id_user' => (string) $row['id_user'],
            'Payment_Method' => 'wallet',
            'price' => (int) round((float) $row['price']),
            'id_invoice' => (self::TYPES[(string) $row['type']] ?? 'getextenduser') . '|' . (string) $row['username'],
            'direct_payment_done' => 0,
            'dec_not_confirmed' => '',
        ];
    }

    public static function paymentFor(PDO $pdo, array $case): ?array
    {
        $row = self::operation($pdo, $case);
        return $row === null ? null : self::payment($row);
    }

    public static function escalate(PDO $pdo, array $row, string $reason): void
    {
        if (!isset(self::TYPES[(string) ($row['type'] ?? '')]) || !RecoveryStore::walletOperationEligible($pdo, (int) $row['id'])) {
            return;
        }
        try {
            $payment = self::payment($row);
            $now = time();
            $pdo->prepare("INSERT IGNORE INTO fulfillment_recovery (id_order, id_user, payment_method, operation, state, attempts, next_attempt_at, last_error, created_at, updated_at)
                VALUES (?, ?, 'wallet', ?, 'manual_review', 0, NULL, ?, ?, ?)")
                ->execute([$payment['id_order'], $payment['id_user'], self::TYPES[(string) $row['type']], RecoveryStore::clip($reason), $now, $now]);
            $case = RecoveryStore::find($pdo, $payment['id_order']);
            if ($case === null || (string) $case['state'] !== 'manual_review') {
                return;
            }
            RecoveryNotifier::alert($pdo, $case, $payment);
            RecoveryNotifier::customer($pdo, $case, 'review_notified_at', 'payment_recovery_manual_review', ['order_id' => $payment['display_order']]);
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('WALLET_OPERATION_REVIEW_FAILED', $e->getMessage(), ['service_other' => (int) $row['id']]);
        }
    }

    private static function settled(PDO $pdo, array $case, array $row): ?string
    {
        $status = (string) $row['status'];
        if ($status !== 'done' && $status !== 'refunded') {
            return null;
        }
        $outcome = $status === 'done' ? 'delivered' : 'refunded';
        $payment = self::payment($row);
        if ($outcome === 'refunded') {
            $pdo->prepare("UPDATE fulfillment_recovery SET refund_amount = COALESCE(refund_amount, ?), updated_at = ? WHERE id = ?")
                ->execute([$payment['price'], time(), (int) $case['id']]);
        }
        if (RecoveryStore::close($pdo, (string) $case['id_order'], $outcome)) {
            $case = RecoveryStore::findById($pdo, (int) $case['id']) ?? $case;
            if ($outcome === 'refunded' && $payment['price'] > 0) {
                RecoveryNotifier::customer($pdo, $case, 'outcome_notified_at', 'payment_recovery_refunded_wallet', [
                    'order_id' => $payment['display_order'],
                    'amount' => \Faoxima\Core\Support\Formatting::rxFormatToman($payment['price']),
                ]);
            }
            RecoveryNotifier::editAlert($case, $payment);
        }
        return $outcome;
    }

    public static function check(PDO $pdo, array $case, $provider): string
    {
        $row = self::operation($pdo, $case);
        if ($row === null) {
            RecoveryStore::close($pdo, (string) $case['id_order'], 'closed');
            return 'عملیات کیف پول پیدا نشد و پرونده بسته شد.';
        }
        $done = self::settled($pdo, $case, $row);
        if ($done !== null) {
            return $done === 'delivered' ? 'عملیات قبلاً روی سرویس اعمال شده بود و پرونده بسته شد.' : 'مبلغ این عملیات قبلاً به کیف پول برگشته بود و پرونده بسته شد.';
        }
        try {
            if ((string) $row['type'] === 'wallet_renewal') {
                \Faoxima\Services\Renewal\WalletRenewal::recover($pdo, $row);
            } else {
                WalletExtensions::recoverPending($pdo, $row, $provider, static fn (string $name) => Db::select('marzban_panel', '*', 'name_panel', $name, 'select'));
            }
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('WALLET_OPERATION_CHECK_FAILED', $e->getMessage(), ['service_other' => (int) $row['id']]);
        }
        $row = self::operation($pdo, $case) ?? $row;
        $done = self::settled($pdo, $case, $row);
        if ($done === 'delivered') {
            return 'تغییر در پنل تأیید شد و عملیات ثبت نهایی شد.';
        }
        if ($done === 'refunded') {
            return 'انجام نشدن عملیات قطعی بود و مبلغ به کیف پول مشتری برگشت داده شد.';
        }
        $state = self::providerState($pdo, $row, $provider);
        if ($state === 'not_applied') {
            return 'تغییری از این عملیات در پنل دیده نشد. در صورت نیاز می‌توانید بازگشت وجه را ثبت کنید.';
        }
        return 'وضعیت سرویس در پنل قطعی نیست. پرونده باز می‌ماند و عملیات تکرار نشد.';
    }

    private static function providerState(PDO $pdo, array $row, $provider): string
    {
        $order = json_decode((string) $row['value'], true);
        if (!is_array($order) || (string) $row['status'] !== 'pending') {
            return 'uncertain';
        }
        $state = (string) ($order['wallet_state'] ?? '');
        if ($state === 'charged' || $state === 'refundable' || ($state === 'applying' && empty($order['dispatched_at']))) {
            return 'not_applied';
        }
        if ((string) $row['type'] === 'wallet_renewal') {
            $stmt = $pdo->prepare("SELECT state FROM renewal_operation WHERE ref = ? AND id_invoice = ? AND username = ?
                AND source IN ('wallet', 'miniapp') ORDER BY id DESC LIMIT 1");
            $stmt->execute([(string) ($order['operation_id'] ?? ''), (string) ($order['invoice_id'] ?? ''), (string) $row['username']]);
            $operation = $stmt->fetchColumn();
            if ($operation === 'verified') {
                return 'applied';
            }
            return $operation === 'failed' ? 'not_applied' : 'uncertain';
        }
        $panel = Db::select('marzban_panel', '*', 'name_panel', (string) ($order['panel'] ?? ''), 'select');
        if (!is_object($provider) || !Delivery::panelReconcilable($panel) || !is_array($order['target'] ?? null) || empty($order['before']['ok'])) {
            return 'uncertain';
        }
        $snapshot = ProviderState::panelSnapshot($provider, (string) $panel['name_panel'], (string) $row['username'], (string) ($panel['type'] ?? ''));
        if (($snapshot['username'] ?? null) !== (string) $row['username']) {
            return 'uncertain';
        }
        $column = ($order['kind'] ?? '') === 'time' ? 'expire' : 'data_limit';
        $class = ProviderState::classify($snapshot, [$column => (int) ($order['before'][$column] ?? 0)], $order['target']);
        if ($class === 'target') {
            return 'applied';
        }
        return $class === 'before' ? 'not_applied' : 'uncertain';
    }

    public static function refund(PDO $pdo, array $case, string $administrator, $provider): string
    {
        $row = self::operation($pdo, $case);
        if ($row === null) {
            return 'عملیات کیف پول پیدا نشد.';
        }
        $done = self::settled($pdo, $case, $row);
        if ($done !== null) {
            return 'این عملیات پیش‌تر نهایی شده بود؛ بازگشت وجه انجام نشد.';
        }
        $state = self::providerState($pdo, $row, $provider);
        if ($state === 'applied') {
            return 'تغییر در پنل دیده شد؛ بازگشت وجه مسدود است. «بررسی وضعیت» را بزنید تا عملیات ثبت نهایی شود.';
        }
        if ($state !== 'not_applied') {
            return 'وضعیت سرویس در پنل قطعی نیست؛ بازگشت وجه انجام نشد و پرونده باز می‌ماند.';
        }
        $price = (float) $row['price'];
        try {
            Store::tx($pdo, static function (PDO $pdo) use ($row, $case, $administrator, $price): void {
                $now = time();
                $lock = $pdo->prepare("SELECT value, status FROM service_other WHERE id = ? FOR UPDATE");
                $lock->execute([(int) $row['id']]);
                $current = $lock->fetch(PDO::FETCH_ASSOC);
                $open = $pdo->prepare("SELECT state FROM fulfillment_recovery WHERE id = ? FOR UPDATE");
                $open->execute([(int) $case['id']]);
                if ($current === false || (string) $current['status'] !== 'pending' || (string) $current['value'] !== (string) $row['value']
                    || $open->fetchColumn() !== 'manual_review') {
                    throw new RuntimeException('wallet_operation_changed');
                }
                $order = json_decode((string) $row['value'], true);
                $order['wallet_state'] = 'refundable';
                $order['refund_reviewed_by'] = $administrator;
                $mark = $pdo->prepare("UPDATE service_other SET value = ? WHERE id = ? AND status = 'pending' AND value = ?");
                $mark->execute([json_encode($order, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (int) $row['id'], (string) $row['value']]);
                if ($mark->rowCount() !== 1) {
                    throw new RuntimeException('wallet_operation_mark_failed');
                }
                WalletExtensions::refund($pdo, (int) $row['id'], ['id' => (string) $row['id_user']], $order, $price,
                    ['status' => false, 'no_mutation' => true, 'reviewed_by' => $administrator], 'بازگشت وجه پس از بررسی مدیر');
                $pdo->prepare("UPDATE fulfillment_recovery SET state = 'refunded', refunded_at = ?, refunded_by = ?, refund_amount = ?, closed_at = ?, updated_at = ? WHERE id = ? AND state = 'manual_review'")
                    ->execute([$now, substr($administrator, 0, 64), (int) round($price), $now, $now, (int) $case['id']]);
            });
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('WALLET_OPERATION_REFUND_FAILED', $e->getMessage(), ['service_other' => (int) $row['id']]);
            return 'بازگشت وجه ثبت نشد. پرونده باز می‌ماند.';
        }
        Store::clearCache(['user', 'service_other']);
        $case = RecoveryStore::findById($pdo, (int) $case['id']) ?? $case;
        $payment = self::payment($row);
        if ($price > 0) {
            \Faoxima\Telegram\Media\EventMedia::notify(\Faoxima\Telegram\Media\EventMedia::REFUND, (string) $row['id_user'], $payment['display_order']);
            RecoveryNotifier::customer($pdo, $case, 'outcome_notified_at', 'payment_recovery_refunded_wallet', [
                'order_id' => $payment['display_order'],
                'amount' => \Faoxima\Core\Support\Formatting::rxFormatToman($price),
            ]);
        }
        return 'مبلغ ' . \Faoxima\Core\Support\Formatting::rxFormatToman($price) . ' تومان به کیف پول مشتری برگشت داده شد.';
    }
}
