<?php

namespace Faoxima\Admin\Web\Support;

use Faoxima\Payments\GatewayOrder;
use PDO;
use RuntimeException;

final class GatewayOrdering
{
    public const KEYBOARD = 'gateways';

    public static function normalize($rows): ?array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            return null;
        }
        $order = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== 1 || !is_string($row[0])) {
                return null;
            }
            $order[] = $row[0];
        }
        $sorted = $order;
        $expected = GatewayOrder::keys();
        sort($sorted);
        sort($expected);
        return $sorted === $expected ? $order : null;
    }

    public static function current(PDO $pdo, bool $lock = false): array
    {
        $sql = 'SELECT ValuePay FROM PaySetting WHERE NamePay = ?' . ($lock ? ' FOR UPDATE' : '');
        $statement = $pdo->prepare($sql);
        if (!$statement->execute([GatewayOrder::SETTING])) {
            throw new RuntimeException('gateway_order_read_failed');
        }

        return GatewayOrder::decode($statement->fetchColumn());
    }

    public static function rows(array $order): array
    {
        $fullOrder = GatewayOrder::mergeOrder($order, [], []);
        return array_map(static fn (string $key): array => [$key], $fullOrder);
    }

    public static function write(PDO $pdo, array $order): void
    {
        $sql = 'INSERT INTO PaySetting (NamePay, ValuePay) VALUES (?, ?) ON DUPLICATE KEY UPDATE ValuePay = VALUES(ValuePay)';
        $statement = $pdo->prepare($sql);
        if (!$statement->execute([GatewayOrder::SETTING, GatewayOrder::encode($order)])) {
            throw new RuntimeException('gateway_order_write_failed');
        }
    }
}
