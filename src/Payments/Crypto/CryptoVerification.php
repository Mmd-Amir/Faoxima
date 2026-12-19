<?php

namespace Faoxima\Payments\Crypto;

use PDO;
use Throwable;

final class CryptoVerification
{
    private const REASONS_FA = [
        'paid' => 'پرداخت تایید شد.',
        'pending' => 'تراکنش ثبت شد و در حال بررسی روی شبکه است. نتیجه به‌محض تایید نمایش داده می‌شود.',
        'review' => 'تراکنش شما در حالت «در انتظار بررسی ادمین» است. پس از تصمیم ادمین نتیجه اعلام می‌شود.',
        'awaiting_payment' => 'در انتظار پرداخت شما.',
        'awaiting_deposit' => 'در انتظار واریز. پس از ارسال مبلغ، روی «بررسی وضعیت پرداخت» بزنید.',
        'throttled' => 'بررسی اخیراً انجام شده است. لطفاً چند ثانیه دیگر دوباره تلاش کنید.',
        'invalid-hash' => 'هش معتبری در متن ارسالی پیدا نشد. هش تراکنش یا لینک اکسپلورر را ارسال کنید، نه آدرس کیف پول.',
        'hash-already-used' => 'این تراکنش قبلاً برای فاکتور دیگری تایید شده است.',
        'order-not-found' => 'فاکتور پیدا نشد.',
        'order-not-pending' => 'این فاکتور دیگر در حالت انتظار پرداخت نیست.',
        'order-paid' => 'این فاکتور قبلاً پرداخت شده است.',
        'hash-not-needed' => 'برای این فاکتور نیازی به ارسال هش نیست؛ پس از پرداخت روی «بررسی وضعیت پرداخت» بزنید.',
        'tx-not-found' => 'تراکنش روی شبکه پیدا نشد. مطمئن شوید هش درست است و تراکنش تایید شده باشد، سپس دوباره ارسال کنید.',
        'tx-not-confirmed' => 'تراکنش هنوز روی شبکه تایید نشده است. چند دقیقه بعد دوباره تلاش کنید.',
        'provider-unavailable' => 'سرویس شبکه موقتاً در دسترس نیست. دوباره بررسی می‌شود.',
        'tx-failed' => 'تراکنش روی شبکه ناموفق بوده است.',
        'bad-hash-format' => 'فرمت هش نامعتبر است.',
        'unsupported-currency' => 'این ارز پشتیبانی نمی‌شود.',
        'wrong-recipient' => 'مقصد تراکنش با آدرس کیف پول فاکتور یکسان نیست.',
        'amount-mismatch' => 'مبلغ تراکنش با مبلغ فاکتور دقیقاً برابر نیست. هش تراکنش صحیح را ارسال کنید؛ فاکتور همچنان معتبر است.',
        'memo-mismatch' => 'ممو (Memo / Comment) تراکنش با ممو فاکتور یکسان نیست.',
        'tx-before-invoice' => 'این تراکنش قبل از ساخت فاکتور شما انجام شده است.',
        'tx-after-window' => 'این تراکنش پس از پایان بازه پرداخت فاکتور انجام شده است.',
        'no-eligible-match' => 'این تراکنش با هیچ فاکتور قابل پرداختی تطبیق ندارد.',
        'invoice-closed' => 'فاکتور مربوط به این تراکنش دیگر قابل پرداخت نیست. با پشتیبانی تماس بگیرید.',
        'review-closed' => 'بررسی این تراکنش توسط ادمین بدون تخصیص بسته شد. در صورت نیاز با پشتیبانی تماس بگیرید.',
        'assigned-elsewhere' => 'این تراکنش توسط ادمین به فاکتور دیگری اختصاص یافت. فاکتور شما همچنان معتبر است و می‌توانید تراکنش صحیح را ارسال کنید.',
        'too-many-attempts' => 'تعداد تلاش‌های ثبت هش برای این فاکتور به حد مجاز رسیده است.',
        'db-error' => 'خطای داخلی. دوباره تلاش کنید.',
        'cancel-blocked' => 'تا پایان بررسی تراکنش ثبت‌شده، امکان لغو فاکتور وجود ندارد.',
    ];

