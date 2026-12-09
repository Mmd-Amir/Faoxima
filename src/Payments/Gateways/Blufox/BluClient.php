<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;
use Throwable;

final class BluClient
{
    public const APP_VERSION = [3, 11, 0, 30];
    public const PLATFORM = 3;
    public const OS = 17;
    public const LOCALE = 'fa_IR';
    public const UA_FAMILY = 'Mobile Safari';
    public const BUNDLE = 'blu.saman.solutions';
    public const PROFILE_REF = 'main';
    public const DEFAULT_PROFILE_ID = '611828001111111101';
    public const PROFILE_TYPE = 41;
    public const ACCOUNT_PROFILE_TYPE = 1;
    public const OTP_PURPOSE = 119;
    public const RATE_LIMIT_BACKOFF_SECONDS = 120;

    private PDO $pdo;
    private BluTransport $transport;

    public function __construct(PDO $pdo, BluTransport $transport)
    {
        $this->pdo = $pdo;
        $this->transport = $transport;
    }

    public static function fromSettings(PDO $pdo, ?int $timeoutCap = null): array
    {
        $route = Settings::routeEndpoint($pdo);
        if ($route['error'] !== null) {
            return ['client' => null, 'error' => $route['error']];
        }
        $transport = new BluTransport($route['endpoint']);
        if ($timeoutCap !== null) {
            $transport->capTimeout($timeoutCap);
        }
        return ['client' => new self($pdo, $transport), 'error' => null];
    }

    public static function failure(string $code, ?string $stage = null, string $message = ''): array
    {
        return ['ok' => false, 'error' => $code, 'stage' => $stage, 'message' => $message];
    }

    public function status(): array
    {
        $unreadable = BluSession::unreadable($this->pdo);
        $s = $unreadable ? null : BluSession::load($this->pdo);
        $token = is_array($s) ? trim((string) ($s['token'] ?? '')) : '';
        $hasCredentials = is_array($s) && trim((string) ($s['username'] ?? '')) !== '' && (string) ($s['password'] ?? '') !== '';
        $blocked = is_array($s) && !empty($s['blocked']);
        $expiresAt = is_array($s) ? (int) ($s['expires_at'] ?? 0) : 0;
        return [
            'logged_in' => $token !== '' || ($hasCredentials && !$blocked),
            'token_fresh' => BluSession::isFresh($s),
            'otp_pending' => is_array($s) && !empty($s['otp']),
            'blocked' => $blocked,
            'has_credentials' => $hasCredentials,
            'unreadable' => $unreadable,
            'expires_in' => max(0, intdiv($expiresAt - (int) floor(microtime(true) * 1000), 1000)),
        ];
    }

    private static function versionParts(): array
    {
        $parts = [];
        foreach (self::APP_VERSION as $i => $value) {
            $parts[] = Proto::num($i + 1, $value);
        }
        return $parts;
    }

    private static function clientInfo(): array
    {
        return [Proto::num(1, 1), Proto::num(2, 1), Proto::msg(3, [Proto::num(1, self::OS)])];
    }

    private function appInner(array $s, bool $withProfile, array $afterNonce = []): array
    {
        $device = (string) BluCrypto::uuidBytes((string) $s['device_id']);
        $parts = [Proto::bytes(1, random_bytes(16))];
        foreach ($afterNonce as $part) {
            $parts[] = $part;
        }
        $parts[] = Proto::msg(8, [Proto::num(10, 0), Proto::bytes(998, $device), Proto::msg(999, self::versionParts())]);
        $parts[] = Proto::msg(9, [Proto::str(1, self::LOCALE)]);
        if ($withProfile) {
            $parts[] = Proto::msg(10, [
                Proto::str(1, (string) ($s['profile_ref'] ?? self::PROFILE_REF)),
                Proto::num(2, (int) ($s['profile_type'] ?? self::ACCOUNT_PROFILE_TYPE)),
                Proto::msg(3, [Proto::str(1, (string) ($s['profile_id'] ?? self::DEFAULT_PROFILE_ID))]),
                Proto::num(4, self::PROFILE_TYPE),
            ]);
        }
        $parts[] = Proto::msg(11, self::clientInfo());
        return $parts;
    }

