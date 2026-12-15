<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

final class Connector
{
    public const CONTRACT = 'faoxima-payment-connector';
    public const VERSION = 1;
    public const CURRENCIES = ['IRT' => 'toman', 'IRR' => 'rial'];
    public const STATUS_VALUES = [
        'pending' => 'pending',
        'confirmed' => 'paid',
        'failed' => 'failed',
        'cancelled' => 'cancelled',
        'expired' => 'expired',
    ];
    public const SIGNATURE_HEADER = 'X-Faoxima-Signature';
    public const TIMESTAMP_HEADER = 'X-Faoxima-Timestamp';
    public const SIGNATURE_PREFIX = 'v1=';
    public const EVENT = 'payment.updated';
    public const TOLERANCE = 300;
    public const IDEMPOTENCY_HOURS = 24;
    public const HEALTH_PATH = '/v1/health';
    public const PAYMENTS_PATH = '/v1/payments';

    public static function is(?array $definition): bool
    {
        return is_array($definition) && is_array($definition['connector'] ?? null);
    }

    public static function isRow(array $row): bool
    {
        return self::is(Store::definition($row));
    }

    public static function endpoint(string $url): ?array
    {
        $url = trim($url);
        if (strlen($url) > 200 || !preg_match('~^(https://[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?)((?:/[A-Za-z0-9_~-][A-Za-z0-9._~-]*)*)/?$~D', $url, $parts)) {
            return null;
        }
        $origin = Http::origin($parts[1]);
        if ($origin === null || strlen($parts[2]) > 120) {
            return null;
        }
        return ['origin' => $origin, 'base' => $parts[2], 'url' => $origin . $parts[2]];
    }

    public static function probe(string $url, string $apiKey): array
    {
        $endpoint = self::endpoint($url);
        if ($endpoint === null) {
            return self::failure('آدرس کانکتور باید یک آدرس HTTPS عمومی باشد، مانند https://pay-adapter.example.test یا https://example.test/faoxima-connector، بدون پارامتر و بدون / اضافه.');
        }
        if (!Secrets::validCredential($apiKey)) {
            return self::failure('کلید API کانکتور را وارد کنید؛ بدون فاصله و حداکثر ۵۰۰ نویسهٔ انگلیسی.');
        }
        $response = Http::request($endpoint['origin'], 'GET', $endpoint['base'] . self::HEALTH_PATH, ['Authorization: Bearer ' . $apiKey], null, 10000, true);
        $status = (int) $response['status'];
        if (!$response['ok']) {
            $messages = [
                'dns_failed' => 'نام دامنهٔ کانکتور پیدا نشد.',
                'blocked_destination' => 'آدرس کانکتور به نشانی خصوصی یا محلی اشاره می‌کند و مجاز نیست.',
                'timeout' => 'کانکتور در مهلت ۱۰ ثانیه پاسخ نداد.',
                'curl_unavailable' => 'افزونهٔ cURL روی این سرور فعال نیست.',
                'response_too_large' => 'پاسخ کانکتور بیش از حد بزرگ است.',
            ];
            return self::failure($messages[(string) $response['error']] ?? 'اتصال به کانکتور برقرار نشد یا گواهی HTTPS آن معتبر نیست.');
        }
        if ($status === 401 || $status === 403) {
            return self::failure('کانکتور کلید API را نپذیرفت (HTTP ' . $status . ').');
        }
        if ($status === 404) {
            return self::failure('مسیر ' . self::HEALTH_PATH . ' در این آدرس پیدا نشد؛ آدرس پایهٔ کانکتور را بررسی کنید.');
        }
        if ($status < 200 || $status >= 300 || !is_array($response['json'])) {
            return self::failure('کانکتور پاسخ JSON معتبر برنگرداند (HTTP ' . $status . ').');
        }
        return self::capabilities($response['json']);
    }

    public static function capabilities(array $json): array
    {
        if (($json['contract'] ?? null) !== self::CONTRACT) {
            return self::failure('این آدرس کانکتور پرداخت فاکسیما نیست؛ مقدار contract باید ' . self::CONTRACT . ' باشد.');
        }
        $version = Definition::int($json['version'] ?? null);
        if ($version !== self::VERSION) {
            return self::failure('نسخهٔ قرارداد کانکتور (' . ($version === null ? 'نامشخص' : (string) $version) . ') با نسخهٔ ' . self::VERSION . ' فاکسیما سازگار نیست.');
        }
        $offered = array_map('strtoupper', Definition::listOf($json['currencies'] ?? []));
        $currencies = array_values(array_intersect(array_keys(self::CURRENCIES), $offered));
        if ($currencies === []) {
            return self::failure('کانکتور هیچ‌یک از ارزهای IRT (تومان) یا IRR (ریال) را اعلام نکرده است.');
        }
        $hosts = [];
        foreach (Definition::listOf($json['checkout_hosts'] ?? []) as $host) {
            $host = strtolower($host);
            if (!Http::validHost($host)) {
                return self::failure('دامنهٔ صفحهٔ پرداخت «' . mb_substr($host, 0, 80) . '» در پاسخ کانکتور معتبر نیست.');
            }
            $hosts[$host] = $host;
        }
        if ($hosts === [] || count($hosts) > 5) {
            return self::failure('کانکتور باید یک تا پنج دامنهٔ صفحهٔ پرداخت را در checkout_hosts اعلام کند.');
        }
        $environment = in_array($json['environment'] ?? '', ['test', 'live'], true) ? (string) $json['environment'] : '';
        $provider = is_string($json['provider'] ?? null) && preg_match('/^[\pL\pN ._\-()]{1,60}$/uD', trim($json['provider'])) ? trim($json['provider']) : '';
        $capabilities = [
            'version' => self::VERSION,
            'currencies' => $currencies,
            'notifications' => ($json['notifications'] ?? false) === true,
            'checkout_hosts' => array_values($hosts),
            'environment' => $environment,
            'provider' => $provider,
        ];
        return ['ok' => true, 'message' => self::summary($capabilities), 'capabilities' => $capabilities];
    }

