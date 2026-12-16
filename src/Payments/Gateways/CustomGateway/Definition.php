<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

final class Definition
{
    public const FORMAT = 'faoxima-custom-payment-gateway';
    public const VERSION = 1;
    public const MAX_IMPORT_BYTES = 65536;
    public const BODY_ROWS = 10;

    public const AUTH_TYPES = [
        'bearer' => 'Bearer ثابت در هدر Authorization',
        'header' => 'کلید API در هدر دلخواه',
        'dual_header' => 'دو اعتبارنامه در دو هدر',
        'body' => 'شناسهٔ پذیرنده در بدنهٔ درخواست',
    ];
    public const ENCODINGS = ['json' => 'JSON', 'form' => 'فرم (x-www-form-urlencoded)'];
    public const OPERATION_METHODS = [
        'create' => ['POST', 'PUT'],
        'status' => ['GET', 'POST'],
        'verify' => ['POST', 'PUT', 'PATCH', 'GET'],
        'check' => ['GET'],
    ];
    public const VARIABLES = [
        'order_ref' => 'شناسهٔ پایدار سفارش در فاکسیما',
        'amount' => 'مبلغ عدد صحیح به واحد درگاه',
        'currency' => 'کد ارز تنظیم‌شده',
        'return_url' => 'آدرس بازگشت مشتری',
        'webhook_url' => 'آدرس وب‌هوک این درگاه',
        'description' => 'توضیح کوتاه سفارش',
        'payment_id' => 'شناسهٔ پرداخت در درگاه',
    ];
    public const SOURCES = [
        'var' => 'متغیر فاکسیما',
        'text' => 'متن ثابت',
        'number' => 'عدد ثابت',
        'boolean' => 'true یا false ثابت',
    ];
    public const STATUSES = [
        'pending' => 'در انتظار پرداخت',
        'confirmed' => 'پرداخت تأییدشده',
        'failed' => 'ناموفق',
        'cancelled' => 'لغوشده',
        'expired' => 'منقضی',
    ];
    public const UNITS = [
        'toman' => 'تومان، بدون تبدیل',
        'rial' => 'ریال، مبلغ تومان × ۱۰',
    ];
    public const PURPOSES = [
        'wallet' => 'شارژ کیف پول',
        'purchase' => 'خرید سرویس',
        'renewal' => 'تمدید، حجم یا زمان اضافه',
    ];
    public const REF_FORMATS = [
        'alnum' => 'حروف و عدد، مانند fx3fa9c1d2e0',
        'numeric' => 'فقط عدد',
    ];
    public const SIGNATURES = [
        'hmac_sha256_hex' => 'HMAC-SHA256 روی بدنهٔ خام، hex',
        'hmac_sha256_base64' => 'HMAC-SHA256 روی بدنهٔ خام، base64',
        'hmac_sha512_hex' => 'HMAC-SHA512 روی بدنهٔ خام، hex',
        'hmac_sha256_ts_hex' => 'HMAC-SHA256 روی «timestamp.body»، hex',
        'none' => 'بدون امضا؛ فقط شروع استعلام',
    ];
    public const CREATE_RESPONSE = [
        'payment_id' => 'شناسهٔ پرداخت در درگاه',
        'checkout_url' => 'آدرس صفحهٔ پرداخت',
        'merchant_ref' => 'شناسهٔ سفارش برگشتی',
        'amount' => 'مبلغ برگشتی',
        'currency' => 'ارز برگشتی',
        'status' => 'وضعیت برگشتی',
        'expires_at' => 'زمان انقضای لینک',
    ];
    public const STATUS_RESPONSE = [
        'payment_id' => 'شناسهٔ پرداخت در درگاه',
        'merchant_ref' => 'شناسهٔ سفارش',
        'amount' => 'مبلغ',
        'currency' => 'ارز',
        'status' => 'وضعیت',
        'transaction_ref' => 'شمارهٔ تراکنش یا مرجع بانکی',
    ];
    public const WEBHOOK_FIELDS = [
        'event_id' => 'شناسهٔ یکتای رویداد',
        'event_type' => 'نوع رویداد',
        'payment_id' => 'شناسهٔ پرداخت در درگاه',
        'merchant_ref' => 'شناسهٔ سفارش',
        'transaction_ref' => 'شمارهٔ تراکنش',
        'status' => 'وضعیت',
    ];
    public const SETTINGS_KEYS = [
        'name', 'gateway_key', 'mode', 'api_origin', 'test_api_origin', 'order_ref_format', 'amount', 'purposes',
        'auth', 'operations', 'status_map', 'checkout', 'webhook', 'notes', 'requires_delivery_report',
    ];