    private function deviceBlock(array $s): string
    {
        return Proto::msg(4, [
            Proto::bytes(1, (string) BluCrypto::uuidBytes((string) $s['device_id'])),
            Proto::msg(2, [Proto::msg(1, self::versionParts()), Proto::str(3, self::BUNDLE)]),
            Proto::msg(3, self::clientInfo()),
            Proto::str(5, self::UA_FAMILY),
            Proto::msg(7, [Proto::str(1, self::LOCALE)]),
        ]);
    }

    private function request(string $path, string $body, string $req, string $resp, bool $signed, array $s, ?string $token): array
    {
        $requestId = BluCrypto::uuid4();
        $headers = [];
        if ($signed) {
            $secret = base64_decode((string) ($s['secret'] ?? ''), true);
            if (!is_string($secret) || strlen($secret) !== 32) {
                return ['transport_ok' => false, 'ok' => false, 'status' => 0, 'body' => '', 'error' => 'reauth_required', 'stage' => 'account', 'message' => ''];
            }
            $headers[] = 'x-jws-signature: ' . BluCrypto::signature($secret, (string) ($s['kid'] ?? ''), $requestId, $body);
        }
        if ($token !== null && $token !== '') {
            $headers[] = 'authorization: Bearer ' . $token;
        }
        return $this->transport->post($path, $body, $req, $resp, $headers, $requestId);
    }

    private static function httpFailure(array $res, ?string $rejectedCode, array $rejectStatuses): array
    {
        $status = (int) ($res['status'] ?? 0);
        $detail = trim('HTTP ' . $status . ' ' . self::bankMessage((string) ($res['body'] ?? '')));
        if ($status === 429) {
            return self::failure('rate_limited', 'http', $detail);
        }
        if ($rejectedCode !== null && in_array($status, $rejectStatuses, true)) {
            return self::failure($rejectedCode, 'account', $detail);
        }
        return self::failure('gateway_error', 'http', $detail);
    }

    public static function bankMessage(string $body): string
    {
        $text = '';
        $json = json_decode($body, true);
        if (is_array($json)) {
            foreach (['message', 'error', 'description', 'detail'] as $key) {
                if (isset($json[$key]) && is_string($json[$key])) {
                    $text = $json[$key];
                    break;
                }
            }
        }
        if ($text === '') {
            $text = (string) Proto::findString($body, static function (string $value): bool {
                return preg_match('/[\x{0600}-\x{06FF}]/u', $value) === 1 && mb_strlen($value, 'UTF-8') <= 400;
            });
        }
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        return mb_substr($text, 0, 200, 'UTF-8');
    }

    private function keyExchange(array &$s): ?array
    {
        $pair = BluCrypto::newKeyPair();
        $device = BluCrypto::uuidBytes((string) ($s['device_id'] ?? ''));
        if ($pair === null || $device === null) {
            return self::failure('crypto_unavailable', 'service');
        }
        $body = Proto::msg(1, $this->appInner($s, false)) . Proto::bytes(2, $device) . Proto::bytes(3, $pair['spki_der']) . Proto::num(4, self::PLATFORM);
        $res = $this->request('session/key-exchange', $body, 'SessionKeyExchangeRequest', 'SessionKeyExchangeResponse', false, $s, null);
        if (empty($res['transport_ok'])) {
            return self::failure((string) $res['error'], $res['stage'], (string) $res['message']);
        }
        if (empty($res['ok'])) {
            return self::httpFailure($res, null, []);
        }
        $serverKey = Proto::bin((string) $res['body'], [3]);
        if ($serverKey === null) {
            return self::failure('bank_protocol_error', 'http', 'key exchange response has no server key');
        }
        $secret = BluCrypto::derive($pair['private_pem'], $serverKey);
        if ($secret === null) {
            return self::failure('crypto_unavailable', 'service');
        }
        $kid = Proto::text((string) $res['body'], [2]);
        $s['priv'] = $pair['private_pem'];
        $s['secret'] = base64_encode($secret);
        $s['kid'] = $kid !== null && $kid !== '' ? $kid : str_replace('-', '', (string) $s['device_id']);
        return null;
    }