    public static function summary(array $capabilities): string
    {
        $parts = ['اتصال و کلید API تأیید شد', 'قرارداد نسخهٔ ' . (int) ($capabilities['version'] ?? 0)];
        if ((string) ($capabilities['provider'] ?? '') !== '') {
            $parts[] = 'درگاه: ' . $capabilities['provider'];
        }
        $parts[] = 'ارز: ' . implode('، ', (array) ($capabilities['currencies'] ?? []));
        $parts[] = 'اعلان وضعیت: ' . (!empty($capabilities['notifications']) ? 'دارد' : 'ندارد');
        if ((string) ($capabilities['environment'] ?? '') !== '') {
            $parts[] = 'محیط: ' . ($capabilities['environment'] === 'test' ? 'آزمایشی' : 'اصلی');
        }
        return implode(' · ', $parts) . '. هیچ پرداختی ساخته نشد.';
    }

    public static function differences(array $stored, array $fresh): array
    {
        $out = [];
        foreach (['currencies' => 'ارزها', 'checkout_hosts' => 'دامنه‌های صفحهٔ پرداخت', 'notifications' => 'پشتیبانی از اعلان وضعیت'] as $key => $label) {
            $a = $stored[$key] ?? null;
            $b = $fresh[$key] ?? null;
            if (is_array($a) && is_array($b)) {
                sort($a);
                sort($b);
            }
            if ($a !== $b) {
                $out[] = $label;
            }
        }
        return $out;
    }

    public static function blankForm(): array
    {
        return [
            'name' => '',
            'gateway_key' => '',
            'url' => '',
            'currency' => '',
            'test' => false,
            'min' => '',
            'max' => '',
            'purposes' => array_keys(Definition::PURPOSES),
            'ttl' => '30',
            'notifications' => false,
        ];
    }

    public static function form(array $input): array
    {
        $text = static fn ($value): string => is_scalar($value) && !is_bool($value) ? trim((string) $value) : '';
        return [
            'name' => $text($input['name'] ?? ''),
            'gateway_key' => strtolower($text($input['gateway_key'] ?? '')),
            'url' => rtrim($text($input['url'] ?? ''), '/'),
            'currency' => strtoupper($text($input['currency'] ?? '')),
            'test' => Definition::flag($input['test'] ?? false),
            'min' => $text($input['min'] ?? ''),
            'max' => $text($input['max'] ?? ''),
            'purposes' => array_values(array_intersect(array_keys(Definition::PURPOSES), Definition::listOf($input['purposes'] ?? []))),
            'ttl' => $text($input['ttl'] ?? ''),
            'notifications' => Definition::flag($input['notifications'] ?? false),
        ];
    }

    public static function formFromDefinition(array $definition): array
    {
        return [
            'name' => (string) ($definition['name'] ?? ''),
            'gateway_key' => (string) ($definition['gateway_key'] ?? ''),
            'url' => (string) ($definition['connector']['url'] ?? ''),
            'currency' => (string) ($definition['amount']['currency'] ?? ''),
            'test' => ($definition['mode'] ?? 'live') === 'test',
            'min' => (string) ($definition['amount']['min'] ?? ''),
            'max' => (string) ($definition['amount']['max'] ?? ''),
            'purposes' => (array) ($definition['purposes'] ?? []),
            'ttl' => (string) ($definition['checkout']['ttl_minutes'] ?? '30'),
            'notifications' => !empty($definition['webhook']['enabled']),
        ];
    }

