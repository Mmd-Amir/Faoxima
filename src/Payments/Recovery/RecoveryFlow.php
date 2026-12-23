<?php

namespace Faoxima\Payments\Recovery;

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\FulfillmentRuntime;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use RuntimeException;
use Throwable;

final class RecoveryFlow
{
    private static ?string $forced = null;

    public static function deferred(string $orderId): ?array
    {
        if ($orderId === '' || self::$forced === $orderId) {
            return null;
        }
        $pdo = RecoveryStore::pdo();
        if ($pdo === null) {
            return null;
        }
        try {
            if (!RecoveryStore::ensure($pdo)) {
                return null;
            }
            $row = RecoveryStore::find($pdo, $orderId);
        } catch (Throwable $e) {
            return null;
        }
        if ($row === null) {
            return null;
        }
        if ((string) $row['state'] === 'manual_review') {
            return Claims::result('manual_review', 'recovery_manual_review');
        }
        if ((string) $row['state'] === 'pending' && (int) $row['attempts'] > 0 && (int) ($row['next_attempt_at'] ?? 0) > time()) {
            return Claims::result('retryable', 'recovery_scheduled');
        }
        return null;
    }

    public static function confirmed(string $orderId): void
    {
        $pdo = RecoveryStore::pdo();
        if ($pdo === null || $orderId === '') {
            return;
        }
        try {
            if (!$pdo->inTransaction()) {
                RecoveryStore::ensure($pdo);
            }
            RecoveryStore::track($pdo, RecoveryStore::payment($pdo, $orderId));
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_CONFIRMED_FAILED', $e->getMessage(), ['id_order' => $orderId]);
        }
    }

    public static function observe(string $orderId, $result)
    {
        if (!is_array($result) || $orderId === '') {
            return $result;
        }
        $pdo = RecoveryStore::pdo();
        if ($pdo === null || $pdo->inTransaction()) {
            return $result;
        }
        try {
            self::afterAttempt($pdo, $orderId, $result);
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_OBSERVE_FAILED', $e->getMessage(), ['id_order' => $orderId]);
        }
        return $result;
    }

    private static function afterAttempt(PDO $pdo, string $orderId, array $result): void
    {
        $payment = RecoveryStore::payment($pdo, $orderId);
        if (!RecoveryStore::eligible($pdo, $payment)) {
            return;
        }
        $status = (string) ($result['status'] ?? '');
        $reason = (string) ($result['reason'] ?? '');
        $pf = Store::fetch($pdo, $orderId);
        $local = RecoveryProbe::localOutcome($payment, $pf);
        if ($local !== null || in_array($status, ['completed', 'already_completed', 'refunded'], true)) {
            $outcome = $local ?? ($status === 'refunded' ? 'refunded' : 'delivered');
            if (($result['resolved'] ?? '') === 'wallet_credit' && $outcome === 'delivered') {
                $outcome = 'wallet_credit';
            }
            self::finish($pdo, $payment, $outcome, self::$forced === $orderId);
            return;
        }
        $pfState = is_array($pf) ? (string) ($pf['state'] ?? '') : '';
        $windowOnly = $status === 'manual_review' && $reason === 'cron_window_elapsed' && (int) ($payment['fulfillment_recovery'] ?? 0) !== 1
            && !in_array($pfState, ['manual_review', 'failed'], true);
        if ($windowOnly) {
            $status = 'retryable';
        }
        if ($status === 'manual_review' || $status === 'failed' || in_array($pfState, ['manual_review', 'failed'], true)) {
            $cause = $reason !== '' ? $reason : (is_array($pf) ? (string) ($pf['last_error'] ?? '') : '');
            self::escalateOrder($pdo, $payment, $cause !== '' ? $cause : $status);
            return;
        }
        if ($status === 'already_processing') {
            if (RecoveryStore::find($pdo, $orderId) === null) {
                RecoveryStore::register($pdo, $payment, $reason, false);
            }
            return;
        }
        $row = RecoveryStore::register($pdo, $payment, $reason !== '' ? $reason : $status, true);
        if ($row === null || (string) $row['state'] !== 'pending') {
            return;
        }
        if ((int) $row['attempts'] >= RecoveryStore::MAX_ATTEMPTS) {
            self::escalateOrder($pdo, $payment, 'recovery_attempts_exhausted: ' . $reason);
            return;
        }
        RecoveryNotifier::customer($pdo, $row, 'pending_notified_at', RecoveryNotifier::pendingTemplate((string) $row['operation']));
    }