    private static function packEntry(?array $entry): ?array
    {
        if ($entry === null) {
            return null;
        }
        return ['w' => (int) $entry['w'], 'v' => (int) $entry['w'] === 0 ? (int) $entry['v'] : base64_encode((string) $entry['v'])];
    }

    private static function unpackEntry(array $packed): array
    {
        return (int) $packed['w'] === 0
            ? ['w' => 0, 'v' => (int) $packed['v']]
            : ['w' => 2, 'v' => (string) base64_decode((string) $packed['v'], true)];
    }

    private function loginRequest(array &$s, string $username, string $password): array
    {
        $secret = base64_decode((string) ($s['secret'] ?? ''), true);
        $sealed = is_string($secret) ? BluCrypto::seal($secret, $password) : null;
        if ($sealed === null) {
            return self::failure('crypto_unavailable', 'service');
        }
        $body = Proto::msg(1, $this->appInner($s, false))
            . Proto::msg(3, [Proto::msg(3, [Proto::str(1, $username), Proto::msg(2, [Proto::bytes(1, $sealed)])])])
            . $this->deviceBlock($s)
            . Proto::str(5, self::PROFILE_REF);
        $res = $this->request('session/login', $body, 'SessionLoginRequest', 'SessionLoginResponse', false, $s, null);
        if (empty($res['transport_ok'])) {
            return self::failure((string) $res['error'], $res['stage'], (string) $res['message']);
        }
        $raw = (string) $res['body'];
        if (empty($res['ok'])) {
            return self::httpFailure($res, 'invalid_credentials', [401, 403]);
        }
        $token = Proto::text($raw, [2, 3]);
        if ($token !== null && BluCrypto::isJwt($token)) {
            return ['ok' => true, 'token' => $token];
        }
        $uri = (string) (Proto::text($raw, [5, 1]) ?? '');
        if (!preg_match('/otp_request=([^&#\s]+)/', $uri, $m)) {
            $found = Proto::findString($raw, [BluCrypto::class, 'isJwt']);
            if ($found !== null) {
                return ['ok' => true, 'token' => $found];
            }
            return self::failure('bank_protocol_error', 'account', self::bankMessage($raw));
        }
        $blob = BluCrypto::b64Decode(rawurldecode($m[1]));
        $requestId = $blob !== null ? Proto::bin($blob, [1]) : null;
        $sessionId = Proto::text($raw, [2, 3]);
        $ts1 = Proto::path($raw, [2, 1, 1]);
        $ts2 = Proto::path($raw, [2, 2, 1]);
        if ($requestId === null || $sessionId === null || $ts1 === null || $ts2 === null) {
            return self::failure('bank_protocol_error', 'account', 'OTP challenge is incomplete');
        }
        return ['ok' => true, 'otp' => [
            'request_id' => base64_encode($requestId),
            'session_id' => $sessionId,
            'ts1' => self::packEntry($ts1),
            'ts2' => self::packEntry($ts2),
            'at' => time(),
        ]];
    }

    private static function newSession(?array $current): array
    {
        $s = is_array($current) ? $current : [];
        if (BluCrypto::uuidBytes((string) ($s['device_id'] ?? '')) === null) {
            $s['device_id'] = BluCrypto::uuid4();
        }
        $s['profile_ref'] = (string) ($s['profile_ref'] ?? self::PROFILE_REF);
        $s['profile_type'] = (int) ($s['profile_type'] ?? self::ACCOUNT_PROFILE_TYPE);
        $s['profile_id'] = (string) ($s['profile_id'] ?? self::DEFAULT_PROFILE_ID);
        $s['created_at'] = (int) ($s['created_at'] ?? time());
        return $s;
    }

    private function ready(): ?array
    {
        if (!Requirements::ok()) {
            return self::failure('capability_missing', 'service');
        }
        if (!BluSession::lock($this->pdo)) {
            return self::failure('busy', 'service');
        }
        return null;
    }

