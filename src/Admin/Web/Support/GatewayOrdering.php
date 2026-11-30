<?php

namespace Faoxima\Admin\Web\Support;

use Faoxima\Payments\GatewayOrder;
use PDO;

final class GatewayOrdering
{
    public const ENTITY = 'gateway';

    public static function modalDef(): array
    {
        return [
            'title' => 'ترتیب درگاه‌های پرداخت',
            'empty' => 'هیچ درگاه پرداختی فعال نیست. درگاه‌ها را از بخش مالی و گزارشات در ربات تلگرام فعال کنید.',
            'hint' => 'درگاه‌های فعال را با کشیدن و رها کردن یا دکمه‌های بالا/پایین جابجا کنید. این ترتیب در لیست پرداخت ربات و وب‌اپ نمایش داده می‌شود.',
        ];
    }

    private static function settingNames(): array
    {
        $names = [GatewayOrder::SETTING, 'Cartstatuspv'];
        foreach (GatewayOrder::keys() as $key) {
            $names[] = GatewayOrder::statusSettingName($key);
        }
        return array_values(array_unique($names));
    }

    private static function state(PDO $pdo, bool $lock): array
    {
        $names = self::settingNames();
        $sql = 'SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN (' . implode(',', array_fill(0, count($names), '?')) . ')';
        if ($lock) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($names);
        $pay = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pay[(string) $row['NamePay']] = (string) $row['ValuePay'];
        }
        $saved = GatewayOrder::decode($pay[GatewayOrder::SETTING] ?? '');
        $enabled = GatewayOrder::enabledKeys($pay);
        $visible = GatewayOrder::visibleOrder($enabled, $saved);
        return ['pay' => $pay, 'saved' => $saved, 'enabled' => $enabled, 'visible' => $visible];
    }

    private static function labels(PDO $pdo): array
    {
        $textKeys = [];
        foreach (GatewayOrder::keys() as $key) {
            $textKeys[] = GatewayOrder::labelTextKey($key);
        }
        $textKeys = array_values(array_unique($textKeys));
        $texts = [];
        try {
            $stmt = $pdo->prepare('SELECT id_text, `text` FROM textbot WHERE id_text IN (' . implode(',', array_fill(0, count($textKeys), '?')) . ')');
            $stmt->execute($textKeys);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $texts[(string) $row['id_text']] = trim(strip_tags((string) $row['text']));
            }
        } catch (\Throwable $e) {
            error_log('[order] gateway labels: ' . $e->getMessage());
        }
        $labels = [];
        foreach (GatewayOrder::keys() as $key) {
            $custom = $texts[GatewayOrder::labelTextKey($key)] ?? '';
            $labels[$key] = $custom !== '' ? $custom : GatewayOrder::fallbackLabel($key);
        }
        return $labels;
    }

    private static function format(array $state, array $labels): array
    {
        $items = [];
        foreach ($state['visible'] as $key) {
            $badges = [$key];
            if ($key === 'cart' && trim((string) ($state['pay']['Cartstatuspv'] ?? '')) === 'oncardpv') {
                $badges[] = 'لینک پیوی تلگرام';
            }
            $items[] = [
                'id' => $key,
                'name' => $labels[$key],
                'badges' => $badges,
                'inactive' => false,
                'showId' => false,
            ];
        }
        return ['ok' => true, 'items' => $items, 'version' => GatewayOrder::version($state['visible'], $state['saved'])];
    }

    public static function payload(PDO $pdo): array
    {
        return self::format(self::state($pdo, false), self::labels($pdo));
    }

    public static function save(PDO $pdo, array $keys, string $version): array
    {
        if (!$keys) {
            return ['status' => 422, 'body' => ['ok' => false, 'error' => 'empty_list']];
        }
        foreach ($keys as $key) {
            if (!is_string($key) || !GatewayOrder::has($key)) {
                return ['status' => 422, 'body' => ['ok' => false, 'error' => 'invalid_id']];
            }
        }
        if (count($keys) !== count(array_unique($keys))) {
            return ['status' => 422, 'body' => ['ok' => false, 'error' => 'duplicate_id']];
        }

        try {
            $pdo->beginTransaction();
            $state = self::state($pdo, true);
            $submitted = $keys;
            $current = $state['visible'];
            sort($submitted);
            sort($current);
            if ($submitted !== $current || !hash_equals(GatewayOrder::version($state['visible'], $state['saved']), $version)) {
                $pdo->rollBack();
                $fresh = self::payload($pdo);
                $fresh['ok'] = false;
                $fresh['error'] = 'stale';
                $fresh['message'] = 'فهرست درگاه‌های فعال یا ترتیب ذخیره‌شده در این بین تغییر کرده بود و به‌روزرسانی شد. ترتیب را دوباره بررسی کنید.';
                return ['status' => 409, 'body' => $fresh];
            }
            $full = GatewayOrder::mergeOrder($state['saved'], $state['enabled'], $keys);
            $stmt = $pdo->prepare('INSERT INTO PaySetting (NamePay, ValuePay) VALUES (?, ?) ON DUPLICATE KEY UPDATE ValuePay = VALUES(ValuePay)');
            $stmt->execute([GatewayOrder::SETTING, GatewayOrder::encode($full)]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[order] save gateway: ' . $e->getMessage());
            return ['status' => 500, 'body' => ['ok' => false, 'error' => 'server_error']];
        }

        self::bustCaches();
        return ['status' => 200, 'body' => self::payload($pdo)];
    }

    private static function bustCaches(): void
    {
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'faoxima_bust_bot_selectcache')) {
            \Faoxima\Core\Database\SelectCache::faoxima_bust_bot_selectcache('PaySetting');
        }
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCache('PaySetting');
        }
    }
}
