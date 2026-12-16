<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

use PDO;
use Throwable;

final class Verification
{
    private const EXPIRY_GRACE_SECONDS = 600;
    private const USER_THROTTLE_SECONDS = 15;
    private const MAX_CREATE_REPLAYS = 6;
    private const CREATE_NOT_FOUND_SECONDS = 900;

    public static function verify($pdo, $setting, string $orderId, array $options = []): array
    {
        if (!($pdo instanceof PDO) || $orderId === '' || !Store::ensureSchema($pdo)) {
            return ['state' => 'error', 'reason' => 'unavailable'];
        }
        $report = Store::report($pdo, $orderId);
        $attempt = Store::attempt($pdo, $orderId);
        if ($report === null || $attempt === null) {
            return ['state' => 'not_found', 'reason' => 'order_not_found'];
        }
        if (strtolower((string) $report['payment_Status']) === 'paid' && (int) ($report['direct_payment_done'] ?? 0) === 1) {
            return ['state' => 'paid', 'reason' => '', 'fulfilled' => true, 'already' => true];
        }
        $lockName = 'cgw_verify_' . substr(md5($orderId), 0, 24);
        $lockWait = max(0, min(15, (int) ($options['lock_wait'] ?? 0)));
        $source = (string) ($options['source'] ?? 'poll');
        $locked = false;
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, ' . $lockWait . ')');
            $stmt->execute([$lockName]);
            if ((int) $stmt->fetchColumn() !== 1) {
                return ['state' => 'busy', 'reason' => 'locked'];
            }
            $locked = true;
            $attempt = Store::attempt($pdo, $orderId);
            $report = Store::report($pdo, $orderId);
            if ($attempt === null || $report === null) {
                return ['state' => 'retry', 'reason' => 'reload_failed'];
            }
            $state = (string) $attempt['state'];
            if ($state === 'confirmed' && (int) $attempt['confirmed_at'] > 0) {
                return self::confirm($pdo, $setting, $attempt, $report, $source);
            }
            if ($state === 'review' || $state === 'closed') {
                return ['state' => $state === 'review' ? 'review' : 'expired', 'reason' => (string) $attempt['review_reason']];
            }
            if ((int) $attempt['created_at'] < time() - Store::RECONCILE_SECONDS) {
                return ['state' => 'expired', 'reason' => 'reconcile_window'];
            }
            $definition = Store::definition($attempt, 'definition_snapshot');
            $secrets = Store::secrets($attempt, 'secrets_snapshot');
            if ($definition === null || $secrets === []) {
                self::toReview($pdo, $setting, $attempt, 'credentials_unavailable');
                return ['state' => 'review', 'reason' => 'credentials_unavailable'];
            }
            if ($state === 'creating' || $state === 'uncertain') {
                return self::recoverCreate($pdo, $setting, $attempt, $definition, $secrets, $source);
            }
            $observed = self::fetch($pdo, $attempt, $definition, $secrets, 'status');
            if ($observed['state'] !== 'ok') {
                return self::transient($pdo, $attempt, $observed);
            }
            if (!empty($observed['mismatch'])) {
                self::toReview($pdo, $setting, $attempt, (string) $observed['mismatch']);
                return ['state' => 'mismatch', 'reason' => (string) $observed['mismatch']];
            }
            $local = (string) $observed['local'];
            if ($local === 'confirmed' && !empty($definition['operations']['verify']['enabled'])) {
                $final = self::fetch($pdo, $attempt, $definition, $secrets, 'verify');
                if ($final['state'] !== 'ok') {
                    return self::transient($pdo, $attempt, $final);
                }
                if (!empty($final['mismatch'])) {
                    self::toReview($pdo, $setting, $attempt, (string) $final['mismatch']);
                    return ['state' => 'mismatch', 'reason' => (string) $final['mismatch']];
                }
                $local = (string) $final['local'];
                if ($final['tx_ref'] !== '') {
                    $observed['tx_ref'] = $final['tx_ref'];
                }
                $observed['remote'] = $final['remote'];
            }
            if ($local === 'confirmed') {
                $now = time();
                Store::updateAttempt($pdo, $orderId, [
                    'state' => 'confirmed',
                    'confirmed_at' => $now,
                    'remote_status' => mb_substr((string) $observed['remote'], 0, 64),
                    'provider_tx_ref' => $observed['tx_ref'] !== '' ? mb_substr((string) $observed['tx_ref'], 0, 191) : null,
                    'last_checked_at' => $now,
                    'last_error' => '',
                ], ['pending', 'failed', 'cancelled', 'expired']);
                $persisted = Store::attempt($pdo, $orderId);
                if ($persisted === null || (string) $persisted['state'] !== 'confirmed') {
                    return ['state' => 'retry', 'reason' => 'confirmation_not_persisted'];
                }
                return self::confirm($pdo, $setting, $persisted, $report, $source);
            }
            return self::notPaid($pdo, $attempt, $report, $local, (string) $observed['remote']);
        } catch (Throwable $e) {
            Http::log('CUSTOM_GATEWAY_VERIFY_FAILED', $e->getMessage(), ['order_id' => $orderId, 'source' => $source]);
            return ['state' => 'error', 'reason' => 'exception'];
        } finally {
            if ($locked) {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
                } catch (Throwable $e) {
                }
            }
        }
    }

    public static function fetch(PDO $pdo, array $attempt, array $definition, array $secrets, string $operation): array
    {
        $vars = Checkout::vars($attempt, $definition);
        $lookup = $operation === 'status' ? ($definition['operations']['status']['lookup'] ?? []) : [];
        if ($lookup !== []) {
            $resolved = self::lookupTransaction($attempt, $definition, $vars, $secrets, $lookup);
            if (!isset($resolved['transaction_id'])) {
                return $resolved;
            }
            $vars['transaction_id'] = $resolved['transaction_id'];
        }
        $request = Mapper::request($definition, $operation, $vars, $secrets);
        if ($request === null) {
            return ['state' => 'error', 'reason' => 'request_build_failed', 'retry_after' => 0];
        }
        $response = Http::request((string) $attempt['api_origin'], $request['method'], $request['path'], $request['headers'], $request['body'], 12000, $request['method'] === 'GET' || $operation === 'status');
        $status = (int) $response['status'];
        if (!$response['ok']) {
            return ['state' => 'retry', 'reason' => (string) $response['error'], 'retry_after' => 0];
        }
        if ($status === 429 || $status >= 500) {
            return ['state' => 'retry', 'reason' => 'http_' . $status, 'retry_after' => (int) $response['retry_after']];
        }
        if ($status === 401 || $status === 403) {
            return ['state' => 'auth', 'reason' => 'http_' . $status, 'retry_after' => 0];
        }
        if ($status === 404) {
            return ['state' => 'not_found', 'reason' => 'http_404', 'retry_after' => 0];
        }
        if ($status < 200 || $status >= 300 || !is_array($response['json'])) {
            return ['state' => 'retry', 'reason' => 'http_' . $status, 'retry_after' => 0];
        }
        $json = $response['json'];
        $map = (array) $definition['operations'][$operation]['response'];
        $remote = Mapper::scalar($json, (string) ($map['status'] ?? ''));
        $local = Mapper::status((array) $definition['status_map'], $remote);
        $mismatch = '';
        $storedId = (string) ($attempt['provider_payment_id'] ?? '');
        $remoteId = (string) ($map['payment_id'] ?? '') !== '' ? Mapper::scalar($json, (string) $map['payment_id']) : null;
        $remoteRef = (string) ($map['merchant_ref'] ?? '') !== '' ? Mapper::scalar($json, (string) $map['merchant_ref']) : null;
        if ($remoteRef !== null && !hash_equals((string) $attempt['merchant_ref'], $remoteRef)) {
            $mismatch = 'reference_mismatch';
        } elseif ($storedId === '' && $remoteRef === null) {
            $mismatch = 'reference_missing';
        } elseif ($storedId !== '' && $remoteId !== null && !hash_equals($storedId, $remoteId)) {
            $mismatch = 'payment_id_mismatch';
        } elseif ($local === 'confirmed' && $remoteId === null && $remoteRef === null) {
            $mismatch = (string) ($map['merchant_ref'] ?? '') !== '' ? 'reference_missing' : 'payment_id_missing';
        }
        if ($mismatch === '' && $local === 'confirmed') {
            if ((string) ($map['amount'] ?? '') !== '') {
                [$found, $amount] = Mapper::remoteAmount($json, (string) $map['amount']);
                if (!$found || $amount === null) {
                    $mismatch = $operation === 'verify' ? '' : 'amount_missing';
                } elseif ($amount !== (int) $attempt['amount_provider']) {
                    $mismatch = 'amount_mismatch';
                }
            } elseif ($operation === 'status') {
                $mismatch = 'amount_missing';
            }
        }
        if ($mismatch === '' && $local === 'confirmed' && (string) ($map['currency'] ?? '') !== '') {
            $currency = Mapper::scalar($json, (string) $map['currency']);
            if ($currency === null || strcasecmp($currency, (string) $attempt['currency']) !== 0) {
                $mismatch = 'currency_mismatch';
            }
        }
        $txRef = (string) ($map['transaction_ref'] ?? '') !== '' ? (string) (Mapper::scalar($json, (string) $map['transaction_ref']) ?? '') : '';
        if ($lookup !== [] && ($remoteId !== $storedId || $txRef !== $vars['transaction_id'])) {
            $mismatch = $remoteId !== $storedId ? 'payment_id_mismatch' : 'transaction_reference_mismatch';
        }
        if ($local === 'unknown' && $remote !== null) {
            Http::log('CUSTOM_GATEWAY_UNMAPPED_STATUS', 'Provider status is not mapped', ['order_id' => (string) $attempt['id_order'], 'status' => mb_substr($remote, 0, 64)]);
        }
        return [
            'state' => 'ok',
            'local' => $local === 'unknown' ? 'pending' : $local,
            'remote' => (string) $remote,
            'mismatch' => $mismatch,
            'tx_ref' => $txRef,
            'payment_id' => (string) ($remoteId ?? ''),
        ];
    }

    private static function lookupTransaction(array $attempt, array $definition, array $vars, array $secrets, array $lookup): array
    {
        $definition['operations']['status'] = ['enabled' => true, 'method' => 'GET', 'path' => $lookup['path']];
        $request = Mapper::request($definition, 'status', $vars, $secrets);
        if ($request === null) {
            return ['state' => 'error', 'reason' => 'request_build_failed'];
        }
        $response = Http::request((string) $attempt['api_origin'], 'GET', $request['path'], $request['headers'], null, 6000, true);
        $status = (int) $response['status'];
        if ($status === 401 || $status === 403) {
            return ['state' => 'auth', 'reason' => 'http_' . $status];
        }
        [$found, $rows] = Mapper::find($response['json'] ?? null, $lookup['list_field']);
        if (!$response['ok'] || $status < 200 || $status >= 300 || !$found || !is_array($rows) || !array_is_list($rows)) {
            return ['state' => 'retry', 'reason' => 'transaction_lookup_failed', 'retry_after' => (int) $response['retry_after']];
        }
        $pending = ['state' => 'ok', 'local' => 'pending', 'remote' => '', 'mismatch' => '', 'tx_ref' => '', 'payment_id' => ''];
        $candidates = [];
        foreach ($rows as $row) {
            if (Mapper::status($definition['status_map'], Mapper::scalar($row, $lookup['status_field'])) !== 'confirmed') {
                continue;
            }
            $id = Mapper::scalar($row, $lookup['id_field']);
            if ($id === null || !preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.:-]{0,190}$/D', $id)) {
                return array_replace($pending, ['mismatch' => 'transaction_reference_mismatch']);
            }
            $candidates[$id] = $id;
        }
        if (count($candidates) > 1) {
            return array_replace($pending, ['mismatch' => 'multiple_confirmed_transactions']);
        }
        return $candidates === [] ? $pending : ['transaction_id' => reset($candidates)];
    }

    private static function transient(PDO $pdo, array $attempt, array $observed): array
    {
        $attempts = (int) $attempt['check_attempts'] + 1;
        $delay = (int) ($observed['retry_after'] ?? 0);
        if ($delay <= 0) {
            $delay = min(3600, 60 * (2 ** min(6, $attempts)));
        }
        Store::updateAttempt($pdo, (string) $attempt['id_order'], [
            'check_attempts' => $attempts,
            'last_checked_at' => time(),
            'next_check_at' => time() + $delay,
            'last_error' => mb_substr((string) ($observed['reason'] ?? 'retry'), 0, 60),
        ]);
        $state = (string) ($observed['state'] ?? 'retry');
        if ($state === 'auth') {
            return ['state' => 'auth_error', 'reason' => (string) $observed['reason']];
        }
        if ($state === 'not_found') {
            return ['state' => 'retry', 'reason' => 'remote_not_found'];
        }
        return ['state' => $state === 'error' ? 'error' : 'retry', 'reason' => (string) ($observed['reason'] ?? '')];
    }

    private static function notPaid(PDO $pdo, array $attempt, array $report, string $local, string $remote): array
    {
        $orderId = (string) $attempt['id_order'];
        $now = time();
        $columns = [
            'remote_status' => mb_substr($remote, 0, 64),
            'last_checked_at' => $now,
            'check_attempts' => 0,
            'last_error' => '',
            'next_check_at' => $now + ((int) $attempt['expires_at'] > $now ? 90 : 900),
        ];
        if (in_array($local, ['failed', 'cancelled', 'expired'], true)) {
            $columns['state'] = $local;
            $columns['next_check_at'] = $now + 3600;
            Store::updateAttempt($pdo, $orderId, $columns, ['pending']);
            if ((int) ($report['direct_payment_done'] ?? 0) === 0) {
                \Faoxima\Payments\Settlement\Confirmation::markUnsettledTerminal($pdo, $orderId, 'expire');
            }
            return ['state' => $local === 'failed' ? 'failed' : 'expired', 'reason' => 'remote_' . $local];
        }
        Store::updateAttempt($pdo, $orderId, $columns, ['pending']);
        $expired = (int) $attempt['expires_at'] > 0 && $now >= (int) $attempt['expires_at'] + self::EXPIRY_GRACE_SECONDS;
        if ($expired && in_array(strtolower((string) $report['payment_Status']), ['unpaid', 'pending', 'waiting'], true) && (int) ($report['direct_payment_done'] ?? 0) === 0) {
            \Faoxima\Payments\Settlement\Confirmation::markUnsettledTerminal($pdo, $orderId, 'expire');
        }
        return ['state' => $expired ? 'expired' : 'pending', 'reason' => 'not_paid'];
    }

    private static function recoverCreate(PDO $pdo, $setting, array $attempt, array $definition, array $secrets, string $source): array
    {
        $orderId = (string) $attempt['id_order'];
        if ((string) $attempt['state'] === 'creating') {
            if ((int) $attempt['updated_at'] > time() - 60) {
                return ['state' => 'pending', 'reason' => 'creating'];
            }
            Store::updateAttempt($pdo, $orderId, ['state' => 'uncertain', 'last_error' => 'create_interrupted'], ['creating']);
            $attempt = Store::attempt($pdo, $orderId);
            if ($attempt === null || (string) $attempt['state'] !== 'uncertain') {
                return ['state' => 'retry', 'reason' => 'reload_failed'];
            }
        } elseif ((int) $attempt['next_check_at'] > time()) {
            return ['state' => 'pending', 'reason' => 'create_uncertain_wait'];
        }
        $replays = (int) $attempt['check_attempts'];
        $provable = (string) ($definition['operations']['create']['response']['merchant_ref'] ?? '') !== ''
            || (string) ($attempt['provider_payment_id'] ?? '') !== '';
        if ($provable && $replays < self::MAX_CREATE_REPLAYS && Checkout::replayAllowed($attempt, $definition)) {
            Store::updateAttempt($pdo, $orderId, ['check_attempts' => $replays + 1], ['uncertain']);
            $current = Store::attempt($pdo, $orderId);
            if ($current === null || (string) $current['state'] !== 'uncertain') {
                return ['state' => 'retry', 'reason' => 'reload_failed'];
            }
            $replayed = Checkout::sendCreate($pdo, $current);
            if (!empty($replayed['ok'])) {
                return ['state' => 'pending', 'reason' => 'create_recovered'];
            }
            $after = Store::attempt($pdo, $orderId);
            if ($after !== null && (string) $after['state'] === 'review') {
                self::toReview($pdo, $setting, $after, (string) $after['review_reason']);
                return ['state' => 'review', 'reason' => (string) $after['review_reason']];
            }
            if ($after === null || (string) $after['state'] !== 'uncertain'
                || !in_array((string) ($replayed['code'] ?? ''), ['unproven', 'replay_rejected', 'replay_unavailable'], true)) {
                return ['state' => 'retry', 'reason' => (string) ($replayed['code'] ?? 'create_retry')];
            }
            $attempt = $after;
        }
        if (!Definition::canRecoverByReference($definition)) {
            self::toReview($pdo, $setting, $attempt, 'create_uncertain');
            return ['state' => 'review', 'reason' => 'create_uncertain'];
        }
        $observed = self::fetch($pdo, $attempt, $definition, $secrets, 'status');
        if ($observed['state'] === 'not_found' && (int) $attempt['created_at'] <= time() - self::CREATE_NOT_FOUND_SECONDS) {
            Store::updateAttempt($pdo, $orderId, ['state' => 'failed', 'last_error' => 'create_not_found', 'last_checked_at' => time()], ['uncertain']);
            \Faoxima\Payments\Settlement\Confirmation::markUnsettledTerminal($pdo, $orderId, 'expire');
            return ['state' => 'failed', 'reason' => 'create_not_found'];
        }
        if ($observed['state'] !== 'ok') {
            if ((int) $attempt['check_attempts'] >= 10) {
                self::toReview($pdo, $setting, $attempt, 'create_unresolved');
                return ['state' => 'review', 'reason' => 'create_unresolved'];
            }
            return self::transient($pdo, $attempt, $observed);
        }
        if (!empty($observed['mismatch'])) {
            self::toReview($pdo, $setting, $attempt, (string) $observed['mismatch']);
            return ['state' => 'mismatch', 'reason' => (string) $observed['mismatch']];
        }
        $now = time();
        $columns = ['remote_status' => mb_substr((string) $observed['remote'], 0, 64), 'last_checked_at' => $now, 'last_error' => ''];
        $remoteId = (string) $observed['payment_id'];
        if ($remoteId !== '' && strlen($remoteId) <= 191 && (string) ($attempt['provider_payment_id'] ?? '') === '') {
            $columns['provider_payment_id'] = $remoteId;
        }
        $local = (string) $observed['local'];
        if ($local === 'confirmed' || in_array($local, ['failed', 'cancelled', 'expired'], true)) {
            $columns['state'] = $local === 'confirmed' ? 'pending' : $local;
            $columns['next_check_at'] = $local === 'confirmed' ? 0 : $now + 3600;
            if (Store::updateAttempt($pdo, $orderId, $columns, ['uncertain']) < 1) {
                self::toReview($pdo, $setting, $attempt, 'payment_id_conflict');
                return ['state' => 'review', 'reason' => 'payment_id_conflict'];
            }
            Http::log('CUSTOM_GATEWAY_CREATE_RECOVERED', 'Uncertain create matched the original order reference', ['order_id' => $orderId, 'remote' => $local]);
            if ($local === 'confirmed') {
                return self::verifyUnlocked($pdo, $setting, $orderId, $source);
            }
            \Faoxima\Payments\Settlement\Confirmation::markUnsettledTerminal($pdo, $orderId, 'expire');
            return ['state' => $local === 'failed' ? 'failed' : 'expired', 'reason' => 'remote_' . $local];
        }
        Store::updateAttempt($pdo, $orderId, $columns, ['uncertain']);
        self::toReview($pdo, $setting, $attempt, 'create_recovered_without_link');
        return ['state' => 'review', 'reason' => 'create_recovered_without_link'];
    }

    private static function verifyUnlocked(PDO $pdo, $setting, string $orderId, string $source): array
    {
        $attempt = Store::attempt($pdo, $orderId);
        $report = Store::report($pdo, $orderId);
        if ($attempt === null || $report === null) {
            return ['state' => 'retry', 'reason' => 'reload_failed'];
        }
        $definition = Store::definition($attempt, 'definition_snapshot');
        $secrets = Store::secrets($attempt, 'secrets_snapshot');
        if ($definition === null || $secrets === []) {
            return ['state' => 'retry', 'reason' => 'reload_failed'];
        }
        $observed = self::fetch($pdo, $attempt, $definition, $secrets, 'status');
        if ($observed['state'] !== 'ok' || !empty($observed['mismatch']) || $observed['local'] !== 'confirmed' || !empty($definition['operations']['verify']['enabled'])) {
            return ['state' => 'retry', 'reason' => 'recheck_required'];
        }
        Store::updateAttempt($pdo, $orderId, ['state' => 'confirmed', 'confirmed_at' => time(), 'remote_status' => mb_substr((string) $observed['remote'], 0, 64)], ['pending']);
        $persisted = Store::attempt($pdo, $orderId);
        return $persisted !== null && (string) $persisted['state'] === 'confirmed'
            ? self::confirm($pdo, $setting, $persisted, $report, $source)
            : ['state' => 'retry', 'reason' => 'confirmation_not_persisted'];
    }

    private static function confirm(PDO $pdo, $setting, array $attempt, array $report, string $source): array
    {
        $orderId = (string) $attempt['id_order'];
        $previous = strtolower((string) $report['payment_Status']);
        if (($previous === 'cancelled' || (int) ($attempt['abandoned_at'] ?? 0) > 0)
            && !empty((Store::definition($attempt, 'definition_snapshot') ?? [])['requires_delivery_report'])) {
            Store::updateAttempt($pdo, $orderId, ['state' => 'review'], ['confirmed']);
            self::toReview($pdo, $setting, $attempt, 'manual_delivery_cancelled_payment');
            return ['state' => 'review', 'reason' => 'manual_delivery_cancelled_payment'];
        }
        if ($previous === 'cancelled') {
            $stmt = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'expire' WHERE id_order = ? AND Payment_Method = ? AND payment_Status = 'cancelled'");
            $stmt->execute([$orderId, Store::METHOD]);
            if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCacheRow')) {
                \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('Payment_report', 'id_order', $orderId);
            }
        }
        $lines = [
            '🧾 شناسهٔ پرداخت در درگاه: ' . htmlspecialchars((string) $attempt['provider_payment_id'], ENT_QUOTES, 'UTF-8'),
            '🔖 شناسهٔ سفارش ارسالی: ' . htmlspecialchars((string) $attempt['merchant_ref'], ENT_QUOTES, 'UTF-8'),
        ];
        if ((string) ($attempt['provider_tx_ref'] ?? '') !== '') {
            $lines[] = '🏦 مرجع تراکنش: ' . htmlspecialchars((string) $attempt['provider_tx_ref'], ENT_QUOTES, 'UTF-8');
        }
        if ((string) $attempt['mode'] === 'test') {
            $lines[] = '🧪 پرداخت در حالت آزمایشی درگاه';
        }
        if (in_array($previous, ['cancelled', 'expire'], true)) {
            $lines[] = '⏰ تأیید دیرهنگام پس از ' . ($previous === 'cancelled' ? 'انصراف مشتری' : 'پایان مهلت محلی');
        }
        $thread = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::select('topicid', 'idreport', 'report', 'paymentreport', 'select') : null;
        $result = \Faoxima\Payments\Settlement\Confirmation::confirmPaid($pdo, $setting, $orderId, '', [
            'method' => htmlspecialchars((string) $attempt['display_name'], ENT_QUOTES, 'UTF-8') . ' (درگاه سفارشی)',
            'thread_id' => is_array($thread) ? ($thread['idreport'] ?? null) : null,
            'extra_lines' => $lines,
        ]);
        $fresh = Store::report($pdo, $orderId);
        if ($fresh === null || strtolower((string) $fresh['payment_Status']) !== 'paid') {
            Http::log('CUSTOM_GATEWAY_CONFIRM_BLOCKED', 'Confirmed provider payment was not recorded locally', ['order_id' => $orderId, 'source' => $source, 'reason' => (string) ($result['reason'] ?? '')]);
            Store::updateAttempt($pdo, $orderId, ['next_check_at' => time() + 120, 'last_error' => mb_substr((string) ($result['reason'] ?? 'confirm_blocked'), 0, 60)]);
            if (in_array((string) ($result['reason'] ?? ''), ['cron_window_elapsed', 'legacy_payment_requires_review'], true)) {
                self::toReview($pdo, $setting, $attempt, 'late_confirmation');
            }
            return ['state' => 'retry', 'reason' => (string) ($result['reason'] ?? 'confirmation_not_persisted')];
        }
        Store::updateAttempt($pdo, $orderId, ['last_error' => '', 'next_check_at' => 0]);
        return [
            'state' => 'paid',
            'reason' => '',
            'confirmed' => true,
            'fulfilled' => !empty($result['ok']),
            'delivery_status' => (string) ($result['delivery_status'] ?? ''),
        ];
    }

    public static function toReview($pdo, $setting, array $attempt, string $reason): void
    {
        $orderId = (string) $attempt['id_order'];
        $current = Store::attempt($pdo, $orderId);
        if ($current === null || (string) $current['state'] === 'confirmed' && $reason !== 'late_confirmation') {
            return;
        }
        if ((string) $current['state'] !== 'confirmed') {
            Store::updateAttempt($pdo, $orderId, ['state' => 'review', 'review_reason' => mb_substr($reason, 0, 64), 'last_checked_at' => time()]);
        }
        $claimed = 0;
        try {
            $stmt = $pdo->prepare('UPDATE custom_payment_attempt SET review_notified = 1 WHERE id_order = ? AND review_notified = 0');
            $stmt->execute([$orderId]);
            $claimed = $stmt->rowCount();
        } catch (Throwable $e) {
        }
        Http::log('CUSTOM_GATEWAY_REVIEW', 'Custom gateway payment needs review', ['order_id' => $orderId, 'reason' => $reason]);
        if ($claimed < 1 || !function_exists('telegram')) {
            return;
        }
        $channel = is_array($setting) ? (string) ($setting['Channel_Report'] ?? '') : '';
        if ($channel === '') {
            return;
        }
        $labels = [
            'amount_mismatch' => 'مبلغ اعلام‌شده با سفارش برابر نیست',
            'amount_missing' => 'درگاه مبلغ پرداخت را برنگرداند',
            'currency_mismatch' => 'ارز اعلام‌شده با سفارش برابر نیست',
            'transaction_reference_mismatch' => 'شناسهٔ تراکنش در پاسخ جزئیات با نتیجهٔ جست‌وجو مطابقت ندارد',
            'multiple_confirmed_transactions' => 'درگاه چند تراکنش تأییدشده برای یک پرداخت برگرداند',
            'payment_id_mismatch' => 'شناسهٔ پرداخت درگاه با سفارش برابر نیست',
            'payment_id_missing' => 'درگاه شناسهٔ پرداخت را برنگرداند',
            'reference_mismatch' => 'شناسهٔ سفارش با سفارش فاکسیما برابر نیست',
            'reference_missing' => 'درگاه شناسهٔ سفارش را برنگرداند',
            'create_uncertain' => 'نتیجهٔ ساخت پرداخت نامشخص ماند',
            'create_unresolved' => 'نتیجهٔ ساخت پرداخت پس از چند تلاش مشخص نشد',
            'create_recovered_without_link' => 'پرداخت در درگاه پیدا شد اما لینک آن به مشتری نرسیده بود',
            'payment_id_conflict' => 'شناسهٔ پرداخت بازیابی‌شده قبلاً برای سفارش دیگری ثبت شده است',
            'checkout_url_rejected' => 'آدرس صفحهٔ پرداخت درگاه در فهرست دامنه‌های مجاز نیست',
            'create_amount_mismatch' => 'مبلغ پرداخت ساخته‌شده با سفارش برابر نیست',
            'create_currency_mismatch' => 'ارز پرداخت ساخته‌شده با سفارش برابر نیست',
            'create_reference_mismatch' => 'شناسهٔ سفارش در پاسخ ساخت پرداخت با سفارش فاکسیما برابر نیست',
            'store_failed' => 'شناسهٔ پرداخت درگاه ذخیره نشد',
            'credentials_unavailable' => 'کلید ذخیره‌شدهٔ این پرداخت قابل بازکردن نیست',
            'late_confirmation' => 'تأیید پرداخت خارج از بازهٔ پیگیری رسید',
        ];
        $thread = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::select('topicid', 'idreport', 'report', 'errorreport', 'select') : null;
        $text = "⚠️ <b>پرداخت درگاه سفارشی نیاز به بررسی دارد</b>\n"
            . "<blockquote>- درگاه: " . htmlspecialchars((string) $attempt['display_name'], ENT_QUOTES, 'UTF-8') . "</blockquote>\n"
            . "<blockquote>- کد سفارش: <code>" . htmlspecialchars($orderId, ENT_QUOTES, 'UTF-8') . "</code></blockquote>\n"
            . "<blockquote>- کاربر: <code>" . htmlspecialchars((string) $attempt['id_user'], ENT_QUOTES, 'UTF-8') . "</code></blockquote>\n"
            . "<blockquote>- مبلغ: " . number_format((int) $attempt['amount_local']) . " تومان</blockquote>\n"
            . "<blockquote>- علت: " . htmlspecialchars($labels[$reason] ?? $reason, ENT_QUOTES, 'UTF-8') . "</blockquote>\n"
            . "هیچ مبلغی به‌صورت خودکار ثبت یا تحویل نشد. وضعیت را در پنل درگاه بررسی کنید.";
        $payload = ['chat_id' => $channel, 'text' => $text, 'parse_mode' => 'HTML'];
        if (is_array($thread) && !empty($thread['idreport'])) {
            $payload['message_thread_id'] = $thread['idreport'];
        }
        try {
            telegram('sendmessage', $payload);
        } catch (Throwable $e) {
        }
    }

    public static function pollThrottled($pdo, $setting, string $orderId, ?string $userId = null): ?array
    {
        if (!($pdo instanceof PDO) || !Store::ensureSchema($pdo)) {
            return null;
        }
        $report = Store::report($pdo, $orderId);
        $attempt = Store::attempt($pdo, $orderId);
        if ($report === null || $attempt === null || ($userId !== null && (string) $report['id_user'] !== $userId)) {
            return null;
        }
        if (strtolower((string) $report['payment_Status']) === 'paid' && (int) ($report['direct_payment_done'] ?? 0) === 1) {
            return $report;
        }
        if (in_array((string) $attempt['state'], ['review', 'closed'], true)) {
            return $report;
        }
        $stmt = $pdo->prepare('UPDATE custom_payment_attempt SET user_check_at = ? WHERE id_order = ? AND user_check_at <= ?');
        $stmt->execute([time(), $orderId, time() - self::USER_THROTTLE_SECONDS]);
        if ($stmt->rowCount() < 1) {
            return $report;
        }
        self::verify($pdo, $setting, $orderId, ['source' => 'user', 'lock_wait' => 0]);
        return Store::report($pdo, $orderId) ?? $report;
    }
}
