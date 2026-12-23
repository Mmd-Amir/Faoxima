<?php

namespace Faoxima\Payments\Settlement;

use Faoxima\Orders\Checkout\Settlement as CheckoutSettlement;
use Faoxima\Payments\Crypto\CryptoSettlement;
use Faoxima\Payments\Crypto\CryptoVerification;
use Faoxima\Payments\Gateways;
use Faoxima\Payments\Receipts\CardInvoiceState;
use Faoxima\Telegram\Support\MessageTemplates;
use PDO;
use Throwable;

final class InvoiceActions
{
    public static function find(PDO $pdo, string $userId, string $orderId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? AND id_user = ? LIMIT 1');
        $stmt->execute([$orderId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function method(array $row): string
    {
        $method = strtolower(trim((string) $row['Payment_Method']));
        return $method === 'currency rial 2' ? 'iranpay2' : $method;
    }

    public static function summary(PDO $pdo, array $row): array
    {
        $method = self::method($row);
        $order = (string) $row['id_order'];
        $state = strtolower((string) $row['payment_Status']);
        $label = match ($method) {
            'customgw' => (string) (Gateways\CustomGateway\Store::attempt($pdo, $order)['display_name'] ?? 'درگاه سفارشی'),
            'iranpay2' => 'ترونادو',
            'blufox' => 'بلو فاکس',
            'cart to cart', 'carttocart_pv' => 'کارت‌به‌کارت',
            'arze digital offline', 'digitaltron' => 'ارز دیجیتال',
            'star telegram' => 'Telegram Stars',
            'startelegrams' => 'Telegram Stars',
            'paymentnotverify' => 'پرداخت دستی',
            'manual crypto recheck' => 'بررسی دستی پرداخت ارزی',
            default => PendingInvoices::rx_gateway_display_name($method),
        };
        $mode = self::cancellationMode($pdo, $row);
        $card = in_array($method, ['cart to cart', 'carttocart_pv'], true)
            ? CardInvoiceState::find($pdo, (string) $row['id_user'], $order) : null;
        $attempt = $method === 'customgw' ? Gateways\CustomGateway\Store::attempt($pdo, $order) : null;
        $resume = empty($row['direct_payment_done']) && match ($method) {
            'cart to cart', 'carttocart_pv' => !empty($card['resumable']),
            'customgw' => $attempt !== null && Gateways\CustomGateway\Checkout::linkAvailable($attempt, $row),
            'rialit' => Gateways\Rialit\PaymentOrders::linkAvailable($row),
            'tetraminator' => Gateways\Tetraminator\PaymentOrders::linkAvailable($row),
            'blufox' => $mode === 'deposit',
            'atlaspay', 'tonpay' => ($row[$method . '_gateway_mode'] ?? '') === 'custom'
                ? $mode !== null : self::link($row) !== '',
            'digitaltron', 'arze digital offline' => self::cryptoResumable($row) || self::cryptoNeedsReceipt($row),
            default => self::link($row) !== '',
        };

        return [
            'order_id' => $order,
            'method' => $method,
            'method_label' => $label,
            'amount' => (int) $row['price'],
            'status' => (string) $row['payment_Status'],
            'resumable' => $resume,
            'cancel_eligible' => $mode !== null,
            'cancel_mode' => $mode,
        ];
    }

    public static function link(array $row): string
    {
        if (strtolower((string) $row['payment_Status']) !== 'unpaid'
            || !empty($row['direct_payment_done'])) {
            return '';
        }
        $method = self::method($row);
        if ($method === 'dornapal' && (int) ($row['dornapal_deadline'] ?? 0) <= time()) {
            return '';
        }
        $created = strtotime(str_replace('/', '-', (string) ($row['time'] ?? '')));
        $minutes = match ($method) {
            'atlaspay' => 20,
            'cubepay', 'variza' => 60,
            default => PendingInvoices::rx_gateway_stale_minutes($method),
        };
        if (!$created || $created + $minutes * 60 <= time()) {
            return '';
        }
        $reference = trim((string) ($row['dec_not_confirmed'] ?? ''));
        $url = match ($method) {
            'tonpay' => Gateways\Tonpay\Client::selectPaymentUrl($row['tonpay_invoice_url'] ?? '', $row['tonpay_web_invoice_url'] ?? ''),
            'atlaspay' => $row['atlaspay_payment_url'] ?? '',
            'blupal', 'cubepay' => $row[$method . '_payment_link'] ?? '',
            'iranpay2' => $row['tronado_payment_url'] ?? (preg_match('/^[A-Za-z0-9_-]+$/D', $reference)
                ? 'https://t.me/tronado_robot/customerpayment?startapp=' . $reference : ''),
            'abangateway' => $reference !== '' ? Gateways\Abangateway\Client::payUrlFor($reference) : '',
            'zarinpal' => $row['checkout_payment_url'] ?? (preg_match('/^[A-Za-z0-9_-]+$/D', $reference)
                ? 'https://www.zarinpal.com/pg/StartPay/' . $reference : ''),
            'star telegram' => $row['stars_invoice_url'] ?? '',
            'plisio', 'nowpayment', 'variza', 'dornapal' => $row['checkout_payment_url'] ?? '',
            default => '',
        };
        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
    }

    public static function rememberLink(PDO $pdo, string $order, string $url): void
    {
        try {
            $pdo->prepare('UPDATE Payment_report SET checkout_payment_url = ? WHERE id_order = ?')->execute([$url, $order]);
        } catch (Throwable $e) {
            error_log('[invoice payment link] ' . $e->getMessage());
        }
    }

    public static function cancellationLock(string $userId, string $order): string
    {
        return 'fx_cancel_' . substr(hash('sha256', $userId . '|' . $order), 0, 40);
    }

    public static function cryptoResumable(array $row): bool
    {
        return in_array(self::method($row), ['digitaltron', 'arze digital offline'], true)
            && in_array(strtolower((string) $row['payment_Status']), ['unpaid', 'awaitinghash'], true)
            && isset($row['crypto_wallet_memo']) && !empty($row['crypto_wallet_to'])
            && empty($row['crypto_tx_hash']) && empty($row['direct_payment_done'])
            && ((int) ($row['crypto_expires_at'] ?? 0) > time()
                || (empty($row['crypto_expires_at']) && strtotime(str_replace('/', '-', (string) $row['time'])) + 1800 > time()))
            && !CryptoVerification::cancelBlocked((string) $row['id_order'], (string) $row['id_user']);
    }

    public static function cryptoNeedsReceipt(array $row): bool
    {
        return self::method($row) === 'arze digital offline'
            && (string) $row['payment_Status'] === 'AwaitingHash'
            && !empty($row['crypto_tx_hash']) && empty($row['card_photo_file_id']) && empty($row['direct_payment_done'])
            && isset(\Faoxima\Payments\Crypto\ManualCrypto::crypto_manual_currencies()[(string) ($row['crypto_currency'] ?? '')]);
    }

    public static function cancellationMode(PDO $pdo, array $row): ?string
    {
        $status = strtolower((string) $row['payment_Status']);
        if (self::finalized($row)) {
            return null;
        }
        $method = self::method($row);
        $order = (string) $row['id_order'];
        if (in_array($method, ['cart to cart', 'carttocart_pv'], true)) {
            $card = CardInvoiceState::find($pdo, (string) $row['id_user'], $order);
            return !empty($card['cancellable']) ? 'deposit' : null;
        }
        if ($method === 'blufox') {
            return !empty(Gateways\Blufox\PaymentOrders::view($pdo, $row)['can_cancel']) ? 'deposit' : null;
        }
        if ($method === 'atlaspay' && ($row['atlaspay_gateway_mode'] ?? '') === 'custom') {
            return !empty(Gateways\Atlaspay\PaymentOrders::buildState($row)['can_cancel']) ? 'provider_deposit' : null;
        }
        if ($method === 'tonpay' && ($row['tonpay_gateway_mode'] ?? '') === 'custom') {
            $state = Gateways\Tonpay\PaymentOrders::buildState($row);
            return !empty($state['can_cancel']) || ($status === 'cancelled' && $state['remote_status'] === 'pending')
                ? 'provider_deposit' : null;
        }
        if (in_array($method, ['rialit', 'tetraminator'], true)) {
            return in_array($status, ['unpaid', 'pending', 'waiting'], true)
                && empty($row[$method . '_abandoned_at'])
                && strtolower((string) ($row[$method . '_status'] ?? '')) !== 'paid' ? 'abandon' : null;
        }
        if ($method === 'dornapal') {
            return $status === 'unpaid' && !empty($row['dec_not_confirmed']) ? 'abandon' : null;
        }
        if ($method === 'customgw') {
            $attempt = Gateways\CustomGateway\Store::attempt($pdo, $order);
            return $attempt !== null && Gateways\CustomGateway\Checkout::linkAvailable($attempt, $row) ? 'local' : null;
        }
        if (in_array($method, ['digitaltron', 'arze digital offline'], true)) {
            return in_array($status, ['unpaid', 'awaitinghash'], true)
                && empty($row['crypto_tx_hash'])
                && !CryptoVerification::cancelBlocked($order, (string) $row['id_user']) ? 'deposit' : null;
        }
        if ($status !== 'unpaid') {
            return null;
        }
        if ($method === 'atlaspay') {
            return !empty($row['atlaspay_order_id']) ? 'provider_deposit' : null;
        }
        $reference = match ($method) {
            'tonpay' => $row['tonpay_invoice_id'] ?? '',
            'blupal' => $row['blupal_invoice_id'] ?? '',
            'cubepay' => $row['cubepay_authority'] ?? '',
            'plisio', 'nowpayment', 'iranpay2', 'variza', 'abangateway', 'residesh' => $row['dec_not_confirmed'] ?? '',
            default => '',
        };
        return trim((string) $reference) !== '' ? 'local' : null;
    }

    private static function finalized(array $row): bool
    {
        if (self::method($row) === 'tonpay' && ($row['tonpay_gateway_mode'] ?? '') === 'custom'
            && strtolower((string) $row['payment_Status']) === 'cancelled'
            && in_array(strtolower((string) ($row['tonpay_remote_status'] ?? '')), ['', 'pending'], true)
            && empty($row['direct_payment_done'])) {
            return false;
        }
        return !empty($row['direct_payment_done'])
            || in_array(strtolower((string) $row['payment_Status']), ['paid', 'reject', 'cancelled', 'expire'], true);
    }

    public static function cancel(PDO $pdo, $settings, string $userId, string $order, string $checkoutId = '', bool $allowTetraminatorOutage = false): array
    {
        $lock = self::cancellationLock($userId, $order);
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $stmt->execute([$lock]);
            if ((int) $stmt->fetchColumn() !== 1) {
                return self::result('review', 'payment_open_cancel_busy');
            }
        } catch (Throwable $e) {
            return self::result('unresolved', 'payment_open_cancel_failed');
        }
        try {
            $row = self::find($pdo, $userId, $order);
            if ($row === null) {
                return self::result('not_found', 'payment_open_not_found');
            }
            if (self::finalized($row)) {
                return self::result('already_finalized', 'payment_open_finalized') + ['status' => (string) $row['payment_Status']];
            }
            $mode = self::cancellationMode($pdo, $row);
            if ($mode === null) {
                return self::blocked($row);
            }
            $method = self::method($row);
            $checkout = $checkoutId !== '' ? \Faoxima\Orders\Checkout\Checkout::fetch($pdo, $checkoutId, $userId) : null;
            $linkedCheckout = $checkout !== null ? CheckoutSettlement::findForReport($pdo, $row) : null;
            $keepCheckout = $checkout !== null && (string) ($linkedCheckout['checkout_id'] ?? '') === $checkoutId
                && (string) $checkout['op_key'] === (string) $row['id_invoice']
                && in_array((string) $checkout['status'], ['confirmed', 'awaiting_payment'], true)
                && empty($checkout['settle_order_id']);
            $result = match (true) {
                $method === 'dornapal' => \Faoxima\Payments\Gateways\Dornapal\Invoices::cancel($pdo, $order, $userId),
                $method === 'rialit' => Gateways\Rialit\PaymentOrders::cancelLocally($pdo, $order, $userId),
                $method === 'tetraminator' => Gateways\Tetraminator\PaymentOrders::cancelLocally($pdo, $order, $userId, $settings, $allowTetraminatorOutage),
                $method === 'blufox' => Gateways\Blufox\PaymentOrders::cancel($pdo, $order, $userId, $keepCheckout),
                $method === 'customgw' => Gateways\CustomGateway\BotRuntime::cancel($pdo, $settings, $order, $userId),
                in_array($method, ['cart to cart', 'carttocart_pv'], true) => CardInvoiceState::cancel($pdo, $userId, $order),
                $method === 'atlaspay' && ($row['atlaspay_gateway_mode'] ?? '') === 'custom' => Gateways\Atlaspay\Settlement::cancel($pdo, $settings, $order, $userId),
                $method === 'tonpay' && ($row['tonpay_gateway_mode'] ?? '') === 'custom' => Gateways\Tonpay\Settlement::cancel($pdo, $settings, $order, $userId),
                default => self::close($pdo, $row),
            };
            if (!empty($result['already_canceled'])) {
                return self::result('already_finalized', 'payment_open_finalized');
            }
            if (empty($result['ok'])) {
                $fresh = self::find($pdo, $userId, $order) ?? $row;
                if (self::finalized($fresh)) {
                    return self::result('already_finalized', 'payment_open_finalized') + ['status' => (string) $fresh['payment_Status']];
                }
                if (!empty($result['paid'])) {
                    return ['kind' => 'review', 'message' => (string) ($result['message'] ?? MessageTemplates::plain('payment_open_cancel_review'))];
                }
                if (self::cancellationMode($pdo, $fresh) === null) {
                    return self::blocked($fresh);
                }
                return ['kind' => 'unresolved', 'message' => (string) ($result['message'] ?? MessageTemplates::plain('payment_open_cancel_failed'))];
            }
            if (!$keepCheckout && !in_array($method, ['blufox', 'cart to cart', 'carttocart_pv'], true)) {
                CheckoutSettlement::releaseForOrder($pdo, $order, 'cancelled', 'user_cancelled');
            }
            if (!$keepCheckout && !empty($row['discount_code'])) {
                $created = strtotime(str_replace('/', '-', (string) $row['time']));
                if ($created) {
                    \Faoxima\Orders\Discounts\SellDiscounts::releaseUnpaidDiscount($pdo, $userId, $row['discount_code'], $created);
                }
            }
            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('Payment_report', 'id_order', $order);
            \Faoxima\Core\Cache\RedisCache::rx_redis_del(\Faoxima\Core\Cache\RedisCache::rx_payment_status_cache_key($order, $userId));
            $key = $mode === 'local' ? 'payment_open_local_closed' : 'payment_invoice_canceled';
            return ['kind' => 'cancelled', 'message' => (string) ($result['message'] ?? MessageTemplates::plain($key))];
        } catch (Throwable $e) {
            error_log('[invoice cancel] ' . $e->getMessage());
            return self::result('unresolved', 'payment_open_cancel_failed');
        } finally {
            PendingInvoices::releaseCreationLock($pdo, $lock);
        }
    }

    private static function close(PDO $pdo, array $row): array
    {
        $order = (string) $row['id_order'];
        $method = self::method($row);
        if ($method === 'atlaspay') {
            $remote = Gateways\Atlaspay\Client::cancelOrder($row['atlaspay_order_id']);
            if (!is_array($remote) || empty($remote['success'])
                || strtolower((string) ($remote['status'] ?? 'cancelled')) !== 'cancelled'
                || (int) ($remote['status_code'] ?? 200) < 200 || (int) ($remote['status_code'] ?? 200) >= 300) {
                return ['ok' => false];
            }
        }
        $crypto = in_array($method, ['digitaltron', 'arze digital offline'], true);
        $guard = $crypto ? " AND COALESCE(crypto_tx_hash, '') = ''" : '';
        if ($crypto
            && \Faoxima\Payments\Crypto\CryptoPolicy::normalizeMode($row['crypto_verify_mode'] ?? null) !== null) {
            $guard .= " AND NOT EXISTS (SELECT 1 FROM crypto_hash_submissions s WHERE s.order_id = Payment_report.id_order AND s.state IN ('pending', 'review'))";
        }
        $stmt = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'cancelled'
            WHERE id = ? AND id_user = ? AND payment_Status = ? AND COALESCE(direct_payment_done, 0) = 0" . $guard);
        $stmt->execute([$row['id'], $row['id_user'], $row['payment_Status']]);
        if ($stmt->rowCount() !== 1) {
            return ['ok' => false];
        }
        if (in_array($method, ['digitaltron', 'arze digital offline'], true)) {
            CryptoSettlement::markClosed($order);
        }
        return ['ok' => true];
    }

    private static function blocked(array $row): array
    {
        $review = in_array(strtolower((string) $row['payment_Status']), ['pending', 'waiting', 'processing', 'reconciling', 'manual_review'], true)
            || in_array(self::method($row), ['blufox', 'cart to cart', 'carttocart_pv', 'arze digital offline', 'digitaltron'], true)
            || (($row['atlaspay_gateway_mode'] ?? '') === 'custom') || (($row['tonpay_gateway_mode'] ?? '') === 'custom');
        return $review ? self::result('review', 'payment_open_cancel_review') : self::result('unavailable', 'payment_open_cancel_unavailable');
    }

    private static function result(string $kind, string $key): array
    {
        return ['kind' => $kind, 'message' => MessageTemplates::plain($key)];
    }
}