    public static function reasonText(string $reason): string
    {
        return self::REASONS_FA[$reason] ?? $reason;
    }

    private static function out(bool $ok, string $state, string $reason = '', array $extra = []): array
    {
        return array_merge([
            'ok' => $ok,
            'state' => $state,
            'reason' => $reason,
            'message' => self::reasonText($reason !== '' ? $reason : $state),
        ], $extra);
    }

    private static function maxChecks(): int
    {
        $configured = (int) ManualCrypto::crypto_pay_setting('cryptocheck_max_retries', (string) CryptoPolicy::MAX_PENDING_CHECKS);
        return max(2, min($configured, 60));
    }

    public static function submitHash(string $orderId, string $userId, string $input, string $source): array
    {
        $pdo = CryptoClaims::pdo();
        $lock = \Faoxima\Payments\Settlement\InvoiceActions::cancellationLock($userId, $orderId);
        if ($pdo === null) {
            return self::out(false, 'error', 'db-error');
        }
        try {
            if (!\Faoxima\Payments\Settlement\PendingInvoices::acquireCreationLock($pdo, $lock)) {
                return self::out(false, 'error', 'order-not-pending');
            }
        } catch (\Throwable $e) {
            return self::out(false, 'error', 'db-error');
        }
        try {
            return self::submitOpenInvoiceHash($orderId, $userId, $input, $source);
        } finally {
            \Faoxima\Payments\Settlement\PendingInvoices::releaseCreationLock($pdo, $lock);
        }
    }

    private static function submitOpenInvoiceHash(string $orderId, string $userId, string $input, string $source): array
    {
        $order = CryptoClaims::orderRow($orderId);
        if ($order === null || (string) ($order['id_user'] ?? '') !== $userId) {
            return self::out(false, 'error', 'order-not-found');
        }
        $mode = CryptoPolicy::normalizeMode($order['crypto_verify_mode'] ?? null);
        if ($mode === null) {
            return self::out(false, 'error', 'order-not-pending');
        }
        if ((string) $order['payment_Status'] === 'paid') {
            return self::out(true, 'paid');
        }
        if ($mode !== CryptoPolicy::MODE_HASH) {
            return self::out(false, 'error', 'hash-not-needed');
        }
        if (!CryptoClaims::isPayable($order)) {
            return self::out(false, 'error', 'order-not-pending');
        }
        $currency = (string) $order['crypto_currency'];
        $hash = CryptoHashNormalizer::normalize($input, CryptoPolicy::network($currency));
        if ($hash === null) {
            return self::out(false, 'error', 'invalid-hash');
        }
        $existingClaim = CryptoClaims::claimByHash($currency, $hash);
        if ($existingClaim !== null && (string) $existingClaim['state'] === 'settled' && (string) $existingClaim['order_id'] !== $orderId) {
            return self::out(false, 'rejected', 'hash-already-used', ['hash' => $hash]);
        }
        $verified = ManualCrypto::crypto_lookup_verified_hash($hash);
        if (is_array($verified) && (string) ($verified['order_id'] ?? '') !== $orderId) {
            return self::out(false, 'rejected', 'hash-already-used', ['hash' => $hash]);
        }
        $previous = CryptoClaims::submissionsForOrder($orderId);
        $reuse = null;
        foreach ($previous as $row) {
            if ((string) $row['tx_hash'] === $hash) {
                $reuse = $row;
                break;
            }
        }
        if ($reuse === null && count($previous) >= 10) {
            return self::out(false, 'rejected', 'too-many-attempts', ['hash' => $hash]);
        }
        if ($reuse !== null) {
            $state = (string) $reuse['state'];
            if ($state === 'settled') {
                return self::out(true, 'paid', '', ['hash' => $hash]);
            }
            if ($state === 'review') {
                return self::out(true, 'review', '', ['hash' => $hash]);
            }
            if ($state === 'rejected') {
                $reason = (string) ($reuse['last_reason'] ?? '');
                if (in_array($reason, ['assigned-elsewhere', 'review-closed', 'order-paid'], true)) {
                    return self::out(false, 'rejected', $reason, ['hash' => $hash]);
                }
                CryptoClaims::updateSubmission((int) $reuse['id'], ['state' => 'pending', 'check_count' => 0, 'last_reason' => null, 'submitted_at' => time()]);
            }
            $submission = CryptoClaims::submission((int) $reuse['id']);
        } else {
            $submission = CryptoClaims::createSubmission($orderId, $userId, $hash, $source === 'miniapp' ? 'miniapp' : 'bot');
        }
        if ($submission === null) {
            return self::out(false, 'error', 'db-error');
        }
        $result = self::processSubmission((int) $submission['id'], false);
        $result['hash'] = $hash;
        return $result;
    }

