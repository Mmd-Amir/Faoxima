<?php

namespace Faoxima\Payments\Recovery;

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Services\Fulfillment\Delivery;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Renewal\Plans;
use PDO;
use Throwable;

final class RecoveryProbe
{
    public static function refundMarked(array $payment): bool
    {
        return stripos((string) ($payment['dec_not_confirmed'] ?? ''), 'auto-refund') !== false;
    }

    public static function localOutcome(array $payment, ?array $pf): ?string
    {
        $result = Claims::decode($pf['result_state'] ?? null);
        if (($pf['state'] ?? '') === 'completed' && ($result['resolved'] ?? '') === 'wallet_credit') {
            return 'wallet_credit';
        }
        if ((int) ($payment['direct_payment_done'] ?? 0) === 1) {
            if (($payment['Payment_Method'] ?? '') === 'dornapal' && !empty($payment['dornapal_abandoned_at'])) {
                return 'wallet_credit';
            }
            return self::refundMarked($payment) ? 'refunded' : 'delivered';
        }
        if (is_array($pf) && (string) ($pf['state'] ?? '') === 'completed') {
            return 'delivered';
        }
        return null;
    }

    public static function serviceUsername(array $payment): string
    {
        $parts = explode('|', (string) ($payment['id_invoice'] ?? ''), 2);
        return trim(explode('%', (string) ($parts[1] ?? ''), 2)[0]);
    }

    public static function serviceInvoice(PDO $pdo, array $payment): ?array
    {
        $username = self::serviceUsername($payment);
        if ($username === '') {
            return null;
        }
        try {
            $stmt = $pdo->prepare("SELECT id_invoice, username, Service_location, Status FROM invoice WHERE username = ? AND id_user = ? ORDER BY time_sell DESC LIMIT 1");
            $stmt->execute([$username, (string) ($payment['id_user'] ?? '')]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;
        }
        return $row === false ? null : $row;
    }

    public static function inspect(PDO $pdo, array $payment, ?array $pf, $managePanel): array
    {
        $local = self::localOutcome($payment, $pf);
        if ($local !== null) {
            return ['state' => $local];
        }
        if ($pf === null) {
            return ['state' => 'not_applied'];
        }
        $state = (string) ($pf['state'] ?? '');
        if (in_array($state, ['claimed', 'applying', 'reconciling'], true) && (int) ($pf['lease_expires_at'] ?? 0) > time()) {
            return ['state' => 'in_progress'];
        }
        if (in_array($state, ['claimed', 'released', 'failed'], true)) {
            return ['state' => 'not_applied'];
        }
        $operation = Claims::operationType($payment['id_invoice'] ?? '');
        if ($operation === 'wallet') {
            return ['state' => 'not_applied'];
        }
        $before = Claims::decode($pf['before_state'] ?? null);
        $target = Claims::decode($pf['target_state'] ?? null);
        if ($operation === 'getconfigafterpay' && $target === null) {
            return ['state' => 'not_applied'];
        }
        if (is_array($target) && !empty($target['national_stock'])) {
            return ['state' => 'uncertain', 'detail' => 'national_stock'];
        }
        if (!is_object($managePanel)) {
            return ['state' => 'uncertain', 'detail' => 'manage_panel_unavailable'];
        }
        if ($operation === 'getconfigafterpay') {
            return self::inspectPurchase($before, $target, $managePanel);
        }
        if ($before === null || $target === null) {
            return ['state' => 'uncertain', 'detail' => 'state_not_recorded'];
        }
        $invoice = self::serviceInvoice($pdo, $payment);
        if ($invoice === null) {
            return ['state' => 'uncertain', 'detail' => 'invoice_not_found'];
        }
        $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', (string) $invoice['Service_location'], 'select');
        if (!Delivery::panelReconcilable($panel)) {
            return ['state' => 'uncertain', 'detail' => 'panel_not_reconcilable'];
        }
        $snapshot = ProviderState::panelSnapshot($managePanel, (string) $invoice['Service_location'], (string) $invoice['username'], (string) ($panel['type'] ?? ''));
        $class = ProviderState::classify($snapshot, $before, $target);
        if ($class === 'target') {
            return ['state' => 'applied'];
        }
        if ($class === 'before' && ($panel['type'] ?? '') === 'guard' && !empty($target['rx_renewal_plan'])
            && Plans::renewalLimitsReached($snapshot, $target)
            && !Plans::renewalLimitsReached($snapshot, ['data_limit' => $target['before_data_limit'] ?? 0, 'expire' => $target['before_expire'] ?? 0])) {
            return ['state' => 'uncertain', 'detail' => 'renewal_applied_unverified'];
        }
        if ($class === 'before') {
            return ['state' => 'not_applied'];
        }
        return ['state' => 'uncertain', 'detail' => $class === 'unknown' ? 'panel_read_failed' : 'panel_state_ambiguous'];
    }

    private static function inspectPurchase(?array $before, array $target, $managePanel): array
    {
        $username = (string) ($target['username'] ?? '');
        $panelName = (string) ($target['panel'] ?? '');
        if ($username === '' || $panelName === '') {
            return ['state' => 'uncertain', 'detail' => 'state_not_recorded'];
        }
        $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $panelName, 'select');
        if (!Delivery::panelReconcilable($panel)) {
            return ['state' => 'uncertain', 'detail' => 'panel_not_reconcilable'];
        }
        $snapshot = ProviderState::panelSnapshot($managePanel, $panelName, $username, (string) ($panel['type'] ?? ''));
        if (empty($snapshot['ok'])) {
            return ['state' => 'uncertain', 'detail' => 'panel_read_failed'];
        }
        if (!empty($snapshot['exists'])) {
            return is_array($before) && ($before['exists'] ?? null) === false
                ? ['state' => 'applied']
                : ['state' => 'uncertain', 'detail' => 'panel_state_ambiguous'];
        }
        return ['state' => 'not_applied'];
    }
}
