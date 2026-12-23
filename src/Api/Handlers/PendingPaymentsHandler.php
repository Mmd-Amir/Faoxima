<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Throwable;

final class PendingPaymentsHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    private const MAX_AGE_SEC = 86400;

    public function handle(): void
    {
        $this->requireMethod('GET');

        $userId = (string)($this->user['id'] ?? '');
        if ($userId === '') {
            \Faoxima\Api\Runtime\Response::ok(['pending' => []]);
        }

        try {
            $rows = \Faoxima\Api\Runtime\Db::fetchAll(
                "SELECT * FROM Payment_report
                  WHERE id_user = :u
                    AND (payment_Status IN ('Unpaid','waiting','AwaitingHash','pending','processing','reconciling','manual_review','ManualPending')
                         OR (Payment_Method = 'tonpay' AND tonpay_gateway_mode = 'custom'
                             AND payment_Status = 'cancelled' AND tonpay_remote_status = 'pending'))
                    AND (Payment_Method <> 'rialit' OR COALESCE(rialit_abandoned_at, 0) = 0)
                    AND (Payment_Method <> 'tetraminator' OR COALESCE(tetraminator_abandoned_at, 0) = 0)
                    AND Payment_Method IN ('plisio','nowpayment','digitaltron','arze digital offline','iranpay2','Currency Rial 2','tonpay','rialit','tetraminator','cubepay','residesh','dornapal','blupal','variza','abangateway','atlaspay','blufox','zarinpal','Star Telegram','paymentnotverify','manual crypto recheck')
                    AND COALESCE(direct_payment_done, 0) = 0
                  ORDER BY id DESC
                  LIMIT 20",
                [':u' => $userId]
            );
        } catch (Throwable $e) {
            \Faoxima\Api\Runtime\Logger::userFacing('PendingPayments fetch failed', ['err' => $e->getMessage()]);
            $rows = [];
        }

        if (!is_array($rows)) {
            $rows = [];
        }

        $now = time();
        $seenMethods = [];
        $pending = [];
        $labels = [];
        try {
            $txtRows = \Faoxima\Api\Runtime\Db::fetchAll("SELECT id_text, text FROM textbot");
            if (is_array($txtRows)) {
                foreach ($txtRows as $tr) {
                    if (isset($tr['id_text'])) {
                        $labels[$tr['id_text']] = trim((string)($tr['text'] ?? ''));
                    }
                }
            }
        } catch (Throwable $e) {}

        $resolveMethodLabel = static function (string $method) use ($labels): string {
            $m = strtolower(trim($method));
            switch ($m) {
                case 'cart to cart':
                case 'carttocart_pv':
                case 'carttocart':
                    return !empty($labels['carttocart']) ? $labels['carttocart'] : 'کارت‌به‌کارت';
                case 'iranpay2':
                    return !empty($labels['iranpay3']) ? $labels['iranpay3'] : 'ترونادو';
                case 'tonpay':
                    return !empty($labels['tonpay']) ? $labels['tonpay'] : 'تون‌پی';
                case 'rialit':
                    return !empty($labels['rialit']) ? $labels['rialit'] : '💚 ریالیت';
                case 'tetraminator':
                    return !empty($labels['tetraminator']) ? $labels['tetraminator'] : '💎 تترامیناتور';
                case 'cubepay':
                    return !empty($labels['cubepay']) ? $labels['cubepay'] : 'کیوب‌پی';
                case 'blupal':
                    return !empty($labels['blupal']) ? $labels['blupal'] : 'بلوپال';
                case 'variza':
                    return !empty($labels['variza']) ? $labels['variza'] : 'واریزا';
                case 'abangateway':
                    return !empty($labels['abangateway']) ? $labels['abangateway'] : 'آبان گیت وی';
                case 'dornapal':
                    return $labels['dornapal'] ?? 'درناپال';
                case 'residesh':
                    return !empty($labels['residesh']) ? $labels['residesh'] : 'رسیدش';
                case 'atlaspay':
                    return !empty($labels['atlaspay']) ? $labels['atlaspay'] : 'اطلس‌پی';
                case 'zarinpal':
                    return !empty($labels['zarinpal']) ? $labels['zarinpal'] : 'زرین‌پال';
                case 'plisio':
                    return !empty($labels['textnowpayment']) ? $labels['textnowpayment'] : 'پرداخت ارزی (Plisio)';
                case 'nowpayment':
                    return !empty($labels['textsnowpayment']) ? $labels['textsnowpayment'] : 'NowPayments';
                case 'digitaltron':
                    return !empty($labels['textnowpaymenttron']) ? $labels['textnowpaymenttron'] : 'پرداخت با ترون';
                case 'arze digital offline':
                case 'crypto_offline':
                    return !empty($labels['textnowpaymenttron']) ? $labels['textnowpaymenttron'] : (!empty($labels['cryptopay']) ? $labels['cryptopay'] : 'ارز آفلاین');
                case 'star telegram':
                case 'startelegrams':
                    return !empty($labels['text_star_telegram']) ? $labels['text_star_telegram'] : 'Telegram Stars';
                case 'blufox':
                    return 'بلو فاکس';
                case 'manual crypto recheck':
                    return 'بررسی دستی پرداخت ارزی';
                case 'paymentnotverify':
                    return !empty($labels['textpaymentnotverify']) ? $labels['textpaymentnotverify'] : 'تایید پرداخت دستی';
                default:
                    return $method;
            }
        };

        $pdo = \Faoxima\Api\Runtime\Db::pdo();
        foreach ($rows as $r) {
            $createdAt = $this->parseLegacyTime((string)($r['time'] ?? ''));
            if ($createdAt === null) continue;
            $summary = \Faoxima\Payments\Settlement\InvoiceActions::summary($pdo, $r);
            $method = $summary['method'];
            $methodLc = $method;
            $decVal = trim((string)($r['dec_not_confirmed'] ?? ''));

            if ($methodLc === 'tonpay') {
                if (trim((string)($r['tonpay_invoice_id'] ?? '')) === '') continue;
            } elseif ($methodLc === 'tetraminator') {
                if (trim((string)($r['tetraminator_pay_id'] ?? '')) === '') continue;
            } elseif ($methodLc === 'cubepay') {
                if (trim((string)($r['cubepay_payment_link'] ?? '')) === '') continue;
            } elseif ($methodLc === 'blupal') {
                if (trim((string)($r['blupal_invoice_id'] ?? '')) === '') continue;
            } elseif ($methodLc === 'atlaspay') {
                if (trim((string)($r['atlaspay_order_id'] ?? '')) === '') continue;
            } elseif (in_array($methodLc, ['plisio', 'nowpayment', 'digitaltron', 'iranpay2', 'variza', 'abangateway', 'residesh', 'dornapal'], true)) {
                if ($decVal === '' && $methodLc !== 'digitaltron') continue;
            }

            if ($methodLc !== 'dornapal' && strtolower((string) $r['payment_Status']) === 'unpaid' && $createdAt + self::MAX_AGE_SEC < $now && !($methodLc === 'tonpay' && (string) ($r['payment_Status'] ?? '') !== 'expire' && method_exists(\Faoxima\Payments\Gateways\Tonpay\BotRuntime::class, 'tonpayCustomFetchReport') && \Faoxima\Payments\Gateways\Tonpay\PaymentOrders::fetchReport(\Faoxima\Api\Runtime\Db::pdo(), (string) $r['id_order']) !== null)) continue;

            $status = (string)($r['payment_Status'] ?? '');
            $windowSec = $this->methodWindow($method, false);
            $expiresAt = $createdAt + $windowSec;
            if ($methodLc === 'dornapal') {
                $expiresAt = (int) $r['dornapal_deadline'];
            }
            if ($methodLc === 'tonpay' && $status !== 'expire' && method_exists(\Faoxima\Payments\Gateways\Tonpay\BotRuntime::class, 'tonpayCustomFetchReport')) {
                $customRow = \Faoxima\Payments\Gateways\Tonpay\PaymentOrders::fetchReport(\Faoxima\Api\Runtime\Db::pdo(), (string) $r['id_order']);
                if ($customRow !== null) {
                    if ((int) ($customRow['tonpay_review_deadline_at'] ?? 0) > 0) {
                        $expiresAt = (int) $customRow['tonpay_review_deadline_at'];
                    }
                    if ($summary['cancel_eligible']) {
                        $expiresAt = max($expiresAt, $now + 60);
                    }
                }
            }
            if ($methodLc === 'atlaspay' && method_exists(\Faoxima\Payments\Gateways\Atlaspay\BotRuntime::class, 'atlaspayCustomFetchReport')) {
                $atlasRow = \Faoxima\Payments\Gateways\Atlaspay\PaymentOrders::fetchReport(\Faoxima\Api\Runtime\Db::pdo(), (string) $r['id_order']);
                if ($atlasRow !== null) {
                    $atlasState = \Faoxima\Payments\Gateways\Atlaspay\PaymentOrders::buildState($atlasRow);
                    if ($atlasState['deadline_at'] > 0 && $atlasState['phase'] === 'awaiting_payment') {
                        $expiresAt = $atlasState['deadline_at'];
                    } elseif ($atlasState['open'] || in_array($atlasState['phase'], ['confirming', 'manual_review'], true)) {
                        $expiresAt = max($now + 60, $createdAt + 7200);
                    }
                }
            }
            $rialitLinkExpiresAt = 0;
            $rialitLinkAvailable = false;
            $rialitAwaitingResult = false;
            if ($methodLc === 'rialit') {
                if (in_array(strtolower((string) ($r['rialit_status'] ?? '')), ['expired','cancelled'], true)) continue;
                $rialitCreated = (int) ($r['rialit_created_at'] ?? 0);
                if ($rialitCreated <= 0) {
                    $rialitCreated = $createdAt;
                }
                $rialitLinkExpiresAt = $rialitCreated > 0 ? $rialitCreated + 1800 : 0;
                $expiresAt = $rialitLinkExpiresAt;
                $rialitRemote = strtolower(trim((string) ($r['rialit_status'] ?? '')));
                $rialitLinkAvailable = trim((string) ($r['rialit_token'] ?? '')) !== '' && $rialitLinkExpiresAt > 0 && $now < $rialitLinkExpiresAt && !in_array($rialitRemote, ['paid', 'expired', 'cancelled'], true);
                $rialitAwaitingResult = !$rialitLinkAvailable;
            }
            $tetraminatorLinkExpiresAt = 0;
            $tetraminatorLinkAvailable = false;
            $tetraminatorAwaitingResult = false;
            if ($methodLc === 'tetraminator') {
                $tetraminatorCreated = (int) ($r['tetraminator_created_at'] ?? 0);
                if ($tetraminatorCreated <= 0) {
                    $tetraminatorCreated = $createdAt;
                }
                $tetraminatorLinkExpiresAt = $tetraminatorCreated > 0 ? $tetraminatorCreated + TETRAMINATOR_LINK_TTL_SECONDS : 0;
                $expiresAt = $tetraminatorLinkExpiresAt;
                $tetraminatorLinkAvailable = in_array(strtolower($status), ['unpaid', 'pending', 'waiting'], true)
                    && trim((string) ($r['tetraminator_payment_url'] ?? '')) !== ''
                    && $tetraminatorLinkExpiresAt > 0 && $now < $tetraminatorLinkExpiresAt
                    && strtolower(trim((string) ($r['tetraminator_status'] ?? ''))) !== 'paid';
                $tetraminatorAwaitingResult = !$tetraminatorLinkAvailable;
            }
            if (strtolower($status) === 'unpaid' && $expiresAt + ($methodLc === 'dornapal' ? 600 : 0) < $now && !$summary['resumable']
                && !in_array($methodLc, ['rialit', 'tetraminator', 'blufox'], true)) {
                continue;
            }

            if (isset($seenMethods[$methodLc])) continue;
            $seenMethods[$methodLc] = true;

            $pending[] = [
                'order_id'      => (string)$r['id_order'],
                'method'        => $method,
                'method_label'  => $resolveMethodLabel($method),
                'amount'        => (int)$r['price'],
                'status'        => (string)$r['payment_Status'],
                'created_at'    => $createdAt,
                'expires_at'    => $expiresAt,
                'remaining_sec' => max(0, $expiresAt - $now),
                'currency_code' => trim((string)($r['crypto_currency'] ?? '')) ?: null,
                'verify'        => false,
                'rialit'        => $methodLc === 'rialit' ? [
                    'token' => trim((string)($r['rialit_token'] ?? '')),
                    'remote_status' => strtolower(trim((string)($r['rialit_status'] ?? ''))),
                    'link_available' => $rialitLinkAvailable,
                    'link_expires_at' => $rialitLinkExpiresAt,
                    'awaiting_result' => $rialitAwaitingResult,
                    'payer_amount' => (int)($r['rialit_payer_amount'] ?? 0),
                    'payer_fee' => (int)($r['rialit_payer_fee'] ?? 0),
                ] : null,
                'tetraminator'  => $methodLc === 'tetraminator' ? [
                    'pay_id' => trim((string)($r['tetraminator_pay_id'] ?? '')),
                    'remote_status' => strtolower(trim((string)($r['tetraminator_status'] ?? ''))),
                    'link_available' => $tetraminatorLinkAvailable,
                    'link_expires_at' => $tetraminatorLinkExpiresAt,
                    'awaiting_result' => $tetraminatorAwaitingResult,
                ] : null,
                'cancellable'   => false,
                'cancel_eligible' => $summary['cancel_eligible'],
                'cancel_mode'   => $summary['cancel_mode'],
                'resumable'     => $summary['resumable'],
            ];
        }

        $cardPending = $this->cardInvoices($userId, $resolveMethodLabel, $now);

        \Faoxima\Api\Runtime\Response::ok(['pending' => array_merge($cardPending, $pending, $this->customGatewayInvoices($userId, $now))]);
    }

    private function customGatewayInvoices(string $userId, int $now): array
    {
        $pdo = \Faoxima\Api\Runtime\Db::pdo();
        $attempt = \Faoxima\Payments\Gateways\CustomGateway\Store::openForUser($pdo, $userId);
        if ($attempt === null) {
            return [];
        }
        $report = \Faoxima\Payments\Gateways\CustomGateway\Store::report($pdo, (string) $attempt['id_order']);
        if ($report === null) {
            return [];
        }
        $view = \Faoxima\Payments\Gateways\CustomGateway\Checkout::publicView($attempt, $report);
        $summary = \Faoxima\Payments\Settlement\InvoiceActions::summary($pdo, $report);
        $expiresAt = (int) $attempt['expires_at'];
        return [[
            'order_id'      => (string) $attempt['id_order'],
            'method'        => \Faoxima\Payments\Gateways\CustomGateway\Store::METHOD,
            'method_label'  => (string) $attempt['display_name'],
            'amount'        => (int) $report['price'],
            'status'        => (string) $report['payment_Status'],
            'created_at'    => (int) $attempt['created_at'],
            'expires_at'    => $expiresAt,
            'remaining_sec' => max(0, $expiresAt - $now),
            'currency_code' => null,
            'verify'        => false,
            'rialit'        => null,
            'tetraminator'  => null,
            'custom_gateway' => $view,
            'cancellable'   => false,
            'cancel_eligible' => $summary['cancel_eligible'],
            'cancel_mode'   => $summary['cancel_mode'],
            'resumable'     => $summary['resumable'],
        ]];
    }


    private function cardInvoices(string $userId, callable $methodLabel, int $now): array
    {
        try {
            $invoices = \Faoxima\Payments\Receipts\CardInvoiceState::listActive(\Faoxima\Api\Runtime\Db::pdo(), $userId);
        } catch (Throwable $e) {
            \Faoxima\Api\Runtime\Logger::userFacing('PendingPayments card lookup failed', ['err' => $e->getMessage()]);
            return [];
        }
        $items = [];
        foreach ($invoices as $invoice) {
            $report = $invoice['report'];
            $createdAt = $this->parseLegacyTime((string) ($report['time'] ?? '')) ?? 0;
            $csp = $invoice['csp'];
            if ($csp !== null) {
                $expiresAt = (int) $csp['expires_at'];
            } elseif ($invoice['resumable'] && $createdAt > 0) {
                $expiresAt = $createdAt + $this->methodWindow('cart to cart', false);
            } else {
                $expiresAt = 0;
            }
            if ($expiresAt <= $now) {
                $expiresAt = 0;
            }
            $items[] = [
                'order_id'      => $invoice['order_id'],
                'method'        => (string) $report['Payment_Method'],
                'method_label'  => $methodLabel((string) $report['Payment_Method']),
                'amount'        => $invoice['amount'],
                'status'        => (string) $report['payment_Status'],
                'created_at'    => $createdAt,
                'expires_at'    => $expiresAt,
                'remaining_sec' => max(0, $expiresAt - $now),
                'currency_code' => null,
                'verify'        => $csp !== null,
                'rialit'        => null,
                'tetraminator'  => null,
                'cancellable'   => $invoice['cancellable'],
                'cancel_eligible' => null,
                'resumable'     => $invoice['resumable'],
                'card'          => [
                    'state' => $invoice['state'],
                    'status_label' => \Faoxima\Payments\Receipts\CardInvoiceState::message($invoice),
                    'receipt' => $invoice['receipt'],
                ],
            ];
        }
        return $items;
    }


    private function methodWindow(string $method, bool $iranian): int
    {
        if (strtolower($method) === 'cubepay') {
            return 3600;
        }
        if (strtolower($method) === 'variza') {
            return 3600;
        }
        if (strtolower($method) === 'atlaspay') {
            return 1200;
        }
        if (strtolower($method) === 'tonpay') {
            return 86400;
        }
        if (strtolower($method) === 'rialit') {
            return 1800;
        }
        if (strtolower($method) === 'tetraminator') {
            return TETRAMINATOR_LINK_TTL_SECONDS;
        }
        return 1800;
    }


    private function parseLegacyTime(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') return null;
        if (ctype_digit($raw)) return (int)$raw;

        $raw = strtr($raw, [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
            '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        ]);

        $ts = strtotime(str_replace('/', '-', $raw));
        return $ts === false ? null : $ts;
    }
}
