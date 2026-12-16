<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

use PDO;
use Throwable;

final class Checkout
{
    public const UNCERTAIN_MESSAGE = 'پاسخ درگاه هنوز در حال بررسی است. لطفاً چند لحظه بعد وضعیت همین سفارش را دوباره بررسی کنید؛ پرداخت دوباره انجام ندهید.';
    public const REVIEW_MESSAGE = 'این پرداخت برای بررسی به پشتیبانی ارسال شد. اگر مبلغی از حساب شما کم شده، پس از بررسی نتیجه اعلام می‌شود. پرداخت دوباره انجام ندهید.';
    private const REPLAY_MARGIN_SECONDS = 300;

    public static function purpose(string $invoice): string
    {
        $tow = (string) explode('|', $invoice, 2)[0];
        if ($tow === '' || $tow === '0') {
            return 'wallet';
        }
        if ($tow === 'getconfigafterpay') {
            return 'purchase';
        }
        if (in_array($tow, ['getextenduser', 'getextravolumeuser', 'getextratimeuser'], true)) {
            return 'renewal';
        }
        return 'other';
    }

    private static $enabledCache = null;
    private static $enabledCachedAt = 0;

    public static function enabledGateways($pdo, $userId = null): array
    {
        if (!($pdo instanceof PDO) || !Store::ensureSchema($pdo)) {
            return [];
        }
        if (self::$enabledCache === null || self::$enabledCachedAt < time() - 20) {
            $out = [];
            try {
                foreach (Store::gateways($pdo, true) as $row) {
                    $definition = Store::definition($row);
                    if ($definition === null || Definition::check($definition)['definition'] === null) {
                        continue;
                    }
                    $row['def'] = $definition;
                    $out[] = $row;
                }
            } catch (Throwable $e) {
                Http::log('CUSTOM_GATEWAY_LIST_FAILED', $e->getMessage());
                return [];
            }
            self::$enabledCache = $out;
            self::$enabledCachedAt = time();
        }
        $preview = $userId !== null && self::isAdmin($pdo, (string) $userId);
        return array_values(array_filter(self::$enabledCache, static function (array $row) use ($preview): bool {
            if (!empty($row['def']['requires_delivery_report']) && ($row['def']['mode'] ?? '') === 'test' && !$preview) {
                return false;
            }
            return (string) $row['status'] === 'enabled'
                || ($preview && (string) $row['status'] === 'draft' && ($row['def']['mode'] ?? '') === 'test');
        }));
    }

    private static $adminCache = [];

    public static function isAdmin(PDO $pdo, string $userId): bool
    {
        if ($userId === '' || !ctype_digit($userId)) {
            return false;
        }
        if (!array_key_exists($userId, self::$adminCache)) {
            try {
                $stmt = $pdo->prepare('SELECT 1 FROM admin WHERE id_admin = ? LIMIT 1');
                $stmt->execute([$userId]);
                self::$adminCache[$userId] = $stmt->fetchColumn() !== false;
            } catch (Throwable $e) {
                self::$adminCache[$userId] = false;
            }
        }
        return self::$adminCache[$userId];
    }

    public static function enabledGateway($pdo, string $key, $userId = null): ?array
    {
        foreach (self::enabledGateways($pdo, $userId) as $row) {
            if ((string) $row['gateway_key'] === $key) {
                return $row;
            }
        }
        return null;
    }

    public static function range(array $definition): array
    {
        return [(int) ($definition['amount']['min'] ?? 0), (int) ($definition['amount']['max'] ?? 0)];
    }

    public static function admissible(array $gateway, int $amount, string $invoice): string
    {
        [$min, $max] = self::range($gateway['def']);
        if ($amount < $min || $amount > $max) {
            return 'amount';
        }
        $purpose = self::purpose($invoice);
        $purposes = self::purposes($gateway['def']);
        $allowed = $purpose === 'other'
            ? empty($gateway['def']['requires_delivery_report']) && count($purposes) === count(Definition::PURPOSES)
            : in_array($purpose, $purposes, true);
        if (!$allowed) {
            return 'purpose';
        }
        if ((string) (Store::secrets($gateway)['credential'] ?? '') === '') {
            return 'credentials';
        }
        return '';
    }

    public static function purposes(array $definition): array
    {
        return (array) ($definition['purposes'] ?? []);
    }

    public static function baseUrl(): string
    {
        $host = trim((string) ($GLOBALS['domainhosts'] ?? ''));
        if ($host === '' && defined('APP_ORIGIN')) {
            $host = (string) APP_ORIGIN;
        }
        $host = rtrim(trim((string) preg_replace('#^https?://#i', '', $host)), '/');
        return $host === '' ? '' : 'https://' . $host . '/payment/custom_gateway.php';
    }

