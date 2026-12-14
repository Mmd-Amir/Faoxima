<?php

namespace Faoxima\Services\Panels\Drivers;

use InvalidArgumentException;
use PDO;

final class CustomPanelApi
{
    public const MARKER = '__faoxima_custom_api_v1';
    public const FAOXIMA_USERNAME_PREFIX = 'fx-';
    public const UNDERSCORE_USERNAME_PREFIX = 'fxu-';
    private const WIREGUARD_SAMPLE_DELIVERY = [
        'method'=>'GET', 'path'=>'/api/wg/user/{id}/configs', 'field'=>'endpoints', 'item_field'=>'id',
        'download_path'=>'/api/wg/user/{id}/config?host={item}', 'download_field'=>'', 'filename_field'=>'file',
    ];
    public const ROUTES = [
        'health' => ['GET'],
        'create' => ['PUT', 'POST'],
        'read' => ['GET'],
        'configs' => ['GET'],
        'renew' => ['PATCH', 'PUT'],
        'delete' => ['DELETE'],
    ];
    public const INPUTS = ['id', 'label', 'plan_id', 'quota_bytes', 'expires_at'];
    public const OUTPUTS = ['id', 'status', 'used_bytes', 'quota_bytes', 'expires_at'];
    public const ACTIONS = [
        'set_enabled' => ['title' => 'فعال و غیرفعال‌کردن سرویس', 'methods' => ['PATCH', 'PUT', 'POST']],
        'reset_usage' => ['title' => 'صفر کردن مصرف', 'methods' => ['POST', 'PATCH']],
        'rotate_configs' => ['title' => 'ساخت دوبارهٔ لینک و کانفیگ', 'methods' => ['POST', 'PATCH']],
        'reset_registered_ips' => ['title' => 'پاک‌کردن IPهای ثبت‌شدهٔ سرویس', 'methods' => ['POST', 'DELETE', 'PATCH']],
    ];
    public const CREATE_OPTIONS = [
        'ip_limit' => 'سقف IP',
        'device_limit' => 'سقف دستگاه',
        'on_hold' => 'شروع اعتبار پس از اولین اتصال',
        'speed_limit' => 'سقف سرعت مشترک',
        'upload_speed' => 'سقف سرعت آپلود',
        'download_speed' => 'سقف سرعت دانلود',
    ];
    public const DELIVERY = [
        'subscription' => 'لینک اشتراک HTTPS',
        'link' => 'لینک کانفیگ',
        'wireguard' => 'فایل WireGuard',
        'openvpn' => 'فایل OpenVPN',
    ];
    public const HEALTH_FIELDS = [
        'name' => 'نام پنل',
        'version' => 'نسخهٔ پنل',
        'cpu_percent' => 'مصرف CPU (درصد)',
        'ram_percent' => 'مصرف RAM (درصد)',
        'ram_used_mb' => 'RAM مصرف‌شده (MB)',
        'ram_total_mb' => 'کل RAM (MB)',
    ];