    public static function escalate(string $orderId, string $reason, array $ctx = []): bool
    {
        $pdo = RecoveryStore::pdo();
        if ($pdo === null || $pdo->inTransaction()) {
            return false;
        }
        try {
            $payment = RecoveryStore::payment($pdo, $orderId);
            if (!RecoveryStore::eligible($pdo, $payment)) {
                return false;
            }
            $local = RecoveryProbe::localOutcome($payment, Store::fetch($pdo, $orderId));
            if ($local !== null) {
                self::finish($pdo, $payment, $local);
                return true;
            }
            self::escalateOrder($pdo, $payment, $reason);
            return true;
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_ESCALATE_FAILED', $e->getMessage(), ['id_order' => $orderId]);
            return false;
        }
    }

    private static function escalateOrder(PDO $pdo, array $payment, string $reason): void
    {
        $orderId = (string) $payment['id_order'];
        $row = RecoveryStore::find($pdo, $orderId) ?? RecoveryStore::register($pdo, $payment, $reason, false);
        if ($row === null || !in_array((string) $row['state'], ['pending', 'manual_review'], true)) {
            return;
        }
        RecoveryStore::markReview($pdo, $orderId, $reason);
        self::hold($pdo, $orderId, $reason);
        $row = RecoveryStore::find($pdo, $orderId);
        if ($row === null) {
            return;
        }
        \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_MANUAL_REVIEW', $reason, ['id_order' => $orderId]);
        RecoveryNotifier::alert($pdo, $row, $payment);
        RecoveryNotifier::customer($pdo, $row, 'review_notified_at', 'payment_recovery_manual_review');
    }

    private static function hold(PDO $pdo, string $orderId, string $reason): void
    {
        try {
            Store::tx($pdo, static function (PDO $pdo) use ($orderId, $reason) {
                $now = time();
                $payment = Store::lockPayment($pdo, $orderId);
                $record = Store::lockRecord($pdo, $orderId);
                if ($payment === null || $record === null || (int) ($payment['direct_payment_done'] ?? 0) === 1) {
                    return;
                }
                $state = (string) $record['state'];
                $leased = (int) ($record['lease_expires_at'] ?? 0) > $now;
                if (in_array($state, ['completed', 'manual_review'], true) || ($leased && $state !== 'failed')) {
                    if ($state === 'manual_review') {
                        Store::setPaymentStatus($pdo, $orderId, 'manual_review', ['processing', 'reconciling']);
                    }
                    return;
                }
                $pdo->prepare("UPDATE payment_fulfillment SET state = 'manual_review', last_error = ?, lease_expires_at = NULL, updated_at = ? WHERE id_order = ?")
                    ->execute([RecoveryStore::clip($reason), $now, $orderId]);
                Store::setPaymentStatus($pdo, $orderId, 'manual_review', ['processing', 'reconciling']);
            });
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_HOLD_FAILED', $e->getMessage(), ['id_order' => $orderId]);
        }
        Store::clearCache();
    }

    public static function finish(PDO $pdo, array $payment, string $outcome, bool $completion = false): void
    {
        $orderId = (string) $payment['id_order'];
        $row = RecoveryStore::find($pdo, $orderId);
        if ($row === null || !in_array((string) $row['state'], ['pending', 'manual_review'], true)) {
            return;
        }
        if ($completion) {
            if (RecoveryStore::startFollowup($pdo, $orderId, $outcome)) {
                RecoveryNotifier::editAlert(RecoveryStore::find($pdo, $orderId) ?? $row, $payment);
            }
            return;
        }
        if (RecoveryStore::close($pdo, $orderId, $outcome)) {
            RecoveryNotifier::editAlert(RecoveryStore::find($pdo, $orderId) ?? $row, $payment);
        }
    }

