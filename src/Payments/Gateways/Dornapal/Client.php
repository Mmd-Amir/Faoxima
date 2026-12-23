<?php

namespace Faoxima\Payments\Gateways\Dornapal;

use Faoxima\Core\Database\Db;

final class Client
{
    public const MIN_TOMAN = 1000;
    public const MAX_TOMAN = 29000000;
    public const LINK_SECONDS = 3600;
    public const RECOVERY_SECONDS = 86400;
    private const API = 'https://api.dornapal.ir/api/v1';

    public static function merchantKey(): string
    {
        return trim((string) Db::getPaySettingValue('apidornapal', ''));
    }

    public static function webhookSecret(): string
    {
        return trim((string) Db::getPaySettingValue('dornapal_webhook_secret', ''));
    }

    public static function canVerify(): bool
    {
        return !in_array(self::merchantKey(), ['', '0'], true);
    }

    public static function isBackingOff(): bool
    {
        return (int) Db::getPaySettingValue('dornapal_retry_after', '0') > time();
    }

    public static function backoff(array $response): void
    {
        $delay = max((int) $response['retry_after'], $response['status'] === 429 ? 300 : 60);
        Db::update('PaySetting', 'ValuePay', (string) (time() + $delay + random_int(0, 15)), 'NamePay', 'dornapal_retry_after');
    }

    public static function isReady(): bool
    {
        return Db::getPaySettingValue('statusdornapal') === 'ondornapal'
            && self::canVerify() && !in_array(self::webhookSecret(), ['', '0'], true);
    }

    public static function limits(): array
    {
        return [
            max(self::MIN_TOMAN, (int) Db::getPaySettingValue('minbalancedornapal', self::MIN_TOMAN)),
            min(self::MAX_TOMAN, (int) Db::getPaySettingValue('maxbalancedornapal', self::MAX_TOMAN)),
        ];
    }

    public static function publicUrl(): string
    {
        global $domainhosts;
        $host = rtrim(preg_replace('#^https?://#i', '', trim((string) $domainhosts)), '/');
        return $host === '' ? '' : 'https://' . $host . '/payment/dornapal.php';
    }

    public static function identifier($value): bool
    {
        return is_string($value) && preg_match('/\A[\x21-\x7e]{1,255}\z/D', $value) === 1;
    }

    public static function create(string $order, int $amount): ?array
    {
        [$min, $max] = self::limits();
        if (!self::isReady() || self::isBackingOff() || $amount < $min || $amount > $max || self::publicUrl() === '') {
            return null;
        }
        $payload = [
            'merchant_key' => self::merchantKey(),
            'order_id' => $order,
            'amount' => $amount,
            'currency' => 'IRT',
            'callback_url' => self::publicUrl() . '?order=' . rawurlencode($order),
        ];
        $headers = ['Idempotency-Key: dornapal-' . $order];
        $response = self::request('/payments/request', $payload, $headers);
        if ($response['retry_after'] === 0 && in_array($response['status'], [0, 500, 502, 504], true)) {
            $response = self::request('/payments/request', $payload, $headers);
        }
        if ($response['status'] === 429 || $response['status'] === 503 || $response['retry_after'] > 0) {
            self::backoff($response);
        }
        $data = $response['body']['data'] ?? [];
        if ($response['status'] !== 200 || ($data['code'] ?? null) !== 100
            || !self::identifier($data['authority'] ?? null)
            || !self::identifier($data['trackingCode'] ?? null)
            || !is_string($data['paymentUrl'] ?? null)
            || !filter_var($data['paymentUrl'], FILTER_VALIDATE_URL)
            || parse_url($data['paymentUrl'], PHP_URL_SCHEME) !== 'https') {
            error_log('[dornapal] create failed for order ' . $order . ' (HTTP ' . $response['status'] . ')');
            return null;
        }
        return $data;
    }

    public static function verify(string $authority): array
    {
        return self::request('/payments/verify', ['merchant_key' => self::merchantKey(), 'authority' => $authority]);
    }

    public static function details(string $authority): array
    {
        $response = self::request('/public/payments/' . rawurlencode($authority));
        return $response['status'] === 200 ? $response['body'] : [];
    }

    public static function matches(array $data, array $row): bool
    {
        $payment = $data['payment'] ?? [];
        $requested = $payment['amounts']['requested'] ?? [];
        return in_array($data['code'] ?? null, [100, 201], true)
            && ($payment['status'] ?? null) === 'CONFIRMED'
            && ($payment['authority'] ?? null) === Invoices::authority($row)
            && ($payment['orderId'] ?? null) === $row['id_order']
            && ($payment['trackingCode'] ?? null) === $row['dornapal_tracking_code']
            && ($requested['currency'] ?? null) === 'IRR'
            && ($requested['amount'] ?? null) === (string) ((int) $row['price'] * 10);
    }

    public static function webhookEvent(string $raw, string $timestamp, string $signature, string $eventId, string $secret, int $now): ?array
    {
        if (in_array($secret, ['', '0'], true) || !preg_match('/\A[0-9]{1,12}\z/D', $timestamp)
            || abs($now - (int) $timestamp) > 900 || !preg_match('/\A[0-9a-f]{64}\z/D', $signature)
            || !hash_equals(hash_hmac('sha256', $timestamp . '.' . $raw, $secret), $signature)) {
            return null;
        }
        $event = json_decode($raw, true);
        if (!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/iD', $eventId)
            || ($event['eventId'] ?? null) !== $eventId || ($event['type'] ?? null) !== 'PAYMENT_CONFIRMED'
            || !self::identifier($event['payment']['authority'] ?? null)) {
            return null;
        }
        return $event;
    }

    private static function request(string $path, ?array $payload = null, array $headers = []): array
    {
        $curl = curl_init(self::API . $path);
        $headers[] = 'Accept: application/json';
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
        ]);
        $raw = curl_exec($curl);
        $retryAfter = defined('CURLINFO_RETRY_AFTER') ? (int) curl_getinfo($curl, CURLINFO_RETRY_AFTER) : 0;
        $status = $raw === false ? 0 : (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $body = is_string($raw) ? json_decode($raw, true) : null;
        return ['status' => $status, 'retry_after' => $retryAfter, 'body' => is_array($body) ? $body : []];
    }
}
