<?php

declare(strict_types=1);

namespace Faoxima\Payments;

final class GatewayOrder
{
    public const SETTING = 'gateway_order';

    private const REGISTRY = [
        'cart' => ['Cartstatus', 'oncard', 'carttocart', '💳 کارت به کارت'],
        'plisio' => ['nowpaymentstatus', 'onnowpayment', 'textnowpayment', '💵 پرداخت ارزی (Plisio)'],
        'nowpayment' => ['statusnowpayment', '1', 'textsnowpayment', 'NowPayments'],
        'digitaltron' => ['digistatus', 'ondigi', 'textnowpaymenttron', '💵 واریز رمزارز ترون'],
        'iranpay2' => ['statustarnado', 'onternado', 'iranpay3', 'ترونادو'],
        'tonpay' => ['statustonpay', 'ontonpay', 'tonpay', '💠 تون‌پی'],
        'rialit' => ['statusrialit', 'onrialit', 'rialit', '💚 ریالیت'],
        'tetraminator' => ['statustetraminator', 'ontetraminator', 'tetraminator', '💎 تترامیناتور'],
        'blufox' => ['statusblufox', 'onblufox', 'blufox', '🦊 بلو فاکس'],
        'cubepay' => ['statuscubepay', 'oncubepay', 'cubepay', '🟦 کیوب‌پی'],
        'blupal' => ['statusblupal', 'onblupal', 'blupal', '💙 بلوپال'],
        'variza' => ['statusvariza', 'onvariza', 'variza', '💳 واریزا'],
        'abangateway' => ['statusabangateway', 'onabangateway', 'abangateway', '💳 آبان گیت وی'],
        'residesh' => ['statusresidesh', 'onresidesh', 'residesh', '💳 رسیدش'],
        'dornapal' => ['statusdornapal', 'ondornapal', 'dornapal', '💳 درناپال'],
        'atlaspay' => ['statusatlaspay', 'onatlaspay', 'atlaspay', '🌐 اطلس‌پی'],
        'zarinpal' => ['zarinpalstatus', 'onzarinpal', 'zarinpal', '🟡 زرین پال'],
        'paymentnotverify' => ['paymentstatussnotverify', 'onverifypay', 'textpaymentnotverify', 'درگاه ریالی'],
        'startelegrams' => ['statusstar', '1', 'text_star_telegram', '💫 Star Telegram'],
    ];

    private const METHOD_ALIASES = [
        'cart_to_offline' => 'cart',
        'carttocart' => 'cart',
        'carttocart_pv' => 'cart',
    ];

    public static function keys(): array
    {
        return array_keys(self::REGISTRY);
    }

    public static function has(string $key): bool
    {
        return isset(self::REGISTRY[$key]);
    }

    public static function statusSettingName(string $key): string
    {
        return self::REGISTRY[$key][0];
    }

    public static function labelTextKey(string $key): string
    {
        return self::REGISTRY[$key][2];
    }

    public static function fallbackLabel(string $key): string
    {
        return self::REGISTRY[$key][3];
    }

    public static function keyForMethodId(string $methodId): string
    {
        return self::METHOD_ALIASES[$methodId] ?? $methodId;
    }

    public static function isEnabled(string $key, array $paySettings): bool
    {
        if (!isset(self::REGISTRY[$key])) {
            return false;
        }
        [$name, $on] = self::REGISTRY[$key];
        $value = trim((string) ($paySettings[$name] ?? ''));
        if ($on === '1') {
            return (int) $value === 1;
        }
        return $value === $on;
    }

    public static function enabledKeys(array $paySettings): array
    {
        $enabled = [];
        foreach (self::REGISTRY as $key => $_) {
            if (self::isEnabled($key, $paySettings)) {
                $enabled[] = $key;
            }
        }
        return $enabled;
    }

    public static function decode($raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $order = [];
        foreach ($decoded as $key) {
            if (is_string($key) && isset(self::REGISTRY[$key]) && !in_array($key, $order, true)) {
                $order[] = $key;
            }
        }
        return $order;
    }

    public static function encode(array $order): string
    {
        return (string) json_encode(array_values($order), JSON_UNESCAPED_UNICODE);
    }

    public static function savedOrder(): array
    {
        return self::decode(\Faoxima\Core\Database\Db::getPaySettingValue(self::SETTING, ''));
    }

    public static function permutation(array $keys): array
    {
        $keys = array_values($keys);
        $indexes = array_keys($keys);
        $saved = self::savedOrder();
        if ($saved === []) {
            return $indexes;
        }
        $rank = array_flip($saved);
        usort($indexes, static function (int $a, int $b) use ($keys, $rank): int {
            $ra = $rank[(string) $keys[$a]] ?? PHP_INT_MAX;
            $rb = $rank[(string) $keys[$b]] ?? PHP_INT_MAX;
            return $ra === $rb ? $a <=> $b : $ra <=> $rb;
        });
        return $indexes;
    }

    public static function sortRows(array $rows): array
    {
        $keys = array_keys($rows);
        $sorted = [];
        foreach (self::permutation($keys) as $index) {
            $sorted[] = $rows[$keys[$index]];
        }
        return $sorted;
    }

    public static function sortMethods(array $methods): array
    {
        $methods = array_values($methods);
        $keys = [];
        foreach ($methods as $method) {
            $keys[] = self::keyForMethodId((string) ($method['id'] ?? ''));
        }
        $sorted = [];
        foreach (self::permutation($keys) as $index) {
            $sorted[] = $methods[$index];
        }
        return $sorted;
    }

    public static function visibleOrder(array $enabled, array $saved): array
    {
        if ($saved === []) {
            return array_values($enabled);
        }
        $visible = [];
        foreach ($saved as $key) {
            if (in_array($key, $enabled, true)) {
                $visible[] = $key;
            }
        }
        foreach ($enabled as $key) {
            if (!in_array($key, $visible, true)) {
                $visible[] = $key;
            }
        }
        return $visible;
    }

    public static function mergeOrder(array $saved, array $enabled, array $submitted): array
    {
        $full = $saved;
        foreach (self::REGISTRY as $key => $_) {
            if (!in_array($key, $full, true)) {
                $full[] = $key;
            }
        }
        $queue = array_values($submitted);
        foreach ($full as $position => $key) {
            if (in_array($key, $enabled, true)) {
                $full[$position] = array_shift($queue);
            }
        }
        return $full;
    }

    public static function version(array $visible, array $saved): string
    {
        return sha1(implode(',', $visible) . '|' . implode(',', $saved));
    }
}
