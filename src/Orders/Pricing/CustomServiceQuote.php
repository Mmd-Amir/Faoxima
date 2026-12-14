<?php

namespace Faoxima\Orders\Pricing;

use InvalidArgumentException;
use PDO;
use Throwable;

final class CustomServiceQuote
{
    public const KINDS = ['custom_volume', 'custom_time'];

    private const MEMO_TTL = 30;

    private static array $panelMemo = [];
    private static int $memoAt = 0;

    public static function eligiblePanels(PDO $pdo, array $user, bool $fresh = false): array
    {
        $agent = (string) ($user['agent'] ?? 'f');
        $key = (string) ($user['id'] ?? '') . '|' . $agent;
        if (time() - self::$memoAt > self::MEMO_TTL || count(self::$panelMemo) > 100) {
            self::$panelMemo = [];
            self::$memoAt = time();
        }
        if (!$fresh && isset(self::$panelMemo[$key])) {
            return self::$panelMemo[$key];
        }
        $panels = [];
        try {
            $stmt = $pdo->prepare("SELECT * FROM marzban_panel WHERE status = 'active' AND type <> 'Manualsale' AND (agent = :agent OR agent = 'all') ORDER BY (position = 0) ASC, position ASC, id ASC");
            $stmt->execute([':agent' => $agent]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $panel) {
                if (self::panelEligible($panel, $user)) {
                    $panels[(int) $panel['id']] = $panel;
                }
            }
        } catch (Throwable $e) {
            error_log('[custom_service] panels: ' . $e->getMessage());
            $panels = [];
        }
        return self::$panelMemo[$key] = $panels;
    }

    public static function panelEligible(array $panel, array $user): bool
    {
        if (($panel['status'] ?? '') !== 'active' || ($panel['type'] ?? '') === 'Manualsale') {
            return false;
        }
        $agent = (string) ($user['agent'] ?? 'f');
        $panelAgent = (string) ($panel['agent'] ?? '');
        if ($panelAgent !== 'all' && $panelAgent !== $agent) {
            return false;
        }
        $hidden = json_decode((string) ($panel['hide_user'] ?? ''), true);
        if (is_array($hidden) && in_array((string) ($user['id'] ?? ''), array_map('strval', $hidden), true)) {
            return false;
        }
        $custom = json_decode((string) ($panel['customvolume'] ?? ''), true);
        if (!is_array($custom) || (string) ($custom[$agent] ?? '0') !== '1') {
            return false;
        }
        if (\Faoxima\Services\Panels\PanelLimits::panel_creation_limit_reached($panel)) {
            return false;
        }
        return self::bounds($panel, $agent) !== null;
    }

    public static function bounds(array $panel, string $agent): ?array
    {
        $minGb = max(1, (int) (ExchangePricing::fxPanelRawUnitPrice($panel, 'mainvolume', $agent) ?? 0));
        $maxGb = (int) (ExchangePricing::fxPanelRawUnitPrice($panel, 'maxvolume', $agent) ?? 0);
        $configuredMinDays = ExchangePricing::fxPanelRawUnitPrice($panel, 'maintime', $agent);
        $minDays = $configuredMinDays === 0.0 ? 0 : max(1, (int) ($configuredMinDays ?? 1));
        $maxDays = (int) (ExchangePricing::fxPanelRawUnitPrice($panel, 'maxtime', $agent) ?? -1);
        if ($maxGb < $minGb) {
            return null;
        }
        $duration = CustomDuration::fx_duration_config($panel, $agent)['enabled'];
        $durations = [];
        if ($duration) {
            $durations = array_keys(CustomDuration::fx_duration_tariffs($panel, $agent));
            sort($durations, SORT_NUMERIC);
            if ($durations === []) {
                return null;
            }
            $minDays = $durations[0];
            $maxDays = $durations[count($durations) - 1];
        } elseif ($maxDays < $minDays) {
            return null;
        }
        return [
            'min_gb' => $minGb,
            'max_gb' => $maxGb,
            'min_days' => $minDays,
            'max_days' => $maxDays,
            'duration' => $duration,
            'durations' => $durations,
        ];
    }

