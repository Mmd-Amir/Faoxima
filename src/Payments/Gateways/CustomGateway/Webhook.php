<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

use PDO;
use Throwable;

final class Webhook
{
    public const MAX_BODY_BYTES = 262144;

    public static function headers(array $server): array
    {
        $headers = [];
        foreach ($server as $name => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (strpos((string) $name, 'HTTP_') === 0) {
                $headers[strtolower(str_replace('_', '-', substr((string) $name, 5)))] = $value;
            } elseif (in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[strtolower(str_replace('_', '-', (string) $name))] = $value;
            }
        }
        return $headers;
    }

    public static function signature(array $webhook, string $secret, string $raw, array $headers, ?int $now = null): string
    {
        $scheme = (string) ($webhook['scheme'] ?? 'none');
        if ($scheme === 'none') {
            return 'unsigned';
        }
        if ($secret === '') {
            return 'invalid';
        }
        $provided = trim((string) ($headers[strtolower((string) $webhook['signature_header'])] ?? ''));
        $prefix = (string) ($webhook['signature_prefix'] ?? '');
        if ($prefix !== '') {
            if (strncasecmp($provided, $prefix, strlen($prefix)) !== 0) {
                return 'invalid';
            }
            $provided = trim(substr($provided, strlen($prefix)));
        }
        if ($provided === '' || strlen($provided) > 512) {
            return 'invalid';
        }
        $payload = $raw;
        $tsHeader = strtolower((string) ($webhook['timestamp_header'] ?? ''));
        if ($tsHeader !== '' && ($scheme === 'hmac_sha256_ts_hex' || isset($headers[$tsHeader]))) {
            $ts = trim((string) ($headers[$tsHeader] ?? ''));
            if (!preg_match('/^[0-9]{10,13}$/D', $ts)) {
                return 'stale';
            }
            $seconds = strlen($ts) === 13 ? intdiv((int) $ts, 1000) : (int) $ts;
            if (abs(($now ?? time()) - $seconds) > (int) ($webhook['tolerance'] ?? 300)) {
                return 'stale';
            }
            if ($scheme === 'hmac_sha256_ts_hex') {
                $payload = $ts . '.' . $raw;
            }
        }
        switch ($scheme) {
            case 'hmac_sha256_hex':
            case 'hmac_sha256_ts_hex':
                $expected = hash_hmac('sha256', $payload, $secret);
                $provided = strtolower($provided);
                break;
            case 'hmac_sha512_hex':
                $expected = hash_hmac('sha512', $payload, $secret);
                $provided = strtolower($provided);
                break;
            case 'hmac_sha256_base64':
                $expected = base64_encode(hash_hmac('sha256', $payload, $secret, true));
                break;
            default:
                return 'invalid';
        }
        return hash_equals($expected, $provided) ? 'ok' : 'invalid';
    }

