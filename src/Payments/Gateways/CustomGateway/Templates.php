<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

final class Templates
{
    public const EXAMPLE_LABEL = 'ExamplePay، نمونهٔ فرضی برای آشنایی با فرم (به درگاه واقعی وصل نمی‌شود)';

    public static function example(): array
    {
        return [
            'name' => 'ExamplePay نمونه',
            'gateway_key' => 'examplepay',
            'mode' => 'test',
            'api_origin' => 'https://api.examplepay.test',
            'test_api_origin' => 'https://sandbox.examplepay.test',
            'order_ref_format' => 'alnum',
            'amount' => ['min' => 10000, 'max' => 50000000, 'provider_unit' => 'rial', 'currency' => 'IRR'],
            'purposes' => ['wallet', 'purchase', 'renewal'],
            'auth' => ['type' => 'bearer', 'header_name' => '', 'body_field' => ''],
            'operations' => [
                'create' => [
                    'enabled' => true,
                    'method' => 'POST',
                    'path' => '/v1/payments',
                    'encoding' => 'json',
                    'body' => [
                        ['field' => 'amount', 'source' => 'var', 'value' => 'amount'],
                        ['field' => 'currency', 'source' => 'var', 'value' => 'currency'],
                        ['field' => 'order_id', 'source' => 'var', 'value' => 'order_ref'],
                        ['field' => 'callback_url', 'source' => 'var', 'value' => 'return_url'],
                        ['field' => 'webhook_url', 'source' => 'var', 'value' => 'webhook_url'],
                        ['field' => 'description', 'source' => 'var', 'value' => 'description'],
                    ],
                    'idempotency_header' => 'Idempotency-Key',
                    'idempotency_ttl_hours' => 24,
                    'response' => [
                        'payment_id' => 'data.id',
                        'checkout_url' => 'data.checkout_url',
                        'merchant_ref' => 'data.order_id',
                        'amount' => 'data.amount',
                        'currency' => 'data.currency',
                        'status' => 'data.status',
                        'expires_at' => 'data.expires_at',
                    ],
                ],
                'status' => [
                    'enabled' => true,
                    'method' => 'GET',
                    'path' => '/v1/payments/{payment_id}',
                    'encoding' => 'json',
                    'body' => [],
                    'idempotency_header' => '',
                    'response' => [
                        'payment_id' => 'data.id',
                        'merchant_ref' => 'data.order_id',
                        'amount' => 'data.amount',
                        'currency' => 'data.currency',
                        'status' => 'data.status',
                        'transaction_ref' => 'data.reference',
                    ],
                ],
                'verify' => ['enabled' => false],
                'check' => ['enabled' => true, 'method' => 'GET', 'path' => '/v1/account', 'encoding' => 'json', 'body' => []],
            ],
            'status_map' => [
                'pending' => ['created', 'pending', 'processing'],
                'confirmed' => ['paid'],
                'failed' => ['failed'],
                'cancelled' => ['cancelled'],
                'expired' => ['expired'],
            ],
            'checkout' => ['allowed_hosts' => ['pay.examplepay.test'], 'ttl_minutes' => 30],
            'webhook' => [
                'enabled' => true,
                'scheme' => 'hmac_sha256_ts_hex',
                'signature_header' => 'X-ExamplePay-Signature',
                'signature_prefix' => 'v1=',
                'timestamp_header' => 'X-ExamplePay-Timestamp',
                'tolerance' => 300,
                'event_id' => 'id',
                'event_type' => 'type',
                'payment_id' => 'data.id',
                'merchant_ref' => 'data.order_id',
                'transaction_ref' => 'data.reference',
                'status' => 'data.status',
                'accepted_events' => ['payment.succeeded', 'payment.failed', 'payment.expired'],
            ],
            'notes' => 'نمونهٔ فرضی برای آموزش. دامنه‌ها و پاسخ‌ها واقعی نیستند و این قالب به هیچ درگاه واقعی وصل نمی‌شود.',
        ];
    }

    public static function blank(): array
    {
        return [
            'mode' => 'live',
            'order_ref_format' => 'alnum',
            'amount' => ['min' => 10000, 'max' => 50000000, 'provider_unit' => '', 'currency' => ''],
            'purposes' => ['wallet'],
            'auth' => ['type' => 'bearer'],
            'operations' => [
                'create' => ['method' => 'POST', 'encoding' => 'json'],
                'status' => ['method' => 'GET', 'encoding' => 'json'],
                'verify' => ['enabled' => false, 'method' => 'POST', 'encoding' => 'json'],
                'check' => ['enabled' => false, 'method' => 'GET'],
            ],
            'checkout' => ['ttl_minutes' => 30],
            'webhook' => ['enabled' => false, 'scheme' => 'hmac_sha256_hex', 'tolerance' => 300],
        ];
    }
}