    public function login(string $username, string $password): array
    {
        $blocked = $this->ready();
        if ($blocked !== null) {
            return $blocked;
        }
        try {
            $s = self::newSession(BluSession::load($this->pdo));
            $err = $this->keyExchange($s);
            if ($err !== null) {
                return $err;
            }
            $res = $this->loginRequest($s, $username, $password);
            if (empty($res['ok'])) {
                return $res;
            }
            $s['username'] = $username;
            $s['password'] = $password;
            $s['blocked'] = false;
            $s['retry_after'] = 0;
            if (isset($res['token'])) {
                $s['token'] = $res['token'];
                $s['expires_at'] = BluCrypto::jwtExpiryMs($res['token']);
                $s['otp'] = null;
            } else {
                $s['token'] = '';
                $s['expires_at'] = 0;
                $s['otp'] = $res['otp'];
            }
            if (!BluSession::save($this->pdo, $s)) {
                return self::failure('session_store_unavailable', 'service');
            }
            return ['ok' => true, 'otp_required' => !isset($res['token'])];
        } catch (Throwable $e) {
            Settings::log('LOGIN_FAILED', get_class($e));
            return self::failure('internal_error', 'service');
        } finally {
            BluSession::unlock($this->pdo);
        }
    }

    public function verifyOtp(string $code): array
    {
        $blocked = $this->ready();
        if ($blocked !== null) {
            return $blocked;
        }
        try {
            $s = BluSession::load($this->pdo);
            if (!is_array($s) || empty($s['otp']) || !is_array($s['otp'])) {
                return self::failure('otp_not_pending', 'account');
            }
            $otp = $s['otp'];
            $secret = base64_decode((string) ($s['secret'] ?? ''), true);
            $sealed = is_string($secret) ? BluCrypto::seal($secret, $code) : null;
            $requestId = base64_decode((string) ($otp['request_id'] ?? ''), true);
            if ($sealed === null || !is_string($requestId) || !is_array($otp['ts1'] ?? null) || !is_array($otp['ts2'] ?? null)) {
                return self::failure('otp_not_pending', 'account');
            }
            $ts1 = self::unpackEntry($otp['ts1']);
            $ts2 = self::unpackEntry($otp['ts2']);
            $timing = Proto::msg(4, [
                Proto::msg(1, [Proto::raw(1, $ts1)]),
                Proto::msg(2, [Proto::raw(1, $ts2)]),
                Proto::str(3, (string) $otp['session_id']),
            ]);
            $body = Proto::msg(1, $this->appInner($s, false, [$timing]))
                . Proto::msg(2, [Proto::bytes(1, $requestId), Proto::msg(2, [Proto::raw(1, $ts1)]), Proto::msg(3, [Proto::num(1, self::OTP_PURPOSE)])])
                . Proto::msg(3, [Proto::bytes(1, $sealed)]);
            $res = $this->request('user/otp/verify', $body, 'UserOTPVerifyRequest', 'UserOTPVerifyResponse', true, $s, null);
            if (empty($res['transport_ok'])) {
                return self::failure((string) $res['error'], $res['stage'], (string) $res['message']);
            }
            if (empty($res['ok'])) {
                return self::httpFailure($res, 'invalid_otp', [400, 401, 403, 404, 409, 410, 422]);
            }
            $token = Proto::findString((string) $res['body'], [BluCrypto::class, 'isJwt']);
            if ($token === null) {
                return self::failure('invalid_otp', 'account', self::bankMessage((string) $res['body']));
            }
            $s['token'] = $token;
            $s['expires_at'] = BluCrypto::jwtExpiryMs($token);
            $s['otp'] = null;
            $s['blocked'] = false;
            if (!BluSession::save($this->pdo, $s)) {
                return self::failure('session_store_unavailable', 'service');
            }
            return ['ok' => true];
        } catch (Throwable $e) {
            Settings::log('OTP_FAILED', get_class($e));
            return self::failure('internal_error', 'service');
        } finally {
            BluSession::unlock($this->pdo);
        }
    }