    public static function presets(array $values, int $min, int $max): array
    {
        $result = [];
        foreach ($values as $value) {
            $value = (int) $value;
            if ($value >= $min && $value <= $max) {
                $result[$value] = true;
            }
        }
        if ($result === []) {
            $result[$min] = true;
            $result[$max] = true;
        }
        $result = array_keys($result);
        sort($result, SORT_NUMERIC);
        return $result;
    }

    public static function dayPresets(array $bounds, array $configured): array
    {
        return $bounds['duration'] ? $bounds['durations'] : self::presets($configured, $bounds['min_days'], $bounds['max_days']);
    }

    public static function clampGb(array $bounds, int $gb): int
    {
        return max($bounds['min_gb'], min($bounds['max_gb'], $gb));
    }

    public static function clampDays(array $bounds, int $days): int
    {
        if (!$bounds['duration']) {
            return max($bounds['min_days'], min($bounds['max_days'], $days));
        }
        $best = $bounds['durations'][0];
        foreach ($bounds['durations'] as $candidate) {
            if (abs($candidate - $days) < abs($best - $days)) {
                $best = $candidate;
            }
        }
        return $best;
    }

    public static function adjustDays(array $bounds, int $days, int $delta): int
    {
        if (!$bounds['duration']) {
            return self::clampDays($bounds, $days + $delta);
        }
        $target = $days + $delta;
        $durations = $bounds['durations'];
        if ($delta > 0) {
            foreach ($durations as $candidate) {
                if ($candidate >= $target) {
                    return $candidate;
                }
            }
            return $durations[count($durations) - 1];
        }
        for ($i = count($durations) - 1; $i >= 0; $i--) {
            if ($durations[$i] <= $target) {
                return $durations[$i];
            }
        }
        return $durations[0];
    }

    public static function unitPrices(array $panel, string $agent, int $gb, int $days): array
    {
        $perDay = null;
        $perGb = null;
        try {
            $resolved = CustomDuration::fx_custom_resolve($panel, $agent, $gb, $days);
            $perGb = (float) $resolved['price_per_gb'];
            if ($resolved['mode'] !== 'duration') {
                $perDay = (float) ExchangePricing::fxAdjustBaseToman(ExchangePricing::fxPanelRawUnitPrice($panel, 'pricecustomtime', $agent) ?? 0.0, $panel, 'custom_time');
            }
        } catch (InvalidArgumentException $e) {
            $perGb = null;
        }
        return ['per_gb' => $perGb, 'per_day' => $perDay];
    }

    public static function quote(array $panel, array $user, int $gb, int $days): ?array
    {
        $agent = (string) ($user['agent'] ?? 'f');
        try {
            $subtotal = CustomDuration::fx_custom_price($panel, $agent, $gb, $days);
        } catch (InvalidArgumentException $e) {
            return null;
        }
        $userDiscount = (int) ($user['pricediscount'] ?? 0);
        $regular = ExchangePricing::fxFinalizeAmount($subtotal - ($userDiscount !== 0 ? ($subtotal * $userDiscount) / 100 : 0), $panel, self::KINDS);
        $auto = \Faoxima\Orders\Discounts\ProductDiscount::resolveFor('buy', $panel, self::KINDS, $subtotal, $regular, null, 1,
            CustomDuration::fx_custom_breakdown($panel, $agent, $gb, $days));
        $final = !empty($auto['applied']) ? $auto['final_price'] : $regular;
        $list = ExchangePricing::fxFinalizeAmount($subtotal, $panel, self::KINDS);
        if (!is_numeric($final) || !is_numeric($list)) {
            return null;
        }
        return [
            'list' => (float) $list,
            'final' => (float) $final,
            'savings' => max(0.0, (float) $list - (float) $final),
            'auto' => $auto,
        ];
    }
}
