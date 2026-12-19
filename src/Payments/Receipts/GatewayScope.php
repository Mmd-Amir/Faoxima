<?php

namespace Faoxima\Payments\Receipts;

use PDO;
use Throwable;

final class GatewayScope
{
    public const FORAPP = 'forapp';
    public const BLUFOX = 'blufox';

    public static function normalize(?string $gateway): string
    {
        return $gateway === self::BLUFOX ? self::BLUFOX : self::FORAPP;
    }

    public static function gatewayOf(?string $scope): ?string
    {
        if (\Faoxima\Payments\Gateways\Blufox\Settings::isBlufoxScope((string) $scope)) {
            return self::BLUFOX;
        }
        return (string) $scope === RX_SBV_SCOPE ? self::FORAPP : null;
    }

    public static function isBlufox(?string $scope): bool
    {
        return self::gatewayOf($scope) === self::BLUFOX;
    }

    public static function enabled($runtimePdo, ?string $scope): bool
    {
        return match (self::gatewayOf($scope)) {
            self::FORAPP => Settings::enabled($runtimePdo),
            self::BLUFOX => \Faoxima\Payments\Gateways\Blufox\Settings::enabled($runtimePdo),
            default => false,
        };
    }

    public static function paymentSql(string $gateway, string $alias = 'csp'): string
    {
        $alias = (string) preg_replace('/[^A-Za-z0-9_]/', '', $alias);
        $column = ($alias !== '' ? $alias . '.' : '') . 'scope';
        return $column . (self::normalize($gateway) === self::BLUFOX ? " LIKE 'bf%'" : " = '" . RX_SBV_SCOPE . "'");
    }

    public static function available($runtimePdo): bool
    {
        return \Faoxima\Payments\Gateways\Blufox\Deposits::ensureSchema($runtimePdo);
    }

    public static function depositSql($runtimePdo, string $gateway, string $alias = 'd'): string
    {
        return self::available($runtimePdo) ? self::paymentSql($gateway, $alias) : '1 = 0';
    }

    public static function recordScope(?array $row): ?string
    {
        $scope = $row === null ? '' : (string) ($row['scope'] ?? '');
        return self::gatewayOf($scope) === null ? null : $scope;
    }

    public static function orderScope($runtimePdo, string $orderId): ?string
    {
        return self::recordScope(ReceiptOrders::get($runtimePdo, $orderId));
    }

    public static function depositScope($runtimePdo, int $depositId): ?string
    {
        self::available($runtimePdo);
        return self::recordScope(ReceiptOrders::deposit($runtimePdo, $depositId));
    }

    public static function unresolved($runtimePdo, ?string $orderId, ?int $depositId): bool
    {
        if ($orderId !== null && $orderId !== '') {
            $csp = ReceiptOrders::get($runtimePdo, $orderId);
            if ($csp !== null && self::recordScope($csp) === null) {
                return true;
            }
        }
        if ($depositId !== null && $depositId > 0) {
            if (!self::available($runtimePdo)) {
                return true;
            }
            $deposit = ReceiptOrders::deposit($runtimePdo, $depositId);
            if ($deposit !== null && self::recordScope($deposit) === null) {
                return true;
            }
        }
        return false;
    }

    public static function owns($runtimePdo, string $gateway, ?string $orderId, ?int $depositId): bool
    {
        $gateway = self::normalize($gateway);
        if (self::unresolved($runtimePdo, $orderId, $depositId)) {
            return false;
        }
        if ($orderId !== null && $orderId !== '') {
            $scope = self::orderScope($runtimePdo, $orderId);
            if ($scope === null || self::gatewayOf($scope) !== $gateway) {
                return false;
            }
        }
        if ($depositId !== null && $depositId > 0) {
            $scope = self::depositScope($runtimePdo, $depositId);
            if ($scope === null || self::gatewayOf($scope) !== $gateway) {
                return false;
            }
        }
        return true;
    }

    public static function suggestionRangeToman($runtimePdo, ?string $scope): int
    {
        return self::isBlufox($scope)
            ? \Faoxima\Payments\Gateways\Blufox\Settings::suggestRangeToman($runtimePdo)
            : Settings::suggestionRangeToman($runtimePdo);
    }
}