    public static function handle($pdo, $setting, string $gatewayKey, string $method, string $raw, array $headers, array $query): array
    {
        if (!($pdo instanceof PDO) || !Store::ensureSchema($pdo)) {
            return ['http' => 503, 'body' => 'unavailable'];
        }
        $gateway = Store::gatewayByKey($pdo, $gatewayKey);
        if ($gateway === null) {
            return ['http' => 404, 'body' => 'not found'];
        }
        $definition = Store::definition($gateway);
        if ($definition === null) {
            return ['http' => 404, 'body' => 'not found'];
        }
        $ref = is_string($query['r'] ?? null) ? trim($query['r']) : '';
        if ($ref !== '' || $method === 'GET') {
            if ($ref === '' || strlen($ref) > 64) {
                return ['http' => 400, 'body' => 'invalid reference', 'page' => true];
            }
            return self::unsignedTrigger($pdo, $setting, $gateway, '', $ref, 'return') + ['page' => true];
        }
        if ($method !== 'POST') {
            return ['http' => 405, 'body' => 'method not allowed'];
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return ['http' => 413, 'body' => 'too large'];
        }
        $webhook = (array) ($definition['webhook'] ?? []);
        $json = json_decode($raw, true, 32);
        if (!is_array($json)) {
            parse_str($raw, $form);
            $json = is_array($form) && $form !== [] ? $form : [];
        }
        $paymentId = empty($webhook['enabled']) ? '' : (string) (Mapper::scalar($json, (string) ($webhook['payment_id'] ?? '')) ?? '');
        $merchantRef = empty($webhook['enabled']) ? '' : (string) (Mapper::scalar($json, (string) ($webhook['merchant_ref'] ?? '')) ?? '');
        if (empty($webhook['enabled']) || (string) ($webhook['scheme'] ?? 'none') === 'none') {
            if ($paymentId === '' && $merchantRef === '') {
                return ['http' => 400, 'body' => 'invalid reference'];
            }
            return self::unsignedTrigger($pdo, $setting, $gateway, $paymentId, $merchantRef, 'callback');
        }
        $secret = (string) (Store::secrets($gateway)['webhook_secret'] ?? '');
        $verdict = self::signature($webhook, $secret, $raw, $headers);
        if ($verdict !== 'ok') {
            Http::log('CUSTOM_GATEWAY_WEBHOOK_REJECTED', 'Webhook signature rejected', ['gateway' => $gatewayKey, 'verdict' => $verdict]);
            return ['http' => 401, 'body' => 'invalid signature'];
        }
        $eventType = (string) (Mapper::scalar($json, (string) ($webhook['event_type'] ?? '')) ?? '');
        $accepted = (array) ($webhook['accepted_events'] ?? []);
        if ($accepted !== [] && !in_array($eventType, $accepted, true)) {
            return ['http' => 200, 'body' => 'ignored'];
        }
        $attempt = Store::attemptByReference($pdo, (int) $gateway['id'], $paymentId, $merchantRef);
        if ($attempt === null) {
            Http::log('CUSTOM_GATEWAY_WEBHOOK_UNKNOWN', 'Signed webhook for an unknown payment', ['gateway' => $gatewayKey]);
            return ['http' => 200, 'body' => 'ignored'];
        }
        $eventId = (string) (Mapper::scalar($json, (string) ($webhook['event_id'] ?? '')) ?? '');
        $eventKey = hash('sha256', $eventId !== '' ? 'id|' . $eventId : 'body|' . $raw);
        $remote = (string) (Mapper::scalar($json, (string) ($webhook['status'] ?? '')) ?? '');
        try {
            $fresh = Store::recordEvent($pdo, (int) $gateway['id'], $eventKey, (string) $attempt['id_order'], true, $remote);
        } catch (Throwable $e) {
            Http::log('CUSTOM_GATEWAY_EVENT_STORE_FAILED', $e->getMessage(), ['gateway' => $gatewayKey]);
            return ['http' => 503, 'body' => 'retry later'];
        }
        Store::updateAttempt($pdo, (string) $attempt['id_order'], ['webhook_at' => time(), 'next_check_at' => 0]);
        if (!$fresh) {
            return ['http' => 200, 'body' => 'duplicate'];
        }
        $result = Verification::verify($pdo, $setting, (string) $attempt['id_order'], ['source' => 'webhook', 'lock_wait' => 5]);
        $state = (string) ($result['state'] ?? 'error');
        if (in_array($state, ['retry', 'busy', 'error', 'auth_error'], true)) {
            Store::finishEvent($pdo, (int) $gateway['id'], $eventKey, 'retry', 60);
        } else {
            Store::finishEvent($pdo, (int) $gateway['id'], $eventKey, 'done');
        }
        return ['http' => 200, 'body' => 'ok'];
    }

    private static function unsignedTrigger(PDO $pdo, $setting, array $gateway, string $paymentId, string $merchantRef, string $source): array
    {
        $attempt = Store::attemptByReference($pdo, (int) $gateway['id'], $paymentId, $merchantRef);
        if ($attempt === null) {
            return ['http' => 404, 'body' => 'not found', 'state' => 'unknown'];
        }
        $orderId = (string) $attempt['id_order'];
        $state = 'pending';
        if (Store::allowUnsigned($pdo, (int) $gateway['id'])) {
            $stmt = $pdo->prepare('UPDATE custom_payment_attempt SET user_check_at = ? WHERE id_order = ? AND user_check_at <= ?');
            $stmt->execute([time(), $orderId, time() - 20]);
            if ($stmt->rowCount() > 0) {
                $result = Verification::verify($pdo, $setting, $orderId, ['source' => $source, 'lock_wait' => 3]);
                $state = (string) ($result['state'] ?? 'pending');
            }
        } else {
            Store::updateAttempt($pdo, $orderId, ['next_check_at' => 0]);
        }
        $report = Store::report($pdo, $orderId);
        if ($report !== null && strtolower((string) $report['payment_Status']) === 'paid') {
            $state = 'paid';
        }
        return ['http' => 200, 'body' => 'ok', 'state' => $state, 'gateway' => (string) $attempt['display_name']];
    }
}