    public static function webhookUrl(string $key): string
    {
        $base = self::baseUrl();
        return $base === '' ? '' : $base . '?gw=' . rawurlencode($key);
    }

    public static function returnUrl(string $key, string $merchantRef): string
    {
        $base = self::baseUrl();
        return $base === '' ? '' : $base . '?gw=' . rawurlencode($key) . '&r=' . rawurlencode($merchantRef);
    }

    public static function merchantRef(array $definition, string $orderId, array $report): string
    {
        if (($definition['order_ref_format'] ?? 'alnum') === 'numeric') {
            return (string) (900000000 + (int) ($report['id'] ?? 0));
        }
        return 'fx' . preg_replace('/[^A-Za-z0-9]/', '', $orderId);
    }

    public static function open(PDO $pdo, array $gateway, string $orderId, string $userId, int $amount): array
    {
        if (!Store::ensureSchema($pdo)) {
            return ['ok' => false, 'code' => 'schema', 'message' => 'ساخت پرداخت فعلاً ممکن نیست. چند دقیقه بعد دوباره تلاش کنید.'];
        }
        $definition = $gateway['def'] ?? Store::definition($gateway);
        $report = Store::report($pdo, $orderId);
        if (!is_array($definition) || $report === null || (int) $report['price'] !== $amount
            || (string) $report['id_user'] !== $userId || strtolower((string) $report['payment_Status']) !== 'unpaid') {
            return ['ok' => false, 'code' => 'prepare', 'message' => 'ثبت سفارش پرداخت ناموفق بود. دوباره تلاش کنید.'];
        }
        if (!empty($definition['requires_delivery_report'])
            && (self::enabledGateway($pdo, (string) $gateway['gateway_key'], $userId) === null
                || self::admissible(['def' => $definition] + $gateway, $amount, (string) $report['id_invoice']) !== '')) {
            return ['ok' => false, 'code' => 'purpose', 'message' => 'این درگاه برای این سفارش در دسترس نیست.'];
        }
        $providerAmount = Mapper::providerAmount($amount, (string) $definition['amount']['provider_unit']);
        if ($providerAmount === null) {
            return ['ok' => false, 'code' => 'amount', 'message' => 'مبلغ این پرداخت برای درگاه قابل تبدیل نیست.'];
        }
        $origin = ($definition['mode'] ?? 'live') === 'test' ? (string) $definition['test_api_origin'] : (string) $definition['api_origin'];
        $now = time();
        $merchantRef = self::merchantRef($definition, $orderId, $report);
        $inserted = false;
        try {
            $inserted = Store::insertAttempt($pdo, [
                'id_order' => $orderId,
                'id_user' => $userId,
                'gateway_id' => (int) $gateway['id'],
                'gateway_key' => (string) $gateway['gateway_key'],
                'display_name' => (string) $definition['name'],
                'config_version' => (int) $gateway['config_version'],
                'mode' => (string) $definition['mode'],
                'api_origin' => $origin,
                'definition_snapshot' => json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'secrets_snapshot' => (string) $gateway['secrets'],
                'merchant_ref' => $merchantRef,
                'amount_local' => $amount,
                'amount_provider' => $providerAmount,
                'currency' => (string) $definition['amount']['currency'],
                'state' => 'creating',
                'expires_at' => $now + 60 * (int) $definition['checkout']['ttl_minutes'],
                'created_at' => $now,
                'updated_at' => $now,
                'next_check_at' => $now + 120,
            ]);
        } catch (Throwable $e) {
            Http::log('CUSTOM_GATEWAY_ATTEMPT_INSERT_FAILED', $e->getMessage(), ['order_id' => $orderId]);
        }
        if (!$inserted) {
            return ['ok' => false, 'code' => 'prepare', 'message' => 'ثبت سفارش پرداخت ناموفق بود. دوباره تلاش کنید.'];
        }
        $attempt = Store::attempt($pdo, $orderId);
        return $attempt === null
            ? ['ok' => false, 'code' => 'prepare', 'message' => 'ثبت سفارش پرداخت ناموفق بود. دوباره تلاش کنید.']
            : self::sendCreate($pdo, $attempt);
    }

    public static function replayAllowed(array $attempt, array $definition): bool
    {
        $create = (array) ($definition['operations']['create'] ?? []);
        if ((string) ($create['idempotency_header'] ?? '') === '') {
            return false;
        }
        $hours = (int) ($create['idempotency_ttl_hours'] ?? 24);
        if ($hours < 1) {
            return false;
        }
        return time() < (int) $attempt['created_at'] + $hours * 3600 - self::REPLAY_MARGIN_SECONDS;
    }

