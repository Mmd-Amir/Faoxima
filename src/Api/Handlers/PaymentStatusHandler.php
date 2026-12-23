<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Faoxima\Payments\Gateways\Dornapal\Invoices as DornapalInvoices;
use Faoxima\Payments\Gateways\Dornapal\Presentation as DornapalPresentation;
use Faoxima\Telegram\Support\MessageTemplates;
use Throwable;

final class PaymentStatusHandler extends \Faoxima\Api\Handlers\BaseHandler
{

    private const REASON_FA = [
        'hash-already-used'          => 'این هش قبلاً برای فاکتور دیگری ثبت شده است',
        'invalid-hash'               => 'فرمت هش نامعتبر است',
        'bad-hash-format'            => 'فرمت هش نامعتبر است',
        'wrong-recipient'            => 'گیرنده تراکنش با کیف‌پول ربات همخوانی ندارد',
        'amount-mismatch'            => 'مبلغ تراکنش با مبلغ فاکتور برابر نیست',
        'tx-failed'                  => 'تراکنش روی شبکه ناموفق بوده است',
        'tx-not-found'               => 'تراکنش روی شبکه پیدا نشد',
        'not-trx-transfer'           => 'تراکنش از نوع انتقال TRX نیست',
        'no-matching-trc20-transfer' => 'انتقال TRC20 معتبری در این هش پیدا نشد',
        'no-matching-jetton-transfer'=> 'انتقال Jetton معتبری در این هش پیدا نشد',
        'sender-mismatch'            => 'فرستنده تراکنش با ثبت قبلی فرق دارد',
        'sender-already-bound'       => 'فرستنده قبلاً به فاکتور دیگری متصل شده است',
        'memo-mismatch'              => 'memo تراکنش با memo فاکتور برابر نیست',
        'order-not-pending'          => 'فاکتور دیگر در حالت انتظار نیست',
        'currency-not-supported'     => 'ارز انتخابی پشتیبانی نمی‌شود',
        'wallet-not-configured'      => 'کیف‌پول این ارز روی سرور تنظیم نشده',
        'rate-unavailable'           => 'نرخ ارز در دسترس نیست — کمی بعد دوباره تلاش کنید',
        'below-min'                  => 'مبلغ کمتر از حداقل مجاز این روش است',
        'above-max'                  => 'مبلغ بیشتر از حداکثر مجاز این روش است',
        'invoice_not_found'          => 'فاکتور مربوط به این پرداخت پیدا نشد — لطفاً با پشتیبانی تماس بگیرید',
    ];