    public static function processSubmission(int $submissionId, bool $notify): array
    {
        $submission = CryptoClaims::submission($submissionId);
        if ($submission === null) {
            return self::out(false, 'error', 'db-error');
        }
        $state = (string) $submission['state'];
        if ($state === 'settled') {
            return self::out(true, 'paid');
        }
        if ($state === 'review') {
            return self::out(true, 'review');
        }
        if ($state === 'rejected') {
            return self::out(false, 'rejected', (string) ($submission['last_reason'] ?? ''));
        }
        $orderId = (string) $submission['order_id'];
        $order = CryptoClaims::orderRow($orderId);
        if ($order === null || CryptoPolicy::normalizeMode($order['crypto_verify_mode'] ?? null) === null) {
            return self::rejectSubmission($submission, 'order-not-found', $notify);
        }
        if ((string) $order['payment_Status'] === 'paid') {
            return self::rejectSubmission($submission, 'order-paid', false);
        }
        if (!CryptoClaims::isPayable($order)) {
            return self::rejectSubmission($submission, 'order-not-pending', $notify);
        }

        $currency = (string) $order['crypto_currency'];
        $wallet = (string) $order['crypto_wallet_to'];
        $lookup = CryptoChain::lookup($currency, (string) $submission['tx_hash']);
        $checks = (int) $submission['check_count'] + 1;
        CryptoClaims::updateSubmission($submissionId, ['check_count' => $checks, 'last_checked_at' => time()]);

        if ($lookup['status'] === 'pending') {
            $expired = $checks >= self::maxChecks() && (time() - (int) $submission['submitted_at']) >= 300;
            if ($expired) {
                $reason = $lookup['reason'] === 'tx-not-confirmed' ? 'tx-not-confirmed' : 'tx-not-found';
                return self::rejectSubmission($submission, $reason, $notify);
            }
            return self::out(true, 'pending', (string) $lookup['reason']);
        }
        if ($lookup['status'] !== 'ok') {
            return self::rejectSubmission($submission, (string) $lookup['reason'], $notify);
        }

        $tx = $lookup['tx'];
        $toWallet = CryptoChain::transfersTo($tx, $currency, $wallet);
        if (empty($toWallet)) {
            return self::rejectSubmission($submission, 'wrong-recipient', $notify);
        }
        $atomic = CryptoPolicy::invoiceAtomic($order);
        $amountHit = null;
        foreach ($toWallet as $transfer) {
            if (CryptoPolicy::atomicEquals($transfer['amount'] ?? '0', $atomic)) {
                $amountHit = $transfer;
                if (!empty($transfer['memo_ok'])) {
                    break;
                }
            }
        }
        if ($amountHit === null) {
            return self::rejectSubmission($submission, 'amount-mismatch', $notify);
        }
        if (empty($amountHit['memo_ok'])) {
            return self::rejectSubmission($submission, 'memo-mismatch', $notify);
        }
        $txTime = (int) ($tx['time'] ?? 0);
        if ($txTime < (int) $order['crypto_created_at']) {
            return self::rejectSubmission($submission, 'tx-before-invoice', $notify);
        }
        if ($txTime > (int) $order['crypto_expires_at']) {
            return self::rejectSubmission($submission, 'tx-after-window', $notify);
        }

        CryptoClaims::updateSubmission($submissionId, ['canonical_hash' => (string) $tx['hash']]);
        $existing = CryptoClaims::claimByHash($currency, (string) $tx['hash']);
        if ($existing !== null && (string) $existing['state'] === 'settled' && (string) $existing['order_id'] !== $orderId) {
            return self::rejectSubmission($submission, 'hash-already-used', $notify);
        }
        $claim = CryptoClaims::upsertClaim($currency, $tx, $wallet);
        if ($claim === null) {
            return self::out(true, 'pending', 'db-error');
        }
        $decision = self::decide($claim, 'submit', $order);
        switch ($decision['outcome']) {
            case 'settled':
                if ((string) $decision['order_id'] === $orderId) {
                    return self::out(true, 'paid');
                }
                return self::rejectSubmission($submission, 'hash-already-used', $notify);
            case 'review':
                return self::out(true, 'review');
            case 'busy':
                return self::out(true, 'pending');
            case 'dismissed':
                return self::rejectSubmission($submission, 'review-closed', $notify);
            case 'closed':
                return self::rejectSubmission($submission, 'invoice-closed', $notify);
            case 'failed':
                if (in_array($decision['reason'], ['invoice-not-payable'], true)) {
                    return self::rejectSubmission($submission, 'order-not-pending', $notify);
                }
                if ($decision['reason'] === 'hash-already-used') {
                    return self::rejectSubmission($submission, 'hash-already-used', $notify);
                }
                return self::out(true, 'pending', (string) $decision['reason']);
        }
        return self::rejectSubmission($submission, 'no-eligible-match', $notify);
    }