    private const SECRET_NAME = '/(?:secret|token|passw|api[_-]?key|apikey|authorization|private|signature|credential|cookie)/i';
    private const FORBIDDEN_HEADERS = ['host', 'content-length', 'content-type', 'cookie', 'connection', 'transfer-encoding', 'accept', 'idempotency-key'];

    public static function check(array $input): array
    {
        $errors = [];
        $def = [];

        $name = self::text($input['name'] ?? '');
        if (!preg_match('/^[\pL\pN ._\-\x{200c}()]{1,60}$/uD', $name)) {
            $errors[] = 'نام نمایشی درگاه را تا ۶۰ حرف، با حروف، عدد، فاصله یا خط تیره بنویسید.';
        }
        $def['name'] = $name;

        $key = strtolower(self::text($input['gateway_key'] ?? ''));
        if (!self::validKey($key)) {
            $errors[] = 'شناسهٔ ثابت درگاه باید ۳ تا ۳۲ حرف کوچک انگلیسی، عدد یا زیرخط باشد و با حرف شروع شود.';
        }
        $def['gateway_key'] = $key;

        $mode = self::text($input['mode'] ?? 'live');
        if (!in_array($mode, ['live', 'test'], true)) {
            $errors[] = 'حالت درگاه باید live یا test باشد.';
            $mode = 'live';
        }
        $def['mode'] = $mode;

        $origin = Http::origin(self::text($input['api_origin'] ?? ''));
        if ($origin === null) {
            $errors[] = 'آدرس API را فقط به‌صورت دامنهٔ HTTPS بدون مسیر وارد کنید، مثل https://api.example.test.';
        }
        $def['api_origin'] = $origin ?? '';
        $testRaw = self::text($input['test_api_origin'] ?? '');
        $testOrigin = $testRaw === '' ? '' : Http::origin($testRaw);
        if ($testOrigin === null) {
            $errors[] = 'آدرس API محیط آزمایشی باید دامنهٔ HTTPS بدون مسیر باشد.';
            $testOrigin = '';
        }
        if ($mode === 'test' && $testOrigin === '') {
            $errors[] = 'برای حالت آزمایشی، آدرس API محیط sandbox را وارد کنید.';
        }
        $def['test_api_origin'] = $testOrigin;

        $refFormat = self::text($input['order_ref_format'] ?? 'alnum');
        if (!isset(self::REF_FORMATS[$refFormat])) {
            $errors[] = 'قالب شناسهٔ سفارش معتبر نیست.';
            $refFormat = 'alnum';
        }
        $def['order_ref_format'] = $refFormat;

        $amount = is_array($input['amount'] ?? null) ? $input['amount'] : [];
        $min = self::int($amount['min'] ?? null);
        $max = self::int($amount['max'] ?? null);
        if ($min === null || $max === null || $min < 1000 || $max < $min || $max > 1000000000000) {
            $errors[] = 'حداقل و حداکثر مبلغ را به تومان و به‌صورت عدد صحیح وارد کنید؛ حداقل از ۱٬۰۰۰ تومان و حداکثر بزرگ‌تر از حداقل.';
        }
        $unit = self::text($amount['provider_unit'] ?? '');
        if (!isset(self::UNITS[$unit])) {
            $errors[] = 'واحد مبلغ درگاه را صریحاً انتخاب کنید؛ تبدیل تومان به ریال فقط با انتخاب «ریال» انجام می‌شود.';
        }
        $currency = strtoupper(self::text($amount['currency'] ?? ''));
        if ($currency !== '' && !preg_match('/^[A-Z]{3,5}$/D', $currency)) {
            $errors[] = 'کد ارز باید ۳ تا ۵ حرف انگلیسی باشد، مانند IRR یا IRT.';
        }
        $def['amount'] = ['min' => (int) $min, 'max' => (int) $max, 'provider_unit' => $unit, 'currency' => $currency];

        $purposes = array_values(array_intersect(array_keys(self::PURPOSES), self::listOf($input['purposes'] ?? [])));
        if ($purposes === []) {
            $errors[] = 'دست‌کم یکی از کاربردهای شارژ کیف پول، خرید یا تمدید را انتخاب کنید.';
        }
        $def['purposes'] = $purposes;

        $auth = is_array($input['auth'] ?? null) ? $input['auth'] : [];
        $authType = self::text($auth['type'] ?? '');
        $headerName = self::text($auth['header_name'] ?? '');
        $secondHeader = self::text($auth['second_header_name'] ?? '');
        $bodyField = self::text($auth['body_field'] ?? '');
        if (!isset(self::AUTH_TYPES[$authType])) {
            $errors[] = 'روش احراز هویت را انتخاب کنید.';
        } elseif (in_array($authType, ['header', 'dual_header'], true) && !self::validAuthHeader($headerName)) {
            $errors[] = 'نام هدر کلید API را طبق مستندات درگاه وارد کنید، مانند X-API-Key.';
        } elseif ($authType === 'body' && !self::validField($bodyField)) {
            $errors[] = 'نام فیلد شناسهٔ پذیرنده در بدنه را وارد کنید، مانند merchant_id.';
        }
        $def['auth'] = [
            'type' => $authType,
            'header_name' => in_array($authType, ['header', 'dual_header'], true) ? $headerName : '',
            'body_field' => $authType === 'body' ? $bodyField : '',
        ];
        if ($authType === 'dual_header') {
            if (!self::validAuthHeader($secondHeader) || strcasecmp($secondHeader, $headerName) === 0) {
                $errors[] = 'نام هدر دوم باید معتبر و با هدر اول متفاوت باشد.';
            }
            $def['auth']['second_header_name'] = $secondHeader;
        }

        $ops = is_array($input['operations'] ?? null) ? $input['operations'] : [];
        $def['operations'] = [
            'create' => self::operation('create', is_array($ops['create'] ?? null) ? $ops['create'] : [], $def, $errors, true),
            'status' => self::operation('status', is_array($ops['status'] ?? null) ? $ops['status'] : [], $def, $errors, true),
            'verify' => self::operation('verify', is_array($ops['verify'] ?? null) ? $ops['verify'] : [], $def, $errors, false),
            'check' => self::operation('check', is_array($ops['check'] ?? null) ? $ops['check'] : [], $def, $errors, false),
        ];

        $statusMap = is_array($input['status_map'] ?? null) ? $input['status_map'] : [];
        $seen = [];
        $map = [];
        foreach (self::STATUSES as $local => $label) {
            $values = [];
            foreach (self::listOf($statusMap[$local] ?? []) as $value) {
                if (strlen($value) > 64 || !preg_match('/^[\x21-\x7e ]{1,64}$/D', $value)) {
                    $errors[] = 'مقدار وضعیت «' . $label . '» باید متن انگلیسی کوتاه باشد.';
                    continue;
                }
                if (isset($seen[$value])) {
                    $errors[] = 'مقدار وضعیت «' . $value . '» فقط باید به یک وضعیت فاکسیما نگاشت شود.';
                    continue;
                }
                $seen[$value] = true;
                $values[] = $value;
            }
            $map[$local] = $values;
        }
        if ($map['confirmed'] === [] || $map['pending'] === []) {
            $errors[] = 'مقادیر وضعیت «پرداخت تأییدشده» و «در انتظار پرداخت» را از مستندات درگاه وارد کنید.';
        }
        $def['status_map'] = $map;

        $checkout = is_array($input['checkout'] ?? null) ? $input['checkout'] : [];
        $hosts = [];
        foreach (self::listOf($checkout['allowed_hosts'] ?? []) as $host) {
            $host = strtolower($host);
            if (!Http::validHost($host)) {
                $errors[] = 'دامنهٔ صفحهٔ پرداخت «' . $host . '» معتبر نیست؛ فقط نام دامنه را بدون https و مسیر بنویسید.';
                continue;
            }
            $hosts[$host] = $host;
        }
        if ($hosts === [] || count($hosts) > 5) {
            $errors[] = 'یک تا پنج دامنهٔ مجاز برای صفحهٔ پرداخت مشتری وارد کنید.';
        }
        $ttl = self::int($checkout['ttl_minutes'] ?? null);
        if ($ttl === null || $ttl < 1 || $ttl > 1440) {
            $errors[] = 'اعتبار لینک پرداخت باید بین ۱ تا ۱۴۴۰ دقیقه باشد.';
        }
        $def['checkout'] = ['allowed_hosts' => array_values($hosts), 'ttl_minutes' => (int) $ttl];

        $def['webhook'] = self::webhook(is_array($input['webhook'] ?? null) ? $input['webhook'] : [], $errors);

        $notes = self::text($input['notes'] ?? '');
        if (!preg_match('/^.{0,600}$/usD', $notes)) {
            $errors[] = 'یادداشت حداکثر ۶۰۰ نویسه است.';
        }
        $def['notes'] = $notes;
        if (self::flag($input['requires_delivery_report'] ?? false)) {
            $def['requires_delivery_report'] = true;
        }

        if ($authType === 'body') {
            foreach (['status', 'verify'] as $op) {
                if (!empty($def['operations'][$op]['enabled']) && $def['operations'][$op]['method'] === 'GET') {
                    $errors[] = 'با احراز هویت در بدنه، عملیات «' . self::operationLabel($op) . '» باید POST باشد تا کلید در آدرس قرار نگیرد.';
                }
            }
        }
        $currencyMapped = ($def['operations']['create']['response']['currency'] ?? '') !== ''
            || ($def['operations']['status']['response']['currency'] ?? '') !== ''
            || ($def['operations']['verify']['response']['currency'] ?? '') !== '';
        if ($currencyMapped && $currency === '') {
            $errors[] = 'وقتی فیلد ارز در پاسخ نگاشت شده، کد ارز مورد انتظار را هم وارد کنید.';
        }

        $errors = array_values(array_unique($errors));
        return ['definition' => $errors === [] ? $def : null, 'errors' => $errors, 'draft' => $def];
    }

