<?php

namespace Faoxima\Payments\Settlement;

use Faoxima\Cashback\Eligibility;
use PDO;

final class Cashback
{
    public static function recoverySetting(PDO $pdo, string $key): ?string
    {
        $stmt = $pdo->prepare('SELECT ValuePay FROM PaySetting WHERE NamePay = ? LIMIT 1');
        if (!$stmt->execute([$key])) {
            throw new \RuntimeException('cashback_setting_unavailable');
        }
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? null : (string) $value;
    }

    public static function recoveryEligible(PDO $pdo, array $report, array $user, string $key): bool
    {
        return Eligibility::cashbackTargetEligible($pdo, self::recoverySetting($pdo, $key . '_target') ?? 'all',
            $user['register'] ?? null, $user['id'], $report['id_order'])
            && (!isset($report['id_invoice'])
                || Eligibility::cashbackScopeEligible(self::recoverySetting($pdo, $key . '_scope') ?? 'all', $report['id_invoice']));
    }

    public static function applyCashback($runtimePdo, array $report, array $balanceUser, string $cashbackKey, bool $retryOnFailure = false): int
    {
        $cashbackPercent = '0';
        if ($retryOnFailure && $cashbackKey !== '') {
            $cashbackPercent = self::recoverySetting($runtimePdo, $cashbackKey) ?? '0';
        } elseif ($cashbackKey !== '') {
            $row = \Faoxima\Core\Database\Db::select('PaySetting', 'ValuePay', 'NamePay', $cashbackKey, 'select');
            if (is_array($row)) {
                $cashbackPercent = (string)($row['ValuePay'] ?? '0');
            }
        }

        if ($cashbackPercent === '' || $cashbackPercent === '0') {
            return 0;
        }
        $eligible = $retryOnFailure
            ? self::recoveryEligible($runtimePdo, $report, $balanceUser, $cashbackKey)
            : Eligibility::cashbackEligibleForKey(
                $runtimePdo, $cashbackKey, $balanceUser['register'] ?? null, $report['id_invoice'] ?? null,
                $balanceUser['id'] ?? null, $report['id_order'] ?? null
            );
        if (!$eligible) {
            return 0;
        }

        $cashbackAmount = (int) floor(((int) ($report['price'] ?? 0) * (int) $cashbackPercent) / 100);
        $result = \Faoxima\Cashback\Credits::creditOnce($runtimePdo, $report['id_order'], $balanceUser['id'], $cashbackAmount,
            $cashbackKey, 'هدیه بازگشت وجه ' . $cashbackKey);
        if ($result === 'failed') {
            if ($retryOnFailure) {
                throw new \RuntimeException('cashback_credit_failed');
            }
            \Faoxima\Payments\Recovery\RecoveryFlow::retryCompletedFollowup($runtimePdo, (string) $report['id_order'], $cashbackKey);
        }
        return $result === 'credited' ? $cashbackAmount : 0;
    }
}
