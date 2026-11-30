<?php

namespace Faoxima\Payments\Crypto;

use PDO;
use Throwable;

final class CryptoPolicy
{
    public const MODE_HASH = 'hash';
    public const MODE_AUTO = 'auto';
    public const SETTING_KEY = 'crypto_verification_mode';
    public const WINDOW_SECONDS = 1800;
    public const SUBMIT_GRACE_SECONDS = 1800;
    public const CHECK_COOLDOWN_SECONDS = 20;
    public const MAX_PENDING_CHECKS = 10;

    public static function verifiedCurrencies(): array
    {
        return ['TRX', 'TON', 'USDT_TRC20', 'USDT_TON'];
    }

    public static function isVerifiedCurrency(string $currency): bool
    {
        return in_array($currency, self::verifiedCurrencies(), true);
    }

    public static function normalizeMode($mode): ?string
    {
        $mode = strtolower(trim((string) $mode));
        return in_array($mode, [self::MODE_HASH, self::MODE_AUTO], true) ? $mode : null;
    }

    public static function mode(): string
    {
        $stored = self::normalizeMode(ManualCrypto::crypto_pay_setting(self::SETTING_KEY, self::MODE_HASH));
        return $stored ?? self::MODE_HASH;
    }

    public static function modeLabel(?string $mode): string
    {
        if ($mode === self::MODE_AUTO) {
            return 'تشخیص خودکار واریز';
        }
        if ($mode === self::MODE_HASH) {
            return 'تایید با هش تراکنش';
        }
        return 'بررسی قدیمی';
    }

    public static function saveMode(string $mode): bool
    {
        $mode = self::normalizeMode($mode);
        if ($mode === null) {
            return false;
        }
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) {
            return false;
        }
        try {
            $upd = $pdo->prepare('UPDATE PaySetting SET ValuePay = :v WHERE NamePay = :k');
            $upd->execute([':v' => $mode, ':k' => self::SETTING_KEY]);
            if ($upd->rowCount() < 1) {
                $has = $pdo->prepare('SELECT COUNT(*) FROM PaySetting WHERE NamePay = :k');
                $has->execute([':k' => self::SETTING_KEY]);
                if ((int) $has->fetchColumn() === 0) {
                    $ins = $pdo->prepare('INSERT INTO PaySetting (NamePay, ValuePay) VALUES (:k, :v)');
                    $ins->execute([':k' => self::SETTING_KEY, ':v' => $mode]);
                }
            }
            if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
                \Faoxima\Core\Database\SelectCache::clearSelectCache('PaySetting');
            }
            return true;
        } catch (Throwable $e) {
            error_log('[crypto] save_mode: ' . $e->getMessage());
            return false;
        }
    }

    public static function assetDecimals(string $currency): int
    {
        $supported = ManualCrypto::crypto_supported_currencies();
        return (int) ($supported[$currency]['decimals'] ?? 6);
    }

    public static function network(string $currency): string
    {
        $supported = ManualCrypto::crypto_supported_currencies();
        return (string) ($supported[$currency]['network'] ?? '');
    }

    public static function unitsToAtomic(int $units, int $displayDecimals, int $assetDecimals): string
    {
        $shift = max(0, $assetDecimals - $displayDecimals);
        return (string) ($units * (int) pow(10, $shift));
    }

    public static function decimalToAtomic($decimal, int $assetDecimals): string
    {
        $text = number_format((float) $decimal, $assetDecimals, '.', '');
        $digits = str_replace('.', '', $text);
        $digits = ltrim($digits, '0');
        return $digits === '' ? '0' : $digits;
    }

    public static function atomicToDecimal(string $atomic, int $assetDecimals): string
    {
        $atomic = self::cleanAtomic($atomic);
        if ($assetDecimals <= 0) {
            return $atomic;
        }
        $padded = str_pad($atomic, $assetDecimals + 1, '0', STR_PAD_LEFT);
        $whole = substr($padded, 0, -$assetDecimals);
        $frac = rtrim(substr($padded, -$assetDecimals), '0');
        return $frac === '' ? $whole : $whole . '.' . $frac;
    }

    public static function cleanAtomic($value): string
    {
        $text = preg_replace('/[^0-9]/', '', (string) $value);
        $text = ltrim((string) $text, '0');
        return $text === '' ? '0' : $text;
    }

    public static function atomicEquals($a, $b): bool
    {
        return self::cleanAtomic($a) === self::cleanAtomic($b);
    }

    public static function invoiceAtomic(array $row): string
    {
        $stored = trim((string) ($row['crypto_amount_atomic'] ?? ''));
        if ($stored !== '') {
            return self::cleanAtomic($stored);
        }
        return self::decimalToAtomic($row['crypto_amount'] ?? 0, self::assetDecimals((string) ($row['crypto_currency'] ?? '')));
    }

    public static function sameAddress(string $network, string $a, string $b): bool
    {
        $a = trim($a);
        $b = trim($b);
        if ($a === '' || $b === '') {
            return false;
        }
        if ($network === 'TON') {
            return \Faoxima\Payments\Gateways\CryptoQuotes::cryptoAddressesMatchTon($a, $b) || strcasecmp($a, $b) === 0;
        }
        return strcasecmp($a, $b) === 0;
    }

    public static function tehranTime(int $ts): string
    {
        $dt = new \DateTimeImmutable('@' . $ts);
        return $dt->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y/m/d H:i:s') . ' (Asia/Tehran)';
    }

    public static function utcTime(int $ts): string
    {
        $dt = new \DateTimeImmutable('@' . $ts);
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC';
    }
}
