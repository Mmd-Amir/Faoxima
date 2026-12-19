<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

final class BlufoxHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    public $mode = 'view';

    public function handle(): void
    {
        $orderId = \Faoxima\Api\Runtime\Input::string($this->data, 'order_id');
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $orderId)) {
            \Faoxima\Api\Runtime\Response::badRequest('order_id is invalid');
        }
        $pdo = \Faoxima\Api\Runtime\Db::pdo();
        $report = \Faoxima\Payments\Gateways\Blufox\PaymentOrders::report($pdo, $orderId);
        if ($report === null || (string) $report['id_user'] !== (string) $this->user['id']) {
            \Faoxima\Api\Runtime\Response::notFound('فاکتور پیدا نشد.');
        }
        if ($this->mode === 'cancel') {
            $this->requireMethod('POST');
            $result = \Faoxima\Payments\Settlement\InvoiceActions::cancel($pdo, $this->setting, (string) $this->user['id'], $orderId);
            if ($result['kind'] !== 'cancelled') {
                \Faoxima\Api\Runtime\Response::fail(409, $result['message'], $result + ['code' => $result['kind']]);
            }
            $fresh = \Faoxima\Payments\Gateways\Blufox\PaymentOrders::report($pdo, $orderId) ?? $report;
            \Faoxima\Api\Runtime\Response::ok($result + ['view' => \Faoxima\Payments\Gateways\Blufox\PaymentOrders::view($pdo, $fresh)], $result['message']);
        }
        if ($this->mode === 'check') {
            $this->requireMethod('POST');
            $res = \Faoxima\Payments\Gateways\Blufox\LiveCheck::check($pdo, $orderId, (string) $this->user['id']);
            if (!is_array($res['view'] ?? null)) {
                \Faoxima\Api\Runtime\Response::notFound((string) $res['message']);
            }
            \Faoxima\Api\Runtime\Response::ok([
                'view' => $res['view'],
                'check' => [
                    'outcome' => (string) $res['outcome'],
                    'message' => (string) $res['message'],
                    'checked' => !empty($res['checked']),
                    'retry_after' => (int) ($res['retry_after'] ?? 0),
                ],
            ], (string) $res['message']);
        }
        \Faoxima\Api\Runtime\Response::ok(['view' => \Faoxima\Payments\Gateways\Blufox\PaymentOrders::view($pdo, $report)]);
    }
}
