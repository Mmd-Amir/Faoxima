<?php

namespace Faoxima\Admin\Web\Support;

use Faoxima\Telegram\Keyboard\ButtonLayouts;
use PDO;
use RuntimeException;
use Throwable;

final class ButtonLayoutStore
{
    public static function current(PDO $pdo): array
    {
        try {
            $raw = self::read($pdo);
            if ($raw === null) {
                $raw = self::readLegacy($pdo);
            }
        } catch (Throwable $e) {
            error_log('[ButtonLayoutStore] read failed: ' . $e->getMessage());
            $raw = null;
        }
        return ButtonLayouts::decode($raw);
    }

    public static function version(?array $rows): string
    {
        return sha1((string) json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function publicState(array $state, ?array $gatewayOrder): array
    {
        $layouts = [];
        $versions = [];
        foreach (ButtonLayouts::keyboards() as $keyboard) {
            $rows = $state['layouts'][$keyboard] ?? null;
            if ($rows !== null) {
                $layouts[$keyboard] = $rows;
            }
            $versions[$keyboard] = self::version($rows);
        }
        $layouts[GatewayOrdering::KEYBOARD] = GatewayOrdering::rows($gatewayOrder ?? []);
        $versions[GatewayOrdering::KEYBOARD] = $gatewayOrder === null ? '' : self::version($gatewayOrder);
        return [
            'epoch' => (int) ($state['epoch'] ?? 0),
            'layouts' => $layouts,
            'versions' => $versions,
        ];
    }

    public static function save(PDO $pdo, string $keyboard, $rows, $epoch, $version): array
    {
        $isGateway = $keyboard === GatewayOrdering::KEYBOARD;
        if (!$isGateway && !ButtonLayouts::has($keyboard)) {
            return ['status' => 422, 'body' => ['ok' => false, 'error' => 'unknown_keyboard']];
        }
        $normalized = $isGateway ? GatewayOrdering::normalize($rows) : ButtonLayouts::normalize($keyboard, $rows);
        if ($normalized === null || !is_int($epoch) || !is_string($version)) {
            return ['status' => 422, 'body' => ['ok' => false, 'error' => 'invalid_layout']];
        }
        try {
            if (!$pdo->beginTransaction()) {
                throw new RuntimeException('transaction_failed');
            }
            $state = self::locked($pdo);
            $gatewayOrder = $isGateway ? GatewayOrdering::current($pdo, true) : null;
            if ($state['epoch'] !== $epoch) {
                $gatewayOrder ??= GatewayOrdering::current($pdo, true);
                $pdo->rollBack();
                return ['status' => 409, 'body' => ['ok' => false, 'error' => 'reset'] + self::publicState($state, $gatewayOrder)];
            }
            $current = $isGateway ? $gatewayOrder : ($state['layouts'][$keyboard] ?? null);
            if ($current !== $normalized && !hash_equals(self::version($current), $version)) {
                $gatewayOrder ??= GatewayOrdering::current($pdo, true);
                $pdo->rollBack();
                return ['status' => 409, 'body' => ['ok' => false, 'error' => 'stale'] + self::publicState($state, $gatewayOrder)];
            }
            if ($current !== $normalized) {
                if ($isGateway) {
                    GatewayOrdering::write($pdo, $normalized);
                } else {
                    $state['layouts'][$keyboard] = $normalized;
                    self::write($pdo, $state);
                }
            }
            if (!$pdo->commit()) {
                throw new RuntimeException('commit_failed');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[ButtonLayoutStore] save failed: ' . $e->getMessage());
            return ['status' => 500, 'body' => ['ok' => false, 'error' => 'save_failed']];
        }
        self::bustCaches();
        return ['status' => 200, 'body' => [
            'ok' => true,
            'keyboard' => $keyboard,
            'rows' => $isGateway ? GatewayOrdering::rows($normalized) : $normalized,
            'epoch' => $state['epoch'],
            'version' => self::version($normalized),
        ]];
    }

    public static function reset(PDO $pdo): array
    {
        try {
            if (!$pdo->beginTransaction()) {
                throw new RuntimeException('transaction_failed');
            }
            $state = self::locked($pdo);
            $state = ['epoch' => $state['epoch'] + 1, 'layouts' => []];
            self::write($pdo, $state);
            GatewayOrdering::write($pdo, []);
            if (!$pdo->commit()) {
                throw new RuntimeException('commit_failed');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[ButtonLayoutStore] reset failed: ' . $e->getMessage());
            return ['status' => 500, 'body' => ['ok' => false, 'error' => 'reset_failed']];
        }
        self::bustCaches();
        return ['status' => 200, 'body' => ['ok' => true] + self::publicState($state, [])];
    }

    private static function read(PDO $pdo, bool $lock = false): ?string
    {
        $sql = 'SELECT ValuePay FROM PaySetting WHERE NamePay = ?' . ($lock ? ' FOR UPDATE' : '');
        $statement = $pdo->prepare($sql);
        if (!$statement->execute([ButtonLayouts::SETTING])) {
            throw new RuntimeException('layout_read_failed');
        }
        $raw = $statement->fetchColumn();
        return is_string($raw) ? $raw : null;
    }

    private static function readLegacy(PDO $pdo): ?string
    {
        $statement = $pdo->query('SELECT * FROM setting LIMIT 1');
        $row = $statement ? $statement->fetch(PDO::FETCH_ASSOC) : false;
        return is_array($row) ? ($row[ButtonLayouts::LEGACY_COLUMN] ?? null) : null;
    }

    private static function locked(PDO $pdo): array
    {
        if (self::read($pdo) === null) {
            $legacy = ButtonLayouts::decode(self::readLegacy($pdo));
            $statement = $pdo->prepare('INSERT INTO PaySetting (NamePay, ValuePay) VALUES (?, ?) ON DUPLICATE KEY UPDATE NamePay = NamePay');
            if (!$statement->execute([ButtonLayouts::SETTING, ButtonLayouts::encode($legacy)])) {
                throw new RuntimeException('layout_init_failed');
            }
        }
        $raw = self::read($pdo, true);
        if ($raw === null) {
            throw new RuntimeException('layout_setting_missing');
        }
        return ButtonLayouts::decode($raw);
    }

    private static function write(PDO $pdo, array $state): void
    {
        $json = ButtonLayouts::encode($state);
        $statement = $pdo->prepare('UPDATE PaySetting SET ValuePay = ? WHERE NamePay = ?');
        if (!$statement->execute([$json, ButtonLayouts::SETTING])) {
            throw new RuntimeException('layout_write_failed');
        }
        if (self::read($pdo) !== $json) {
            throw new RuntimeException('layout_verification_failed');
        }
    }

    private static function bustCaches(): void
    {
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCache('PaySetting');
        }
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'faoxima_bust_bot_selectcache')) {
            \Faoxima\Core\Database\SelectCache::faoxima_bust_bot_selectcache('PaySetting');
        }
    }
}