    private static function rejectSubmission(array $submission, string $reason, bool $notify): array
    {
        CryptoClaims::updateSubmission((int) $submission['id'], ['state' => 'rejected', 'last_reason' => $reason]);
        if ($notify) {
            self::notifyUser((string) $submission['id_user'], "❌ تراکنش ثبت‌شده برای فاکتور <code>" . htmlspecialchars((string) $submission['order_id']) . "</code> تایید نشد.\n📝 " . htmlspecialchars(self::reasonText($reason)));
        }
        return self::out(false, 'rejected', $reason);
    }

    private static function decide(array $claim, string $trigger, ?array $submitterOrder): array
    {
        $fresh = CryptoClaims::claimById((int) $claim['id']);
        if ($fresh !== null) {
            $claim = $fresh;
        }
        $state = (string) $claim['state'];
        if ($state === 'settled') {
            return ['outcome' => 'settled', 'order_id' => (string) $claim['order_id']];
        }
        if ($state === 'dismissed') {
            return ['outcome' => 'dismissed'];
        }
        if ($state === 'settling') {
            return ['outcome' => 'busy'];
        }
        $candidates = CryptoClaims::candidates($claim);
        $total = count($candidates);
        if ($total === 0) {
            return ['outcome' => 'none'];
        }
        if ($total >= 2) {
            $hasAuto = false;
            foreach ($candidates as $candidate) {
                if ((string) $candidate['crypto_verify_mode'] === CryptoPolicy::MODE_AUTO) {
                    $hasAuto = true;
                    break;
                }
            }
            if ($trigger === 'scan' && !$hasAuto) {
                return ['outcome' => 'wait'];
            }
            return self::openReview($claim, $candidates);
        }
        $candidate = $candidates[0];
        if (empty($candidate['payable'])) {
            return ['outcome' => 'closed', 'order_id' => (string) $candidate['id_order']];
        }
        $submitted = [];
        foreach (CryptoClaims::submissionsForClaim($claim) as $submission) {
            if (in_array((string) $submission['state'], ['pending', 'review'], true)) {
                $submitted[(string) $submission['order_id']] = true;
            }
        }
        $orderId = (string) $candidate['id_order'];
        $isAuto = (string) $candidate['crypto_verify_mode'] === CryptoPolicy::MODE_AUTO;
        $bySubmitter = $trigger === 'submit' && is_array($submitterOrder) && (string) $submitterOrder['id_order'] === $orderId;
        if (!$isAuto && !$bySubmitter && !isset($submitted[$orderId])) {
            return ['outcome' => 'wait'];
        }
        $order = CryptoClaims::orderRow($orderId);
        if ($order === null) {
            return ['outcome' => 'none'];
        }
        $result = CryptoSettlement::settle($order, $claim, $isAuto ? 'auto_scan' : 'hash_user');
        if (!empty($result['ok'])) {
            return ['outcome' => 'settled', 'order_id' => $orderId];
        }
        if (!empty($result['already'])) {
            return ['outcome' => 'settled', 'order_id' => $orderId];
        }
        return ['outcome' => 'failed', 'reason' => (string) ($result['reason'] ?? 'db-error')];
    }

