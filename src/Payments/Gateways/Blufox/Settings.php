<?php

namespace Faoxima\Payments\Gateways\Blufox;

use Faoxima\Core\Http\Socks5Endpoint;
use Faoxima\Services\Panels\Proxy\ProxyProfileStore;
use PDO;
use Throwable;

final class Settings
{
    public const METHOD = 'blufox';
    public const STATUS_KEY = 'statusblufox';
    public const STATUS_ON = 'onblufox';
    public const STATUS_OFF = 'offblufox';
    public const DISPLAY_NAME = '🦊 بلو فاکس';
    public const LIFETIME_MIN_MINUTES = 10;
    public const LIFETIME_MAX_MINUTES = 1440;
    public const LIFETIME_DEFAULT_MINUTES = 30;
    public const SYNC_STALE_SECONDS = 600;
    public const SETTLE_LAG_SECONDS = 300;
    public const CLOCK_SKEW_SECONDS = 120;
    public const RECOVERY_WINDOW_SECONDS = 604800;
    public const SCOPE_PREFIX = 'bf_';
    public const DISPLAY_NAME_MAX_LENGTH = 48;
    public const RECEIPT_DELAY_DEFAULT_MINUTES = 5;
    public const MATCH_REVIEW = 'review';
    public const MATCH_AUTO = 'auto';

    private const SECRET_PREFIX = 'bfx1:';
    private const CASHBACK_KEY = 'blufox_cashback';

    public static function cashback($runtimePdo, bool $strict = false): array
    {
        $raw = $strict
            ? \Faoxima\Payments\Settlement\Cashback::recoverySetting($runtimePdo, self::CASHBACK_KEY)
            : self::get($runtimePdo, self::CASHBACK_KEY);
        $config = json_decode($raw ?? '', true);
        return [
            'percent' => (int) ($config['percent'] ?? 0),
            'target' => (string) ($config['target'] ?? 'all'),
            'scopes' => $config['scopes'] ?? \Faoxima\Cashback\Eligibility::cashbackScopeDefault(),
        ];
    }

    public static function setCashback($runtimePdo, array $config): bool
    {
        return self::setJson($runtimePdo, self::CASHBACK_KEY, $config);
    }

    public static function displayName($runtimePdo = null): string
    {
        $name = trim(self::get($runtimePdo, 'blufox_display_name', ''));
        if ($name !== '') {
            return $name;
        }
        $legacy = trim((string) \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('blufox', ''));
        return $legacy !== '' ? $legacy : self::DISPLAY_NAME;
    }