    public static function ensureSchema(PDO $pdo): void
    {
        try {
            $pdo->query('SELECT code_panel, profile FROM panel_custom_api LIMIT 0');
        } catch (\PDOException $exception) {
            if ($exception->getCode() !== '42S02') {
                throw $exception;
            }
            $pdo->exec('CREATE TABLE IF NOT EXISTS panel_custom_api (
            code_panel VARCHAR(100) NOT NULL PRIMARY KEY,
            profile MEDIUMTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        }
        CustomPanelIdentity::ensureSchema($pdo);
    }

    public static function profile(PDO $pdo, string $code, bool $forUpdate = false): ?array
    {
        $stmt = $pdo->prepare('SELECT profile FROM panel_custom_api WHERE code_panel = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([$code]);
        $raw = $stmt->fetchColumn();
        return is_string($raw) ? json_decode($raw, true, 24, JSON_THROW_ON_ERROR) : null;
    }

    public static function preservePlanIds(array $profile, array $old): array
    {
        $samplePlans = $old['sampleWireguardPlans'] ?? [];
        if ($samplePlans !== []) {
            if (isset($samplePlans[$profile['plan']]) || !self::supportsWireguardSamples($profile)) {
                throw new InvalidArgumentException('برای این پنل پلن کاربر نمونه ثبت شده است. شناسهٔ پیش‌فرض را جدا نگه دارید و مسیر ساخت وایرگارد را حفظ کنید.');
            }
            $profile['sampleWireguardPlans'] = $samplePlans;
        }
        $aliases = array_values(array_filter(
            array_unique([$old['plan'], ...($old['planAliases'] ?? [])]),
            static fn ($id) => $id !== $profile['plan'] && Connector::validPlanId($id)
        ));
        if (count($aliases) + count($samplePlans) > 99) {
            throw new InvalidArgumentException('تعداد شناسه‌های قبلی این پلن به سقف مجاز رسیده است.');
        }
        $profile['planAliases'] = $aliases;
        // The local plan ID can change independently of the plan identifier sent to the provider.
        if (($old['input']['plan_id'] ?? '') !== '' && $profile['input']['plan_id'] === $old['input']['plan_id']) {
            $profile['upstreamPlan'] = $old['upstreamPlan'] ?? $old['plan'];
        }
        return $profile;
    }

    public static function supportsWireguardSamples(array $profile): bool
    {
        return !isset($profile['identity'])
            && ($profile['routes']['create']['method'] ?? '') === 'POST'
            && ($profile['routes']['create']['path'] ?? '') === '/api/user'
            && ($profile['input']['id'] ?? '') === 'username'
            && isset(self::deliveries($profile)['wireguard'])
            && !CustomPanelPayload::overlaps('wg_hosts', array_values($profile['input']))
            && !CustomPanelPayload::overlaps('wg_hosts', array_column($profile['createOptions'] ?? [], 'field'))
            && !CustomPanelPayload::overlaps('wg_hosts', array_column($profile['createOptions'] ?? [], 'state_field'));
    }

    public static function wireguardSampleHosts(array $panel, array $profile, string $username): array
    {
        if (!self::supportsWireguardSamples($profile) || CustomPanelIdentity::safeId($username) === null) {
            throw new InvalidArgumentException('نام کاربر نمونه و مسیر ساخت وایرگارد را بررسی کنید.');
        }
        $profile['routes']['sample_wireguard_hosts'] = ['method'=>'GET', 'path'=>'/api/wg/users/{id}/hosts'];
        $response = self::dispatch($panel, $profile, 'GET', 'sample-wireguard-hosts/' . $username, null, '');
        if ($response['http'] !== 200) {
            throw new InvalidArgumentException('خواندن لوکیشن‌های کاربر نمونه تأیید نشد. نام کاربر و دسترسی نماینده را بررسی کنید.');
        }
        $data = json_decode($response['body'], true);
        $available = is_array($data['available'] ?? null) ? array_column($data['available'], 'id') : [];
        $selected = $data['selected'] ?? null;
        if (!is_array($selected) || !array_is_list($selected) || $selected === [] || count($selected) > 16) {
            throw new InvalidArgumentException('کاربر نمونه باید از ۱ تا ۱۶ لوکیشن ذخیره‌شده داشته باشد.');
        }
        $allowed = array_map('strval', array_filter($available, 'is_scalar'));
        $hosts = [];
        foreach ($selected as $value) {
            $id = self::bytes($value);
            if (!is_int($id) || $id < 1 || !in_array((string)$id, $allowed, true)) {
                throw new InvalidArgumentException('یکی از لوکیشن‌های انتخابی کاربر نمونه در تعرفهٔ فعلی در دسترس نیست.');
            }
            $hosts[$id] = $id;
        }
        return array_values($hosts);
    }

    public static function validate(array $params): array
    {
        $routes = $input = $output = $status = [];
        foreach (self::ROUTES as $name => $methods) {
            $method = (string)($params['method'][$name] ?? $methods[0]);
            $path = trim((string)($params['path'][$name] ?? ''));
            if ($name === 'configs' && ($path === '' || isset($params['delivery']))) {
                $routes[$name] = $routes['read'];
                continue;
            }
            $dummy = str_replace('{id}', 'test-id', $path);
            if (!in_array($method, $methods, true) || !self::validPath($dummy)
                || ($name !== 'health' && $name !== 'create' && !str_contains($path, '{id}'))
                || ($name === 'health' && str_contains($path, '{id}'))) {
                throw new InvalidArgumentException('مسیر یا متد «' . $name . '» معتبر نیست. برای عملیات سرویس از شناسهٔ {id} استفاده کنید.');
            }
            $routes[$name] = ['method' => $method, 'path' => $path];
        }
        $identity = null;
        $localIdFormat = (string)($params['local_id_format'] ?? 'uuid');
        if (!in_array($localIdFormat, ['uuid', 'hex32', 'underscore32'], true)) {
            throw new InvalidArgumentException('قالب شناسهٔ ارسالی معتبر نیست.');
        }
        if (($params['identity_mode'] ?? '') === 'upstream') {
            $field = trim((string)($params['create_id_field'] ?? ''));
            $reference = trim((string)($params['read_reference_field'] ?? ''));
            $retention = filter_var($params['idempotency_retention'] ?? '', FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 60, 'max_range' => 2592000]]);
            if ($routes['create']['method'] !== 'POST' || str_contains($routes['create']['path'], '{id}')
                || !self::validField($field) || ($reference !== '' && !self::validField($reference))
                || $retention === false || empty($params['upstream_replay_confirm'])) {
                throw new InvalidArgumentException('شناسهٔ تولیدشده توسط پنل به POST ساخت، فیلد شناسهٔ پاسخ و تأیید بازپخش پاسخ با همان Idempotency-Key نیاز دارد.');
            }
            $identity = ['field'=>$field, 'reference'=>$reference, 'retention'=>$retention];
        }
        foreach (self::INPUTS as $field) {
            $value = trim((string)($params['input'][$field] ?? ''));
            $optional = in_array($field, ['label', 'plan_id'], true)
                || ($field === 'id' && ($identity !== null && $identity['reference'] === '' || str_contains($routes['create']['path'], '{id}')));
            if ((!$optional || $value !== '') && !CustomPanelPayload::validField($value)) {
                throw new InvalidArgumentException('نام فیلد درخواست «' . $field . '» را وارد کنید.');
            }
            if ($value !== '' && CustomPanelPayload::overlaps($value, $input)) {
                throw new InvalidArgumentException('هر فیلد درخواست باید نام جداگانه داشته باشد.');
            }
            $input[$field] = $value;
        }
        foreach (self::OUTPUTS as $field) {
            $value = trim((string)($params['output'][$field] ?? ''));
            if (!self::validField($value)) {
                throw new InvalidArgumentException('مسیر فیلد پاسخ «' . $field . '» معتبر نیست.');
            }
            $output[$field] = $value;
        }
        foreach (['active', 'disabled', 'expired', 'limited'] as $name) {
            $value = trim((string)($params['status'][$name] ?? $name));
            if ($value === '' || strlen($value) > 40 || in_array($value, $status, true)) {
                throw new InvalidArgumentException('مقادیر وضعیت پاسخ باید مشخص و متفاوت باشند.');
            }
            $status[$name] = $value;
        }
        $plan = trim((string)($params['plan'] ?? ''));
        $auth = (string)($params['auth'] ?? '');
        $kind = (string)($params['kind'] ?? '');
        $field = trim((string)($params['config_field'] ?? ''));
        $format = (string)($params['time_format'] ?? '');
        if (!Connector::validPlanId($plan) || !in_array($auth, ['bearer', 'x-api-key', 'login'], true)
            || !in_array($format, ['iso', 'unix'], true)) {
            throw new InvalidArgumentException('پلن، احراز هویت و قالب زمان را بررسی کنید.');
        }
        if (empty($params['contract_confirm'])) {
            throw new InvalidArgumentException('پشتیبانی پنل از روش شناسه، تمدید با مقادیر مطلق و تلاش مجدد را تأیید کنید.');
        }
        $login = $auth === 'login' ? self::validateLogin((array)($params['login'] ?? [])) : null;
        $delivery = [];
        foreach (self::DELIVERY as $type => $label) {
            $item = $params['delivery'][$type] ?? [];
            if (!isset($params['delivery']) && $type === $kind) {
                $item = ['enabled' => true, 'field' => $field, 'path' => $routes['configs'] === $routes['read'] ? '' : $routes['configs']['path']];
            }
            if (empty($item['enabled'])) {
                continue;
            }
            $path = trim((string)($item['path'] ?? ''));
            $source = trim((string)($item['field'] ?? ''));
            if (!empty($item['multiple'])) {
                $delivery[$type] = self::validateFileList($type, $item);
                continue;
            }
            if (($path !== '' && (!str_contains($path, '{id}') || !self::validPath(str_replace('{id}', 'test-id', $path))))
                || ($source !== '' && !self::validField($source))
                || ($source === '' && ($path === '' || !in_array($type, ['wireguard','openvpn'], true)))) {
                throw new InvalidArgumentException('مسیر دریافت یا نام فیلد پاسخ «' . $label . '» معتبر نیست.');
            }
            $delivery[$type] = ['method' => 'GET', 'path' => $path, 'field' => $source];
        }
        if ($delivery === []) {
            throw new InvalidArgumentException('دست‌کم یکی از روش‌های تحویل را فعال کنید.');
        }
        $subscriptionOrigin = trim((string)($params['subscription_origin'] ?? ''));
        if ($subscriptionOrigin !== '' && self::origin($subscriptionOrigin) === null) {
            throw new InvalidArgumentException('آدرس عمومی اشتراک را به‌صورت دامنهٔ HTTPS وارد کنید، مثل https://sub.example.org.');
        }
        if (isset($delivery['subscription'])) {
            $delivery['subscription']['origin'] = self::origin($subscriptionOrigin) ?? '';
            $delivery['subscription']['sample_enabled'] = !empty($params['sample_subscription']);
        }
        $actions = $createOptions = [];
        $used = array_values($input);
        foreach (self::CREATE_OPTIONS as $name => $label) {
            $item = $params['create_options'][$name] ?? [];
            if (empty($item['enabled'])) {
                continue;
            }
            $destination = trim((string)($item['field'] ?? ''));
            $checkField = trim((string)($item['check_field'] ?? ''));
            if (!CustomPanelPayload::validField($destination) || CustomPanelPayload::overlaps($destination, $used)
                || !self::validField($checkField)) {
                throw new InvalidArgumentException('برای «' . $label . '» نام فیلد درخواست و مسیر تأیید در استعلام را وارد کنید.');
            }
            $used[] = $destination;
            $option = ['field'=>$destination, 'check_field'=>$checkField];
            if ($name === 'on_hold') {
                $stateField = trim((string)($item['state_field'] ?? ''));
                $stateValue = trim((string)($item['state_value'] ?? ''));
                if (!CustomPanelPayload::validField($stateField) || CustomPanelPayload::overlaps($stateField, $used)
                    || $stateValue === '' || strlen($stateValue) > 40 || in_array($stateValue, $status, true)) {
                    throw new InvalidArgumentException('فیلد و مقدار وضعیت شروع پس از اولین اتصال را مشخص کنید.');
                }
                $used[] = $stateField;
                $status['on_hold'] = $stateValue;
                $option += ['state_field'=>$stateField, 'state_value'=>$stateValue];
            } elseif (in_array($name, ['speed_limit','upload_speed','download_speed'], true)) {
                $limit = filter_var($item['limit'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                $unit = trim((string)($item['unit'] ?? ''));
                if ($limit === false || !in_array($unit, ['bps','kbps','Mbps','bytes/s'], true)) {
                    throw new InvalidArgumentException('مقدار صحیح و واحد سرعت را طبق مستندات پنل وارد کنید.');
                }
                $option += ['limit'=>$limit, 'unit'=>$unit];
            }
            $createOptions[$name] = $option;
        }
        if (isset($createOptions['speed_limit']) && (isset($createOptions['upload_speed']) || isset($createOptions['download_speed']))) {
            throw new InvalidArgumentException('سقف مشترک سرعت یا سقف‌های جداگانه را انتخاب کنید.');
        }
        foreach (self::ACTIONS as $name => $definition) {
            $item = $params['actions'][$name] ?? [];
            if (empty($item['enabled'])) {
                continue;
            }
            $path = trim((string)($item['path'] ?? ''));
            $method = (string)($item['method'] ?? '');
            $enabledField = trim((string)($item['enabled_field'] ?? ''));
            if (!in_array($method, $definition['methods'], true) || !str_contains($path, '{id}')
                || !self::validPath(str_replace('{id}', 'test-id', $path))
                || ($method === 'DELETE' && $path === $routes['delete']['path'])
                || ($name === 'set_enabled' && !CustomPanelPayload::validField($enabledField))
                || ($name !== 'set_enabled' && empty($item['replay_safe']))) {
                throw new InvalidArgumentException('مسیر، متد یا تأیید تکرار امن «' . $definition['title'] . '» را بررسی کنید.');
            }
            $actions[$name] = ['path'=>$path, 'method'=>$method, 'enabled_field'=>$enabledField];
        }
        $healthFields = [];
        foreach (self::HEALTH_FIELDS as $name => $label) {
            $path = trim((string)($params['health_fields'][$name] ?? ''));
            if ($path !== '') {
                if (!self::validField($path)) {
                    throw new InvalidArgumentException('مسیر پاسخ «' . $label . '» معتبر نیست.');
                }
                $healthFields[$name] = $path;
            }
        }
        $otherFeatures = trim((string)($params['other_features'] ?? ''));
        if (strlen($otherFeatures) > 4000 || !preg_match('/^.{0,1000}$/usD', $otherFeatures)) {
            throw new InvalidArgumentException('یادداشت قابلیت‌های اختصاصی حداکثر ۱۰۰۰ نویسه است.');
        }
        $constants = [
            'create' => CustomPanelPayload::constants((string)($params['create_json'] ?? ''), array_filter($used)),
            'renew' => CustomPanelPayload::constants((string)($params['renew_json'] ?? ''), [$input['quota_bytes'], $input['expires_at']]),
        ];
        $debug = !empty($params['debug']);
        $normalizeUsername = $identity === null && !empty($params['normalize_username']);
        return compact('routes', 'input', 'output', 'status', 'plan', 'auth', 'kind', 'field', 'format', 'delivery', 'createOptions', 'actions', 'healthFields', 'otherFeatures', 'constants', 'identity', 'login', 'debug', 'localIdFormat', 'normalizeUsername');
    }

    public static function underscoreUsername(string $username): string
    {
        $name = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($username)), '_');
        if (strlen($name) >= 3 && strlen($name) <= 32) {
            return $name;
        }
        $stem = rtrim(substr($name, 0, 23), '_');
        return ($stem === '' ? 'fx' : $stem) . '_' . substr(hash('sha256', $username), 0, 8);
    }