    public static function build(array $form, array $capabilities): array
    {
        $errors = [];
        $endpoint = self::endpoint((string) $form['url']);
        if ($endpoint === null) {
            $errors[] = 'آدرس کانکتور باید یک آدرس HTTPS عمومی باشد، بدون پارامتر.';
        }
        $currency = (string) $form['currency'];
        if (!isset(self::CURRENCIES[$currency])) {
            $errors[] = 'ارز پرداخت را انتخاب کنید: IRT برای تومان یا IRR برای ریال.';
            $currency = '';
        } elseif (!in_array($currency, (array) ($capabilities['currencies'] ?? []), true)) {
            $errors[] = 'کانکتور ارز ' . $currency . ' را پشتیبانی نمی‌کند؛ یکی از ارزهای اعلام‌شده را انتخاب کنید.';
        }
        $notifications = !empty($form['notifications']);
        if ($notifications && empty($capabilities['notifications'])) {
            $errors[] = 'این کانکتور اعلان وضعیت ندارد؛ گزینهٔ اعلان را خاموش کنید. وضعیت پرداخت‌ها با پیگیری زمان‌بندی‌شده بررسی می‌شود.';
            $notifications = false;
        }
        $base = $endpoint['base'] ?? '';
        $origin = $endpoint['origin'] ?? '';
        $mode = !empty($form['test']) ? 'test' : 'live';
        $raw = [
            'name' => $form['name'],
            'gateway_key' => $form['gateway_key'],
            'mode' => $mode,
            'api_origin' => $origin,
            'test_api_origin' => $mode === 'test' ? $origin : '',
            'order_ref_format' => 'alnum',
            'amount' => [
                'min' => $form['min'],
                'max' => $form['max'],
                'provider_unit' => $currency !== '' ? self::CURRENCIES[$currency] : '',
                'currency' => $currency,
            ],
            'purposes' => $form['purposes'],
            'auth' => ['type' => 'bearer'],
            'operations' => [
                'create' => [
                    'method' => 'POST',
                    'path' => $base . self::PAYMENTS_PATH,
                    'encoding' => 'json',
                    'body' => [
                        ['field' => 'order_ref', 'source' => 'var', 'value' => 'order_ref'],
                        ['field' => 'amount', 'source' => 'var', 'value' => 'amount'],
                        ['field' => 'currency', 'source' => 'var', 'value' => 'currency'],
                        ['field' => 'return_url', 'source' => 'var', 'value' => 'return_url'],
                        ['field' => 'notify_url', 'source' => 'var', 'value' => 'webhook_url'],
                        ['field' => 'description', 'source' => 'var', 'value' => 'description'],
                    ],
                    'idempotency_header' => 'Idempotency-Key',
                    'idempotency_ttl_hours' => self::IDEMPOTENCY_HOURS,
                    'response' => [
                        'payment_id' => 'payment_id',
                        'checkout_url' => 'payment_url',
                        'merchant_ref' => 'order_ref',
                        'amount' => 'amount',
                        'currency' => 'currency',
                        'status' => 'status',
                        'expires_at' => 'expires_at',
                    ],
                ],
                'status' => [
                    'method' => 'GET',
                    'path' => $base . self::PAYMENTS_PATH . '/{merchant_ref}',
                    'encoding' => 'json',
                    'body' => [],
                    'response' => [
                        'payment_id' => 'payment_id',
                        'merchant_ref' => 'order_ref',
                        'amount' => 'amount',
                        'currency' => 'currency',
                        'status' => 'status',
                        'transaction_ref' => 'transaction_ref',
                    ],
                ],
                'verify' => ['enabled' => false],
                'check' => [
                    'enabled' => true,
                    'method' => 'GET',
                    'path' => $base . self::HEALTH_PATH,
                    'encoding' => 'json',
                    'body' => [],
                    'response' => [],
                ],
            ],
            'status_map' => array_map(static fn (string $value): array => [$value], self::STATUS_VALUES),
            'checkout' => [
                'allowed_hosts' => (array) ($capabilities['checkout_hosts'] ?? []),
                'ttl_minutes' => $form['ttl'],
            ],
            'webhook' => $notifications ? [
                'enabled' => true,
                'scheme' => 'hmac_sha256_ts_hex',
                'signature_header' => self::SIGNATURE_HEADER,
                'signature_prefix' => self::SIGNATURE_PREFIX,
                'timestamp_header' => self::TIMESTAMP_HEADER,
                'tolerance' => self::TOLERANCE,
                'event_id' => 'event_id',
                'event_type' => 'event',
                'payment_id' => 'payment_id',
                'merchant_ref' => 'order_ref',
                'transaction_ref' => 'transaction_ref',
                'status' => 'status',
                'accepted_events' => [self::EVENT],
            ] : ['enabled' => false, 'scheme' => 'none'],
            'notes' => '',
        ];
        $checked = Definition::check($raw);
        $errors = array_values(array_unique(array_merge($errors, $checked['errors'])));
        if ($errors !== [] || $checked['definition'] === null) {
            return ['definition' => null, 'errors' => $errors];
        }
        $definition = $checked['definition'];
        $definition['connector'] = [
            'contract' => self::CONTRACT,
            'version' => self::VERSION,
            'url' => $endpoint['url'],
            'capabilities' => $capabilities,
        ];
        return ['definition' => $definition, 'errors' => []];
    }

    private static function failure(string $message): array
    {
        return ['ok' => false, 'message' => $message, 'capabilities' => null];
    }
}