    private static function uncertain(PDO $pdo, array $attempt, string $reason, int $retryAfter): array
    {
        $orderId = (string) $attempt['id_order'];
        $delay = $retryAfter > 0 ? $retryAfter : (int) min(3600, 60 * (2 ** min(5, (int) $attempt['check_attempts'])));
        Store::updateAttempt($pdo, $orderId, [
            'state' => 'uncertain',
            'last_error' => mb_substr($reason, 0, 60),
            'last_checked_at' => time(),
            'next_check_at' => time() + max(60, min(3600, $delay)),
        ], ['creating', 'uncertain']);
        Http::log('CUSTOM_GATEWAY_CREATE_UNCERTAIN', 'Create request outcome is unknown', [
            'order_id' => $orderId,
            'gateway' => (string) $attempt['gateway_key'],
            'reason' => mb_substr($reason, 0, 60),
        ]);
        return ['ok' => false, 'code' => 'uncertain', 'message' => self::UNCERTAIN_MESSAGE];
    }

    public static function sendCreate(PDO $pdo, array $attempt): array
    {
        $orderId = (string) $attempt['id_order'];
        $recovering = (string) $attempt['state'] === 'uncertain';
        $definition = Store::definition($attempt, 'definition_snapshot');
        $secrets = Store::secrets($attempt, 'secrets_snapshot');
        $request = $definition === null || $secrets === [] ? null : Mapper::request($definition, 'create', self::vars($attempt, $definition), $secrets);
        if ($request === null) {
            if ($recovering) {
                return ['ok' => false, 'code' => 'replay_unavailable', 'message' => self::UNCERTAIN_MESSAGE];
            }
            Store::updateAttempt($pdo, $orderId, ['state' => 'failed', 'last_error' => $definition === null || $secrets === [] ? 'credentials_unavailable' : 'request_build_failed'], ['creating']);
            \Faoxima\Payments\Settlement\Confirmation::markUnsettledTerminal($pdo, $orderId, 'expire');
            return ['ok' => false, 'code' => 'config', 'message' => 'تنظیمات این درگاه کامل نیست؛ با پشتیبانی تماس بگیرید.'];
        }
        $response = Http::request((string) $attempt['api_origin'], $request['method'], $request['path'], $request['headers'], $request['body'], 15000, false);
        $status = (int) $response['status'];
        if ($response['ok'] && $status >= 200 && $status < 300) {
            if (!is_array($response['json'])) {
                return self::uncertain($pdo, $attempt, 'create_response_unreadable', 0);
            }
            return self::acceptCreated($pdo, $attempt, $definition, $response['json'], $recovering);
        }
        $rejected = $response['ok']
            ? $status >= 400 && $status < 500 && !in_array($status, [408, 409, 425], true)
            : empty($response['uncertain']);
        if (!$rejected) {
            return self::uncertain($pdo, $attempt, $status > 0 ? 'http_' . $status : (string) $response['error'], (int) $response['retry_after']);
        }
        if ($recovering) {
            Store::updateAttempt($pdo, $orderId, [
                'last_error' => mb_substr('replay_' . ($status > 0 ? 'http_' . $status : (string) $response['error']), 0, 60),
                'last_checked_at' => time(),
            ], ['uncertain']);
            return ['ok' => false, 'code' => 'replay_rejected', 'message' => self::UNCERTAIN_MESSAGE];
        }
        Store::updateAttempt($pdo, $orderId, ['state' => 'failed', 'last_error' => mb_substr($status > 0 ? 'http_' . $status : (string) $response['error'], 0, 60)], ['creating']);
        \Faoxima\Payments\Settlement\Confirmation::markUnsettledTerminal($pdo, $orderId, 'expire');
        if (!$response['ok']) {
            return ['ok' => false, 'code' => 'connection', 'message' => 'ارتباط با درگاه پرداخت برقرار نشد. چند دقیقه بعد دوباره تلاش کنید.'];
        }
        return ['ok' => false, 'code' => $status === 401 || $status === 403 ? 'auth' : 'rejected', 'message' => $status === 401 || $status === 403
            ? 'درگاه کلید پذیرنده را نپذیرفت؛ با پشتیبانی تماس بگیرید.'
            : ($status === 429 ? 'درگاه موقتاً درخواست جدید نمی‌پذیرد. چند دقیقه بعد دوباره تلاش کنید.' : 'درگاه درخواست پرداخت را نپذیرفت. دوباره تلاش کنید یا روش دیگری انتخاب کنید.')];
    }