    private static function validateLogin(array $input): array
    {
        $login = [];
        foreach (['path','username','user_field','password_field','token_field','expires_field','refresh_path','refresh_input','refresh_token_field','encoding'] as $name) {
            $login[$name] = trim((string)($input[$name] ?? ''));
        }
        if (!self::validPath($login['path']) || !CustomPanelToken::validCredential($login['username'])
            || !in_array($login['encoding'], ['json','form'], true)
            || !self::validField($login['token_field']) || ($login['expires_field'] !== '' && !self::validField($login['expires_field']))) {
            throw new InvalidArgumentException('مسیر ورود، نام کاربری، نوع بدنه و فیلدهای توکن را بررسی کنید.');
        }
        $fields = [$login['user_field'], $login['password_field']];
        if ($login['refresh_path'] !== '') {
            if (!self::validPath($login['refresh_path']) || !self::validField($login['refresh_token_field'])) {
                throw new InvalidArgumentException('مسیر تمدید و فیلد توکن تمدید را بررسی کنید.');
            }
            $fields[] = $login['refresh_input'];
        }
        foreach ($fields as $field) {
            if (!CustomPanelPayload::validField($field) || ($login['encoding'] === 'form' && str_contains($field, '.'))) {
                throw new InvalidArgumentException('نام فیلدهای ورودی ورود یا تمدید معتبر نیست.');
            }
        }
        if (CustomPanelPayload::overlaps($login['user_field'], [$login['password_field']])) {
            throw new InvalidArgumentException('فیلد نام کاربری و رمز عبور باید جدا باشند.');
        }
        $login['constants'] = CustomPanelPayload::constants((string)($input['constants'] ?? ''), array_slice($fields, 0, 2));
        $login['refresh_constants'] = CustomPanelPayload::constants((string)($input['refresh_constants'] ?? ''), array_slice($fields, 2));
        if ($login['encoding'] === 'form') {
            foreach ([$login['constants'], $login['refresh_constants']] as $json) {
                foreach ($json === null ? [] : json_decode($json, true) as $value) {
                    if (!is_scalar($value)) {
                        throw new InvalidArgumentException('در بدنهٔ فرم ورود، مقادیر ثابت باید ساده باشند.');
                    }
                }
            }
        }
        return $login;
    }

    private static function validateFileList(string $type, array $input): array
    {
        $path = trim((string)($input['list_path'] ?? ''));
        $field = trim((string)($input['list_field'] ?? ''));
        $item = trim((string)($input['item_field'] ?? ''));
        $download = trim((string)($input['download_path'] ?? ''));
        $content = trim((string)($input['download_field'] ?? ''));
        $filename = trim((string)($input['filename_field'] ?? ''));
        if (!in_array($type, ['wireguard','openvpn'], true)
            || !str_contains($path, '{id}') || !self::validPath(str_replace('{id}', 'test-id', $path))
            || !str_contains($download, '{item}') || !self::validDownloadPath(strtr($download, ['{id}'=>'test-id','{item}'=>'test-item']))
            || array_filter([$field, $item, $content, $filename], static fn ($value) => $value !== '' && !self::validField($value))) {
            throw new InvalidArgumentException('برای دریافت چند فایل، مسیر فهرست دارای {id} و مسیر دانلود دارای {item} را بررسی کنید.');
        }
        return ['method'=>'GET','path'=>$path,'field'=>$field,'item_field'=>$item,
            'download_path'=>$download,'download_field'=>$content,'filename_field'=>$filename];
    }

    public static function deliveries(array $profile): array
    {
        return $profile['delivery'] ?? [
            $profile['kind'] => $profile['routes']['configs'] + ['field'=>$profile['field']],
        ];
    }

    public static function canDeferFileDownloads(array $profile, string $plan): bool
    {
        $delivery = self::deliveries($profile);
        $subscription = $delivery['subscription'] ?? null;
        if (isset($profile['sampleWireguardPlans'][$plan]) && empty($subscription['sample_enabled'])) {
            return true;
        }
        return array_diff(array_keys($delivery), ['subscription', 'wireguard', 'openvpn']) === []
            && (isset($delivery['wireguard']) || isset($delivery['openvpn']))
            && ($subscription === null || $subscription['path'] === '' || $subscription['path'] === $profile['routes']['read']['path']);
    }

