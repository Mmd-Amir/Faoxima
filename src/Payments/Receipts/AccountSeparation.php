<?php

namespace Faoxima\Payments\Receipts;

use PDO;
use PDOException;
use Throwable;

final class AccountSeparation
{
    public const REASON = 'shared_receiving_account';
    public const MESSAGE = 'فوراپ و بلو فاکس نمی‌توانند هم‌زمان با یک حساب دریافت تأیید خودکار داشته باشند، چون یک واریز ممکن است در هر دو درگاه ثبت شود. کارت دریافت یکی را تغییر دهید، یا تأیید خودکار بلو فاکس یا یکی از دو درگاه را خاموش کنید.';

    public static function configurationAllowed($runtimePdo, array $change): bool
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null) {
            return false;
        }
        try {
            $forappOn = $change['forapp_on'] ?? Settings::enabled($pdo);
            $blufoxOn = $change['blufox_on'] ?? \Faoxima\Payments\Gateways\Blufox\Settings::enabled($pdo);
            $auto = $change['blufox_auto'] ?? \Faoxima\Payments\Gateways\Blufox\Settings::autoConfirm($pdo);
            if (!$forappOn || !$blufoxOn || !$auto) {
                return true;
            }
            return !self::shared($pdo, $change['blufox_cards'] ?? null);
        } catch (Throwable $e) {
            Settings::log('ACCOUNT_SEPARATION_CHECK_FAILED', $e->getMessage());
            return false;
        }
    }

    public static function cardAllowed($runtimePdo, string $cardNumber): bool
    {
        $pdo = Settings::pdo($runtimePdo);
        if ($pdo === null) {
            return false;
        }
        try {
            if (!Settings::enabled($pdo)
                || !\Faoxima\Payments\Gateways\Blufox\Settings::enabled($pdo)
                || !\Faoxima\Payments\Gateways\Blufox\Settings::autoConfirm($pdo)) {
                return true;
            }
            return !in_array(self::digits($cardNumber), self::blufoxCards($pdo), true);
        } catch (Throwable $e) {
            Settings::log('ACCOUNT_SEPARATION_CHECK_FAILED', $e->getMessage());
            return false;
        }
    }

    public static function autoConfirmBlocked(PDO $pdo): bool
    {
        try {
            if (!\Faoxima\Payments\Gateways\Blufox\Settings::autoConfirm($pdo)) {
                return false;
            }
            if (!Settings::enabled($pdo) && !self::hasLiveInvoice($pdo, GatewayScope::FORAPP)) {
                return false;
            }
            if (!\Faoxima\Payments\Gateways\Blufox\Settings::enabled($pdo) && !self::hasLiveInvoice($pdo, GatewayScope::BLUFOX)) {
                return false;
            }
            return self::shared($pdo, null);
        } catch (Throwable $e) {
            Settings::log('ACCOUNT_SEPARATION_CHECK_FAILED', $e->getMessage());
            return true;
        }
    }

    private static function shared(PDO $pdo, ?array $blufoxCards): bool
    {
        $blufox = $blufoxCards !== null ? array_map([self::class, 'digits'], $blufoxCards) : self::blufoxCards($pdo);
        return $blufox !== [] && array_intersect($blufox, self::forappCards($pdo)) !== [];
    }

    private static function blufoxCards(PDO $pdo): array
    {
        return \Faoxima\Payments\Gateways\Blufox\Settings::account($pdo)['cards'];
    }

    private static function forappCards(PDO $pdo): array
    {
        $cards = $pdo->query("SELECT cn.cardnumber FROM card_number cn WHERE cn.is_active = 1 OR EXISTS (SELECT 1 FROM card_whitelist cw WHERE cw.card_id = cn.id)")->fetchAll(PDO::FETCH_COLUMN);
        try {
            $stmt = $pdo->prepare("SELECT pr.card_destination FROM card_sms_payment p JOIN Payment_report pr ON pr.id_order = p.id_order WHERE p.scope = ? AND p.state = 'open' AND p.expires_at >= ?");
            $stmt->execute([RX_SBV_SCOPE, time()]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $saved) {
                $decoded = json_decode((string) $saved, true);
                foreach ((array) (is_array($decoded) ? ($decoded['cards'] ?? []) : []) as $card) {
                    $cards[] = is_array($card) ? (string) ($card['number'] ?? '') : '';
                }
            }
        } catch (PDOException $e) {
            if (!in_array((string) $e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
        }
        return array_values(array_unique(array_filter(array_map([self::class, 'digits'], $cards))));
    }

    private static function hasLiveInvoice(PDO $pdo, string $gateway): bool
    {
        try {
            $grace = $gateway === GatewayScope::BLUFOX
                ? max(RX_SBV_EXPIRE_GRACE, \Faoxima\Payments\Gateways\Blufox\Settings::SETTLE_LAG_SECONDS)
                : RX_SBV_EXPIRE_GRACE;
            $stmt = $pdo->prepare(
                "SELECT 1 FROM card_sms_payment p WHERE " . GatewayScope::paymentSql($gateway, 'p') . "
                    AND (p.state = 'matched' OR (p.state = 'open' AND p.expires_at >= ?))
                    LIMIT 1"
            );
            $stmt->execute([time() - $grace]);
            return $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '42S02') {
                return false;
            }
            throw $e;
        }
    }

    private static function digits($value): string
    {
        return (string) preg_replace('/\D+/', '', (string) $value);
    }
}