    private static function acceptCreated(PDO $pdo, array $attempt, array $definition, array $json, bool $recovering): array
    {
        $orderId = (string) $attempt['id_order'];
        $map = (array) $definition['operations']['create']['response'];
        $paymentId = Mapper::scalar($json, (string) $map['payment_id']);
        $rawUrl = Mapper::find($json, (string) $map['checkout_url'])[1];
        if ($paymentId === null || strlen($paymentId) > 191 || !is_string($rawUrl) || trim($rawUrl) === '') {
            return self::uncertain($pdo, $attempt, 'create_response_incomplete', 0);
        }
        $storedId = (string) ($attempt['provider_payment_id'] ?? '');
        if ($storedId !== '' && !hash_equals($storedId, $paymentId)) {
            return self::createProblem($pdo, $attempt, 'payment_id_mismatch', null);
        }
        $ref = (string) $map['merchant_ref'] !== '' ? Mapper::scalar($json, (string) $map['merchant_ref']) : null;
        if ($ref !== null && !hash_equals((string) $attempt['merchant_ref'], $ref)) {
            return self::createProblem($pdo, $attempt, $recovering ? 'reference_mismatch' : 'create_reference_mismatch', null);
        }
        $proven = $ref !== null || $storedId !== '';
        if ($recovering && !$proven) {
            Store::updateAttempt($pdo, $orderId, ['last_error' => 'replay_reference_missing', 'last_checked_at' => time()], ['uncertain']);
            Http::log('CUSTOM_GATEWAY_RECOVERY_UNPROVEN', 'Replayed create response did not return the order reference', ['order_id' => $orderId]);
            return ['ok' => false, 'code' => 'unproven', 'message' => self::UNCERTAIN_MESSAGE];
        }
        $url = Http::checkoutUrl($rawUrl, (array) $definition['checkout']['allowed_hosts']);
        $problem = $url === '' ? 'checkout_url_rejected' : '';
        if ($problem === '' && (string) $map['amount'] !== '') {
            [$found, $amount] = Mapper::remoteAmount($json, (string) $map['amount']);
            if ($found && $amount !== (int) $attempt['amount_provider']) {
                $problem = 'create_amount_mismatch';
            }
        }
        if ($problem === '' && (string) $map['currency'] !== '') {
            $currency = Mapper::scalar($json, (string) $map['currency']);
            if ($currency !== null && strcasecmp($currency, (string) $attempt['currency']) !== 0) {
                $problem = 'create_currency_mismatch';
            }
        }
        $expires = (int) $attempt['expires_at'];
        if ((string) $map['expires_at'] !== '') {
            $remoteExpiry = Mapper::timestamp(Mapper::find($json, (string) $map['expires_at'])[1]);
            if ($remoteExpiry > time()) {
                $expires = min($expires, $remoteExpiry);
            }
        }
        if ($problem !== '') {
            return self::createProblem($pdo, $attempt, $problem, $paymentId);
        }
        try {
            $updated = Store::updateAttempt($pdo, $orderId, [
                'state' => 'pending',
                'provider_payment_id' => $paymentId,
                'checkout_url' => $url,
                'expires_at' => $expires,
                'last_error' => '',
                'next_check_at' => time() + 120,
            ], ['creating', 'uncertain']);
        } catch (Throwable $e) {
            $updated = 0;
        }
        $stored = Store::attempt($pdo, $orderId);
        if ($updated < 1 && ($stored === null || (string) $stored['provider_payment_id'] !== $paymentId)) {
            Store::updateAttempt($pdo, $orderId, ['state' => 'review', 'review_reason' => 'store_failed', 'provider_payment_id' => null], ['creating', 'uncertain']);
            return ['ok' => false, 'code' => 'store', 'message' => 'ثبت پرداخت ناموفق بود. با پشتیبانی تماس بگیرید.'];
        }
        return ['ok' => true, 'code' => 'created', 'url' => $url, 'expires_at' => $expires, 'attempt' => $stored];
    }

    private static function createProblem(PDO $pdo, array $attempt, string $problem, ?string $paymentId): array
    {
        $orderId = (string) $attempt['id_order'];
        $columns = ['state' => 'review', 'review_reason' => $problem, 'last_error' => $problem, 'last_checked_at' => time()];
        $updated = $paymentId !== null && (string) ($attempt['provider_payment_id'] ?? '') === ''
            ? Store::updateAttempt($pdo, $orderId, $columns + ['provider_payment_id' => $paymentId], ['creating', 'uncertain'])
            : 0;
        if ($updated < 1) {
            Store::updateAttempt($pdo, $orderId, $columns, ['creating', 'uncertain']);
        }
        \Faoxima\Payments\Settlement\Confirmation::markUnsettledTerminal($pdo, $orderId, 'expire');
        Http::log('CUSTOM_GATEWAY_CREATE_REJECTED', 'Create response failed validation', ['order_id' => $orderId, 'reason' => $problem]);
        return ['ok' => false, 'code' => $problem, 'message' => 'پاسخ درگاه با سفارش مطابقت نداشت و پرداخت ساخته نشد. با پشتیبانی تماس بگیرید.'];
    }