    private static function subscriptionUrl(mixed $value, array $delivery, array $profile): string
    {
        if (!is_string($value) || ($url = trim($value)) === '' || preg_match('~[\x00-\x20\x7f\\\\]~', $url)) {
            return '';
        }
        $origin = $delivery['origin'] ?? '';
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $url = ($origin ?: ($profile['apiOrigin'] ?? '')) . $url;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        if ($origin !== '') {
            $url = $origin . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '')
                . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
        }
        return $url;
    }

    private static function capabilities(array $profile): array
    {
        return [...Connector::REQUIRED, 'plans',
            ...array_intersect(['ip_limit','device_limit','on_hold'], array_keys($profile['createOptions'] ?? [])),
            ...array_intersect(['set_enabled','reset_usage','rotate_configs'], array_keys($profile['actions'] ?? []))];
    }

    public static function origin(string $url): ?string
    {
        $url = trim($url);
        return preg_match('~^https://([a-z0-9](?:[a-z0-9.-]{0,250}[a-z0-9])?)(?::([0-9]{1,5}))?/?$~iD', $url, $parts)
            && (filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/iD', $parts[1]))
            && (!isset($parts[2]) || (int)$parts[2] <= 65535 && (int)$parts[2] > 0)
            ? strtolower(rtrim($url, '/')) : null;
    }

    private static function validPath(string $path): bool
    {
        return strlen($path) <= 400 && preg_match('~^/(?:[A-Za-z0-9_\-.]+/)*[A-Za-z0-9_\-.]+/?$~D', $path) === 1
            && !preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path);
    }

    private static function validDownloadPath(string $path): bool
    {
        [$route, $query] = array_pad(explode('?', $path, 2), 2, null);
        return self::validPath($route) && strlen($path) <= 500 && ($query === null
            || preg_match('/^[A-Za-z0-9_-]+=[A-Za-z0-9_.-]+(?:&[A-Za-z0-9_-]+=[A-Za-z0-9_.-]+){0,7}$/D', $query) === 1);
    }

    private static function validField(string $field): bool
    {
        return strlen($field) <= 160 && preg_match('/^[A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)*$/D', $field) === 1;
    }

    public static function keyValid(string $key): bool
    {
        return strlen($key) > 0 && strlen($key) <= 500 && preg_match('/^[\x21-\x7e]+$/D', $key) === 1;
    }

    private static function response(int $http, ?array $value = null, int $retry = 0): array
    {
        return ['http' => $http, 'body' => $value === null ? '' : json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'transport' => 'ok', 'error' => '', 'retry_after' => $retry];
    }

    private static function error(int $http, string $code, int $retry = 0, string $diagnostic = ''): array
    {
        return self::response($http, ['error' => ['code' => $code]], $retry) + ['diagnostic' => $diagnostic ?: $code];
    }

    public static function testCreate(array $panel, array $profile, string $username): array
    {
        return self::dispatch($panel, $profile, 'PUT', 'services/' . Connector::uuid4(), [
            'plan_id' => $profile['plan'],
            'label' => $username,
            'quota_bytes' => 10485760,
            'expires_at' => Connector::isoFromTs(time() + 3600),
        ], 'test-' . bin2hex(random_bytes(16)), testUsername: $username);
    }

    public static function dispatch(array $panel, array $profile, string $method, string $path, ?array $payload, string $key, ?PDO $pdo = null, ?string $testUsername = null): array
    {
        $profile['apiOrigin'] = self::origin((string)($panel['url_panel'] ?? '')) ?? '';
        $target = null;
        $deadline = microtime(true) + 18;
        $trace = !empty($profile['debug']) ? bin2hex(random_bytes(6)) : '';
        $send = static function (string $method, string $path, ?string $header, ?array $body, string $idem, string $encoding = 'json') use ($panel, $profile, &$target, $deadline, $trace): array {
            $target ??= self::resolveTarget((string)($panel['url_panel'] ?? ''));
            $result = self::send($target, $method, $path, $header, $body, $idem, $encoding, $deadline);
            if ($trace !== '' && $header === null && ($result['status'] < 200 || $result['status'] >= 300 || !is_array($result['json']))) {
                $stage = $path === ($profile['login']['refresh_path'] ?? '') ? 'refresh_token' : 'login';
                CustomPanelDiagnostics::write($panel, $trace, $stage, $result['status'], $result['diagnostic'] ?? 'auth_endpoint_error', $result['curl_error'] ?? 0);
            }
            return $result;
        };
        $usesUnderscoreUsername = str_starts_with($path, 'services/' . self::UNDERSCORE_USERNAME_PREFIX);
        $usesFaoximaUsername = $usesUnderscoreUsername || str_starts_with($path, 'services/' . self::FAOXIMA_USERNAME_PREFIX);
        $call = static function (string $operation, string $id = '', ?array $body = null, string $idem = '', string $item = '') use ($panel, $profile, $send, $trace, $testUsername, $usesFaoximaUsername, $usesUnderscoreUsername): array {
            $result = self::call($panel, $profile, $operation, $id, $body, $idem, $item, $send);
            $status = $result['status'];
            if ($trace !== '' && ($status < 200 || $status >= 300 || $status === 202)
                && !($status === 404 && $operation === 'read')) {
                $shape = $operation === 'create' && !isset($profile['identity'])
                    ? CustomPanelDiagnostics::createShape($id, $body) : [];
                if ($shape !== []) {
                    $shape['configured_id_format'] = match (true) {
                        $testUsername !== null => 'manual_test',
                        $usesUnderscoreUsername => 'faoxima_underscore_username',
                        $usesFaoximaUsername => 'faoxima_username',
                        default => $profile['localIdFormat'] ?? 'uuid',
                    };
                }
                $stage = $operation === 'create' && $testUsername !== null ? 'create_test' : $operation;
                CustomPanelDiagnostics::write($panel, $trace, $stage, $status, $result['diagnostic'] ?? 'upstream_http',
                    $result['curl_error'] ?? 0, $shape, CustomPanelDiagnostics::summarizeUpstreamError($result));
            }
            return $result;
        };
        $identity = isset($profile['identity']) && $pdo !== null && !empty($panel['code_panel'])
            ? new CustomPanelIdentity($pdo, (string)$panel['code_panel'], $profile['identity']['retention']) : null;
        $stage = match (true) {
            $path === 'health' => 'health',
            $path === 'plans' => 'plans',
            str_ends_with($path, '/configs') => 'configs',
            $method === 'PUT' => $testUsername === null ? 'create' : 'create_test',
            $method === 'PATCH' => 'update',
            $method === 'DELETE' => 'delete',
            default => 'read',
        };
        try {
            $localUsername = null;
            $servicePlan = null;
            if ($pdo !== null && ($usesFaoximaUsername || (str_ends_with($path, '/configs') && !empty($profile['sampleWireguardPlans'])))) {
                $serviceId = explode('/', $path, 3)[1];
                $stmt = $pdo->prepare('SELECT username, plan_id FROM panel_connector_services WHERE code_panel = ? AND service_id = ?');
                $stmt->execute([(string)($panel['code_panel'] ?? ''), $serviceId]);
                $mapping = $stmt->fetch(PDO::FETCH_ASSOC);
                $localUsername = CustomPanelIdentity::safeId($mapping['username'] ?? null);
                $servicePlan = $mapping['plan_id'] ?? null;
            }
            $result = self::translate($profile, $method, $path, $payload, $key, $call, $identity, $testUsername, $localUsername, $servicePlan);
        } catch (\Throwable $error) {
            if ($trace !== '') {
                CustomPanelDiagnostics::write($panel, $trace, $stage, 0, 'internal_exception');
            }
            throw $error;
        }
        if ($trace !== '' && isset($result['diagnostic']) && ($result['http'] !== 404 || $stage !== 'read')) {
            CustomPanelDiagnostics::write($panel, $trace, $stage, $result['http'], $result['diagnostic']);
        }
        return $result;
    }

    public static function translate(array $profile, string $method, string $path, ?array $payload, string $key, callable $call, ?CustomPanelIdentity $identity = null, ?string $testUsername = null, ?string $localUsername = null, ?string $servicePlan = null): array
    {
        if ($method === 'GET' && isset($profile['routes']['sample_wireguard_hosts']) && str_starts_with($path, 'sample-wireguard-hosts/')) {
            $username = CustomPanelIdentity::safeId(substr($path, strlen('sample-wireguard-hosts/')));
            if ($username === null) {
                return self::error(422, 'validation_failed');
            }
            $result = $call('sample_wireguard_hosts', $username);
            return $result['status'] === 200 && is_array($result['json'])
                ? self::response(200, array_intersect_key($result['json'], ['available'=>true, 'selected'=>true]))
                : self::upstreamError($result);
        }
        if ($method === 'GET' && $path === 'health') {
            $result = $call('health');
            if ($result['status'] !== 200 || !is_array($result['json'])) {
                return self::upstreamError($result);
            }
            $kinds = array_map(static fn ($kind) => in_array($kind, ['subscription','link'], true) ? $kind : 'file', array_keys(self::deliveries($profile)));
            $info = $metrics = [];
            foreach ($profile['healthFields'] ?? [] as $field => $path) {
                $value = CustomPanelPayload::value($result['json'], $path);
                if (in_array($field, ['name','version'], true)) {
                    if (is_scalar($value)) {
                        $info[$field] = Connector::safeText($value, 60);
                    }
                } elseif (is_numeric($value) && (float)$value >= 0
                    && (float)$value <= (str_ends_with($field, '_percent') ? 100 : 1000000000)) {
                    $metrics[$field] = round((float)$value, 2);
                }
            }
            return self::response(200, ['version' => '1', 'status' => 'ok', 'upstream' => ['reachable' => true],
                'capabilities' => self::capabilities($profile), 'config_kinds' => array_values(array_unique($kinds)),
                'panel' => $info + ['name' => 'Custom API'], 'metrics' => $metrics, 'limits' => ['max_configs' => 32, 'max_file_bytes' => 1048576]]);
        }
        if ($method === 'GET' && $path === 'plans') {
            $protocols = array_values(array_intersect(['wireguard','openvpn'], array_keys(self::deliveries($profile))));
            $samples = $profile['sampleWireguardPlans'] ?? [];
            $ids = [$profile['plan'], ...($profile['planAliases'] ?? []), ...array_map('strval', array_keys($samples))];
            return self::response(200, ['plans' => array_map(static fn ($id) => [
                'id' => $id, 'name' => $samples[$id]['name'] ?? $id,
                'protocols' => isset($samples[$id]) ? ['wireguard'] : ($protocols ?: ['other']),
            ], $ids)]);
        }
        $prefix = preg_quote(self::FAOXIMA_USERNAME_PREFIX, '~') . '|' . preg_quote(self::UNDERSCORE_USERNAME_PREFIX, '~');
        if (!preg_match('~^services/((?:' . $prefix . ')?[a-f0-9-]{36})(/configs)?$~D', $path, $match)) {
            return self::error(422, 'unsupported_capability');
        }
        $id = $match[1];
        $effectivePlan = $servicePlan ?? ($payload['plan_id'] ?? null);
        if (isset($profile['sampleWireguardPlans'][$effectivePlan])) {
            $profile['servicePlan'] = $effectivePlan;
        }
        $assigned = isset($profile['identity']);
        $usesUnderscoreUsername = str_starts_with($id, self::UNDERSCORE_USERNAME_PREFIX);
        $usesFaoximaUsername = $usesUnderscoreUsername || str_starts_with($id, self::FAOXIMA_USERNAME_PREFIX);
        if ($usesFaoximaUsername && ($assigned || CustomPanelIdentity::safeId($localUsername) === null)) {
            return self::error(503, 'upstream_unavailable', 0, 'faoxima_username_mapping_missing');
        }
        $create = $method === 'PUT' && !isset($match[2]);
        if ($testUsername !== null && (!$create || $assigned || !preg_match('/^[A-Za-z0-9_]{3,32}$/D', $testUsername))) {
            return self::error(422, 'invalid_test_username');
        }
        if ($assigned && $identity === null) {
            return self::error(503, 'upstream_unavailable');
        }
        $mapping = $identity?->find($id);
        $remote = $assigned ? ($mapping['remote_id'] ?? null)
            : ($testUsername ?? match (true) {
                $usesUnderscoreUsername => self::underscoreUsername($localUsername),
                $usesFaoximaUsername => $localUsername,
                default => self::localRemoteId($profile, $id),
            });
        if ($remote === null && !$create) {
            if ($mapping !== null) {
                return self::error(503, 'operation_pending', 10);
            }
            return $method === 'DELETE' && $key !== '' ? self::response(204) : self::error(404, 'service_not_found');
        }
        if ($assigned && $remote !== null && empty($mapping['confirmed_at'])) {
            $expected = json_decode($mapping['expected'], true, 12, JSON_THROW_ON_ERROR);
            $observed = self::read($profile, $id, $call, $remote);
            if (!self::matches($observed, $expected['service'], $expected['options'])) {
                return self::error(503, 'operation_pending', 10);
            }
            $identity->confirm($id);
            if ($method === 'GET' && !isset($match[2])) {
                return $observed;
            }
        }
        if (isset($match[2]) && $method === 'GET') {
            return self::configs($profile, $remote, $call, $profile['sampleWireguardPlans'][$servicePlan]['hosts'] ?? []);
        }
        if (isset($match[2])) {
            return self::error(422, 'unsupported_action');
        }
        if ($method === 'GET') {
            return self::read($profile, $id, $call, $remote);
        }
        if ($key === '') {
            return self::error(400, 'validation_failed');
        }
        if ($method === 'DELETE') {
            $read = self::read($profile, $id, $call, $remote);
            if ($read['http'] === 404) {
                return self::response(204);
            }
            if ($read['http'] !== 200) {
                return $read;
            }
            $write = $call('delete', $remote, null, $key);
            if ($write['status'] !== 404 && ($write['status'] < 200 || $write['status'] >= 300)) {
                return self::upstreamError($write);
            }
            return self::read($profile, $id, $call, $remote)['http'] === 404
                ? self::response(204) : self::error(503, 'operation_pending', 10);
        }

        $action = $payload['action'] ?? '';
        if ($method === 'PATCH' && is_string($action) && isset($profile['actions'][$action])) {
            return self::action($profile, $id, $remote, $action, $payload, $key, $call);
        }
        if (!$create && ($method !== 'PATCH' || ($payload['action'] ?? '') !== 'renew')) {
            return self::error(422, 'unsupported_action');
        }
        $plan = $payload['plan_id'] ?? '';
        $sampleHosts = $profile['sampleWireguardPlans'][$plan]['hosts'] ?? [];
        if ($create && $sampleHosts === [] && !in_array($plan, [$profile['plan'], ...($profile['planAliases'] ?? [])], true)) {
            return self::error(422, 'plan_unknown');
        }
        $options = $profile['createOptions'] ?? [];
        if (!empty($payload['reset_usage']) || (!$create && (!empty($payload['limits']) || !empty($payload['on_hold'])))
            || array_diff_key($payload['limits'] ?? [], $options) || (!empty($payload['on_hold']) && !isset($options['on_hold']))) {
            return self::error(422, 'unsupported_option');
        }
        $read = $remote === null ? self::error(404, 'service_not_found') : self::read($profile, $id, $call, $remote);
        $optionBody = $create ? self::creationOptions($options, $payload) : [];
        $optionTargets = [];
        foreach ($options as $name => $map) {
            if (array_key_exists($map['field'], $optionBody)) {
                $optionTargets[$name] = $optionBody[$map['field']];
            }
        }
        if ($create && $read['http'] === 200) {
            if ($testUsername !== null) {
                return self::error(409, 'test_username_exists');
            }
            return self::matches($read, $payload, $optionTargets) ? $read : self::error(409, 'idempotency_conflict');
        }
        if ($read['http'] !== ($create ? 404 : 200)) {
            return $read;
        }
        if ($create && $assigned && $remote !== null) {
            return self::error(409, 'service_deleted');
        }
        $values = ['id' => $assigned ? $id : $remote] + $payload;
        if ($create && isset($profile['upstreamPlan'])) {
            $values['plan_id'] = $profile['upstreamPlan'];
        }
        $target = $payload;
        if (!$create) {
            $before = json_decode($read['body'], true);
            if (!empty($payload['enable']) && $before['enabled'] === false) {
                return self::error(422, 'unsupported_option');
            }
            $renewFields = array_flip(['quota_bytes', 'expires_at']);
            $changes = array_intersect_key($payload, $renewFields);
            if ($changes === []) {
                return self::error(422, 'unsupported_option');
            }
            $target = $changes + array_intersect_key($before, $renewFields);
            if (self::matches($read, $target)) {
                return $read;
            }
            $values = $profile['routes']['renew']['method'] === 'PUT' ? $target : $changes;
        }
        $operation = $create ? 'create' : 'renew';
        $body = CustomPanelPayload::compose(self::writeBody($profile, $values) + $optionBody, $profile['constants'][$operation] ?? null);
        if ($create && $sampleHosts !== []) {
            $body['wg_hosts'] = $sampleHosts;
        }
        $expected = ['service'=>array_intersect_key($target, array_flip(['quota_bytes','expires_at','on_hold'])), 'options'=>$optionTargets];
        if ($create && $assigned && !$identity->reserve($id, $body, $expected)) {
            // A parallel request may have associated the ID, or this is outside the safe replay window.
            return self::error(503, 'operation_pending', 10);
        }
        $write = $call($operation, $remote ?? $id, $body, $key);
        if ($testUsername !== null && $write['status'] === 409) {
            return self::error(409, 'test_username_exists');
        }
        if ($create && $assigned) {
            $upstreamId = $write['status'] >= 200 && $write['status'] < 300
                ? CustomPanelIdentity::safeId(CustomPanelPayload::value($write['json'], $profile['identity']['field'])) : null;
            if ($upstreamId === null || !$identity->bind($id, $upstreamId)) {
                return self::error(503, 'operation_pending', max(10, $write['retry']), 'create_identity_unconfirmed');
            }
            $remote = $upstreamId;
        }
        if (($write['status'] < 200 || $write['status'] >= 300) && $write['status'] !== 409) {
            return self::upstreamError($write);
        }
        $confirmed = self::read($profile, $id, $call, $remote);
        if (!self::matches($confirmed, $target, $optionTargets)) {
            return self::error(503, 'operation_pending', 10, $confirmed['diagnostic'] ?? ($confirmed['http'] === 200 ? 'created_values_mismatch' : 'created_service_not_confirmed'));
        }
        if ($create && $assigned) {
            $identity->confirm($id);
        }
        return $confirmed;
    }

    private static function creationOptions(array $options, array $payload): array
    {
        $body = [];
        foreach ($options as $name => $map) {
            $value = $map['limit'] ?? ($payload['limits'][$name] ?? null);
            if ($name === 'on_hold' && isset($payload['on_hold']['duration_seconds'])) {
                $value = $payload['on_hold']['duration_seconds'];
                $body[$map['state_field']] = $map['state_value'];
            }
            if (is_int($value) && $value > 0) {
                $body[$map['field']] = $value;
            }
        }
        return $body;
    }

    private static function action(array $profile, string $id, string $remote, string $action, array $payload, string $key, callable $call): array
    {
        $before = self::read($profile, $id, $call, $remote);
        if ($before['http'] !== 200) {
            return $before;
        }
        $enabled = $payload['enabled'] ?? null;
        $body = null;
        if ($action === 'set_enabled') {
            if (!is_bool($enabled)) {
                return self::error(422, 'unsupported_option');
            }
            $body = CustomPanelPayload::compose([$profile['actions'][$action]['enabled_field'] => $enabled]);
        }
        $write = $call($action, $remote, $body, $key);
        if ($write['status'] === 202) {
            return self::error(503, 'operation_pending', 10);
        }
        if ($write['status'] < 200 || $write['status'] >= 300) {
            return self::upstreamError($write);
        }
        $after = self::read($profile, $id, $call, $remote);
        if ($after['http'] !== 200) {
            return self::error(503, 'operation_pending', 10);
        }
        $service = json_decode($after['body'], true);
        if (($action === 'set_enabled' && $service['enabled'] !== $enabled)
            || ($action === 'reset_usage' && $service['used_bytes'] !== 0)) {
            return self::error(503, 'operation_pending', 10);
        }
        return $after;
    }

    private static function writeBody(array $profile, array $values): array
    {
        $body = [];
        foreach ($profile['input'] as $field => $destination) {
            if ($destination === '' || !array_key_exists($field, $values)) {
                continue;
            }
            $value = $values[$field];
            if ($profile['format'] === 'unix') {
                $value = match ($field) {
                    'expires_at' => $value === null ? 0 : strtotime($value),
                    'quota_bytes' => $value ?? 0,
                    default => $value,
                };
            }
            $body[$destination] = $value;
        }
        return $body;
    }

    private static function matches(array $read, array $target, array $optionTargets = []): bool
    {
        if ($read['http'] !== 200) {
            return false;
        }
        $service = json_decode($read['body'], true);
        foreach (['quota_bytes','expires_at'] as $field) {
            if (array_key_exists($field, $target) && $service[$field] !== $target[$field]) {
                return false;
            }
        }
        foreach ($optionTargets as $name => $value) {
            if (($service['custom_options'][$name] ?? null) !== $value) {
                return false;
            }
        }
        if (isset($target['on_hold']) && $service['status'] !== 'on_hold') {
            return false;
        }
        return true;
    }

    private static function read(array $profile, string $id, callable $call, string $remote): array
    {
        $result = $call('read', $remote);
        if ($result['status'] !== 200) {
            return self::upstreamError($result, true);
        }
        $values = [];
        foreach ($profile['output'] as $name => $field) {
            $values[$name] = CustomPanelPayload::value($result['json'], $field, false);
        }
        $status = array_search($values['status'], $profile['status'], true);
        $reference = $profile['identity']['reference'] ?? '';
        if (CustomPanelIdentity::safeId($values['id']) !== $remote || $status === false || $values['expires_at'] === false
            || ($reference !== '' && CustomPanelPayload::value($result['json'], $reference) !== $id)) {
            return self::error(503, 'upstream_unavailable', 0, 'lookup_identity_status_or_expire_mapping');
        }
        $used = self::bytes($values['used_bytes']);
        $quota = self::bytes($values['quota_bytes']);
        $expiry = $values['expires_at'];
        if (!in_array($expiry, [null, 0, '0'], true)) {
            $expiry = $profile['format'] === 'unix' && (is_int($expiry) || is_string($expiry) && ctype_digit($expiry))
                ? (int)$expiry
                : (is_string($expiry) && preg_match('/^\d{4}-\d\d-\d\dT.*(?:Z|[+-]\d\d:\d\d)$/D', $expiry) ? strtotime($expiry) : false);
            if ($expiry === false || $expiry <= 0) {
                return self::error(503, 'upstream_unavailable', 0, 'lookup_expiry_format');
            }
        }
        if ($used === false || $quota === false) {
            return self::error(503, 'upstream_unavailable', 0, 'lookup_traffic_format');
        }
        $options = [];
        foreach ($profile['createOptions'] ?? [] as $name => $map) {
            $number = self::bytes(CustomPanelPayload::value($result['json'], $map['check_field']));
            if (is_int($number)) {
                $options[$name] = $number;
            }
        }
        $panelUsername = str_starts_with($id, self::UNDERSCORE_USERNAME_PREFIX) || preg_match('/^[a-f0-9]{8}_[a-f0-9]{23}$/D', $remote)
            ? ['panel_username' => $remote] : [];
        $subscription = self::deliveries($profile)['subscription'] ?? null;
        $subscriptionState = match (true) {
            $subscription === null => 'disabled',
            isset($profile['servicePlan']) && empty($subscription['sample_enabled']) => 'sample_disabled',
            $subscription['path'] !== '' && $subscription['path'] !== $profile['routes']['read']['path'] => 'separate_endpoint',
            default => 'missing_from_response',
        };
        $subscriptionUrl = '';
        if ($subscriptionState === 'missing_from_response') {
            $value = CustomPanelPayload::value($result['json'], $subscription['field']);
            foreach (is_array($value) ? array_slice($value, 0, 16) : [$value] as $candidate) {
                $subscriptionUrl = self::subscriptionUrl($candidate, $subscription, $profile);
                if ($subscriptionUrl !== '') {
                    $subscriptionState = 'available';
                    break;
                }
            }
        }
        return self::response(200, $panelUsername + ['id' => $id, 'status' => $status, 'enabled' => $status !== 'disabled',
            'subscription_url' => $subscriptionUrl, 'subscription_state' => $subscriptionState,
            'plan_id' => $profile['servicePlan'] ?? $profile['plan'], 'quota_bytes' => $quota ?: null, 'used_bytes' => $used,
            'expires_at' => $expiry ? Connector::isoFromTs($expiry) : null, 'custom_options' => $options,
            'on_hold_duration_seconds' => $status === 'on_hold' ? ($options['on_hold'] ?? null) : null]);
    }

    private static function localRemoteId(array $profile, string $id): string
    {
        // UUIDv8 distinguishes new underscore accounts from already-created or pending UUIDv4 accounts.
        if (($profile['localIdFormat'] ?? '') === 'underscore32'
            && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-8[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id)) {
            $hex = str_replace('-', '', $id);
            return substr($hex, 0, 8) . '_' . substr($hex, 8, 4) . substr($hex, 13);
        }
        return ($profile['legacyLocalIdFormat'] ?? $profile['localIdFormat'] ?? 'uuid') === 'hex32'
            ? str_replace('-', '', $id) : $id;
    }

    private static function bytes(mixed $value): int|null|false
    {
        if ($value === null) {
            return null;
        }
        if ((is_int($value) && $value >= 0) || (is_string($value) && ctype_digit($value)
            && (string)(int)$value === ltrim($value, '0'))) {
            return (int)$value;
        }
        return $value === '0' ? 0 : false;
    }

    private static function configs(array $profile, string $id, callable $call, array $sampleHosts = []): array
    {
        if ($sampleHosts !== []) {
            $subscription = self::deliveries($profile)['subscription'] ?? null;
            $profile['delivery'] = ['wireguard' => self::WIREGUARD_SAMPLE_DELIVERY];
            if (!empty($subscription['sample_enabled'])) {
                $profile['delivery']['subscription'] = $subscription;
            }
        }
        $entries = $results = [];
        $filesPending = false;
        $retryAfter = 0;
        $lastFailure = null;
        $deliveries = self::deliveries($profile);
        if (isset($deliveries['subscription'])) {
            $deliveries = ['subscription'=>$deliveries['subscription']] + $deliveries;
        }
        foreach ($deliveries as $kind => $delivery) {
            $path = $delivery['path'] ?: $profile['routes']['read']['path'];
            $operation = match (true) {
                $sampleHosts !== [] && $kind === 'wireguard' => 'sample_wireguard_configs',
                $path === $profile['routes']['read']['path'] => 'read',
                isset($profile['delivery']) => 'delivery:' . $kind,
                default => 'configs',
            };
            $result = $results[$path] ??= $call($operation, $id);
            $items = [];
            if ($result['status'] === 200) {
                if (isset($delivery['download_path'])) {
                    $batch = self::listedFiles($kind, $delivery, $result['json'], $id, $call, $sampleHosts);
                    $items = $batch['entries'];
                    $filesPending = $filesPending || $batch['pending'];
                    $retryAfter = max($retryAfter, $batch['retry_after']);
                } else {
                    $value = $delivery['field'] === '' ? $result['raw'] : CustomPanelPayload::value($result['json'], $delivery['field']);
                    if ($kind === 'subscription') {
                        $value = is_array($value)
                            ? array_map(static fn ($url) => self::subscriptionUrl($url, $delivery, $profile), $value)
                            : self::subscriptionUrl($value, $delivery, $profile);
                    }
                    $items = self::configEntries($kind, $value, !isset($profile['delivery']));
                    if (isset($items[0]) && in_array($kind, ['wireguard', 'openvpn'], true) && isset($result['filename'])) {
                        $items[0]['filename'] = self::fileName($result['filename'], $kind) ?: $items[0]['filename'];
                    }
                }
            } else {
                $lastFailure = $result;
                $retryAfter = max($retryAfter, (int) ($result['retry'] ?? 0), $result['status'] === 429 ? 60 : 0);
            }
            if (!$items && in_array($kind, ['wireguard','openvpn'], true)) {
                $filesPending = true;
            }
            array_push($entries, ...$items);
        }
        if (count($entries) > 32) {
            return self::error(422, 'unsupported_option');
        }
        if ($entries) {
            return self::response(200, ['configs' => $entries, 'files_pending' => $filesPending], $filesPending ? ($retryAfter ?: 2) : 0)
                + ($filesPending ? ['diagnostic'=>'partial_config_delivery'] : []);
        }
        if ($lastFailure !== null && !in_array($lastFailure['status'], [202,503], true)) {
            return self::upstreamError($lastFailure, true);
        }
        return self::error(503, 'config_pending', $retryAfter ?: 2,
            $lastFailure === null ? 'no_valid_config_content_or_list' : 'upstream_config_pending');
    }

    private static function listedFiles(string $kind, array $delivery, mixed $json, string $id, callable $call, array $sampleHosts = []): array
    {
        $list = $delivery['field'] === '' ? $json : CustomPanelPayload::value($json, $delivery['field']);
        if (!is_array($list) || !array_is_list($list) || !$list || count($list) > ($sampleHosts === [] ? 16 : 256)) {
            return ['entries'=>[], 'pending'=>true, 'retry_after'=>0];
        }
        $entries = $seen = [];
        $pending = false;
        $retryAfter = 0;
        foreach ($list as $item) {
            $itemId = CustomPanelIdentity::safeId($delivery['item_field'] === '' ? $item : CustomPanelPayload::value($item, $delivery['item_field']));
            if ($itemId === null) {
                $pending = true;
                continue;
            }
            if ($sampleHosts !== [] && !in_array(self::bytes($itemId), $sampleHosts, true)) {
                continue;
            }
            if (isset($seen[$itemId])) {
                continue;
            }
            $seen[$itemId] = true;
            $operation = $sampleHosts !== [] ? 'sample_wireguard_download' : 'download:' . $kind;
            $result = $call($operation, $id, null, '', $itemId);
            $content = $delivery['download_field'] === '' ? ($result['raw'] ?? '') : CustomPanelPayload::value($result['json'] ?? null, $delivery['download_field']);
            $entry = $result['status'] === 200 && is_string($content) ? (self::configEntries($kind, $content, false)[0] ?? null) : null;
            if ($entry === null) {
                $pending = true;
                $retryAfter = max($retryAfter, (int) ($result['retry'] ?? 0), $result['status'] === 429 ? 60 : 0);
                continue;
            }
            $entry['id'] = $kind . '-item-' . substr(hash('sha256', $itemId), 0, 20);
            $entry['naming_filename'] = $entry['id'] . ($kind === 'wireguard' ? '.conf' : '.ovpn');
            $filenameField = ($delivery['filename_field'] ?? '') ?: 'file';
            $entry['filename'] = self::fileName($result['filename'] ?? null, $kind)
                ?: self::fileName(CustomPanelPayload::value($item, $filenameField), $kind)
                ?: self::fileName(CustomPanelPayload::value($item, 'filename'), $kind)
                ?: $entry['naming_filename'];
            $entry['order'] = count($entries) + 1;
            $title = CustomPanelPayload::value($item, 'name');
            $entry['name'] = is_string($title) && trim($title) !== '' ? Connector::safeText($title, 64) : $entry['filename'];
            $entries[] = $entry;
        }
        return ['entries'=>$entries, 'pending'=>$pending || ($sampleHosts !== [] && count($entries) < count($sampleHosts)), 'retry_after'=>$retryAfter];
    }

    private static function fileName(mixed $value, string $kind): string
    {
        if (!is_string($value)) {
            return '';
        }
        $filename = Connector::safeFilename($value);
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === ($kind === 'wireguard' ? 'conf' : 'ovpn') ? $filename : '';
    }

    private static function dispositionFilename(string $value): string
    {
        if (preg_match("/(?:^|;)\s*filename\*=UTF-8'[^']*'([^;\s]+)/i", $value, $match)) {
            return Connector::safeFilename(rawurldecode($match[1]));
        }
        if (preg_match('/(?:^|;)\s*filename\s*=\s*(?:"([^"]+)"|([^;\r\n]+))/i', $value, $match)) {
            return Connector::safeFilename(trim($match[1] !== '' ? $match[1] : $match[2]));
        }
        return '';
    }

    private static function configEntries(string $kind, mixed $value, bool $legacy): array
    {
        $entries = [];
        foreach (array_slice(is_array($value) && array_is_list($value) ? $value : [$value], 0, $legacy ? 16 : 8) as $item) {
            if (!is_string($item) || trim($item) === '') {
                continue;
            }
            $number = count($entries) + 1;
            $entry = ['id' => ($legacy ? 'config' : $kind) . '-' . $number, 'name' => 'Config ' . $number, 'order' => $number];
            if ($kind === 'subscription' || $kind === 'link') {
                $item = trim($item);
                $pattern = $kind === 'subscription' ? '~^https://[^\s]+$~iD' : '~^(?:vless|vmess|trojan|ss|hysteria2|tuic)://[^\s]+$~iD';
                if (strlen($item) <= 8192 && preg_match($pattern, $item)) {
                    $entries[] = $entry + ['kind' => $kind, 'url' => $item];
                }
                continue;
            }
            $content = str_replace(["\r\n", "\r"], "\n", trim($item)) . "\n";
            $validFile = $kind === 'wireguard'
                ? preg_match('/^\[Interface\]\h*$/mi', $content) && preg_match('/^\[Peer\]\h*$/mi', $content)
                    && preg_match('/^PrivateKey\h*=\h*\S+/mi', $content) && preg_match('/^Address\h*=\h*\S+/mi', $content)
                    && preg_match('/^PublicKey\h*=\h*\S+/mi', $content) && preg_match('/^Endpoint\h*=\h*\S+/mi', $content)
                    && preg_match('/^AllowedIPs\h*=\h*\S+/mi', $content)
                    && !preg_match('/^\s*(?:PreUp|PostUp|PreDown|PostDown|SaveConfig)\s*=/mi', $content)
                : self::validOpenVpn($content);
            if ($validFile && strlen($content) <= 1048576 && preg_match('//u', $content)) {
                $extension = $kind === 'wireguard' ? 'conf' : 'ovpn';
                $entries[] = $entry + ['kind' => 'file', 'protocol' => $kind, 'filename' => "config-$number.$extension",
                    'encoding' => 'utf-8', 'content' => $content, 'sha256' => hash('sha256', $content)];
            }
        }
        return $entries;
    }

    private static function validOpenVpn(string $content): bool
    {
        if (!preg_match('/^client\h*$/mi', $content) || !preg_match('/^remote\h+\S+/mi', $content)
            || !preg_match('/^<ca>\h*\n[\s\S]+?^<\/ca>\h*$/mi', $content)) {
            return false;
        }
        // Only inline certificate/key blocks and client configuration directives are portable.
        $directives = preg_replace('/^<(ca|cert|key|tls-auth|tls-crypt)>\h*\n[\s\S]+?^<\/\1>\h*$/mi', '', $content);
        foreach (explode("\n", $directives) as $line) {
            if (!preg_match('/^\h*(?:$|[#;]|(?:client|dev|proto|remote|resolv-retry|nobind|persist-key|persist-tun|remote-cert-tls|cipher|data-ciphers|data-ciphers-fallback|auth|verb|key-direction|reneg-sec|auth-nocache|tls-version-min|explicit-exit-notify|pull)(?:\h|$))/i', $line)
                && !preg_match('/^\h*auth-user-pass\h*$/iD', $line)) {
                return false;
            }
        }
        return true;
    }

    private static function upstreamError(array $result, bool $service = false): array
    {
        return match ($result['status']) {
            401, 403 => self::error($result['status'], 'invalid_key'),
            404 => $service ? self::error(404, 'service_not_found') : self::error(503, 'upstream_unavailable'),
            400, 422 => $service ? self::error(503, 'upstream_unavailable') : self::error(422, 'validation_failed'),
            429 => self::error(429, 'rate_limited', $result['retry']),
            default => self::error(503, 'upstream_unavailable', $result['retry']),
        };
    }

    private static function call(array $panel, array $profile, string $operation, string $id, ?array $body, string $idem, string $item, callable $send): array
    {
        $result = ['status' => 401, 'raw' => '', 'json' => null, 'retry' => 0];
        $key = (string)($panel['api_key'] ?? '');
        $login = $profile['login'] ?? null;
        if ($login === null && !self::keyValid($key)) {
            return $result;
        }
        if ($operation === 'sample_wireguard_configs') {
            $route = self::WIREGUARD_SAMPLE_DELIVERY;
        } elseif ($operation === 'sample_wireguard_download') {
            $route = ['method'=>'GET', 'path'=>self::WIREGUARD_SAMPLE_DELIVERY['download_path']];
        } elseif (str_starts_with($operation, 'download:')) {
            $delivery = self::deliveries($profile)[substr($operation, strlen('download:'))];
            $route = ['method'=>'GET', 'path'=>$delivery['download_path']];
        } elseif (str_starts_with($operation, 'delivery:')) {
            $route = self::deliveries($profile)[substr($operation, strlen('delivery:'))];
        } else {
            $route = $profile['routes'][$operation] ?? $profile['actions'][$operation];
        }
        $path = strtr($route['path'], ['{id}'=>$id, '{item}'=>$item]);
        if (!self::validDownloadPath($path)) {
            return ['status' => 0, 'raw' => '', 'json' => null, 'retry' => 0];
        }
        if ($login === null) {
            $header = $profile['auth'] === 'bearer' ? 'Authorization: Bearer ' . $key : 'X-API-Key: ' . $key;
            return $send($route['method'], $path, $header, $body, $idem);
        }
        $authSend = static fn (string $route, array $data, string $encoding): array => $send('POST', $route, null, $data, '', $encoding);
        $auth = CustomPanelToken::access($panel, $login, $authSend);
        if ($auth['token'] === null) {
            return self::authFailure($auth);
        }
        $result = $send($route['method'], $path, 'Authorization: Bearer ' . $auth['token'], $body, $idem);
        if ($result['status'] !== 401) {
            return $result;
        }
        $auth = CustomPanelToken::access($panel, $login, $authSend, $auth['token']);
        return $auth['token'] !== null
            ? $send($route['method'], $path, 'Authorization: Bearer ' . $auth['token'], $body, $idem)
            : self::authFailure($auth);
    }

    private static function authFailure(array $auth): array
    {
        $status = in_array($auth['status'], [401,403,429], true) ? $auth['status'] : 503;
        return ['status'=>$status, 'retry'=>$auth['retry'], 'raw'=>'', 'json'=>null, 'diagnostic'=>'token_not_available'];
    }

    private static function resolveTarget(string $url): array
    {
        $origin = self::origin($url);
        if ($origin === null) {
            return [];
        }
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT) ?? 443;
        // Pin a public IPv4 address and disable proxy and redirects for these configurable destinations.
        $addresses = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$host] : gethostbynamel($host);
        foreach ($addresses ?: [] as $address) {
            if (!defined('FILTER_FLAG_GLOBAL_RANGE') || !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                return [];
            }
        }
        if (!$addresses) {
            return [];
        }
        return ['origin'=>$origin, 'address'=>"$host:$port:" . $addresses[0]];
    }

    private static function send(array $target, string $method, string $path, ?string $header, ?array $body, string $idem, string $encoding, float $deadline): array
    {
        $result = ['status'=>0, 'raw'=>'', 'json'=>null, 'retry'=>0];
        $remaining = (int) (($deadline - microtime(true)) * 1000);
        if ($target === [] || $remaining <= 0) {
            return $result + ['diagnostic'=>$target === [] ? 'public_api_origin_unreachable' : 'request_deadline'];
        }
        $headers = ['Accept: application/json, text/plain, application/octet-stream'];
        if ($header !== null) {
            $headers[] = $header;
        }
        if ($idem !== '') {
            $headers[] = 'Idempotency-Key: ' . $idem;
        }
        $options = [
            CURLOPT_URL => $target['origin'] . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT_MS => min(4000, $remaining),
            CURLOPT_TIMEOUT_MS => min(9000, $remaining),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => [$target['address']],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$result): int {
                if (strlen($result['raw']) + strlen($chunk) > 4194304) {
                    return 0;
                }
                $result['raw'] .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$result): int {
                if (preg_match('/^Retry-After:\s*(\d{1,5})\s*$/iD', trim($line), $match)) {
                    $result['retry'] = min(3600, (int)$match[1]);
                }
                if (stripos($line, 'Content-Disposition:') === 0) {
                    $result['filename'] = self::dispositionFilename(trim(substr($line, strlen('Content-Disposition:'))));
                }
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $headers[] = $encoding === 'form' ? 'Content-Type: application/x-www-form-urlencoded' : 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = $encoding === 'form'
                ? http_build_query($body, '', '&', PHP_QUERY_RFC3986) : json_encode($body, JSON_THROW_ON_ERROR);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        $curl = curl_init();
        curl_setopt_array($curl, $options + \Faoxima\Services\Panels\PanelHttp::faoxima_curl_tls_options());
        if (curl_exec($curl) === false) {
            $result['raw'] = '';
            return $result + ['diagnostic'=>'curl_transport_failed','curl_error'=>curl_errno($curl)];
        }
        $result['status'] = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $result['json'] = json_decode($result['raw'], true);
        return $result;
    }
}