    public function handle(): void
    {
        $this->requireMethod('GET');

        $orderId = \Faoxima\Api\Runtime\Input::string($this->data, 'order_id');
        if ($orderId === '') {
            \Faoxima\Api\Runtime\Response::badRequest('order_id is required');
        }

        $rxPayCacheKey = \Faoxima\Core\Cache\RedisCache::rx_payment_status_cache_key($orderId, $this->user['id']);
        [$report, $sbvView] = $this->loadStatusReport($orderId, $rxPayCacheKey);
        if ($report === null) {
            \Faoxima\Api\Runtime\Response::notFound('Payment not found');
        }

        [$report, $sbvView] = $this->refreshStatusReport($orderId, $rxPayCacheKey, $report, $sbvView);

        $paymentStatus = (string)($report['payment_Status'] ?? 'Unpaid');
        $reasonRaw = trim((string)($report['dec_not_confirmed'] ?? ''));
        $reasonFa  = $this->resolveReason($paymentStatus, $reasonRaw);


        $dornapalAbandoned = ($report['Payment_Method'] ?? '') === 'dornapal' && !empty($report['dornapal_abandoned_at']);
        $invoice = $dornapalAbandoned ? null : $this->resolveInvoice($report, $orderId);

        $service = null;
        $isServiceReady = false;
        $invoiceStatus = $invoice ? (string)($invoice['Status'] ?? '') : '';

        if ($invoice !== null && in_array($invoiceStatus, ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'], true)) {

            try {
                $svcHandler = new \Faoxima\Api\Handlers\ServiceHandler($this->user, []);
                $service = $svcHandler->buildPayloadFromInvoice($invoice);
                if ($service !== null) {
                    $isServiceReady = true;
                }
            } catch (Throwable $e) {
                \Faoxima\Api\Runtime\Logger::userFacing('PaymentStatus buildPayloadFromInvoice failed', [
                    'order' => $orderId,
                    'err'   => $e->getMessage(),
                ]);
            }
        }


        $createdAt = $this->parseTimestamp((string)($report['time'] ?? ''));
        $hashAt = (int)($report['crypto_hash_at'] ?? 0);
        $isCrypto = trim((string)($report['crypto_currency'] ?? '')) !== '';

        $cryptoView = $isCrypto ? \Faoxima\Payments\Crypto\CryptoVerification::publicView($report, (string)$this->user['id']) : null;
        if (($report['Payment_Method'] ?? '') === 'dornapal') {
            $expiresAt = (int) ($report['dornapal_deadline'] ?? 0);
        } elseif ($isCrypto && (int)($report['crypto_expires_at'] ?? 0) > 0) {
            $expiresAt = (int)$report['crypto_expires_at'];
        } elseif ($isCrypto && $hashAt > 0) {
            $expiresAt = $hashAt + 1800;
        } elseif ($isCrypto) {
            $expiresAt = 0;
        } else {
            $ttlSec = $this->resolveTtl($report);
            $expiresAt = $createdAt > 0 ? ($createdAt + $ttlSec) : 0;
        }
        if ($sbvView !== null && (string) ($report['id_user'] ?? '') === (string) $this->user['id']) {
            $expiresAt = (int) $sbvView['expires_at'];
        } else {
            $sbvView = null;
        }

        $rawInvoiceField = (string)($report['id_invoice'] ?? '');
        $hasPurchaseTarget = false;
        $pendingActionTag = '';
        if ($rawInvoiceField !== '' && strpos($rawInvoiceField, '|') !== false) {
            $parts = explode('|', $rawInvoiceField, 2);
            $tag    = isset($parts[0]) ? trim((string)$parts[0]) : '';
            $target = isset($parts[1]) ? trim((string)$parts[1]) : '';
            if ($tag === 'getconfigafterpay' && $target !== '') {
                $hasPurchaseTarget = true;
            } elseif (in_array($tag, ['getextenduser', 'getextratimeuser', 'getextravolumeuser'], true) && $target !== '') {
                $pendingActionTag = $tag;
            }
        }
        $flow = !$dornapalAbandoned && $hasPurchaseTarget ? 'direct_buy' : (!$dornapalAbandoned && $pendingActionTag !== '' ? 'pending_action' : 'recharge');

        $tonpayCustomView = null;
        if ((string)($report['Payment_Method'] ?? '') === 'tonpay'
            && (string)($report['tonpay_gateway_mode'] ?? '') === 'custom'
            && is_callable([\Faoxima\Payments\Gateways\Tonpay\Settlement::class, 'publicView'])) {
            $tonpayCustomView = \Faoxima\Payments\Gateways\Tonpay\Settlement::publicView($report);
        }

        $rialitGatewayUrl = '';
        $rialitMeta = null;
        if ((string)($report['Payment_Method'] ?? '') === 'rialit') {
            $rialitToken = trim((string)($report['rialit_token'] ?? ''));
            $rialitCreatedAt = is_callable([\Faoxima\Payments\Gateways\Rialit\PaymentOrders::class, 'reportCreatedAt']) ? \Faoxima\Payments\Gateways\Rialit\PaymentOrders::reportCreatedAt($report) : $createdAt;
            $rialitLinkExpiresAt = $rialitCreatedAt > 0 ? $rialitCreatedAt + 1800 : 0;
            $rialitStatus = strtolower(trim((string)($report['rialit_status'] ?? '')));
            $rialitLinkAvailable = is_callable([\Faoxima\Payments\Gateways\Rialit\PaymentOrders::class, 'linkAvailable'])
                ? \Faoxima\Payments\Gateways\Rialit\PaymentOrders::linkAvailable($report)
                : ($rialitToken !== '' && $paymentStatus !== 'paid' && $rialitLinkExpiresAt > 0 && time() < $rialitLinkExpiresAt);
            if ($rialitLinkAvailable && is_callable([\Faoxima\Payments\Gateways\Rialit\Client::class, 'paymentUrl'])) {
                $rialitGatewayUrl = \Faoxima\Payments\Gateways\Rialit\Client::paymentUrl($rialitToken);
            }
            $rialitMeta = [
                'token' => $rialitToken,
                'remote_status' => $rialitStatus,
                'link_available' => $rialitLinkAvailable,
                'link_expires_at' => $rialitLinkExpiresAt,
                'awaiting_result' => $paymentStatus !== 'paid' && $rialitLinkExpiresAt > 0 && time() >= $rialitLinkExpiresAt && !in_array($rialitStatus, ['expired','cancelled'], true),
                'payer_amount' => (int)($report['rialit_payer_amount'] ?? 0),
                'payer_fee' => (int)($report['rialit_payer_fee'] ?? 0),
                'paid_at' => trim((string)($report['rialit_paid_at'] ?? '')),
                'reference' => trim((string)($report['rialit_reference'] ?? '')),
                'fulfillment_done' => (int) ($report['direct_payment_done'] ?? 0) === 1,
                'locally_cancelled' => (int) ($report['rialit_abandoned_at'] ?? 0) > 0,
            ];
        }

        $tetraminatorGatewayUrl = '';
        $tetraminatorMeta = null;
        if ((string)($report['Payment_Method'] ?? '') === 'tetraminator') {
            $tetraminatorPayId = trim((string)($report['tetraminator_pay_id'] ?? ''));
            $tetraminatorCreatedAt = \Faoxima\Payments\Gateways\Tetraminator\PaymentOrders::reportCreatedAt($report);
            $tetraminatorLinkExpiresAt = \Faoxima\Payments\Gateways\Tetraminator\PaymentOrders::linkExpiresAt($report);
            $tetraminatorStatus = strtolower(trim((string)($report['tetraminator_status'] ?? '')));
            $tetraminatorLinkAvailable = \Faoxima\Payments\Gateways\Tetraminator\PaymentOrders::linkAvailable($report);
            if ($tetraminatorLinkAvailable) {
                $tetraminatorGatewayUrl = \Faoxima\Payments\Gateways\Tetraminator\PaymentOrders::paymentUrl($report);
            }
            $tetraminatorMeta = [
                'pay_id' => $tetraminatorPayId,
                'remote_status' => $tetraminatorStatus,
                'link_available' => $tetraminatorLinkAvailable,
                'link_expires_at' => $tetraminatorLinkExpiresAt,
                'awaiting_result' => !in_array(strtolower($paymentStatus), ['paid', 'expire', 'cancelled'], true) && $tetraminatorCreatedAt > 0 && $tetraminatorLinkExpiresAt > 0 && time() >= $tetraminatorLinkExpiresAt,
                'confirmed_at' => (int)($report['tetraminator_confirmed_at'] ?? 0),
                'fulfillment_done' => (int) ($report['direct_payment_done'] ?? 0) === 1,
                'locally_cancelled' => (int) ($report['tetraminator_abandoned_at'] ?? 0) > 0,
            ];
        }

        $atlaspayCustomView = null;
        if ((string)($report['Payment_Method'] ?? '') === 'atlaspay'
            && (string)($report['atlaspay_gateway_mode'] ?? '') === 'custom'
            && is_callable([\Faoxima\Payments\Gateways\Atlaspay\PaymentOrders::class, 'publicView'])) {
            $atlaspayCustomView = \Faoxima\Payments\Gateways\Atlaspay\PaymentOrders::publicView($report);
        }

        $atlaspayReceipt = null;
        if ((string)($report['Payment_Method'] ?? '') === 'atlaspay'
            && is_callable([\Faoxima\Payments\Gateways\Atlaspay\PaymentOrders::class, 'buildState'])) {
            $atlaspayState = \Faoxima\Payments\Gateways\Atlaspay\PaymentOrders::buildState($report);
            $atlaspayReceipt = [
                'url' => $atlaspayState['receipt_url'],
                'message' => $atlaspayState['receipt_url'] !== '' ? \Faoxima\Payments\Gateways\Atlaspay\BotRuntime::atlaspayReceiptInstructions() : '',
                'expires_at' => $atlaspayState['deadline_at'],
            ];
        }

        $customGatewayView = null;
        $customGatewayUrl = '';
        if ((string) ($report['Payment_Method'] ?? '') === \Faoxima\Payments\Gateways\CustomGateway\Store::METHOD) {
            $customGatewayAttempt = \Faoxima\Payments\Gateways\CustomGateway\Store::attempt(\Faoxima\Api\Runtime\Db::pdo(), $orderId);
            $customGatewayView = \Faoxima\Payments\Gateways\CustomGateway\Checkout::publicView($customGatewayAttempt, $report);
            if ($customGatewayAttempt !== null && \Faoxima\Payments\Gateways\CustomGateway\Checkout::linkAvailable($customGatewayAttempt, $report)) {
                $customGatewayUrl = (string) $customGatewayAttempt['checkout_url'];
            }
            if ($customGatewayAttempt !== null && (int) $customGatewayAttempt['expires_at'] > 0) {
                $expiresAt = (int) $customGatewayAttempt['expires_at'];
            }
        }

        $recoveryView = (string) ($report['id_user'] ?? '') === (string) $this->user['id']
            ? \Faoxima\Payments\Recovery\RecoveryFlow::publicState(\Faoxima\Api\Runtime\Db::pdo(), $report)
            : null;

        if ($dornapalAbandoned && !empty($report['direct_payment_done'])) {
            $recoveryView = ['state' => 'wallet_credit', 'message' => 'پرداخت پس از انصراف تأیید شد و مبلغ سفارش به کیف پول اضافه شد.'];
        }

        $gatewayUrl = $customGatewayUrl ?: $rialitGatewayUrl ?: $tetraminatorGatewayUrl
            ?: \Faoxima\Payments\Settlement\InvoiceActions::link($report);
        $payload = [
            'order_id'         => $orderId,
            'payment_status'   => $paymentStatus,
            'fulfillment_state'   => $recoveryView['state'] ?? null,
            'fulfillment_message' => ($recoveryView['message'] ?? '') !== '' ? $recoveryView['message'] : null,
            'invoice_status'   => $invoiceStatus !== '' ? $invoiceStatus : null,
            'is_service_ready' => $isServiceReady,
            'service'          => $service,
            'reason'           => $reasonFa,
            'method'           => (string) ($report['Payment_Method'] ?? ''),
            'method_key'       => \Faoxima\Payments\Settlement\InvoiceActions::method($report),
            'amount'           => (int)($report['price'] ?? 0),
            'checkout_id'      => ($report['Payment_Method'] ?? '') === 'dornapal' ? ($report['dornapal_checkout_id'] ?? null) : null,
            'tracking_code'    => ($report['Payment_Method'] ?? '') === 'dornapal' ? ($report['dornapal_tracking_code'] ?? null) : null,
            'created_at'       => $createdAt,
            'expires_at'       => $expiresAt,
            'hash_at'          => $hashAt > 0 ? $hashAt : null,
            'flow'             => $flow,
            'pending_action'   => $pendingActionTag !== '' ? $pendingActionTag : null,
            'currency_code'    => trim((string)($report['crypto_currency'] ?? '')) ?: null,
            'crypto_amount'    => trim((string)($report['crypto_amount']   ?? '')) ?: null,
            'wallet_to'        => trim((string)($report['crypto_wallet_to'] ?? '')) ?: null,
            'crypto_invoice'   => (\Faoxima\Payments\Settlement\InvoiceActions::cryptoResumable($report)
                || \Faoxima\Payments\Settlement\InvoiceActions::cryptoNeedsReceipt($report)) ? [
                'order_id' => $orderId,
                'currency' => (string) $report['crypto_currency'],
                'network' => (string) $report['crypto_network'],
                'wallet_to' => (string) $report['crypto_wallet_to'],
                'wallet_memo' => (string) ($report['crypto_wallet_memo'] ?? ''),
                'crypto_amount' => (string) $report['crypto_amount'],
                'amount_toman' => (int) $report['price'],
                'amount_toman_final' => (int) round((float) $report['crypto_amount'] * (float) $report['crypto_rate_irt']),
                'verify_mode' => (string) ($report['crypto_verify_mode'] ?? ''),
                'is_manual' => isset(\Faoxima\Payments\Crypto\ManualCrypto::crypto_manual_currencies()[(string) $report['crypto_currency']]),
                'receipt_required' => \Faoxima\Payments\Settlement\InvoiceActions::cryptoNeedsReceipt($report),
            ] : null,
            'card_resumable'   => in_array(\Faoxima\Payments\Settlement\InvoiceActions::method($report), ['cart to cart', 'carttocart_pv'], true)
                && !empty(\Faoxima\Payments\Receipts\CardInvoiceState::find(\Faoxima\Api\Runtime\Db::pdo(), (string) $this->user['id'], $orderId)['resumable']),
            'verify'           => $sbvView,
            'crypto'           => $cryptoView,
            'tonpay_custom'    => $tonpayCustomView,
            'atlaspay_custom'  => $atlaspayCustomView,
            'atlaspay_receipt' => $atlaspayReceipt,
            'rialit'           => $rialitMeta,
            'tetraminator'     => $tetraminatorMeta,
            'custom_gateway'   => $customGatewayView,
            'fulfillment'      => ($sbvView !== null && method_exists(\Faoxima\Payments\Receipts\ReceiptRuntime::class, 'rx_sbv_fulfillment_outcome')) ? \Faoxima\Payments\Receipts\Recovery::fulfillmentOutcome(\Faoxima\Api\Runtime\Db::pdo(), $orderId) : null,
            'gateway_url'      => $gatewayUrl,
            'cancel_mode'      => \Faoxima\Payments\Settlement\InvoiceActions::cancellationMode(\Faoxima\Api\Runtime\Db::pdo(), $report),
        ];
        if ($payload['method_key'] === 'dornapal') {
            $deadlineNotice = MessageTemplates::plain('payment_dornapal_deadline_notice');
            $payload['payment_deadline_notice'] = $deadlineNotice;
            if ($paymentStatus === 'expire') {
                $payload['reason'] = MessageTemplates::plain('payment_dornapal_expired', ['deadline_notice' => $deadlineNotice]);
            }
            if (\Faoxima\Api\Runtime\Input::int($this->data, 'include_payment_details', 0) === 1) {
                $payload['dornapal_inline'] = DornapalPresentation::inlineMode();
                $payload['dornapal_card'] = $payload['dornapal_inline'] && $gatewayUrl !== ''
                    ? DornapalPresentation::card(DornapalPresentation::details(DornapalInvoices::authority($report), (int) $report['price']))
                    : null;
            }
        }

        \Faoxima\Api\Runtime\Response::ok($payload);
    }


    private function loadStatusReport(string $orderId, string $rxPayCacheKey): array
    {
        $report = null;
        if (method_exists(\Faoxima\Core\Cache\RedisCache::class, 'rx_redis_is_active') && \Faoxima\Core\Cache\RedisCache::rx_redis_is_active()) {
            $rxPayCached = \Faoxima\Core\Cache\RedisCache::rx_redis_get($rxPayCacheKey);
            if ($rxPayCached !== null) {
                $rxPayDecoded = json_decode($rxPayCached, true);
                if (is_array($rxPayDecoded)
                    && (string) ($rxPayDecoded['id_order'] ?? '') === $orderId
                    && (string) ($rxPayDecoded['id_user'] ?? '') === (string) $this->user['id']) {
                    $report = $rxPayDecoded;
                }
            }
        }

        $sbvView = method_exists(\Faoxima\Payments\Receipts\ReceiptRuntime::class, 'rx_sbv_public_view') ? \Faoxima\Payments\Receipts\ReceiptOrders::publicView(\Faoxima\Api\Runtime\Db::pdo(), $orderId) : null;
        if ($report === null) {
            $report = \Faoxima\Api\Runtime\Db::fetchOne(
                'SELECT * FROM Payment_report WHERE id_order = :o AND id_user = :u LIMIT 1',
                [
                    ':o' => $orderId,
                    ':u' => (string)$this->user['id'],
                ]
            );
            if (is_array($report) && method_exists(\Faoxima\Core\Cache\RedisCache::class, 'rx_redis_is_active') && \Faoxima\Core\Cache\RedisCache::rx_redis_is_active()) {
                $rxPayEncoded = json_encode($report, JSON_UNESCAPED_UNICODE);
                if ($rxPayEncoded !== false) {
                    \Faoxima\Core\Cache\RedisCache::rx_redis_set($rxPayCacheKey, $rxPayEncoded, 3);
                }
            }
        }
        return [$report, $sbvView];
    }

    private function refreshStatusReport(string $orderId, string $rxPayCacheKey, $report, $sbvView): array
    {
        if ($sbvView !== null && (string) ($report['id_user'] ?? '') === (string) $this->user['id']) {
            $sbvPayment = \Faoxima\Payments\Receipts\ReceiptOrders::get(\Faoxima\Api\Runtime\Db::pdo(), $orderId);
            if (is_array($sbvPayment) && (string) $sbvPayment['state'] === 'matched' && !empty($sbvPayment['deposit_id'])) {
                try {
                    $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
                    if (is_file($autoload)) {
                        require_once $autoload;
                    }
                    \Faoxima\Payments\Gateways\GatewayRuntime::rxEnsurePaymentRuntime();
                    \Faoxima\Payments\Gateways\Tronado\Runtime::rxPaymentV2PrepareContext();
                    \Faoxima\Payments\Receipts\Recovery::processDeposit(\Faoxima\Api\Runtime\Db::pdo(), (int) $sbvPayment['deposit_id'], dirname(__DIR__, 3) . '/images.jpg');
                } catch (Throwable $e) {
                    \Faoxima\Payments\Receipts\Settings::log('SBV_STATUS_RECOVER_FAILED', $e->getMessage(), ['id_order' => $orderId]);
                }
                $report = \Faoxima\Api\Runtime\Db::fetchOne(
                    'SELECT * FROM Payment_report WHERE id_order = :o AND id_user = :u LIMIT 1',
                    [':o' => $orderId, ':u' => (string) $this->user['id']]
                );
                if ($report === null) {
                    \Faoxima\Api\Runtime\Response::notFound('Payment not found');
                }
                $sbvView = \Faoxima\Payments\Receipts\ReceiptOrders::publicView(\Faoxima\Api\Runtime\Db::pdo(), $orderId);
                if (method_exists(\Faoxima\Core\Cache\RedisCache::class, 'rx_redis_del')) {
                    \Faoxima\Core\Cache\RedisCache::rx_redis_del($rxPayCacheKey);
                }
            }
        }

        if (($report['Payment_Method'] ?? '') === 'dornapal') {
            $pdo = \Faoxima\Api\Runtime\Db::pdo();
            $fresh = \Faoxima\Payments\Gateways\Dornapal\Invoices::find($pdo, $orderId, (string) $this->user['id']);
            if ($fresh !== null) {
                if (in_array(strtolower((string) $fresh['payment_Status']), ['unpaid', 'expire', 'cancelled'], true)
                    && (int) $fresh['dornapal_deadline'] > time() - \Faoxima\Payments\Gateways\Dornapal\Client::RECOVERY_SECONDS) {
                    \Faoxima\Payments\Gateways\Dornapal\Invoices::settle($pdo, $fresh, 'miniapp');
                    $fresh = \Faoxima\Payments\Gateways\Dornapal\Invoices::find($pdo, $orderId, (string) $this->user['id']) ?? $fresh;
                }
                $report = $fresh;
            }
        }
        if ((string) ($report['Payment_Method'] ?? '') === 'tetraminator' && method_exists(\Faoxima\Payments\Gateways\Tetraminator\BotRuntime::class, 'tetraminatorPollThrottled')) {
            $fresh = \Faoxima\Payments\Gateways\Tetraminator\BotRuntime::tetraminatorPollThrottled($orderId, (string) $this->user['id']);
            if (is_array($fresh)) {
                $report = $fresh;
            }
            if (method_exists(\Faoxima\Core\Cache\RedisCache::class, 'rx_redis_del')) {
                \Faoxima\Core\Cache\RedisCache::rx_redis_del($rxPayCacheKey);
            }
        }
        if ((string) ($report['Payment_Method'] ?? '') === \Faoxima\Payments\Gateways\CustomGateway\Store::METHOD) {
            $fresh = \Faoxima\Payments\Gateways\CustomGateway\Verification::pollThrottled(\Faoxima\Api\Runtime\Db::pdo(), $this->setting, $orderId, (string) $this->user['id']);
            if (is_array($fresh)) {
                $report = $fresh;
            }
            if (method_exists(\Faoxima\Core\Cache\RedisCache::class, 'rx_redis_del')) {
                \Faoxima\Core\Cache\RedisCache::rx_redis_del($rxPayCacheKey);
            }
        }
        if ((string) ($report['Payment_Method'] ?? '') === 'rialit' && method_exists(\Faoxima\Payments\Gateways\Rialit\BotRuntime::class, 'rialitPollThrottled')) {
            $fresh = \Faoxima\Payments\Gateways\Rialit\BotRuntime::rialitPollThrottled($orderId, (string) $this->user['id']);
            if (is_array($fresh)) {
                $report = $fresh;
            }
            if (method_exists(\Faoxima\Core\Cache\RedisCache::class, 'rx_redis_del')) {
                \Faoxima\Core\Cache\RedisCache::rx_redis_del($rxPayCacheKey);
            }
        }
        return [$report, $sbvView];
    }

    private function resolveInvoice(array $report, string $orderId): ?array
    {

        $rawInvoiceField = (string)($report['id_invoice'] ?? '');
        $candidateUsernames = [];


        if ($rawInvoiceField !== '') {
            if (strpos($rawInvoiceField, '|') !== false) {
                $parts = explode('|', $rawInvoiceField, 2);
                if (isset($parts[1]) && $parts[1] !== '') {
                    $target = $parts[1];
                    if (strpos($target, '%') !== false) {
                        $target = explode('%', $target, 2)[0];
                    }
                    if ($target !== '') {
                        $candidateUsernames[] = $target;
                    }
                }
            }

            $candidateUsernames[] = $rawInvoiceField;
        }


        foreach ($candidateUsernames as $username) {
            $invoice = \Faoxima\Api\Runtime\Db::fetchOne(
                'SELECT * FROM invoice WHERE id_user = :u AND username = :n LIMIT 1',
                [':u' => $this->user['id'], ':n' => $username]
            );
            if ($invoice !== null) return $invoice;
        }


        $invoice = \Faoxima\Api\Runtime\Db::fetchOne(
            'SELECT * FROM invoice WHERE id_user = :u AND id_invoice = :i LIMIT 1',
            [':u' => $this->user['id'], ':i' => $orderId]
        );
        return $invoice;
    }


    private function resolveReason(string $paymentStatus, string $reasonRaw): ?string
    {
        if ($paymentStatus !== 'reject' && $paymentStatus !== 'expire' && $paymentStatus !== 'cancelled') {
            return null;
        }
        if ($paymentStatus === 'expire') {
            return 'فاکتور منقضی شده است';
        }
        if ($paymentStatus === 'cancelled') {
            return 'فاکتور توسط شما لغو شده است';
        }
        if ($reasonRaw === '') {
            return 'پرداخت تایید نشد';
        }

        if (preg_match('/^\s*([a-z0-9\-_]+)/i', $reasonRaw, $m)) {
            $code = strtolower($m[1]);
            if (isset(self::REASON_FA[$code])) {
                return self::REASON_FA[$code];
            }
        }

        if (mb_strlen($reasonRaw) > 200) {
            return mb_substr($reasonRaw, 0, 200) . '…';
        }
        return $reasonRaw;
    }


    private function parseTimestamp(string $raw): int
    {
        $raw = trim($raw);
        if ($raw === '') return 0;

        $raw = strtr($raw, [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
            '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        ]);


        if (preg_match('#^(\d{4})[/\-](\d{1,2})[/\-](\d{1,2})(?:\s+(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?#', $raw, $m)) {
            $jy = (int)$m[1]; $jm = (int)$m[2]; $jd = (int)$m[3];
            $h  = isset($m[4]) ? (int)$m[4] : 0;
            $mi = isset($m[5]) ? (int)$m[5] : 0;
            $s  = isset($m[6]) ? (int)$m[6] : 0;
            if ($jy < 1700 && function_exists('jalali_to_gregorian')) {
                [$gy, $gm, $gd] = jalali_to_gregorian($jy, $jm, $jd);
                $ts = mktime($h, $mi, $s, $gm, $gd, $gy);
                if ($ts !== false) return (int)$ts;
            }
        }

        $ts = strtotime(str_replace('/', '-', $raw));
        return $ts === false ? 0 : (int)$ts;
    }


    private function resolveTtl(array $report): int
    {
        if ((string)($report['Payment_Method'] ?? '') === 'cubepay') {
            return 3600;
        }
        if ((string)($report['Payment_Method'] ?? '') === 'variza') {
            return 3600;
        }
        if ((string)($report['Payment_Method'] ?? '') === 'atlaspay') {
            return 1200;
        }
        if ((string)($report['Payment_Method'] ?? '') === 'tonpay') {
            return 86400;
        }
        if ((string)($report['Payment_Method'] ?? '') === 'rialit') {
            return 1800;
        }
        if ((string)($report['Payment_Method'] ?? '') === 'tetraminator') {
            return TETRAMINATOR_LINK_TTL_SECONDS;
        }
        return 1800;
    }
}
