<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Throwable;

final class CryptoCheckPaymentHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    public function handle(): void
    {
        $this->requireMethod('POST');

        $orderId = \Faoxima\Api\Runtime\Input::string($this->data, 'order_id');
        if ($orderId === '') {
            \Faoxima\Api\Runtime\Response::badRequest('order_id is required');
        }

        $report = \Faoxima\Api\Runtime\Db::fetchOne(
            'SELECT id_order FROM Payment_report WHERE id_order = :o AND id_user = :u AND Payment_Method = \'arze digital offline\' LIMIT 1',
            [':o' => $orderId, ':u' => (string)$this->user['id']]
        );
        if ($report === null) {
            \Faoxima\Api\Runtime\Response::notFound('Payment not found');
        }

        try {
            $result = \Faoxima\Payments\Crypto\CryptoVerification::checkStatus($orderId, (string)$this->user['id'], 'miniapp');
        } catch (Throwable $e) {
            \Faoxima\Api\Runtime\Logger::exception($e, 'crypto checkStatus threw', [
                'user' => $this->user['id'], 'order' => $orderId,
            ]);
            \Faoxima\Api\Runtime\Response::serverError('خطا در بررسی وضعیت پرداخت');
        }
        if (empty($result['ok'])) {
            \Faoxima\Api\Runtime\Response::fail(422, (string)($result['message'] ?? 'خطا در بررسی وضعیت پرداخت'), ['code' => (string)($result['reason'] ?? '')]);
        }

        \Faoxima\Api\Runtime\Response::ok([
            'kind'        => 'crypto_check',
            'order_id'    => $orderId,
            'state'       => (string)($result['state'] ?? ''),
            'message'     => (string)($result['message'] ?? ''),
            'throttled'   => !empty($result['throttled']),
            'retry_after' => (int)($result['retry_after'] ?? 0),
            'cooldown'    => (int)($result['cooldown'] ?? 0),
        ]);
    }
}
