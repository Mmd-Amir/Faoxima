<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use Faoxima\Api\Runtime\Db;
use Faoxima\Api\Runtime\Input;
use Faoxima\Api\Runtime\Response;
use Faoxima\Payments\Settlement\InvoiceActions;

final class CryptoCancelInvoiceHandler extends BaseHandler
{
    public function handle(): void
    {
        $this->requireMethod('POST');

        $orderId = Input::string($this->data, 'order_id');
        if ($orderId === '') {
            Response::badRequest('order_id is required');
        }

        $result = InvoiceActions::cancel(Db::pdo(), $this->setting, (string) $this->user['id'], $orderId, Input::string($this->data, 'checkout_id'));
        if ($result['kind'] === 'not_found') {
            Response::notFound($result['message']);
        }
        if (in_array($result['kind'], ['cancelled', 'already_finalized'], true)) {
            Response::ok($result);
        }
        Response::fail($result['kind'] === 'unavailable' ? 422 : 409, $result['message'], $result);
    }
}