    private static function validAuthHeader(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9-]{1,64}$/D', $name) === 1 && !in_array(strtolower($name), self::FORBIDDEN_HEADERS, true);
    }

    public static function operationLabel(string $operation): string
    {
        return [
            'create' => 'ساخت پرداخت',
            'status' => 'استعلام وضعیت',
            'verify' => 'تأیید نهایی',
            'check' => 'تست اتصال',
        ][$operation] ?? $operation;
    }

    private static function operation(string $name, array $op, array $def, array &$errors, bool $required): array
    {
        $label = self::operationLabel($name);
        $enabled = $required || self::flag($op['enabled'] ?? false);
        $out = ['enabled' => $enabled];
        if (!$enabled) {
            return $out + ['method' => '', 'path' => '', 'encoding' => 'json', 'body' => [], 'response' => [], 'idempotency_header' => ''];
        }
        $method = strtoupper(self::text($op['method'] ?? ''));
        if (!in_array($method, self::OPERATION_METHODS[$name], true)) {
            $errors[] = 'متد HTTP عملیات «' . $label . '» باید یکی از ' . implode('، ', self::OPERATION_METHODS[$name]) . ' باشد.';
        }
        $path = self::text($op['path'] ?? '');
        $lookup = $name === 'status' && is_array($op['lookup'] ?? null) ? $op['lookup'] : [];
        $lookupPath = self::text($lookup['path'] ?? '');
        $placeholders = $name === 'create' || $name === 'check' ? ($name === 'create' ? ['merchant_ref'] : []) : ['payment_id', 'merchant_ref'];
        if ($lookupPath !== '') {
            $placeholders[] = 'transaction_id';
        }
        if (!self::validPath($path, $placeholders)) {
            $errors[] = 'مسیر نسبی عملیات «' . $label . '» معتبر نیست. با / شروع کنید، دامنه ننویسید و فقط از '
                . ($placeholders === [] ? 'مسیر ثابت' : implode(' و ', array_map(static fn ($p) => '{' . $p . '}', $placeholders)))
                . ' استفاده کنید.';
        }
        $encoding = self::text($op['encoding'] ?? 'json');
        if (!isset(self::ENCODINGS[$encoding])) {
            $errors[] = 'قالب بدنهٔ عملیات «' . $label . '» معتبر نیست.';
            $encoding = 'json';
        }
        $out += ['method' => $method, 'path' => $path, 'encoding' => $encoding];

        $allowedVars = $name === 'create'
            ? ['order_ref', 'amount', 'currency', 'return_url', 'webhook_url', 'description']
            : ($name === 'check' ? [] : ['order_ref', 'payment_id', 'amount', 'currency']);
        $rows = [];
        $fields = [];
        if (($def['auth']['type'] ?? '') === 'body' && $name !== 'check') {
            $fields[] = (string) $def['auth']['body_field'];
        }
        foreach (array_slice(self::rows($op['body'] ?? []), 0, self::BODY_ROWS) as $row) {
            $field = self::text($row['field'] ?? '');
            $source = self::text($row['source'] ?? '');
            $value = $row['value'] ?? '';
            if ($field === '' && (is_array($value) || self::text($value) === '')) {
                continue;
            }
            if (!self::validField($field) || ($method === 'GET' && strpos($field, '.') !== false)) {
                $errors[] = 'نام فیلد «' . $field . '» در عملیات «' . $label . '» معتبر نیست' . ($method === 'GET' ? '؛ در درخواست GET فقط نام ساده مجاز است.' : '.');
                continue;
            }
            if (self::overlaps($field, $fields)) {
                $errors[] = 'فیلد «' . $field . '» در عملیات «' . $label . '» تکراری است یا با فیلد دیگری هم‌پوشانی دارد.';
                continue;
            }
            $fields[] = $field;
            if ($source === 'var') {
                $value = self::text($value);
                if (!in_array($value, $allowedVars, true)) {
                    $errors[] = 'متغیر «' . $value . '» برای عملیات «' . $label . '» مجاز نیست. متغیرهای مجاز: ' . implode('، ', $allowedVars) . '.';
                    continue;
                }
            } elseif ($source === 'text') {
                $value = self::text($value);
                if (!preg_match('/^[^\x00-\x1f\x7f]{0,200}$/uD', $value)) {
                    $errors[] = 'مقدار ثابت فیلد «' . $field . '» باید متن کوتاه تک‌خطی باشد.';
                    continue;
                }
                if (self::looksSecret($field, $value)) {
                    $errors[] = 'مقدار ثابت فیلد «' . $field . '» شبیه کلید یا رمز است. کلید را فقط در بخش احراز هویت وارد کنید.';
                    continue;
                }
            } elseif ($source === 'number') {
                $number = self::int($value);
                if ($number === null) {
                    $errors[] = 'مقدار عددی فیلد «' . $field . '» باید عدد صحیح باشد.';
                    continue;
                }
                $value = (string) $number;
            } elseif ($source === 'boolean') {
                $value = is_bool($value) ? ($value ? 'true' : 'false') : strtolower(self::text($value));
                if (!in_array($value, ['true', 'false'], true)) {
                    $errors[] = 'مقدار فیلد «' . $field . '» باید true یا false باشد.';
                    continue;
                }
            } else {
                $errors[] = 'نوع مقدار فیلد «' . $field . '» در عملیات «' . $label . '» را انتخاب کنید.';
                continue;
            }
            $rows[] = ['field' => $field, 'source' => $source, 'value' => (string) $value];
        }
        $out['body'] = $rows;

        $idem = self::text($op['idempotency_header'] ?? '');
        if ($name !== 'create' || $idem === '') {
            $idem = '';
        } elseif (!preg_match('/^[A-Za-z0-9-]{1,64}$/D', $idem) || in_array(strtolower($idem), array_diff(self::FORBIDDEN_HEADERS, ['idempotency-key']), true)) {
            $errors[] = 'نام هدر تکرارناپذیری ساخت پرداخت معتبر نیست، مانند Idempotency-Key.';
            $idem = '';
        }
        $out['idempotency_header'] = $idem;
        if ($name === 'create') {
            $ttl = 0;
            if ($idem !== '') {
                $ttl = self::text($op['idempotency_ttl_hours'] ?? '') === '' ? 24 : self::int($op['idempotency_ttl_hours']);
                if ($ttl === null || $ttl < 0 || $ttl > 720) {
                    $errors[] = 'مدت اعتبار کلید تکرارناپذیری باید بین ۰ تا ۷۲۰ ساعت باشد. مقدار ۰ تلاش مجدد خودکار را غیرفعال می‌کند.';
                    $ttl = 0;
                }
            }
            $out['idempotency_ttl_hours'] = $ttl;
        }

        $responseKeys = $name === 'create' ? self::CREATE_RESPONSE : ($name === 'check' ? [] : self::STATUS_RESPONSE);
        $response = is_array($op['response'] ?? null) ? $op['response'] : [];
        $mapped = [];
        foreach ($responseKeys as $field => $fieldLabel) {
            $fieldPath = self::text($response[$field] ?? '');
            if ($fieldPath !== '' && !self::validField($fieldPath)) {
                $errors[] = 'مسیر پاسخ «' . $fieldLabel . '» در عملیات «' . $label . '» معتبر نیست؛ برای فیلد تودرتو از نقطه استفاده کنید.';
                $fieldPath = '';
            }
            $mapped[$field] = $fieldPath;
        }
        if ($name === 'create' && ($mapped['payment_id'] === '' || $mapped['checkout_url'] === '')) {
            $errors[] = 'در پاسخ ساخت پرداخت، مسیر شناسهٔ پرداخت و آدرس صفحهٔ پرداخت الزامی است.';
        }
        if ($name === 'status') {
            if ($mapped['status'] === '' || $mapped['amount'] === '') {
                $errors[] = 'در پاسخ استعلام، مسیر وضعیت و مبلغ الزامی است؛ بدون مبلغ، تأیید خودکار پرداخت ممکن نیست.';
            }
            if ($mapped['payment_id'] === '' && $mapped['merchant_ref'] === '') {
                $errors[] = 'در پاسخ استعلام، مسیر شناسهٔ پرداخت یا شناسهٔ سفارش را برای تطبیق هویت وارد کنید.';
            }
        }
        if ($name === 'verify' && $mapped['status'] === '') {
            $errors[] = 'در پاسخ تأیید نهایی، مسیر وضعیت الزامی است.';
        }
        if ($lookupPath !== '') {
            $listField = self::text($lookup['list_field'] ?? '');
            $idField = self::text($lookup['id_field'] ?? '');
            $statusField = self::text($lookup['status_field'] ?? '');
            if ($method !== 'GET' || !str_contains($path, '{transaction_id}')
                || !self::validPath($lookupPath, ['payment_id']) || !str_contains($lookupPath, '{payment_id}')
                || !self::validField($listField) || !self::validField($idField) || !self::validField($statusField)
                || $mapped['payment_id'] === '' || $mapped['currency'] === '' || $mapped['transaction_ref'] === '') {
                $errors[] = 'برای استعلام دومرحله‌ای، مسیر GET فهرست با شناسهٔ پرداخت، مسیر GET جزئیات با شناسهٔ تراکنش و نگاشت وضعیت، ارز و هر دو شناسه را وارد کنید.';
            }
            $out['lookup'] = ['path' => $lookupPath, 'list_field' => $listField, 'id_field' => $idField, 'status_field' => $statusField];
        }
        if ($name === 'status' || $name === 'verify') {
            $identity = $lookupPath !== '' || strpos($path, '{payment_id}') !== false || strpos($path, '{merchant_ref}') !== false;
            foreach ($rows as $row) {
                if ($row['source'] === 'var' && in_array($row['value'], ['payment_id', 'order_ref'], true)) {
                    $identity = true;
                }
            }
            if (!$identity) {
                $errors[] = 'عملیات «' . $label . '» باید شناسهٔ پرداخت یا شناسهٔ سفارش را در مسیر یا بدنه بفرستد.';
            }
        }
        $out['response'] = $mapped;
        return $out;
    }

    private static function webhook(array $wh, array &$errors): array
    {
        $enabled = self::flag($wh['enabled'] ?? false);
        $out = ['enabled' => $enabled];
        $scheme = self::text($wh['scheme'] ?? 'none');
        if (!isset(self::SIGNATURES[$scheme])) {
            $errors[] = 'روش امضای وب‌هوک پشتیبانی نمی‌شود.';
            $scheme = 'none';
        }
        $sigHeader = self::text($wh['signature_header'] ?? '');
        $prefix = self::text($wh['signature_prefix'] ?? '');
        $tsHeader = self::text($wh['timestamp_header'] ?? '');
        $tolerance = self::int($wh['tolerance'] ?? 300) ?? 300;
        if ($enabled && $scheme !== 'none' && !preg_match('/^[A-Za-z0-9-]{1,64}$/D', $sigHeader)) {
            $errors[] = 'نام هدر امضای وب‌هوک را وارد کنید، مانند X-Signature.';
        }
        if ($prefix !== '' && !preg_match('/^[A-Za-z0-9=_:\-]{1,16}$/D', $prefix)) {
            $errors[] = 'پیشوند امضا حداکثر ۱۶ نویسهٔ انگلیسی است، مانند sha256=.';
        }
        if ($enabled && $scheme === 'hmac_sha256_ts_hex' && !preg_match('/^[A-Za-z0-9-]{1,64}$/D', $tsHeader)) {
            $errors[] = 'برای امضای دارای زمان، نام هدر timestamp را وارد کنید.';
        }
        if ($tsHeader !== '' && !preg_match('/^[A-Za-z0-9-]{1,64}$/D', $tsHeader)) {
            $tsHeader = '';
        }
        if ($tolerance < 30 || $tolerance > 3600) {
            $errors[] = 'بازهٔ مجاز اختلاف زمان وب‌هوک باید بین ۳۰ تا ۳۶۰۰ ثانیه باشد.';
            $tolerance = 300;
        }
        $out += [
            'scheme' => $scheme,
            'signature_header' => $sigHeader,
            'signature_prefix' => $prefix,
            'timestamp_header' => $tsHeader,
            'tolerance' => $tolerance,
        ];
        $fields = [];
        foreach (self::WEBHOOK_FIELDS as $field => $label) {
            $path = self::text($wh[$field] ?? '');
            if ($path !== '' && !self::validField($path)) {
                $errors[] = 'مسیر «' . $label . '» در بدنهٔ وب‌هوک معتبر نیست.';
                $path = '';
            }
            $fields[$field] = $path;
        }
        if ($enabled && $fields['payment_id'] === '' && $fields['merchant_ref'] === '') {
            $errors[] = 'برای وب‌هوک، مسیر شناسهٔ پرداخت یا شناسهٔ سفارش را وارد کنید تا پرداخت شناخته شود.';
        }
        $events = [];
        foreach (self::listOf($wh['accepted_events'] ?? []) as $event) {
            if (!preg_match('/^[\x21-\x7e]{1,64}$/D', $event)) {
                $errors[] = 'نام رویداد «' . $event . '» معتبر نیست.';
                continue;
            }
            $events[$event] = $event;
        }
        if ($events !== [] && $fields['event_type'] === '') {
            $errors[] = 'برای فیلتر رویدادها، مسیر نوع رویداد را هم وارد کنید.';
        }
        return $out + $fields + ['accepted_events' => array_values($events)];
    }

    public static function parseImport(string $raw): array
    {
        if (strlen($raw) === 0 || strlen($raw) > self::MAX_IMPORT_BYTES) {
            return ['settings' => null, 'errors' => ['یک فایل JSON با حجم حداکثر ۶۴ کیلوبایت انتخاب کنید.']];
        }
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        $data = json_decode((string) $raw, true, 16);
        if (!is_array($data)) {
            return ['settings' => null, 'errors' => ['فایل JSON معتبر نیست. توضیح، Markdown یا کاما‌ی اضافه را از فایل حذف کنید.']];
        }
        $keys = array_keys($data);
        sort($keys);
        if ($keys !== ['format', 'settings', 'version'] || ($data['format'] ?? '') !== self::FORMAT || ($data['version'] ?? null) !== self::VERSION || !is_array($data['settings'])) {
            return ['settings' => null, 'errors' => ['فایل باید فقط کلیدهای format، version و settings را داشته باشد و قالب آن ' . self::FORMAT . ' نسخهٔ ۱ باشد. فایل پنل سفارشی API در این فرم قابل ورود نیست.']];
        }
        $settings = $data['settings'];
        $errors = [];
        foreach (array_keys($settings) as $settingKey) {
            if (!in_array((string) $settingKey, self::SETTINGS_KEYS, true)) {
                $errors[] = 'کلید «' . $settingKey . '» در قالب درگاه سفارشی پشتیبانی نمی‌شود.';
            }
        }
        foreach (self::secretPaths($settings) as $path) {
            $errors[] = 'فایل شامل فیلد محرمانهٔ «' . $path . '» است. کلید، رمز و امضا را فقط در فرم وارد کنید و از فایل حذف کنید.';
        }
        $result = self::check(array_intersect_key($settings, array_flip(self::SETTINGS_KEYS)));
        return ['settings' => $result['draft'], 'errors' => array_values(array_unique(array_merge($errors, $result['errors'])))];
    }

    public static function export(array $definition): array
    {
        $settings = array_intersect_key($definition, array_flip(self::SETTINGS_KEYS));
        foreach (self::secretPaths($settings) as $path) {
            self::unsetPath($settings, $path);
        }
        return ['format' => self::FORMAT, 'version' => self::VERSION, 'settings' => $settings];
    }

    public static function capabilities(array $definition): array
    {
        $list = ['ساخت پرداخت', 'استعلام وضعیت'];
        if (!empty($definition['operations']['verify']['enabled'])) {
            $list[] = 'تأیید نهایی';
        }
        if (!empty($definition['operations']['check']['enabled'])) {
            $list[] = 'تست اتصال';
        }
        if (!empty($definition['webhook']['enabled'])) {
            $list[] = ($definition['webhook']['scheme'] ?? 'none') === 'none' ? 'وب‌هوک بدون امضا' : 'وب‌هوک امضاشده';
        }
        if (!empty($definition['operations']['create']['idempotency_header'])) {
            $list[] = 'تکرارناپذیری ساخت';
        }
        return $list;
    }

    public static function canRecoverByReference(array $definition): bool
    {
        $status = $definition['operations']['status'] ?? [];
        if (!empty($status['lookup']) || (string) ($status['response']['merchant_ref'] ?? '') === '' || strpos((string) ($status['path'] ?? ''), '{payment_id}') !== false) {
            return false;
        }
        foreach ((array) ($status['body'] ?? []) as $row) {
            if (($row['source'] ?? '') === 'var' && ($row['value'] ?? '') === 'payment_id') {
                return false;
            }
        }
        return true;
    }

    public static function value(array $source, string $path, string $default = ''): string
    {
        $node = $source;
        foreach (explode('.', $path) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }
        if (is_bool($node)) {
            return $node ? '1' : '';
        }
        if (is_array($node)) {
            return implode(', ', array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $node));
        }
        return is_scalar($node) ? (string) $node : $default;
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{2,31}$/D', $key) === 1;
    }

    public static function validField(string $field): bool
    {
        return strlen($field) <= 200 && preg_match('/^[A-Za-z0-9_\-]{1,64}(?:\.[A-Za-z0-9_\-]{1,64}){0,7}$/D', $field) === 1;
    }

    public static function validPath(string $path, array $placeholders): bool
    {
        if ($path === '' || strlen($path) > 300 || $path[0] !== '/' || preg_match('~(?:^|/)\.{1,2}(?:/|$|\?)~', $path)) {
            return false;
        }
        $token = '(?:\{(?:' . ($placeholders === [] ? 'x^' : implode('|', $placeholders)) . ')\})';
        [$route, $query] = array_pad(explode('?', $path, 2), 2, null);
        if (!preg_match('#^/(?:(?:[A-Za-z0-9_\-.~]+|' . $token . ')(?:/(?:[A-Za-z0-9_\-.~]+|' . $token . '))*/?)?$#D', $route)) {
            return false;
        }
        if ($query === null) {
            return true;
        }
        foreach (explode('&', $query) as $pair) {
            if (!preg_match('#^([A-Za-z0-9_\-.]{1,64})=(?:[A-Za-z0-9_\-.~]{0,100}|' . $token . ')$#D', $pair, $m) || preg_match(self::SECRET_NAME, $m[1])) {
                return false;
            }
        }
        return true;
    }

    public static function overlaps(string $field, array $fields): bool
    {
        foreach ($fields as $other) {
            $other = (string) $other;
            if ($other === '') {
                continue;
            }
            if ($field === $other || strpos($field . '.', $other . '.') === 0 || strpos($other . '.', $field . '.') === 0) {
                return true;
            }
        }
        return false;
    }

    public static function looksSecret(string $field, string $value): bool
    {
        if (preg_match(self::SECRET_NAME, $field)) {
            return true;
        }
        if (stripos($value, 'bearer ') === 0 || preg_match('~://[^/\s]*@~', $value)) {
            return true;
        }
        if (preg_match('/[?&](?:access_token|token|api[_-]?key|key|password|secret|signature)=/i', $value)) {
            return true;
        }
        return strlen($value) >= 24 && preg_match('/^[A-Za-z0-9+\/=_\-.]+$/D', $value) === 1
            && preg_match('/[A-Za-z]/', $value) === 1 && preg_match('/[0-9]/', $value) === 1;
    }

    private static function secretPaths(array $settings, string $prefix = ''): array
    {
        $paths = [];
        foreach ($settings as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (!is_int($key) && preg_match(self::SECRET_NAME, (string) $key)
                && !in_array((string) $key, ['signature_header', 'signature_prefix'], true)) {
                $paths[] = $path;
                continue;
            }
            if (is_array($value)) {
                $paths = array_merge($paths, self::secretPaths($value, $path));
            }
        }
        return $paths;
    }

    private static function unsetPath(array &$data, string $path): void
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $node = &$data;
        foreach ($parts as $part) {
            if (!isset($node[$part]) || !is_array($node[$part])) {
                return;
            }
            $node = &$node[$part];
        }
        unset($node[$last]);
    }

    private static function rows($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $rows = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    public static function listOf($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\r\n,]+/', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return array_values(array_unique($out));
    }

    public static function flag($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string) (is_scalar($value) ? $value : ''))), ['1', 'on', 'true', 'yes'], true);
    }

    public static function int($value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $value = trim(strtr($value, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', ',' => '', '٬' => '']));
            if (preg_match('/^-?[0-9]{1,15}$/D', $value)) {
                return (int) $value;
            }
        }
        return null;
    }

    private static function text($value): string
    {
        return is_scalar($value) && !is_bool($value) ? trim((string) $value) : '';
    }
}