    public static function vars(array $attempt, array $definition): array
    {
        return [
            'order_ref' => (string) $attempt['merchant_ref'],
            'amount' => (int) $attempt['amount_provider'],
            'currency' => (string) $attempt['currency'],
            'return_url' => self::returnUrl((string) $attempt['gateway_key'], (string) $attempt['merchant_ref']),
            'webhook_url' => !empty($definition['webhook']['enabled']) ? self::webhookUrl((string) $attempt['gateway_key']) : self::returnUrl((string) $attempt['gateway_key'], (string) $attempt['merchant_ref']),
            'description' => 'Order ' . (string) $attempt['merchant_ref'],
            'payment_id' => (string) ($attempt['provider_payment_id'] ?? ''),
        ];
    }

    public static function linkAvailable(?array $attempt, ?array $report): bool
    {
        if ($attempt === null || $report === null) {
            return false;
        }
        return (string) $attempt['state'] === 'pending'
            && (int) $attempt['abandoned_at'] === 0
            && (string) ($attempt['checkout_url'] ?? '') !== ''
            && in_array(strtolower((string) $report['payment_Status']), ['unpaid', 'pending', 'waiting'], true)
            && (int) $attempt['expires_at'] > time();
    }

    public static function publicView(?array $attempt, ?array $report): ?array
    {
        if ($attempt === null || $report === null) {
            return null;
        }
        $link = self::linkAvailable($attempt, $report);
        $state = (string) $attempt['state'];
        $paid = $state === 'confirmed' || strtolower((string) $report['payment_Status']) === 'paid';
        $message = '';
        if (!$paid && in_array($state, ['creating', 'uncertain'], true)) {
            $message = self::UNCERTAIN_MESSAGE;
        } elseif (!$paid && $state === 'review') {
            $message = self::REVIEW_MESSAGE;
        }
        return [
            'gateway' => (string) $attempt['display_name'],
            'state' => (string) $attempt['state'],
            'link_available' => $link,
            'link_expires_at' => (int) $attempt['expires_at'],
            'payment_confirmed' => $paid,
            'awaiting_result' => !$link && in_array((string) $attempt['state'], ['creating', 'uncertain', 'pending'], true),
            'locally_cancelled' => (int) $attempt['abandoned_at'] > 0,
            'message' => $message,
        ];
    }

    public static function findReusable(PDO $pdo, string $userId, int $gatewayId, string $invoice, int $amount, array $context): ?array
    {
        if (!Store::ensureSchema($pdo)) {
            return null;
        }
        $checkoutId = (string) ($context['checkout_id'] ?? '');
        try {
            $stmt = $pdo->prepare(
                "SELECT a.* FROM custom_payment_attempt a
                   INNER JOIN Payment_report p ON p.id_order = a.id_order
                  WHERE a.id_user = ? AND a.gateway_id = ? AND a.state IN ('creating','uncertain','pending') AND a.abandoned_at = 0
                    AND a.created_at >= ?
                    AND p.Payment_Method = ? AND p.payment_Status IN ('Unpaid','pending','waiting')
                    AND p.id_invoice = ? AND p.price = ?
                    AND COALESCE(p.charge_bonus, 0) = ?
                    AND COALESCE(p.discount_code, '') = ?
                    AND (? = '' OR EXISTS (SELECT 1 FROM checkout_order ck WHERE ck.checkout_id = ? AND ck.payment_order_id = p.id_order AND ck.id_user = p.id_user))
                  ORDER BY a.id DESC LIMIT 1"
            );
            $stmt->execute([
                $userId, $gatewayId, time() - 86400, Store::METHOD, $invoice, $amount,
                (int) ($context['charge_bonus'] ?? 0), (string) ($context['discount_code'] ?? ''),
                $checkoutId, $checkoutId,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            Http::log('CUSTOM_GATEWAY_REUSE_LOOKUP_FAILED', $e->getMessage());
            return null;
        }
    }

    public static function userLockName(string $userId): string
    {
        return 'faoxima_payment_init_' . preg_replace('/[^0-9A-Za-z_\-]/', '', $userId) . '_customgw';
    }
}