    private static function openReview(array $claim, array $candidates): array
    {
        CryptoClaims::transitionClaim((int) $claim['id'], ['verified', 'review'], 'review');
        $fresh = CryptoClaims::claimById((int) $claim['id']);
        if ($fresh === null) {
            return ['outcome' => 'busy'];
        }
        if ((string) $fresh['state'] === 'settled') {
            return ['outcome' => 'settled', 'order_id' => (string) $fresh['order_id']];
        }
        if ((string) $fresh['state'] === 'dismissed') {
            return ['outcome' => 'dismissed'];
        }
        if ((string) $fresh['state'] !== 'review') {
            return ['outcome' => 'busy'];
        }
        $candidateOrders = [];
        foreach ($candidates as $candidate) {
            $candidateOrders[(string) $candidate['id_order']] = true;
        }
        foreach (CryptoClaims::submissionsForClaim($fresh) as $submission) {
            if ((string) $submission['state'] === 'pending' && isset($candidateOrders[(string) $submission['order_id']])) {
                CryptoClaims::updateSubmission((int) $submission['id'], ['state' => 'review']);
            }
        }
        CryptoReview::publish((int) $fresh['id']);
        return ['outcome' => 'review'];
    }

    public static function processPendingSubmissions(int $limit, ?callable $timeUp = null): int
    {
        $processed = 0;
        foreach (CryptoClaims::pendingSubmissions($limit) as $submission) {
            if ($timeUp !== null && $timeUp()) {
                break;
            }
            try {
                self::processSubmission((int) $submission['id'], true);
                $processed++;
            } catch (Throwable $e) {
                error_log('[crypto] process_submission: ' . $e->getMessage());
            }
        }
        return $processed;
    }