    public function disconnect(): bool
    {
        $locked = BluSession::lock($this->pdo);
        try {
            return BluSession::clear($this->pdo);
        } finally {
            if ($locked) {
                BluSession::unlock($this->pdo);
            }
        }
    }

    private function ensureFresh(array &$s): ?array
    {
        if (BluSession::isFresh($s)) {
            return null;
        }
        if (!empty($s['otp'])) {
            return self::failure('otp_required', 'account');
        }
        if (!empty($s['blocked'])) {
            return self::failure('reauth_required', 'account');
        }
        $username = trim((string) ($s['username'] ?? ''));
        $password = (string) ($s['password'] ?? '');
        if ($username === '' || $password === '') {
            return self::failure('no_session', 'account');
        }
        $err = $this->keyExchange($s);
        if ($err !== null) {
            return $err;
        }
        $res = $this->loginRequest($s, $username, $password);
        if (empty($res['ok'])) {
            if (($res['error'] ?? '') === 'invalid_credentials') {
                $s['blocked'] = true;
                $s['token'] = '';
                BluSession::save($this->pdo, $s);
                return self::failure('reauth_required', 'account', (string) ($res['message'] ?? ''));
            }
            return $res;
        }
        if (isset($res['token'])) {
            $s['token'] = $res['token'];
            $s['expires_at'] = BluCrypto::jwtExpiryMs($res['token']);
            $s['otp'] = null;
            BluSession::save($this->pdo, $s);
            return null;
        }
        $s['token'] = '';
        $s['expires_at'] = 0;
        $s['otp'] = $res['otp'];
        $s['blocked'] = true;
        BluSession::save($this->pdo, $s);
        return self::failure('otp_required', 'account');
    }

    private function backoff(array &$s, array $failure): array
    {
        if (($failure['error'] ?? '') === 'rate_limited') {
            $s['retry_after'] = time() + self::RATE_LIMIT_BACKOFF_SECONDS;
            BluSession::save($this->pdo, $s);
        }
        return $failure;
    }

