<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;
use Throwable;

final class BluSession
{
    public const SETTING = 'blufox_session';

    public static function load(PDO $pdo): ?array
    {
        $sealed = Settings::get($pdo, self::SETTING, '');
        if ($sealed === '') {
            return null;
        }
        $plain = Settings::decrypt($sealed);
        $data = is_string($plain) ? json_decode($plain, true) : null;
        return is_array($data) ? $data : null;
    }

    public static function save(PDO $pdo, array $session): bool
    {
        $session['updated_at'] = time();
        $json = json_encode($session, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return false;
        }
        $sealed = Settings::encrypt($json);
        return $sealed !== null && Settings::set($pdo, self::SETTING, $sealed);
    }

    public static function clear(PDO $pdo): bool
    {
        $current = self::load($pdo);
        $keep = is_array($current) && isset($current['device_id']) ? ['device_id' => (string) $current['device_id']] : [];
        if ($keep === []) {
            return Settings::set($pdo, self::SETTING, '');
        }
        return self::save($pdo, $keep);
    }

    public static function unreadable(PDO $pdo): bool
    {
        return Settings::get($pdo, self::SETTING, '') !== '' && self::load($pdo) === null;
    }

    public static function isFresh(?array $session): bool
    {
        if (!is_array($session) || trim((string) ($session['token'] ?? '')) === '') {
            return false;
        }
        return (int) floor(microtime(true) * 1000) < (int) ($session['expires_at'] ?? 0) - 60000;
    }

    public static function lockName(): string
    {
        return 'rx_blufox_session_' . substr(hash('sha256', (string) ($GLOBALS['dbname'] ?? '')), 0, 16);
    }

    public static function lock(PDO $pdo, int $timeout = 20): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
            $stmt->execute([self::lockName(), $timeout]);
            return (int) $stmt->fetchColumn() === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function unlock(PDO $pdo): void
    {
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([self::lockName()]);
        } catch (Throwable $e) {
        }
    }
}