    public static function setDisplayName($runtimePdo, string $name): bool
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F<>\s]+/u', ' ', $name));
        $length = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($length > self::DISPLAY_NAME_MAX_LENGTH) {
            return false;
        }
        return self::set($runtimePdo, 'blufox_display_name', $name);
    }

    public static function receiptEnabled($runtimePdo): bool
    {
        return self::get($runtimePdo, 'blufox_receipt_status', 'off') === 'on';
    }

    public static function setReceiptEnabled($runtimePdo, bool $on): bool
    {
        return self::set($runtimePdo, 'blufox_receipt_status', $on ? 'on' : 'off');
    }

    private static function storedReceiptDelay($runtimePdo): int
    {
        $raw = self::get($runtimePdo, 'blufox_receipt_delay_min', (string) self::RECEIPT_DELAY_DEFAULT_MINUTES);
        return ctype_digit($raw) ? (int) $raw : self::RECEIPT_DELAY_DEFAULT_MINUTES;
    }

    public static function receiptDelayMinutes($runtimePdo): int
    {
        return max(0, min(self::lifetimeMinutes($runtimePdo) - 1, self::storedReceiptDelay($runtimePdo)));
    }

    public static function setReceiptDelayMinutes($runtimePdo, int $minutes): bool
    {
        return self::setTiming($runtimePdo, self::lifetimeMinutes($runtimePdo), $minutes);
    }

    public static function setTiming($runtimePdo, int $lifetimeMinutes, int $delayMinutes): bool
    {
        if ($lifetimeMinutes < self::LIFETIME_MIN_MINUTES || $lifetimeMinutes > self::LIFETIME_MAX_MINUTES) {
            return false;
        }
        if ($delayMinutes < 0 || $delayMinutes >= $lifetimeMinutes) {
            return false;
        }
        return self::set($runtimePdo, 'blufox_lifetime_min', (string) $lifetimeMinutes)
            && self::set($runtimePdo, 'blufox_receipt_delay_min', (string) $delayMinutes);
    }

    public static function suggestRangeToman($runtimePdo): int
    {
        $raw = self::get($runtimePdo, 'blufox_suggest_range_toman', (string) RX_SBV_SUGGEST_RANGE_DEFAULT_TOMAN);
        $toman = ctype_digit($raw) ? (int) $raw : RX_SBV_SUGGEST_RANGE_DEFAULT_TOMAN;
        return max(RX_SBV_SUGGEST_RANGE_MIN_TOMAN, min(RX_SBV_SUGGEST_RANGE_MAX_TOMAN, $toman));
    }

    public static function setSuggestRangeToman($runtimePdo, int $toman): bool
    {
        if ($toman < RX_SBV_SUGGEST_RANGE_MIN_TOMAN || $toman > RX_SBV_SUGGEST_RANGE_MAX_TOMAN) {
            return false;
        }
        return self::set($runtimePdo, 'blufox_suggest_range_toman', (string) $toman);
    }

    public static function matchMode($runtimePdo): string
    {
        return self::get($runtimePdo, 'blufox_match_mode', self::MATCH_REVIEW) === self::MATCH_AUTO ? self::MATCH_AUTO : self::MATCH_REVIEW;
    }

    public static function setMatchMode($runtimePdo, string $mode): bool
    {
        if ($mode !== self::MATCH_REVIEW && $mode !== self::MATCH_AUTO) {
            return false;
        }
        return self::set($runtimePdo, 'blufox_match_mode', $mode);
    }

    public static function pdo($runtimePdo = null): ?PDO
    {
        return \Faoxima\Payments\Receipts\Settings::pdo($runtimePdo ?? ($GLOBALS['pdo'] ?? null));
    }

    public static function get($runtimePdo, string $name, string $default = ''): string
    {
        $value = \Faoxima\Payments\Receipts\Settings::settingGet(self::pdo($runtimePdo), $name, $default);
        return $value === null ? $default : (string) $value;
    }

    public static function set($runtimePdo, string $name, string $value): bool
    {
        return \Faoxima\Payments\Receipts\Settings::settingSet(self::pdo($runtimePdo), $name, $value);
    }

    public static function getJson($runtimePdo, string $name): array
    {
        $decoded = json_decode(self::get($runtimePdo, $name, ''), true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function setJson($runtimePdo, string $name, array $value): bool
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($encoded) && self::set($runtimePdo, $name, $encoded);
    }

    public static function log(string $event, string $message, array $ctx = []): void
    {
        \Faoxima\Payments\Receipts\Settings::log('BLUFOX_' . $event, $message, $ctx);
    }

    public static function enabled($runtimePdo): bool
    {
        return self::get($runtimePdo, self::STATUS_KEY, self::STATUS_OFF) === self::STATUS_ON;
    }

    public static function setEnabled($runtimePdo, bool $on): bool
    {
        if (!$on) {
            return \Faoxima\Payments\Receipts\Settings::disableGateway(
                self::pdo($runtimePdo), \Faoxima\Payments\Receipts\GatewayScope::BLUFOX, self::STATUS_KEY, self::STATUS_OFF
            );
        }
        if (!\Faoxima\Payments\Receipts\AccountSeparation::configurationAllowed($runtimePdo, ['blufox_on' => true])) {
            return false;
        }
        return self::set($runtimePdo, self::STATUS_KEY, self::STATUS_ON);
    }

    public static function autoConfirm($runtimePdo): bool
    {
        return self::get($runtimePdo, 'blufox_auto_confirm', 'on') !== 'off';
    }

    public static function setAutoConfirm($runtimePdo, bool $on): bool
    {
        if ($on && !\Faoxima\Payments\Receipts\AccountSeparation::configurationAllowed($runtimePdo, ['blufox_auto' => true])) {
            return false;
        }
        return self::set($runtimePdo, 'blufox_auto_confirm', $on ? 'on' : 'off');
    }

    public static function lifetimeMinutes($runtimePdo): int
    {
        $raw = self::get($runtimePdo, 'blufox_lifetime_min', (string) self::LIFETIME_DEFAULT_MINUTES);
        $min = ctype_digit($raw) ? (int) $raw : self::LIFETIME_DEFAULT_MINUTES;
        return max(self::LIFETIME_MIN_MINUTES, min(self::LIFETIME_MAX_MINUTES, $min));
    }

    public static function setLifetimeMinutes($runtimePdo, int $minutes): bool
    {
        return self::setTiming($runtimePdo, $minutes, self::storedReceiptDelay($runtimePdo));
    }

    public static function feeRange($runtimePdo): array
    {
        $minRaw = self::get($runtimePdo, 'blufox_fee_min', (string) RX_SBV_FEE_MIN);
        $maxRaw = self::get($runtimePdo, 'blufox_fee_max', (string) RX_SBV_FEE_MAX);
        $min = ctype_digit($minRaw) ? (int) $minRaw : RX_SBV_FEE_MIN;
        $max = ctype_digit($maxRaw) ? (int) $maxRaw : RX_SBV_FEE_MAX;
        $min = max(RX_SBV_FEE_MIN, min(RX_SBV_FEE_MAX, $min));
        $max = max($min, min(RX_SBV_FEE_MAX, $max));
        return [$min, $max];
    }

    public static function setFeeRange($runtimePdo, int $min, int $max): bool
    {
        if ($min < RX_SBV_FEE_MIN || $max > RX_SBV_FEE_MAX || $min > $max || $max - $min < 9) {
            return false;
        }
        return self::set($runtimePdo, 'blufox_fee_min', (string) $min) && self::set($runtimePdo, 'blufox_fee_max', (string) $max);
    }

    public static function amountRange($runtimePdo): array
    {
        $min = (int) self::get($runtimePdo, 'minbalanceblufox', '0');
        $max = (int) self::get($runtimePdo, 'maxbalanceblufox', '0');
        if ($min <= 0) {
            $min = 10000;
        }
        if ($max <= 0 || $max < $min) {
            $max = 100000000;
        }
        return [$min, $max];
    }

    public static function setAmountRange($runtimePdo, int $min, int $max): bool
    {
        if ($min <= 0 || $max <= 0 || $min > $max || $max > 1000000000) {
            return false;
        }
        return self::set($runtimePdo, 'minbalanceblufox', (string) $min) && self::set($runtimePdo, 'maxbalanceblufox', (string) $max);
    }

    public static function route($runtimePdo): array
    {
        $data = self::getJson($runtimePdo, 'blufox_route');
        $port = (int) ($data['port'] ?? 0);
        return [
            'mode' => ($data['mode'] ?? 'direct') === 'socks5' ? 'socks5' : 'direct',
            'source' => ($data['source'] ?? 'custom') === 'profile' ? 'profile' : 'custom',
            'profile_id' => (int) ($data['profile_id'] ?? 0),
            'host' => (string) ($data['host'] ?? ''),
            'port' => $port > 0 && $port <= 65535 ? $port : 0,
            'username' => (string) ($data['username'] ?? ''),
            'has_password' => trim((string) ($data['password'] ?? '')) !== '',
        ];
    }

    public static function proxyPassword($runtimePdo): string
    {
        $data = self::getJson($runtimePdo, 'blufox_route');
        return (string) self::decrypt((string) ($data['password'] ?? ''));
    }

    public static function displayEndpoint(string $host, int $port): string
    {
        return (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port;
    }

    private static function findProfile(PDO $pdo, int $id): ?array
    {
        try {
            return ProxyProfileStore::find($pdo, $id);
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function proxyProfiles($runtimePdo): array
    {
        $pdo = self::pdo($runtimePdo);
        if ($pdo === null) {
            return [];
        }
        try {
            $names = ProxyProfileStore::names($pdo);
        } catch (Throwable $e) {
            return [];
        }
        krsort($names);
        $out = [];
        foreach (array_slice($names, 0, 100, true) as $id => $name) {
            $row = self::findProfile($pdo, (int) $id);
            if ($row === null) {
                continue;
            }
            $out[] = [
                'id' => (int) $id,
                'name' => (string) $name,
                'endpoint' => self::displayEndpoint((string) $row['host'], (int) $row['port']),
                'has_auth' => trim((string) $row['username']) !== '',
            ];
        }
        return $out;
    }

    public static function endpointFromInput($runtimePdo, array $in): array
    {
        $pdo = self::pdo($runtimePdo);
        $out = [
            'mode' => ($in['mode'] ?? '') === 'socks5' ? 'socks5' : 'direct',
            'source' => ($in['source'] ?? '') === 'profile' ? 'profile' : 'custom',
            'profile_id' => 0,
            'endpoint' => null,
            'errors' => [],
            'error' => null,
            'label' => '',
        ];
        if ($out['source'] === 'profile') {
            $id = (int) ($in['profile_id'] ?? 0);
            $out['profile_id'] = $id;
            $row = $pdo !== null && $id > 0 ? self::findProfile($pdo, $id) : null;
            if ($row === null) {
                $out['error'] = 'proxy_profile_missing';
                return $out;
            }
            $parsed = Socks5Endpoint::parse([
                'host' => (string) $row['host'],
                'port' => (string) $row['port'],
                'username' => (string) $row['username'],
                'password' => (string) $row['password'],
            ]);
            if ($parsed['endpoint'] === null) {
                $out['error'] = 'proxy_invalid';
                $out['errors'] = $parsed['errors'];
                return $out;
            }
            $out['endpoint'] = $parsed['endpoint'];
            $out['label'] = (string) $row['name'] . ' (' . $parsed['endpoint']->display() . ')';
            return $out;
        }
        $host = is_string($in['host'] ?? null) ? mb_substr($in['host'], 0, 300) : '';
        if (trim($host) === '') {
            $out['error'] = 'proxy_not_configured';
            return $out;
        }
        $username = is_string($in['username'] ?? null) ? mb_substr($in['username'], 0, 300) : '';
        $password = is_string($in['password'] ?? null) ? mb_substr($in['password'], 0, 300) : '';
        if ($password === '' && !empty($in['keep_password']) && trim($username) !== '') {
            $password = self::proxyPassword($runtimePdo);
        }
        $parsed = Socks5Endpoint::parse([
            'host' => $host,
            'port' => is_scalar($in['port'] ?? null) ? mb_substr((string) $in['port'], 0, 16) : '',
            'username' => $username,
            'password' => $password,
        ]);
        if ($parsed['endpoint'] === null) {
            $out['error'] = 'proxy_invalid';
            $out['errors'] = $parsed['errors'];
            return $out;
        }
        $out['endpoint'] = $parsed['endpoint'];
        $out['label'] = $parsed['endpoint']->display();
        return $out;
    }

    public static function routeEndpoint($runtimePdo): array
    {
        $route = self::route($runtimePdo);
        if ($route['mode'] === 'direct') {
            return ['mode' => 'direct', 'endpoint' => null, 'error' => null, 'label' => 'مستقیم'];
        }
        $resolved = self::endpointFromInput($runtimePdo, [
            'mode' => 'socks5',
            'source' => $route['source'],
            'profile_id' => $route['profile_id'],
            'host' => $route['host'],
            'port' => (string) $route['port'],
            'username' => $route['username'],
            'password' => self::proxyPassword($runtimePdo),
        ]);
        return [
            'mode' => 'socks5',
            'endpoint' => $resolved['endpoint'],
            'error' => $resolved['endpoint'] === null ? ($resolved['error'] ?? 'proxy_not_configured') : null,
            'label' => 'SOCKS5' . ($resolved['label'] !== '' ? ' — ' . $resolved['label'] : ''),
        ];
    }

    public static function saveRoute($runtimePdo, array $in): array
    {
        $resolved = self::endpointFromInput($runtimePdo, $in);
        $current = self::getJson($runtimePdo, 'blufox_route');
        $next = [
            'mode' => $resolved['mode'],
            'source' => $resolved['source'],
            'profile_id' => $resolved['source'] === 'profile' ? $resolved['profile_id'] : (int) ($current['profile_id'] ?? 0),
            'host' => (string) ($current['host'] ?? ''),
            'port' => (int) ($current['port'] ?? 0),
            'username' => (string) ($current['username'] ?? ''),
            'password' => (string) ($current['password'] ?? ''),
        ];
        $endpoint = $resolved['endpoint'];
        if ($resolved['source'] === 'custom') {
            if ($endpoint !== null) {
                $next['host'] = $endpoint->host;
                $next['port'] = $endpoint->port;
                $next['username'] = $endpoint->username;
                $typed = is_string($in['password'] ?? null) ? (string) $in['password'] : '';
                if ($endpoint->username === '' || !empty($in['clear_password'])) {
                    $next['password'] = '';
                } elseif ($typed !== '') {
                    $sealed = self::encrypt($endpoint->password);
                    if ($sealed === null) {
                        return ['ok' => false, 'reason' => 'secret_store_unavailable', 'errors' => []];
                    }
                    $next['password'] = $sealed;
                } elseif (empty($in['keep_password'])) {
                    $next['password'] = '';
                }
            } elseif ($resolved['mode'] === 'socks5') {
                return ['ok' => false, 'reason' => (string) $resolved['error'], 'errors' => $resolved['errors']];
            }
        } elseif ($endpoint === null && $resolved['mode'] === 'socks5') {
            return ['ok' => false, 'reason' => (string) $resolved['error'], 'errors' => $resolved['errors']];
        }
        if (!self::setJson($runtimePdo, 'blufox_route', $next)) {
            return ['ok' => false, 'reason' => 'db_error', 'errors' => []];
        }
        foreach (['blufox_bridge_key', 'blufox_bridge_url'] as $obsolete) {
            if (self::get($runtimePdo, $obsolete, '') !== '') {
                self::set($runtimePdo, $obsolete, '');
            }
        }
        return ['ok' => true, 'route' => self::route($runtimePdo)];
    }

    public static function account($runtimePdo): array
    {
        $data = self::getJson($runtimePdo, 'blufox_account');
        $deposit = preg_replace('/\D+/', '', (string) ($data['deposit_number'] ?? ''));
        $card = preg_replace('/\D+/', '', (string) ($data['card_number'] ?? ''));
        $cards = self::cardList(array_merge([$card], (array) ($data['cards'] ?? [])));
        return [
            'deposit_number' => $deposit,
            'iban' => strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) ($data['iban'] ?? ''))),
            'cards' => $cards,
            'card_number' => strlen($card) === 16 ? $card : '',
            'card_holder' => trim((string) ($data['card_holder'] ?? '')),
            'owner' => trim((string) ($data['owner'] ?? '')),
            'card_verified_at' => strlen($card) === 16 ? (int) ($data['card_verified_at'] ?? 0) : 0,
            'scope' => $deposit !== '' ? self::scopeFor($deposit) : '',
            'linked_at' => (int) ($data['linked_at'] ?? 0),
        ];
    }

    private static function cardList(array $values): array
    {
        $cards = [];
        foreach ($values as $value) {
            $digits = preg_replace('/\D+/', '', is_scalar($value) ? (string) $value : '');
            if (strlen($digits) === 16) {
                $cards[$digits] = $digits;
            }
        }
        return array_map('strval', array_values($cards));
    }

    public static function accountReady(array $account): bool
    {
        return $account['deposit_number'] !== '' && $account['card_number'] !== '' && $account['scope'] !== '';
    }

    public static function saveAccount($runtimePdo, array $input): array
    {
        $deposit = preg_replace('/\D+/', '', (string) ($input['deposit_number'] ?? ''));
        $card = preg_replace('/\D+/', '', (string) ($input['card_number'] ?? ''));
        $iban = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) ($input['iban'] ?? '')));
        $holder = trim((string) ($input['card_holder'] ?? ''));
        if ($deposit === '' || strlen($deposit) > 32) {
            return ['ok' => false, 'reason' => 'account_invalid'];
        }
        if (strlen($card) !== 16 || !self::luhn($card)) {
            return ['ok' => false, 'reason' => 'card_invalid'];
        }
        if ($iban !== '' && !preg_match('/^IR\d{24}$/', $iban)) {
            return ['ok' => false, 'reason' => 'iban_invalid'];
        }
        if (function_exists('mb_strlen') ? mb_strlen($holder, 'UTF-8') > 80 : strlen($holder) > 160) {
            return ['ok' => false, 'reason' => 'holder_invalid'];
        }
        $current = self::account($runtimePdo);
        $cards = self::cardList(array_merge([$card], (array) ($input['cards'] ?? ($current['deposit_number'] === $deposit ? $current['cards'] : []))));
        if (!\Faoxima\Payments\Receipts\AccountSeparation::configurationAllowed($runtimePdo, ['blufox_cards' => $cards])) {
            return ['ok' => false, 'reason' => \Faoxima\Payments\Receipts\AccountSeparation::REASON];
        }
        $linkedAt = $current['deposit_number'] === $deposit && $current['linked_at'] > 0 ? $current['linked_at'] : time();
        $ok = self::setJson($runtimePdo, 'blufox_account', [
            'deposit_number' => $deposit,
            'iban' => $iban,
            'cards' => $cards,
            'card_number' => $card,
            'card_holder' => $holder,
            'owner' => trim((string) ($input['owner'] ?? '')),
            'card_verified_at' => max(0, (int) ($input['card_verified_at'] ?? 0)),
            'linked_at' => $linkedAt,
        ]);
        if (!$ok) {
            return ['ok' => false, 'reason' => 'db_error'];
        }
        if ($current['deposit_number'] !== $deposit) {
            self::set($runtimePdo, 'blufox_sync_cursor_ms', '0');
            self::set($runtimePdo, 'blufox_covered_until', '0');
        }
        return ['ok' => true, 'account' => self::account($runtimePdo)];
    }

    public static function clearAccount($runtimePdo): bool
    {
        self::set($runtimePdo, 'blufox_sync_cursor_ms', '0');
        self::set($runtimePdo, 'blufox_covered_until', '0');
        return self::set($runtimePdo, 'blufox_account', '');
    }

    public static function scopeFor(string $depositNumber): string
    {
        return self::SCOPE_PREFIX . substr(hash('sha256', 'blufox|' . $depositNumber), 0, 24);
    }

    public static function isBlufoxScope(string $scope): bool
    {
        return strpos($scope, self::SCOPE_PREFIX) === 0;
    }

    public static function luhn(string $digits): bool
    {
        if ($digits === '' || !ctype_digit($digits)) {
            return false;
        }
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = !$alt;
        }
        return $sum % 10 === 0;
    }

    public static function formatCard(string $card): string
    {
        $card = preg_replace('/\D+/', '', $card);
        return strlen($card) === 16 ? implode('-', str_split($card, 4)) : $card;
    }

    public static function maskCard(string $card): string
    {
        $card = preg_replace('/\D+/', '', $card);
        if (strlen($card) < 10) {
            return $card === '' ? '' : '••••';
        }
        return substr($card, 0, 4) . '-' . substr($card, 4, 2) . '••-••••-' . substr($card, -4);
    }

    public static function maskAccount(string $deposit): string
    {
        $deposit = preg_replace('/\D+/', '', $deposit);
        if (strlen($deposit) <= 6) {
            return $deposit;
        }
        return substr($deposit, 0, 3) . str_repeat('•', max(3, strlen($deposit) - 7)) . substr($deposit, -4);
    }

    public static function state($runtimePdo): array
    {
        return [
            'auth' => self::get($runtimePdo, 'blufox_auth_state', 'disconnected'),
            'auth_at' => (int) self::get($runtimePdo, 'blufox_auth_state_at', '0'),
            'last_sync_ok_at' => (int) self::get($runtimePdo, 'blufox_last_sync_ok_at', '0'),
            'last_sync_attempt_at' => (int) self::get($runtimePdo, 'blufox_last_sync_attempt_at', '0'),
            'last_sync_error' => self::get($runtimePdo, 'blufox_last_sync_error', ''),
            'last_sync_error_at' => (int) self::get($runtimePdo, 'blufox_last_sync_error_at', '0'),
            'covered_until' => (int) self::get($runtimePdo, 'blufox_covered_until', '0'),
            'cursor_ms' => (int) self::get($runtimePdo, 'blufox_sync_cursor_ms', '0'),
        ];
    }

    public static function setAuthState($runtimePdo, string $state): void
    {
        $allowed = ['connected', 'disconnected', 'otp_required', 'reauth_required'];
        if (!in_array($state, $allowed, true)) {
            return;
        }
        if (self::get($runtimePdo, 'blufox_auth_state', '') !== $state) {
            self::set($runtimePdo, 'blufox_auth_state', $state);
            self::set($runtimePdo, 'blufox_auth_state_at', (string) time());
        }
    }

    public static function secretStoreAvailable(): bool
    {
        return function_exists('openssl_encrypt') && self::secretKey() !== null;
    }

    public static function encrypt(string $plain): ?string
    {
        $key = self::secretKey();
        if ($key === null || !function_exists('openssl_encrypt')) {
            return null;
        }
        try {
            $iv = random_bytes(12);
        } catch (Throwable $e) {
            return null;
        }
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'faoxima-blufox', 16);
        if (!is_string($cipher) || strlen($tag) !== 16) {
            return null;
        }
        return self::SECRET_PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $sealed): ?string
    {
        if ($sealed === '' || strpos($sealed, self::SECRET_PREFIX) !== 0) {
            return null;
        }
        $key = self::secretKey();
        if ($key === null || !function_exists('openssl_decrypt')) {
            return null;
        }
        $raw = base64_decode(substr($sealed, strlen(self::SECRET_PREFIX)), true);
        if (!is_string($raw) || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'faoxima-blufox');
        return is_string($plain) ? $plain : null;
    }

    private static function secretKey(): ?string
    {
        $env = getenv('FAOXIMA_SECRET_KEY');
        if (is_string($env) && strlen(trim($env)) >= 16) {
            $material = trim($env);
        } else {
            $material = (string) ($GLOBALS['APIKEY'] ?? '') . '|' . (string) ($GLOBALS['passworddb'] ?? '') . '|' . (string) ($GLOBALS['dbname'] ?? '');
            if (strlen(str_replace('|', '', $material)) < 16) {
                return null;
            }
        }
        return hash_hmac('sha256', 'faoxima-blufox-secret-v1', $material, true);
    }
}