    public static function scanOpenInvoices(?callable $timeUp = null): void
    {
        $pdo = CryptoClaims::pdo();
        if ($pdo === null) {
            return;
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT crypto_currency, crypto_wallet_to, MIN(crypto_created_at) AS since_ts
                   FROM Payment_report
                  WHERE crypto_verify_mode = 'auto'
                    AND payment_Status = 'Unpaid'
                    AND crypto_closed_at IS NULL
                    AND crypto_expires_at >= ?
                  GROUP BY crypto_currency, crypto_wallet_to
                  LIMIT 20"
            );
            $stmt->execute([time() - CryptoPolicy::SUBMIT_GRACE_SECONDS]);
            $groups = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            error_log('[crypto] scan groups: ' . $e->getMessage());
            return;
        }
        foreach ($groups as $group) {
            if ($timeUp !== null && $timeUp()) {
                break;
            }
            self::scanWallet((string) $group['crypto_currency'], (string) $group['crypto_wallet_to'], (int) $group['since_ts'] - 60, $timeUp);
        }
    }

    private static function scanWallet(string $currency, string $wallet, int $since, ?callable $timeUp = null): bool
    {
        $pdo = CryptoClaims::pdo();
        if ($pdo === null || !CryptoPolicy::isVerifiedCurrency($currency)) {
            return false;
        }
        $lockName = 'faoxima_cxscan_' . substr(sha1($currency . '|' . $wallet), 0, 32);
        $locked = false;
        try {
            $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $lock->execute([$lockName]);
            $locked = (int) $lock->fetchColumn() === 1;
            if (!$locked) {
                return false;
            }
            $listing = CryptoChain::listIncoming($currency, $wallet, max(0, $since));
            if (empty($listing['ok'])) {
                return false;
            }
            $handled = 0;
            foreach ($listing['items'] as $item) {
                if ($timeUp !== null && $timeUp()) {
                    break;
                }
                if (++$handled > 60) {
                    break;
                }
                $hash = (string) $item['hash'];
                $claim = CryptoClaims::claimByHash($currency, $hash);
                if ($claim === null) {
                    $tx = null;
                    if (is_array($item['tx'] ?? null)) {
                        if (($item['tx']['status'] ?? '') === 'ok') {
                            $tx = $item['tx']['tx'];
                        }
                    } else {
                        $lookup = CryptoChain::lookup($currency, $hash);
                        if ($lookup['status'] === 'ok') {
                            $tx = $lookup['tx'];
                        }
                    }
                    if (!is_array($tx)) {
                        continue;
                    }
                    $claim = CryptoClaims::upsertClaim($currency, $tx, $wallet);
                    if ($claim === null) {
                        continue;
                    }
                }
                if (in_array((string) $claim['state'], ['settled', 'dismissed', 'settling', 'review'], true)) {
                    continue;
                }
                self::decide($claim, 'scan', null);
            }
            return true;
        } catch (Throwable $e) {
            error_log('[crypto] scan wallet: ' . $e->getMessage());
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

    public static function checkStatus(string $orderId, string $userId, string $source): array
    {
        $order = CryptoClaims::orderRow($orderId);
        if ($order === null || (string) ($order['id_user'] ?? '') !== $userId) {
            return self::out(false, 'error', 'order-not-found');
        }
        $mode = CryptoPolicy::normalizeMode($order['crypto_verify_mode'] ?? null);
        if ($mode === null) {
            return self::out(false, 'error', 'order-not-pending');
        }
        if ((string) $order['payment_Status'] !== 'paid') {
            if (CryptoClaims::isPayable($order)) {
                $wait = self::acquireCheckSlot($orderId);
                if ($wait > 0) {
                    return array_merge(self::publicView($order, $userId), ['ok' => true, 'throttled' => true, 'retry_after' => $wait]);
                }
                if ($mode === CryptoPolicy::MODE_AUTO) {
                    self::scanWallet((string) $order['crypto_currency'], (string) $order['crypto_wallet_to'], (int) $order['crypto_created_at'] - 60);
                } else {
                    foreach (CryptoClaims::submissionsForOrder($orderId) as $submission) {
                        if ((string) $submission['state'] === 'pending') {
                            self::processSubmission((int) $submission['id'], false);
                        }
                    }
                }
                $order = CryptoClaims::orderRow($orderId) ?? $order;
            }
        }
        return array_merge(self::publicView($order, $userId), ['ok' => true]);
    }

    private static function acquireCheckSlot(string $orderId): int
    {
        $pdo = CryptoClaims::pdo();
        if ($pdo === null) {
            return 0;
        }
        $now = time();
        try {
            $upd = $pdo->prepare('UPDATE Payment_report SET crypto_last_check_at = ? WHERE id_order = ? AND (crypto_last_check_at IS NULL OR crypto_last_check_at <= ?)');
            $upd->execute([$now, $orderId, $now - CryptoPolicy::CHECK_COOLDOWN_SECONDS]);
            if ($upd->rowCount() === 1) {
                return 0;
            }
            $sel = $pdo->prepare('SELECT crypto_last_check_at FROM Payment_report WHERE id_order = ? LIMIT 1');
            $sel->execute([$orderId]);
            $last = (int) $sel->fetchColumn();
            return max(1, CryptoPolicy::CHECK_COOLDOWN_SECONDS - ($now - $last));
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function cancelBlocked(string $orderId, string $userId): bool
    {
        $order = CryptoClaims::orderRow($orderId);
        if ($order === null || (string) ($order['id_user'] ?? '') !== $userId || CryptoPolicy::normalizeMode($order['crypto_verify_mode'] ?? null) === null) {
            return false;
        }
        return self::hasOpenSubmission($orderId);
    }

    public static function hasOpenSubmission(string $orderId): bool
    {
        foreach (CryptoClaims::submissionsForOrder($orderId) as $submission) {
            if (in_array((string) $submission['state'], ['pending', 'review'], true)) {
                return true;
            }
        }
        return false;
    }

    public static function publicView(array $order, string $userId): ?array
    {
        $mode = CryptoPolicy::normalizeMode($order['crypto_verify_mode'] ?? null);
        if ($mode === null || (string) ($order['id_user'] ?? '') !== $userId) {
            return null;
        }
        $status = (string) ($order['payment_Status'] ?? '');
        $submissions = CryptoClaims::submissionsForOrder((string) $order['id_order']);
        $state = $mode === CryptoPolicy::MODE_AUTO ? 'awaiting_deposit' : 'awaiting_payment';
        $reason = '';
        if ($status === 'paid') {
            $state = 'paid';
        } elseif ($status === 'cancelled') {
            $state = 'cancelled';
        } elseif ($status === 'expire') {
            $state = 'expired';
        } else {
            $hasReview = false;
            $hasPending = false;
            foreach ($submissions as $submission) {
                $subState = (string) $submission['state'];
                $hasReview = $hasReview || $subState === 'review';
                $hasPending = $hasPending || $subState === 'pending';
            }
            if ($hasReview) {
                $state = 'under_admin_review';
            } elseif ($hasPending) {
                $state = 'checking';
            } elseif (!empty($submissions) && (string) $submissions[0]['state'] === 'rejected') {
                $state = 'rejected';
                $reason = (string) ($submissions[0]['last_reason'] ?? '');
            }
        }
        $messageKey = [
            'paid' => 'paid',
            'under_admin_review' => 'review',
            'checking' => 'pending',
            'awaiting_payment' => 'awaiting_payment',
            'awaiting_deposit' => 'awaiting_deposit',
        ][$state] ?? '';
        $lastCheck = (int) ($order['crypto_last_check_at'] ?? 0);
        $cooldown = max(0, CryptoPolicy::CHECK_COOLDOWN_SECONDS - (time() - $lastCheck));
        return [
            'mode' => $mode,
            'state' => $state,
            'message' => $reason !== '' ? self::reasonText($reason) : ($messageKey !== '' ? self::reasonText($messageKey) : ''),
            'reason' => $reason,
            'hash_submitted' => !empty($submissions),
            'can_check' => in_array($state, ['awaiting_deposit', 'awaiting_payment', 'checking', 'rejected'], true) && $mode === CryptoPolicy::MODE_AUTO || $state === 'checking',
            'cooldown' => $cooldown,
            'window_ends_at' => (int) ($order['crypto_expires_at'] ?? 0),
        ];
    }

    public static function adminApprove(int $claimId, string $orderId, string $adminId, string $adminUsername): array
    {
        $claim = CryptoClaims::claimById($claimId);
        if ($claim === null) {
            return ['ok' => false, 'reason' => 'claim-missing', 'message' => 'بررسی پیدا نشد.'];
        }
        if ((string) $claim['state'] === 'settled') {
            return ['ok' => false, 'reason' => 'claim-settled', 'message' => 'این تراکنش قبلاً تایید شده است.'];
        }
        if ((string) $claim['state'] !== 'review') {
            return ['ok' => false, 'reason' => 'claim-closed', 'message' => 'این بررسی دیگر باز نیست.'];
        }
        $invoice = CryptoClaims::orderRow($orderId);
        if ($invoice === null || CryptoPolicy::normalizeMode($invoice['crypto_verify_mode'] ?? null) === null) {
            return ['ok' => false, 'reason' => 'invoice-missing', 'message' => 'فاکتور پیدا نشد.'];
        }
        $lookup = CryptoChain::lookup((string) $claim['currency'], (string) $claim['tx_hash']);
        if ($lookup['status'] !== 'ok' || CryptoClaims::matchTransfer((array) ($lookup['tx']['transfers'] ?? []), $invoice) === null) {
            return ['ok' => false, 'reason' => 'tx-unavailable', 'message' => 'تراکنش در حال حاضر روی شبکه قابل تایید نیست؛ کمی بعد دوباره تلاش کنید.'];
        }
        $eligible = null;
        foreach (CryptoClaims::candidates($claim) as $candidate) {
            if ((string) $candidate['id_order'] === $orderId) {
                $eligible = $candidate;
                break;
            }
        }
        if ($eligible === null) {
            return ['ok' => false, 'reason' => 'invoice-not-eligible', 'message' => 'این فاکتور واجد شرایط این تراکنش نیست.'];
        }
        if (empty($eligible['payable'])) {
            return ['ok' => false, 'reason' => 'invoice-not-payable', 'message' => 'این فاکتور دیگر قابل پرداخت نیست.'];
        }
        $result = CryptoSettlement::settle($invoice, $claim, 'admin_review', ['id' => $adminId, 'username' => $adminUsername]);
        if (empty($result['ok'])) {
            return ['ok' => false, 'reason' => (string) ($result['reason'] ?? 'db-error'), 'message' => 'تایید انجام نشد: ' . ($result['reason'] ?? 'db-error')];
        }
        $fresh = CryptoClaims::claimById($claimId) ?? $claim;
        \Faoxima\Payments\Fulfillment\PaymentPolicy::log('CRYPTO_REVIEW_APPROVED', 'crypto transaction assigned by admin', [
            'claim_id' => $claimId, 'tx_hash' => $claim['tx_hash'], 'order_id' => $orderId, 'admin_id' => $adminId, 'admin_username' => $adminUsername,
        ]);
        CryptoReview::publish($claimId);
        foreach (CryptoClaims::submissionsForClaim($fresh) as $submission) {
            if ((string) $submission['order_id'] === $orderId) {
                self::notifyUser((string) $submission['id_user'], "✅ تراکنش شما توسط ادمین تایید شد.\n🛒 کد فاکتور: <code>" . htmlspecialchars($orderId) . "</code>");
            } elseif ((string) $submission['state'] === 'rejected' && (string) $submission['last_reason'] === 'assigned-elsewhere') {
                self::notifyUser((string) $submission['id_user'], "ℹ️ " . htmlspecialchars(self::reasonText('assigned-elsewhere')) . "\n🛒 کد فاکتور: <code>" . htmlspecialchars((string) $submission['order_id']) . "</code>");
            }
        }
        return ['ok' => true, 'reason' => '', 'message' => '✅ تایید شد.'];
    }

    public static function adminDismiss(int $claimId, string $adminId, string $adminUsername): array
    {
        $claim = CryptoClaims::claimById($claimId);
        if ($claim === null) {
            return ['ok' => false, 'reason' => 'claim-missing', 'message' => 'بررسی پیدا نشد.'];
        }
        $changed = CryptoClaims::transitionClaim($claimId, ['review'], 'dismissed', [
            'decision' => 'dismissed',
            'decided_by' => $adminId,
            'decided_by_name' => $adminUsername !== '' ? $adminUsername : null,
            'decided_at' => time(),
        ]);
        if (!$changed) {
            return ['ok' => false, 'reason' => 'claim-closed', 'message' => 'این بررسی دیگر باز نیست.'];
        }
        $fresh = CryptoClaims::claimById($claimId) ?? $claim;
        \Faoxima\Payments\Fulfillment\PaymentPolicy::log('CRYPTO_REVIEW_DISMISSED', 'crypto review closed without assignment', [
            'claim_id' => $claimId, 'tx_hash' => $claim['tx_hash'], 'admin_id' => $adminId, 'admin_username' => $adminUsername,
        ]);
        foreach (CryptoClaims::submissionsForClaim($fresh) as $submission) {
            if (in_array((string) $submission['state'], ['pending', 'review'], true)) {
                CryptoClaims::updateSubmission((int) $submission['id'], ['state' => 'rejected', 'last_reason' => 'review-closed']);
                self::notifyUser((string) $submission['id_user'], "ℹ️ " . htmlspecialchars(self::reasonText('review-closed')) . "\n🛒 کد فاکتور: <code>" . htmlspecialchars((string) $submission['order_id']) . "</code>");
            }
        }
        CryptoReview::publish($claimId);
        return ['ok' => true, 'reason' => '', 'message' => '🚫 بررسی بدون تخصیص بسته شد.'];
    }

    private static function notifyUser(string $userId, string $text): void
    {
        if ($userId !== '' && function_exists('sendmessage')) {
            @sendmessage($userId, $text, null, 'HTML');
        }
    }
}