    private function signedCall(string $path, string $req, string $resp, array $extra, ?callable $learn = null): array
    {
        $blocked = $this->ready();
        if ($blocked !== null) {
            return $blocked;
        }
        try {
            $s = BluSession::load($this->pdo);
            if (!is_array($s) || BluCrypto::uuidBytes((string) ($s['device_id'] ?? '')) === null) {
                return self::failure('no_session', 'account');
            }
            if ((int) ($s['retry_after'] ?? 0) > time()) {
                return self::failure('rate_limited', 'http', 'backoff');
            }
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $err = $this->ensureFresh($s);
                if ($err !== null) {
                    return $this->backoff($s, $err);
                }
                $body = Proto::msg(1, $this->appInner($s, true)) . implode('', $extra);
                $res = $this->request($path, $body, $req, $resp, true, $s, (string) $s['token']);
                if (empty($res['transport_ok'])) {
                    return self::failure((string) $res['error'], $res['stage'], (string) $res['message']);
                }
                if ((int) $res['status'] === 401) {
                    $s['token'] = '';
                    $s['expires_at'] = 0;
                    if ($attempt === 0) {
                        continue;
                    }
                    $s['blocked'] = true;
                    BluSession::save($this->pdo, $s);
                    return self::failure('reauth_required', 'account');
                }
                if (empty($res['ok'])) {
                    return $this->backoff($s, self::httpFailure($res, null, []));
                }
                if ($learn !== null && $learn($s, (string) $res['body']) === true) {
                    BluSession::save($this->pdo, $s);
                }
                return ['ok' => true, 'body' => (string) $res['body']];
            }
            return self::failure('reauth_required', 'account');
        } catch (Throwable $e) {
            Settings::log('CALL_FAILED', get_class($e), ['path' => $path]);
            return self::failure('internal_error', 'service');
        } finally {
            BluSession::unlock($this->pdo);
        }
    }

    public function deposits(): array
    {
        $res = $this->signedCall('account/deposit/list/all', 'AccountListAllRequest', 'AccountListAllResponse', [], static function (array &$s, string $body): bool {
            $first = Proto::text($body, [3, 1, 1]);
            if ($first !== null && $first !== '' && $first !== (string) ($s['profile_id'] ?? '')) {
                $s['profile_id'] = $first;
                return true;
            }
            return false;
        });
        if (empty($res['ok'])) {
            return $res;
        }
        if (Proto::decode($res['body']) === null) {
            return self::failure('bank_protocol_error', 'http', 'account list is not a readable protobuf message');
        }
        $accounts = [];
        foreach (Proto::all($res['body'], 3) as $entry) {
            if ($entry['w'] !== 2) {
                continue;
            }
            $row = (string) $entry['v'];
            $deposit = preg_replace('/\D+/', '', TransactionParser::digits((string) (Proto::text($row, [1, 1]) ?? '')));
            if ($deposit === '') {
                continue;
            }
            $accounts[] = [
                'deposit_number' => $deposit,
                'iban' => strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) (Proto::text($row, [5, 1, 1]) ?? ''))),
                'type' => (string) (Proto::text($row, [15]) ?? ''),
                'owner' => (string) (Proto::text($row, [10, 2]) ?? ''),
                'available_rial' => TransactionParser::money(Proto::text($row, [6, 1, 1, 1])),
                'current_rial' => TransactionParser::money(Proto::text($row, [6, 2, 1, 1])),
            ];
        }
        return ['ok' => true, 'accounts' => $accounts];
    }

    public function cards(string $depositNumber): array
    {
        $res = $this->signedCall('account/card/list/all', 'CardListAllRequest', 'CardListAllResponse', [
            Proto::msg(3, [Proto::msg(3, [Proto::str(1, $depositNumber)])]),
        ]);
        if (empty($res['ok'])) {
            return $res;
        }
        if (Proto::decode($res['body']) === null) {
            return self::failure('bank_protocol_error', 'http', 'card list is not a readable protobuf message');
        }
        $cards = [];
        $seen = [];
        foreach (Proto::all($res['body'], 3) as $entry) {
            if ($entry['w'] !== 2) {
                continue;
            }
            $row = (string) $entry['v'];
            $pan = preg_replace('/\D+/', '', TransactionParser::digits((string) (Proto::text($row, [2, 1]) ?? '')));
            $account = preg_replace('/\D+/', '', (string) (Proto::text($row, [4, 1, 1]) ?? ''));
            if (strlen($pan) !== 16 || isset($seen[$pan]) || ($account !== '' && $account !== $depositNumber)) {
                continue;
            }
            $seen[$pan] = true;
            $cards[] = [
                'card_number' => $pan,
                'masked' => Settings::maskCard($pan),
                'deposit_number' => $account,
                'status' => (string) (Proto::text($row, [4, 4, 1]) ?? ''),
                'valid' => Settings::luhn($pan),
            ];
        }
        return ['ok' => true, 'cards' => $cards];
    }

    public function transactions(string $depositNumber, int $page, int $size): array
    {
        $res = $this->signedCall('account/transaction/list/all', 'AccountTransactionListAllRequest', 'AccountTransactionListAllResponse', [
            Proto::msg(2, [Proto::num(1, max(1, min(100, $size))), Proto::num(2, max(1, $page))]),
            Proto::msg(3, [Proto::msg(2, [Proto::msg(1, [Proto::str(1, $depositNumber)])])]),
        ]);
        if (empty($res['ok'])) {
            return $res;
        }
        $entries = Proto::decode($res['body']);
        if ($entries === null) {
            return self::failure('bank_protocol_error', 'http', 'transaction list is not a readable protobuf message');
        }
        $rows = [];
        foreach ($entries as $entry) {
            if ($entry['f'] !== 3) {
                continue;
            }
            if ($entry['w'] !== 2 || Proto::decode((string) $entry['v']) === null) {
                return self::failure('bank_protocol_error', 'http', 'transaction row is not readable');
            }
            $rows[] = (string) $entry['v'];
        }
        return ['ok' => true, 'rows' => $rows];
    }
}