    private static function completeMethod(PDO $pdo, array $payment, array $row, string $outcome): void
    {
        $orderId = (string) $payment['id_order'];
        $csp = null;
        if (\Faoxima\Payments\Receipts\Settings::hasSchema($pdo, true)) {
            $receipt = $pdo->prepare("SELECT state, deposit_id, received_rial, payable_rial FROM card_sms_payment WHERE id_order = ? LIMIT 1");
            $receipt->execute([$orderId]);
            $csp = $receipt->fetch(PDO::FETCH_ASSOC);
        }
        if (is_array($csp)) {
            if (!in_array((string) $csp['state'], ['approved', 'credited'], true)) {
                $resolution = $csp['deposit_id'] !== null ? 'auto'
                    : ($csp['received_rial'] === null ? 'admin_unverified' : ((int) $csp['received_rial'] < (int) $csp['payable_rial'] ? 'admin_shortfall' : 'admin_approved'));
                \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_after_approval($orderId, $resolution, 'system', null, false, true);
            }
            $receipt->execute([$orderId]);
            $finalReceipt = $receipt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($finalReceipt) || !in_array((string) $finalReceipt['state'], ['approved', 'credited'], true)) {
                throw new RuntimeException('receipt_not_finalized');
            }
            if ($outcome === 'delivered' && $finalReceipt['state'] === 'approved') {
                \Faoxima\Payments\Receipts\ReceiptAudit::cashback($pdo, $payment, true);
            }
            return;
        }
        if ($outcome !== 'delivered') {
            return;
        }
        if (($payment['Payment_Method'] ?? '') === \Faoxima\Payments\Gateways\Blufox\Settings::METHOD) {
            \Faoxima\Payments\Receipts\ReceiptAudit::cashback($pdo, $payment, true);
            return;
        }
        if (($payment['Payment_Method'] ?? '') === 'dornapal' && !empty($payment['dornapal_abandoned_at'])) {
            return;
        }
        $key = trim((string) ($row['cashback_key'] ?? ''));
        if ($key === '') {
            $key = match (strtolower((string) ($payment['Payment_Method'] ?? ''))) {
                'cart to cart' => 'chashbackcart',
                'zarinpal' => 'chashbackzarinpal',
                'iranpay2' => 'chashbackiranpay2',
                'cubepay' => 'chashbackcubepay',
                'tonpay' => 'chashbacktonpay',
                'abangateway' => 'chashbackabangateway',
                'residesh' => 'chashbackresidesh',
                'dornapal' => 'chashbackdornapal',
                default => '',
            };
        }
        if ($key !== '') {
            self::creditCashback($pdo, $payment, $key);
        }
    }

    private static function creditCashback(PDO $pdo, array $payment, string $key): void
    {
        $user = \Faoxima\Core\Database\Db::select('user', '*', 'id', (string) $payment['id_user'], 'select');
        if (!is_array($user)) {
            throw new RuntimeException('cashback_user_unavailable');
        }
        $amount = \Faoxima\Payments\Settlement\Cashback::applyCashback($pdo, $payment, $user, $key, true);
        if ($amount > 0 && function_exists('sendmessage')) {
            sendmessage($user['id'], \Faoxima\Telegram\Support\MessageTemplates::get('notify_cashback_gift', ['amount' => \Faoxima\Core\Support\Formatting::rxFormatToman($amount)]), null, 'HTML');
        }
    }

    public static function rememberCashback(string $orderId, string $key): void
    {
        $pdo = RecoveryStore::pdo();
        if ($pdo === null || $key === '') {
            return;
        }
        try {
            if (RecoveryStore::ensure($pdo)) {
                RecoveryStore::rememberCashback($pdo, $orderId, $key);
            }
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_CASHBACK_KEY_FAILED', $e->getMessage(), ['id_order' => $orderId]);
        }
    }

    public static function retryCompletedFollowup($runtimePdo, string $orderId, string $cashbackKey = ''): void
    {
        if (!($runtimePdo instanceof PDO) || $runtimePdo->inTransaction() || $orderId === '' || !RecoveryStore::ensure($runtimePdo)) {
            return;
        }
        try {
            $row = RecoveryStore::find($runtimePdo, $orderId);
            if ($row === null || !in_array((string) $row['state'], ['delivered', 'refunded', 'wallet_credit'], true)) {
                return;
            }
            $payment = RecoveryStore::payment($runtimePdo, $orderId);
            if (!RecoveryStore::eligible($runtimePdo, $payment) || (int) ($payment['direct_payment_done'] ?? 0) !== 1) {
                return;
            }
            RecoveryStore::rememberCashback($runtimePdo, $orderId, $cashbackKey);
            RecoveryStore::startFollowup($runtimePdo, $orderId, (string) $row['state'], true);
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_FOLLOWUP_QUEUE_FAILED', $e->getMessage(), ['id_order' => $orderId]);
        }
    }

    public static function scheduledLater(string $orderId): bool
    {
        $deferred = self::deferred($orderId);
        return $deferred !== null;
    }

    public static function sweep(PDO $pdo, string $image, callable $stop): int
    {
        if (!RecoveryStore::ensure($pdo)) {
            return 0;
        }
        $done = 0;
        try {
            foreach (RecoveryStore::discover($pdo, time(), 20) as $found) {
                if ($stop()) {
                    return $done;
                }
                if ((int) ($found['recovery_deposit_id'] ?? 0) > 0) {
                    \Faoxima\Payments\Receipts\Recovery::processDeposit($pdo, (int) $found['recovery_deposit_id'], $image, (string) $found['id_order']);
                } else {
                    RecoveryStore::registerConfirmed($pdo, $found, time());
                }
                $done++;
            }
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_DISCOVERY_FAILED', $e->getMessage());
        }
        foreach (RecoveryStore::due($pdo, time(), 20) as $row) {
            if ($stop()) {
                break;
            }
            try {
                self::recoverOne($pdo, $row, $image);
            } catch (Throwable $e) {
                \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_ROW_FAILED', $e->getMessage(), ['id_order' => (string) $row['id_order']]);
                RecoveryStore::reschedule($pdo, (int) $row['id'], RecoveryStore::delay((int) $row['attempts'] + 1), true, 'recovery_error');
            }
            $done++;
        }
        return $done;
    }

    private static function recoverOne(PDO $pdo, array $row, string $image): void
    {
        $orderId = (string) $row['id_order'];
        $id = (int) $row['id'];
        $started = time();
        $payment = RecoveryStore::payment($pdo, $orderId);
        if (str_starts_with((string) $row['state'], 'post_')) {
            self::recoverFollowup($pdo, $row, $payment);
            return;
        }
        if ($payment === null) {
            RecoveryStore::close($pdo, $orderId, 'closed');
            return;
        }
        $pf = Store::fetch($pdo, $orderId);
        $local = RecoveryProbe::localOutcome($payment, $pf);
        if ($local !== null) {
            if (is_array($pf) && (string) $pf['state'] === 'completed' && (int) ($payment['direct_payment_done'] ?? 0) === 0) {
                FulfillmentRuntime::rx_pf_recover($orderId);
            }
            self::finish($pdo, RecoveryStore::payment($pdo, $orderId) ?? $payment, $local, true);
            return;
        }
        $pfState = is_array($pf) ? (string) ($pf['state'] ?? '') : '';
        $status = (string) ($payment['payment_Status'] ?? '');
        if (in_array($pfState, ['manual_review', 'failed'], true)) {
            self::escalateOrder($pdo, $payment, (string) ($pf['last_error'] ?? $pfState));
            return;
        }
        if (in_array(strtolower($status), ['manual_review', 'reject', 'cancelled'], true)) {
            self::escalateOrder($pdo, $payment, 'payment_status_' . $status);
            return;
        }
        if ((int) $row['attempts'] >= RecoveryStore::MAX_ATTEMPTS) {
            self::escalateOrder($pdo, $payment, 'recovery_attempts_exhausted: ' . (string) ($row['last_error'] ?? ''));
            return;
        }
        $token = null;
        $releaseTo = 'waiting';
        if (in_array($status, ['processing', 'reconciling', 'paid'], true)) {
            $recovered = FulfillmentRuntime::rx_pf_recover($orderId);
            $outcome = (string) ($recovered['status'] ?? '');
            if ($outcome === 'claimed' || $outcome === 'reconcile') {
                $token = (string) $recovered['token'];
            } elseif ($outcome === 'finalized') {
                self::finish($pdo, RecoveryStore::payment($pdo, $orderId) ?? $payment, 'delivered', true);
                return;
            } elseif ($outcome === 'busy') {
                RecoveryStore::reschedule($pdo, $id, 60, false);
                return;
            } elseif ($outcome === 'released') {
                RecoveryStore::reschedule($pdo, $id, 30, false);
                return;
            } elseif ($outcome === 'manual_review' || $outcome === 'not_eligible' || $outcome === 'rejected') {
                self::escalateOrder($pdo, $payment, 'recover_' . $outcome . (isset($recovered['reason']) ? ': ' . (string) $recovered['reason'] : ''));
                return;
            } else {
                RecoveryStore::reschedule($pdo, $id, RecoveryStore::delay((int) $row['attempts'] + 1), true, 'recover_' . ($outcome !== '' ? $outcome : 'error'));
                return;
            }
        } elseif (in_array($status, ['waiting', 'Unpaid', 'expire'], true)) {
            $claim = FulfillmentRuntime::rx_pf_claim($orderId, ['from' => [$status], 'to' => 'processing']);
            $outcome = (string) ($claim['status'] ?? '');
            if ($outcome === 'claimed') {
                $token = (string) $claim['token'];
                $releaseTo = $status;
            } elseif ($outcome === 'already_completed') {
                $fresh = RecoveryStore::payment($pdo, $orderId) ?? $payment;
                self::finish($pdo, $fresh, RecoveryProbe::localOutcome($fresh, Store::fetch($pdo, $orderId)) ?? 'delivered', true);
                return;
            } elseif ($outcome === 'manual_review' || $outcome === 'not_eligible') {
                self::escalateOrder($pdo, $payment, 'claim_' . $outcome);
                return;
            } elseif ($outcome === 'busy') {
                RecoveryStore::reschedule($pdo, $id, 60, false);
                return;
            } else {
                RecoveryStore::reschedule($pdo, $id, RecoveryStore::delay((int) $row['attempts'] + 1), true, 'claim_' . ($outcome !== '' ? $outcome : 'error'));
                return;
            }
        } else {
            RecoveryStore::reschedule($pdo, $id, RecoveryStore::delay((int) $row['attempts'] + 1), true, 'payment_status_' . $status);
            return;
        }
        $run = self::runAttempt($pdo, $orderId, $token, $image, $releaseTo);
        RecoveryStore::rescheduleIfDue($pdo, $id, $started, 'delivery_' . (string) ($run['result']['status'] ?? 'unknown'));
    }

    private static function recoverFollowup(PDO $pdo, array $row, ?array $payment): void
    {
        $error = null;
        try {
            if ($payment === null) {
                throw new RuntimeException('payment_missing');
            }
            if ((int) ($payment['direct_payment_done'] ?? 0) !== 1) {
                $orderId = (string) $row['id_order'];
                Store::tx($pdo, static function (PDO $pdo) use ($orderId): void {
                    $payment = Store::lockPayment($pdo, $orderId);
                    $fulfillment = Store::lockRecord($pdo, $orderId);
                    if ($payment !== null && ($fulfillment['state'] ?? '') === 'completed') {
                        Store::markPaidDone($pdo, $orderId);
                    }
                });
                Store::clearCache();
                $payment = RecoveryStore::payment($pdo, (string) $row['id_order']) ?? $payment;
                if ((int) ($payment['direct_payment_done'] ?? 0) !== 1) {
                    throw new RuntimeException('payment_completion_not_recorded');
                }
            }
            self::completeMethod($pdo, $payment, $row, substr((string) $row['state'], 5));
        } catch (Throwable $e) {
            $error = $e->getMessage();
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_COMPLETION_FAILED', $error, ['id_order' => (string) $row['id_order']]);
        }
        if (!RecoveryStore::updateFollowup($pdo, $row, $error) || $payment === null) {
            return;
        }
        $fresh = RecoveryStore::findById($pdo, (int) $row['id']) ?? $row;
        if ($error === null) {
            RecoveryNotifier::editAlert($fresh, $payment);
        } elseif ($fresh['next_attempt_at'] === null) {
            RecoveryNotifier::alert($pdo, $fresh, $payment);
        }
    }

    private static function runAttempt(PDO $pdo, string $orderId, string $token, string $image, string $releaseTo): array
    {
        self::$forced = $orderId;
        try {
            $result = \Faoxima\Services\Fulfillment\Delivery::attemptClaimedDelivery($orderId, $token, $image, static function (Throwable $e) use ($orderId) {
                \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_DIRECT_PAYMENT_THROWABLE', $e->getMessage(), [
                    'id_order' => $orderId,
                    'class' => get_class($e),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            });
        } finally {
            self::$forced = null;
        }
        $settle = \Faoxima\Payments\Fulfillment\Settlement::settle($pdo, $orderId, $token, $result, $releaseTo, 'manual_review');
        return ['result' => $result, 'settle' => $settle];
    }

    public static function publicState($runtimePdo, ?array $report): ?array
    {
        if (!($runtimePdo instanceof PDO) || !is_array($report) || $runtimePdo->inTransaction()) {
            return null;
        }
        try {
            if (!RecoveryStore::eligible($runtimePdo, $report)) {
                return null;
            }
            $orderId = (string) $report['id_order'];
            $payment = RecoveryStore::payment($runtimePdo, $orderId) ?? $report;
            $row = RecoveryStore::find($runtimePdo, $orderId);
            $local = RecoveryProbe::localOutcome($payment, Store::fetch($runtimePdo, $orderId));
            if ($local !== null) {
                $state = is_array($row) && in_array((string) $row['state'], ['wallet_credit', 'post_wallet_credit'], true)
                    ? 'wallet_credit' : ($local === 'delivered' ? 'completed' : $local);
                $message = is_array($row) && $state === 'refunded' ? RecoveryNotifier::publicMessage('refunded', $row, $payment) : '';
                return ['state' => $state, 'message' => strip_tags($message)];
            }
            if (is_array($row) && in_array((string) $row['state'], ['pending', 'manual_review'], true)) {
                return ['state' => (string) $row['state'], 'message' => strip_tags(RecoveryNotifier::publicMessage((string) $row['state'], $row, $payment))];
            }
            if (in_array((string) ($payment['payment_Status'] ?? ''), ['paid', 'processing', 'reconciling', 'manual_review'], true)) {
                $operation = Claims::operationType($payment['id_invoice'] ?? '');
                return ['state' => 'pending', 'message' => strip_tags(RecoveryNotifier::publicMessage('pending', ['operation' => $operation], $payment))];
            }
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_PUBLIC_STATE_FAILED', $e->getMessage(), ['id_order' => (string) ($report['id_order'] ?? '')]);
        }
        return null;
    }

    public static function subject(PDO $pdo, array $row): ?array
    {
        return WalletOperationReview::owns($row) ? WalletOperationReview::paymentFor($pdo, $row) : RecoveryStore::payment($pdo, (string) $row['id_order']);
    }

    public static function refundQuote(PDO $pdo, array $payment): array
    {
        $external = max(0, (int) round((float) ($payment['price'] ?? 0)));
        $wallet = 0;
        try {
            $stmt = $pdo->prepare("SELECT wallet_amount FROM checkout_order WHERE settle_order_id = ? AND wallet_state = 'debited' AND status NOT IN ('completed', 'resolved_credit', 'failed') ORDER BY id DESC LIMIT 1");
            $stmt->execute([(string) $payment['id_order']]);
            $value = $stmt->fetchColumn();
            $wallet = $value === false ? 0 : max(0, (int) $value);
        } catch (Throwable $e) {
            $wallet = 0;
        }
        return ['external' => $external, 'wallet_share' => $wallet, 'total' => $external + $wallet];
    }

    public static function checkStatus(int $id, $managePanel, string $image): string
    {
        $pdo = RecoveryStore::pdo();
        if ($pdo === null || !RecoveryStore::ensure($pdo)) {
            return 'اتصال به پایگاه داده برقرار نشد.';
        }
        $row = RecoveryStore::findById($pdo, $id);
        if ($row !== null && WalletOperationReview::owns($row)) {
            return WalletOperationReview::check($pdo, $row, $managePanel);
        }
        $payment = $row !== null ? RecoveryStore::payment($pdo, (string) $row['id_order']) : null;
        if ($row === null || $payment === null) {
            return 'سفارش پیدا نشد.';
        }
        $orderId = (string) $row['id_order'];
        $pf = Store::fetch($pdo, $orderId);
        $probe = RecoveryProbe::inspect($pdo, $payment, $pf, $managePanel);
        $state = (string) $probe['state'];
        if (in_array($state, ['delivered', 'refunded', 'wallet_credit'], true)) {
            if (is_array($pf) && (string) $pf['state'] === 'completed' && (int) ($payment['direct_payment_done'] ?? 0) === 0) {
                Store::tx($pdo, static fn (PDO $pdo) => Store::markPaidDone($pdo, $orderId));
                Store::clearCache();
            }
            self::finish($pdo, RecoveryStore::payment($pdo, $orderId) ?? $payment, $state, true);
            return match ($state) {
                'refunded' => 'بازگشت وجه این سفارش قبلاً ثبت شده بود.',
                'wallet_credit' => 'مبلغ این سفارش قبلاً به کیف پول واریز شده بود.',
                default => 'عملیات سفارش قبلاً تکمیل شده بود.',
            };
        }
        if ($state === 'in_progress') {
            return 'سفارش هم‌اکنون در حال پردازش است. کمی بعد دوباره بررسی کنید.';
        }
        if ($state === 'uncertain') {
            return 'وضعیت سرویس در پنل قطعی نیست (' . (string) ($probe['detail'] ?? 'unknown') . '). پرونده باز می‌ماند و عملیات تکرار نشد.';
        }
        if ($state === 'not_applied' && (string) $row['operation'] !== 'wallet') {
            return 'تغییری از این سفارش در پنل دیده نشد. در صورت نیاز می‌توانید بازگشت وجه را ثبت کنید.';
        }
        if ((string) $row['state'] !== 'manual_review') {
            return 'این پرونده دیگر باز نیست.';
        }
        $token = self::reopen($pdo, $orderId);
        if ($token === null) {
            return 'پرونده برای تکمیل باز نشد؛ احتمالاً هم‌زمان در حال پردازش است.';
        }
        $run = self::runAttempt($pdo, $orderId, $token, $image, self::releaseTarget($payment));
        $fresh = RecoveryStore::payment($pdo, $orderId) ?? $payment;
        $outcome = RecoveryProbe::localOutcome($fresh, Store::fetch($pdo, $orderId));
        if ($outcome !== null) {
            self::finish($pdo, $fresh, $outcome, true);
            return 'نتیجه ثبت شد و پیام معمول برای مشتری ارسال شد.';
        }
        self::escalateOrder($pdo, $fresh, 'check_status_' . (string) ($run['result']['reason'] ?? ($run['result']['status'] ?? 'unknown')));
        return 'ثبت نتیجه کامل نشد. پرونده باز می‌ماند.';
    }

    private static function releaseTarget(array $payment): string
    {
        $status = (string) ($payment['payment_Status'] ?? '');
        return in_array($status, ['waiting', 'Unpaid', 'expire'], true) ? $status : 'waiting';
    }

    private static function reopen(PDO $pdo, string $orderId): ?string
    {
        try {
            $token = Store::tx($pdo, static function (PDO $pdo) use ($orderId): ?string {
                $now = time();
                $payment = Store::lockPayment($pdo, $orderId);
                $record = Store::lockRecord($pdo, $orderId);
                if ($payment === null || $record === null || (int) ($payment['direct_payment_done'] ?? 0) === 1) {
                    return null;
                }
                $state = (string) $record['state'];
                if (!in_array($state, ['manual_review', 'failed', 'released', 'claimed', 'applying', 'reconciling'], true)
                    || (in_array($state, ['claimed', 'applying', 'reconciling'], true) && (int) ($record['lease_expires_at'] ?? 0) > $now)) {
                    return null;
                }
                $token = Claims::newToken();
                $pdo->prepare("UPDATE payment_fulfillment SET state = 'reconciling', processing_token = ?, lease_expires_at = ?, updated_at = ? WHERE id_order = ?")
                    ->execute([$token, $now + RX_PF_LEASE_SECONDS, $now, $orderId]);
                Store::setPaymentStatus($pdo, $orderId, 'reconciling', ['manual_review', 'processing']);
                return $token;
            });
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_REOPEN_FAILED', $e->getMessage(), ['id_order' => $orderId]);
            return null;
        }
        Store::clearCache();
        return $token;
    }

    public static function refund(int $id, string $administrator, $managePanel): string
    {
        $pdo = RecoveryStore::pdo();
        if ($pdo === null || !RecoveryStore::ensure($pdo)) {
            return 'اتصال به پایگاه داده برقرار نشد.';
        }
        $row = RecoveryStore::findById($pdo, $id);
        if ($row !== null && (string) $row['state'] === 'manual_review' && WalletOperationReview::owns($row)) {
            return WalletOperationReview::refund($pdo, $row, $administrator, $managePanel);
        }
        $payment = $row !== null ? RecoveryStore::payment($pdo, (string) $row['id_order']) : null;
        if ($row === null || $payment === null) {
            return 'سفارش پیدا نشد.';
        }
        if ((string) $row['state'] !== 'manual_review') {
            return 'این پرونده دیگر باز نیست.';
        }
        if ((string) $row['operation'] === 'wallet') {
            return 'بازگشت وجه برای شارژ کیف پول کاربرد ندارد. از «بررسی وضعیت» استفاده کنید.';
        }
        $orderId = (string) $row['id_order'];
        $pf = Store::fetch($pdo, $orderId);
        $probe = RecoveryProbe::inspect($pdo, $payment, $pf, $managePanel);
        $state = (string) $probe['state'];
        if (in_array($state, ['delivered', 'refunded', 'wallet_credit'], true)) {
            self::finish($pdo, $payment, $state, true);
            return 'سفارش پیش‌تر نهایی شده بود؛ بازگشت وجه انجام نشد.';
        }
        if ($state === 'applied') {
            return 'تغییر سفارش در پنل دیده شد؛ بازگشت وجه مسدود است. «بررسی وضعیت» را بزنید تا سفارش تکمیل شود.';
        }
        if ($state !== 'not_applied') {
            return 'وضعیت سرویس در پنل قطعی نیست؛ بازگشت وجه انجام نشد و پرونده باز می‌ماند.';
        }
        $quote = self::refundQuote($pdo, $payment);
        \Faoxima\Orders\Checkout\Schema::ensureSchema($pdo);
        try {
            $outcome = Store::tx($pdo, static function (PDO $pdo) use ($orderId, $administrator, $quote): array {
                $now = time();
                $locked = Store::lockPayment($pdo, $orderId);
                $record = Store::lockRecord($pdo, $orderId);
                $case = $pdo->prepare("SELECT state FROM fulfillment_recovery WHERE id_order = ? FOR UPDATE");
                $case->execute([$orderId]);
                if ($locked === null || $case->fetchColumn() !== 'manual_review'
                    || (int) ($locked['direct_payment_done'] ?? 0) === 1 || RecoveryProbe::refundMarked($locked)) {
                    return ['status' => 'closed'];
                }
                if ($record !== null && ((string) $record['state'] === 'completed'
                    || (in_array((string) $record['state'], ['claimed', 'applying', 'reconciling'], true) && (int) ($record['lease_expires_at'] ?? 0) > $now))) {
                    return ['status' => 'busy'];
                }
                $refund = $quote['external'] > 0
                    ? \Faoxima\Payments\Settlement\Refunds::paymentOnce($pdo, $orderId, (string) $locked['id_user'], $quote['external'], 'بازگشت وجه پس از بررسی مدیر - سفارش تکمیل نشد', null)
                    : 'refunded';
                if ($refund !== 'refunded') {
                    throw new RuntimeException('refund_' . $refund);
                }
                $released = \Faoxima\Orders\Checkout\Settlement::releaseFailedFulfillment($pdo, $orderId, 'admin_refund');
                if ($released === 'error' || ($quote['wallet_share'] > 0 && $released !== 'wallet_restored')) {
                    throw new RuntimeException('wallet_share_' . $released);
                }
                $total = $quote['external'] + ($released === 'wallet_restored' ? $quote['wallet_share'] : 0);
                if ($record !== null) {
                    $pdo->prepare("UPDATE payment_fulfillment SET state = 'failed', last_error = 'admin_refund', lease_expires_at = NULL, updated_at = ? WHERE id_order = ?")
                        ->execute([$now, $orderId]);
                }
                $pdo->prepare("UPDATE fulfillment_recovery SET state = 'refunded', next_attempt_at = NULL, refunded_at = ?, refunded_by = ?, refund_amount = ?, closed_at = ?, updated_at = ? WHERE id_order = ? AND state = 'manual_review'")
                    ->execute([$now, substr($administrator, 0, 64), $total, $now, $now, $orderId]);
                return ['status' => 'refunded', 'total' => $total];
            });
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('FULFILLMENT_RECOVERY_REFUND_FAILED', $e->getMessage(), ['id_order' => $orderId]);
            return 'بازگشت کامل وجه ثبت نشد و هیچ بخشی از آن پرداخت نشد. پرونده باز می‌ماند.';
        }
        Store::clearCache(['Payment_report', 'user', 'checkout_order']);
        if ($outcome['status'] === 'busy') {
            return 'سفارش هم‌اکنون در حال پردازش است؛ بازگشت وجه انجام نشد.';
        }
        if ($outcome['status'] !== 'refunded') {
            return 'وضعیت سفارش تغییر کرده است؛ بازگشت وجه انجام نشد.';
        }
        $total = (int) $outcome['total'];
        $note = 'مبلغ ' . \Faoxima\Core\Support\Formatting::rxFormatToman($total) . ' تومان'
            . ($quote['wallet_share'] > 0 ? ' (شامل سهم کیف پول)' : '') . ' به کیف پول مشتری برگشت داده شد.';
        $row = RecoveryStore::findById($pdo, $id) ?? $row;
        if ($total > 0) {
            \Faoxima\Telegram\Media\EventMedia::notify(\Faoxima\Telegram\Media\EventMedia::REFUND, (string) $row['id_user'], $orderId);
            RecoveryNotifier::customer($pdo, $row, 'outcome_notified_at', 'payment_recovery_refunded_wallet', [
                'amount' => \Faoxima\Core\Support\Formatting::rxFormatToman($total),
            ]);
        }
        return $note;
    }
}
