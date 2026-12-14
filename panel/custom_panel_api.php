<?php

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Services\Panels\Drivers\Connector;
use Faoxima\Services\Panels\Drivers\CustomPanelApi;
use Faoxima\Services\Panels\Drivers\CustomPanelDiagnostics;
use Faoxima\Services\Panels\Drivers\CustomPanelToken;
use Faoxima\Services\Panels\PanelFeatures;

require_once __DIR__ . '/../src/bootstrap.php';
defined('FAOXIMA_SKIP_BOTAPI_ROUTER') || define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
Csrf::fx_session_start();
header('Cache-Control: no-store');
require_once __DIR__ . '/../config.php';
if (!(@include_once __DIR__ . '/lib/ad_boot.php') || !isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(503);
    exit;
}
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
Csrf::fx_csrf_guard();

$escape = static fn ($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$inputLabels = [
    'id' => 'شناسهٔ ثابت سرویس', 'label' => 'نام نمایشی', 'plan_id' => 'شناسهٔ پلن',
    'quota_bytes' => 'حجم کل به بایت', 'expires_at' => 'زمان پایان',
];
$outputLabels = [
    'id' => 'شناسهٔ ثابت سرویس', 'status' => 'وضعیت', 'used_bytes' => 'مصرف به بایت',
    'quota_bytes' => 'حجم کل به بایت', 'expires_at' => 'زمان پایان',
];
$routeLabels = ['health'=>'تست اتصال', 'create'=>'ساخت سرویس', 'read'=>'استعلام سرویس',
    'configs'=>'گرفتن لینک یا فایل', 'renew'=>'تمدید سرویس', 'delete'=>'حذف سرویس'];
$template = is_string($_GET['template'] ?? null) ? $_GET['template'] : '';
$editCode = ($_GET['mode'] ?? '') === 'edit' ? $template : '';
$data = [];
$panels = [];
$ipResetPanels = [];
$metrics = [];
$notice = isset($_GET['saved']) ? 'پنل سفارشی ثبت شد. قبل از فروش، یک سرویس آزمایشی بسازید و دریافت کانفیگ، تمدید و حذف را بررسی کنید.' : '';
$error = '';
$available = false;
$samplePlans = [];
$sampleSupported = false;
$stage = 'schema';

try {
    if (PHP_VERSION_ID < 80200) {
        throw new InvalidArgumentException('اتصال سفارشی به PHP 8.2 یا بالاتر نیاز دارد.');
    }
    if (!class_exists(CustomPanelApi::class) || !class_exists(CustomPanelToken::class) || !class_exists(CustomPanelDiagnostics::class)
        || !class_exists(\Faoxima\Services\Panels\Drivers\CustomPanelIdentity::class)
        || !class_exists(\Faoxima\Services\Panels\Drivers\CustomPanelPayload::class)) {
        throw new InvalidArgumentException('فایل‌های به‌روزرسانی پنل سفارشی کامل نصب نشده‌اند.');
    }
    if (!Connector::ensureSchema()) {
        throw new InvalidArgumentException('جدول‌های کانکتور در دسترس نیستند. دسترسی دیتابیس را بررسی کنید.');
    }
    CustomPanelApi::ensureSchema($pdo);
    $available = true;
    $stage = 'settings';
    $query = $pdo->prepare('SELECT p.code_panel, p.name_panel, c.profile FROM marzban_panel p
        INNER JOIN panel_custom_api c ON CAST(c.code_panel AS BINARY) = CAST(p.code_panel AS BINARY)
        WHERE p.type = ? AND p.username_panel = ? ORDER BY p.id DESC');
    $query->execute([Connector::TYPE, CustomPanelApi::MARKER]);
    $panels = $query->fetchAll(PDO::FETCH_ASSOC);
    $ipResetPanels = array_filter($panels, static fn ($row) => isset(json_decode($row['profile'], true)['actions']['reset_registered_ips']));
    $getPanel = static function (string $code) use ($pdo): ?array {
        $stmt = $pdo->prepare('SELECT * FROM marzban_panel WHERE code_panel = ? AND type = ? AND username_panel = ?');
        $stmt->execute([$code, Connector::TYPE, CustomPanelApi::MARKER]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (($_POST['intent'] ?? '') === 'import_wireguard_sample' && $editCode !== '' && ($samplePanel = $getPanel($editCode))) {
            $username = is_string($_POST['sample_username'] ?? null) ? trim($_POST['sample_username']) : '';
            $planId = is_string($_POST['sample_plan_id'] ?? null) ? trim($_POST['sample_plan_id']) : '';
            $name = is_string($_POST['sample_plan_name'] ?? null) ? trim($_POST['sample_plan_name']) : '';
            try {
                if (!Connector::validPlanId($planId) || !preg_match('/^.{1,60}$/uD', $name)) {
                    throw new InvalidArgumentException('شناسهٔ پلن و یک نام نمایشی تا ۶۰ حرف وارد کنید.');
                }
                $profile = CustomPanelApi::profile($pdo, $editCode);
                if ($profile === null || !CustomPanelApi::supportsWireguardSamples($profile)) {
                    throw new InvalidArgumentException('قبل از ساخت پلن نمونه، مسیر ساخت کاربر و تحویل فایل وایرگارد را تنظیم و ذخیره کنید.');
                }
                $hosts = CustomPanelApi::wireguardSampleHosts($samplePanel, $profile, $username);
                $pdo->beginTransaction();
                $saved = CustomPanelApi::profile($pdo, $editCode, true);
                if ($saved === null || !CustomPanelApi::supportsWireguardSamples($saved) || ($saved['login'] ?? null) !== ($profile['login'] ?? null)) {
                    throw new InvalidArgumentException('تنظیمات اتصال تغییر کرده است. دوباره تلاش کنید.');
                }
                $samples = $saved['sampleWireguardPlans'] ?? [];
                $reservedIds = [$saved['plan'], ...($saved['planAliases'] ?? []), ...array_map('strval', array_keys($samples))];
                if (in_array($planId, $reservedIds, true) || count($reservedIds) >= 100) {
                    throw new InvalidArgumentException('شناسهٔ پلن تکراری است یا ظرفیت فهرست پلن‌ها پر شده است.');
                }
                $saved['sampleWireguardPlans'][$planId] = ['name'=>$name, 'hosts'=>$hosts];
                $stmt = $pdo->prepare('UPDATE panel_custom_api SET profile = ? WHERE code_panel = ?');
                $stmt->execute([json_encode($saved, JSON_THROW_ON_ERROR), $editCode]);
                $pdo->commit();
                Connector::plans($samplePanel, true);
                $sampleNotice = ['ok'=>true, 'message'=>'پلن «' . $planId . '» با ' . count($hosts) . ' لوکیشن ذخیره شد. شناسه را روی محصول فاکسیما بگذارید.'];
            } catch (InvalidArgumentException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $sampleNotice = ['ok'=>false, 'message'=>$exception->getMessage()];
            }
            $_SESSION['custom_api_wireguard_sample'][$editCode] = $sampleNotice;
            header('Location: custom_panel_api.php?mode=edit&template=' . rawurlencode($editCode) . '#customApiWireguardSamples', true, 303);
            exit;
        }
        if (($_POST['intent'] ?? '') === 'test_create') {
            $testCode = is_string($_POST['test_panel'] ?? null) ? $_POST['test_panel'] : '';
            $testUsername = is_string($_POST['test_username'] ?? null) ? trim($_POST['test_username']) : '';
            if (empty($_POST['confirm_test_create']) || !preg_match('/^[A-Za-z0-9_]{3,32}$/D', $testUsername)
                || !in_array($testCode, array_column($panels, 'code_panel'), true) || !($testPanel = $getPanel($testCode))) {
                throw new InvalidArgumentException('نام آزمایشی باید ۳ تا ۳۲ حرف انگلیسی، عدد یا زیرخط داشته باشد.');
            }
            $profile = CustomPanelApi::profile($pdo, $testCode);
            if ($profile === null || isset($profile['identity'])) {
                throw new InvalidArgumentException('تست با نام دلخواه فقط برای پنلی است که فاکسیما شناسهٔ آن را تعیین می‌کند.');
            }
            $result = Connector::decode(CustomPanelApi::testCreate($testPanel, $profile, $testUsername));
            $_SESSION['custom_api_create_test'] = !empty($result['ok'])
                ? ['ok'=>true, 'message'=>'سرویس آزمایشی با نام «' . $testUsername . '» در پنل ساخته و با استعلام تأیید شد.']
                : ['ok'=>false, 'message'=>($result['code'] ?? '') === 'test_username_exists'
                    ? 'این نام از قبل در پنل وجود دارد. یک نام آزمایشی تازه انتخاب کنید.'
                    : 'ساخت آزمایشی تأیید نشد. وضعیت همین نام را در پنل مقصد و گزارش خطا بررسی کنید.'];
            header('Location: custom_panel_api.php?mode=edit&template=' . rawurlencode($testCode) . '#customApiCreateTest', true, 303);
            exit;
        }
        if (($_POST['intent'] ?? '') === 'reset_ips') {
            $code = is_string($_POST['reset_panel'] ?? null) ? $_POST['reset_panel'] : '';
            $username = is_string($_POST['reset_user'] ?? null) ? trim($_POST['reset_user']) : '';
            if ($username === '' || strlen($username) > 191 || empty($_POST['reset_confirm'])
                || !in_array($code, array_column($ipResetPanels, 'code_panel'), true) || !($panel = $getPanel($code))) {
                throw new InvalidArgumentException('پنل، نام سرویس و تأیید پاک‌سازی IP را بررسی کنید.');
            }
            if (empty(Connector::resetCustomRegisteredIps($panel, $username)['status'])) {
                throw new InvalidArgumentException('پاک‌سازی IP تأیید نشد. وضعیت همان سرویس را در پنل اصلی بررسی کنید.');
            }
            $_SESSION['custom_api_ip_reset'] = true;
            header('Location: custom_panel_api.php', true, 303);
            exit;
        }
        $data = $_POST;
        unset($data['api_key']);
        $editCode = is_string($_POST['edit_code'] ?? null) ? $_POST['edit_code'] : '';
        $existing = $editCode !== '' ? $getPanel($editCode) : null;
        if ($editCode !== '' && $existing === null) {
            throw new InvalidArgumentException('پنل سفارشی برای ویرایش پیدا نشد.');
        }
        $apiKey = is_string($_POST['api_key'] ?? null) ? $_POST['api_key'] : '';
        $tokenLogin = ($data['auth'] ?? '') === 'login';
        if (!$tokenLogin) {
            $apiKey = trim($apiKey);
        }
        $apiKey = $apiKey === '' && $existing !== null ? (string)$existing['api_key'] : $apiKey;
        $url = CustomPanelApi::origin(is_string($_POST['origin'] ?? null) ? $_POST['origin'] : '');
        $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        if ($url === null || !($tokenLogin ? CustomPanelToken::validCredential($apiKey) : CustomPanelApi::keyValid($apiKey))) {
            throw new InvalidArgumentException('دامنهٔ عمومی HTTPS و کلید یا رمز ورود معتبر وارد کنید. مسیرهای API را در فیلدهای جدا بنویسید.');
        }
        $profile = CustomPanelApi::validate($data);
        $panel = ['url_panel' => $url, 'api_key' => $apiKey, 'code_panel' => $editCode];
        $health = Connector::healthFromDecoded(Connector::decode(CustomPanelApi::dispatch($panel, $profile, 'GET', 'health', null, '')));
        if (empty($health['ok'])) {
            throw new InvalidArgumentException('تست اتصال ناموفق بود. مسیر خواندنی، احراز هویت، HTTPS و دسترسی عمومی دامنه را بررسی کنید.');
        }
        $metrics = $health['metrics'] ?? [];
        if (($_POST['intent'] ?? '') === 'save') {
            if ($name === '' || !preg_match('/^[\pL\pN ._\-\x{200c}]{1,60}$/uD', $name)) {
                throw new InvalidArgumentException('برای پنل یک نام تا ۶۰ حرف با حروف، اعداد، فاصله یا خط تیره بنویسید.');
            }
            $delivery = CustomPanelApi::deliveries($profile);
            $subscriptionFlag = isset($delivery['subscription']) ? 'onsublink' : 'offsublink';
            $fileFlag = isset($delivery['wireguard']) || isset($delivery['openvpn']) ? 'onautofile' : 'offautofile';
            if ($existing !== null) {
                $pdo->beginTransaction();
                $oldProfile = CustomPanelApi::profile($pdo, $editCode, true);
                if ($oldProfile === null || $url !== $existing['url_panel'] || $name !== $existing['name_panel']
                    || $profile['routes']['read'] !== $oldProfile['routes']['read'] || $profile['output']['id'] !== $oldProfile['output']['id']
                    || ($profile['identity'] ?? null) !== ($oldProfile['identity'] ?? null)) {
                    throw new InvalidArgumentException('برای تغییر دامنه، نام یا روش شناسایی سرویس از «بارگذاری به‌عنوان قالب» استفاده کنید.');
                }
                $profile['localIdFormat'] = $oldProfile['localIdFormat'] ?? 'uuid';
                if (isset($oldProfile['legacyLocalIdFormat'])) {
                    $profile['legacyLocalIdFormat'] = $oldProfile['legacyLocalIdFormat'];
                }
                $profile = CustomPanelApi::preservePlanIds($profile, $oldProfile);
                $panel['code_panel'] = $editCode;
                $planChanged = $profile['plan'] !== $oldProfile['plan'];
                $stmt = $pdo->prepare('UPDATE panel_custom_api SET profile = ? WHERE code_panel = ?');
                $stmt->execute([json_encode($profile, JSON_THROW_ON_ERROR), $editCode]);
                if ($planChanged && !Connector::setDefaultPlan($panel, $profile['plan'])) {
                    throw new RuntimeException('ذخیرهٔ پلن پیش‌فرض ممکن نشد.');
                }
                $stmt = $pdo->prepare('UPDATE marzban_panel SET api_key = ?, sublink = ?, auto_file = ? WHERE code_panel = ? AND username_panel = ?');
                $stmt->execute([$apiKey, $subscriptionFlag, $fileFlag, $editCode, CustomPanelApi::MARKER]);
                $stmt = $pdo->prepare('UPDATE panel_connector_services SET configs_cache = NULL, configs_at = 0 WHERE code_panel = ?');
                $stmt->execute([$editCode]);
                $pdo->commit();
                Connector::recordHealth($panel, $health);
                if ($planChanged) {
                    Connector::plans($panel, true);
                }
                SelectCache::clearSelectCache('marzban_panel');
                header('Location: custom_panel_api.php?saved=1&mode=edit&template=' . rawurlencode($editCode), true, 303);
                exit;
            }
            $duplicate = $pdo->prepare('SELECT 1 FROM marzban_panel WHERE name_panel = ? LIMIT 1');
            $pdo->beginTransaction();
            $duplicate->execute([$name]);
            if ($duplicate->fetchColumn()) {
                throw new InvalidArgumentException('این نام از قبل استفاده شده است.');
            }
            $code = bin2hex(random_bytes(6));
            $panel['code_panel'] = $code;
            $insert = $pdo->prepare("INSERT INTO marzban_panel
              (code_panel,name_panel,type,username_panel,url_panel,api_key,status,agent,config,sublink,auto_file,
               status_extend,MethodUsername,Methodextend,TestAccount,on_hold_test,conecton,inboundstatus,subvip,
               changeloc,limit_panel,shop_features,time_usertest,val_usertest)
              VALUES (?,?,?,?,?,?,'active','all','onconfig',?,?,'on_extend',?,'اضافه شدن زمان و حجم به ماه بعد','ONTestAccount',
                      '0','offconecton','offinbounddisable','offsubvip','offchangeloc','unlimited',?,'1','100')");
            $insert->execute([$code, $name, Connector::TYPE, CustomPanelApi::MARKER, $url, $apiKey,
                $subscriptionFlag, $fileFlag, 'آیدی عددی + حروف و عدد رندوم', PanelFeatures::panel_features_new_panel_defaults_json()]);
            $stmt = $pdo->prepare('INSERT INTO panel_custom_api (code_panel, profile) VALUES (?, ?)');
            $stmt->execute([$code, json_encode($profile, JSON_THROW_ON_ERROR)]);
            if (!Connector::setDefaultPlan($panel, $profile['plan'])) {
                throw new RuntimeException('ذخیرهٔ پلن ممکن نشد.');
            }
            $pdo->commit();
            Connector::recordHealth($panel, $health);
            SelectCache::clearSelectCache('marzban_panel');
            header('Location: custom_panel_api.php?saved=1&mode=edit&template=' . rawurlencode($code), true, 303);
            exit;
        }
        $notice = 'مسیر خواندنی پنل پاسخ داد. پیش از فروش، قابلیت‌های انتخاب‌شده را روی سرویس آزمایشی بررسی کنید.';
    } elseif (in_array($template, array_column($panels, 'code_panel'), true)) {
        $profile = CustomPanelApi::profile($pdo, $template);
        if ($profile !== null) {
            $data = ['path' => array_map(static fn ($r) => $r['path'], $profile['routes']),
                'method' => array_map(static fn ($r) => $r['method'], $profile['routes']),
                'input' => $profile['input'], 'output' => $profile['output'], 'status' => $profile['status'],
                'auth' => $profile['auth'], 'time_format' => $profile['format'], 'kind' => $profile['kind'],
                'config_field' => $profile['field'], 'plan' => $profile['plan'],
                'other_features' => $profile['otherFeatures'] ?? '',
                'debug' => $editCode !== '' && !empty($profile['debug']),
                'create_json' => $profile['constants']['create'] ?? '',
                'renew_json' => $profile['constants']['renew'] ?? '',
                'subscription_origin' => CustomPanelApi::deliveries($profile)['subscription']['origin'] ?? '',
                'sample_subscription' => !empty(CustomPanelApi::deliveries($profile)['subscription']['sample_enabled']),
                'identity_mode' => isset($profile['identity']) ? 'upstream' : 'local',
                'normalize_username' => !empty($profile['normalizeUsername']),
                'create_id_field' => $profile['identity']['field'] ?? '',
                'read_reference_field' => $profile['identity']['reference'] ?? '',
                'idempotency_retention' => isset($profile['identity']) ? (string)$profile['identity']['retention'] : '',
                'login' => array_diff_key($profile['login'] ?? [], ['username'=>true]),
                'health_fields' => $profile['healthFields'] ?? [],
                'delivery' => array_map(static fn ($row) => isset($row['download_path']) ? $row + [
                    'enabled'=>'1', 'multiple'=>'1', 'list_path'=>$row['path'], 'list_field'=>$row['field'],
                ] : $row + ['enabled'=>'1'], CustomPanelApi::deliveries($profile)),
                'actions' => array_map(static fn ($row) => $row + ['enabled'=>'1','replay_safe'=>'1'], $profile['actions'] ?? []),
                'create_options' => array_map(static fn ($row) => $row + ['enabled'=>'1'], $profile['createOptions'] ?? [])];
            if ($editCode !== '' && ($existing = $getPanel($editCode))) {
                $data += ['name'=>$existing['name_panel'], 'origin'=>$existing['url_panel']];
                $data['login'] = $profile['login'] ?? [];
                $metrics = Connector::panelState($existing)['health']['last']['metrics'] ?? [];
                $samplePlans = $profile['sampleWireguardPlans'] ?? [];
                $sampleSupported = CustomPanelApi::supportsWireguardSamples($profile);
                $sampleNotice = $_SESSION['custom_api_wireguard_sample'][$editCode] ?? null;
                unset($_SESSION['custom_api_wireguard_sample'][$editCode]);
            }
        }
    }
    if (!empty($_SESSION['custom_api_ip_reset'])) {
        unset($_SESSION['custom_api_ip_reset']);
        $notice = 'پنل مقصد پاک‌سازی IPهای ثبت‌شدهٔ سرویس را تأیید کرد.';
    }
    if (isset($_SESSION['custom_api_create_test'])) {
        $lastTest = $_SESSION['custom_api_create_test'];
        unset($_SESSION['custom_api_create_test']);
    }
} catch (InvalidArgumentException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[custom-panel-api] ' . $stage . ': ' . get_class($exception)
        . ($exception instanceof PDOException ? ' SQLSTATE=' . (string)$exception->getCode() : ''));
    $error = $stage === 'schema'
        ? 'جدول‌های پنل سفارشی آماده نیستند. دسترسی ساخت جدول و به‌روز بودن فایل‌های فاکسیما را بررسی کنید.'
        : 'خواندن یا ذخیرهٔ تنظیمات ممکن نشد. برای تشخیص، گزارش PHP همین درخواست را بررسی کنید.';
}

$value = static fn (array $source, string $key, string $default = ''): string =>
    is_string($source[$key] ?? null) ? $source[$key] : $default;
$debugRows = $available && in_array($editCode, array_column($panels, 'code_panel'), true)
    ? CustomPanelDiagnostics::recent($editCode) : [];
$debugStages = ['create'=>'ساخت سرویس','create_test'=>'ساخت آزمایشی','read'=>'استعلام سرویس','configs'=>'تحویل کانفیگ','login'=>'ورود به پنل',
    'refresh_token'=>'تازه‌کردن توکن','health'=>'تست اتصال','delivery:wireguard'=>'فهرست یا فایل WireGuard',
    'download:wireguard'=>'دانلود فایل WireGuard','update'=>'تغییر سرویس','delete'=>'حذف سرویس',
    'sample_wireguard_hosts'=>'خواندن لوکیشن‌های کاربر نمونه','sample_wireguard_configs'=>'فهرست فایل‌های پلن نمونه',
    'sample_wireguard_download'=>'دانلود فایل پلن نمونه'];
$debugReasons = ['plan_unknown'=>'شناسهٔ پلن در تنظیمات پنل وجود ندارد','product_plan_missing'=>'برای محصول پلن تعریف نشده',
    'upstream_http'=>'پاسخ ناموفق از API پنل','validation_failed'=>'پنل درخواست را نامعتبر تشخیص داد',
    'invalid_key'=>'احراز هویت پنل رد شد','token_not_available'=>'توکن ورود در دسترس نبود',
    'lookup_identity_status_or_expire_mapping'=>'شناسه، وضعیت یا تاریخ انقضا در پاسخ استعلام مطابق فرم نیست',
    'lookup_expiry_format'=>'قالب تاریخ انقضای پنل متفاوت است','lookup_traffic_format'=>'حجم یا مصرف برگشتی عدد معتبر نیست',
    'no_valid_config_content_or_list'=>'فهرست لوکیشن یا محتوای فایل معتبر پیدا نشد',
    'upstream_config_pending'=>'کانفیگ در پنل هنوز آماده نیست','partial_config_delivery'=>'بخشی از فایل‌ها هنوز آماده نیست',
    'created_values_mismatch'=>'حجم، انقضا یا محدودیت‌های برگشتی با سفارش مطابقت ندارند',
    'create_identity_unconfirmed'=>'شناسهٔ سرویس ساخته‌شده هنوز تأیید نشده',
    'created_service_not_confirmed'=>'نتیجهٔ ساخت در استعلام تأیید نشد','curl_transport_failed'=>'ارتباط با API پنل ناموفق بود',
    'upstream_unavailable'=>'نتیجهٔ درخواست از سمت فاکسیما تأیید نشد','test_username_exists'=>'این نام آزمایشی از قبل در پنل وجود دارد',
    'invalid_faoxima_username'=>'نام ساخته‌شده با روش فاکسیما برای پنل سفارشی معتبر نیست',
    'faoxima_username_mapping_missing'=>'نام کاربری ذخیره‌شده برای این سرویس در دسترس نیست'];
$upstreamErrorLabels = [
    'duplicate_username'=>'پنل نام کاربری را تکراری اعلام کرد.',
    'invalid_username'=>'پنل نام کاربری را نامعتبر اعلام کرد.',
    'invalid_proxy'=>'پنل به تنظیمات پروکسی یا پروتکل ایراد گرفته است.',
    'user_limit'=>'پاسخ پنل به سقف تعداد کاربران اشاره دارد.',
    'invalid_locations'=>'پنل به نامعتبر بودن لوکیشن اشاره دارد.',
    'missing_field'=>'پنل اعلام کرد یک فیلد الزامی وارد نشده است.',
    'invalid_fields'=>'پنل فیلدهای درخواست را نامعتبر تشخیص داد.',
    'unrecognized_detail'=>'پنل جزئیات فرستاد، اما علت از متن پاسخ قابل تشخیص نبود.',
    'no_detail'=>'پاسخ JSON پنل جزئیات خطا نداشت.',
    'empty_response'=>'بدنهٔ پاسخ خطای پنل خالی بود.',
    'non_json_response'=>'بدنهٔ پاسخ خطای پنل JSON معتبر نبود.',
];
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>پنل سفارشی API | فاکسیما</title>
  <link rel="stylesheet" href="css/theme.css">
  <link rel="stylesheet" href="css/custom_panel_api.css?v=<?= filemtime(__DIR__ . '/css/custom_panel_api.css') ?>">
  <script src="js/theme.js" defer></script>
  <script src="js/custom_panel_api_import.js?v=<?= filemtime(__DIR__ . '/js/custom_panel_api_import.js') ?>" defer></script>
</head>
<body>
<section id="container">
  <?php include __DIR__ . '/header.php'; ?>
  <section id="main-content"><main class="wrapper custom-api">
    <div class="page-head"><div>
      <h1 class="page-head__title"><?= \Faoxima\Admin\Web\Support\Icons::icon('server', 'svg-icon svg-lg') ?> پنل سفارشی API</h1>
      <p class="page-head__sub">ثبت اتصال و تنظیم مسیرهای ساخت، تمدید و تحویل سرویس</p>
    </div></div>
    <?php if ($error !== ''): ?><p class="alert alert-error" role="alert"><?= $escape($error) ?></p><?php endif ?>
    <?php if ($notice !== ''): ?><p class="alert alert-success" role="status"><?= $escape($notice) ?></p><?php endif ?>
    <?php if ($available): ?>
    <section class="card custom-api-form custom-api-import" aria-labelledby="customApiImportTitle">
      <div class="card__head">
        <h2 class="card__title" id="customApiImportTitle">ورود و خروجی فایل تنظیمات</h2>
      </div>
      <p>فایل <b dir="ltr">.faoxima.json</b> را برای پر کردن فرم باز کنید. «دانلود JSON فرم» از مقادیر فعلی خروجی می‌گیرد و برای انتقال به نصب دیگر قابل استفاده است.</p>
      <div class="custom-api-buttons">
        <label class="btn btn-outline custom-api-file-button">انتخاب فایل JSON
          <input type="file" id="customApiImportFile" accept=".json,application/json">
        </label>
        <button class="btn btn-outline" type="button" id="customApiExportFile">دانلود JSON فرم</button>
        <a class="btn btn-outline" href="#customApiEditor">تنظیم دستی</a>
      </div>
      <p id="customApiImportStatus" role="status" aria-live="polite" hidden></p>
    </section>
    <details class="card custom-api-form">
      <summary>فهرست قابلیت‌ها و محل تنظیم آن‌ها</summary>
      <ul>
        <li>در این فرم: ساخت و استعلام، تمدید و حذف، تحویل لینک و فایل، محدودیت IP و دستگاه، سرعت، شروع پس از اولین اتصال، ریست مصرف، تعویض لینک، پاک‌کردن IP ثبت‌شده و پایش CPU و RAM.</li>
        <li>در تنظیمات فاکسیما: خرید و پرداخت، کیف پول، اکانت تست، محصولات، تخفیف، اعلان‌ها، مینی‌اپ، صف فایل، بررسی دوره‌ای اتصال، کرون تمدید و حذف، گزارش و پشتیبانی.</li>
        <li>در کانکتور عمومی: امکاناتی که به احراز هویت ویژه یا چند درخواست نیاز دارند، مثل گردش‌کار اختصاصی ساخت فایل و نگاشت پیچیدهٔ لوکیشن.</li>
      </ul>
    </details>
    <?php if ($panels): ?>
      <form class="card custom-api-form" method="get">
        <h2>استفاده از قالب موجود</h2>
        <label>قالب
          <select class="form-control" name="template" required>
            <option value="">انتخاب پنل</option>
            <?php foreach ($panels as $existing): ?>
              <option value="<?= $escape($existing['code_panel']) ?>" <?= $existing['code_panel'] === $template ? 'selected' : '' ?>><?= $escape($existing['name_panel']) ?></option>
            <?php endforeach ?>
          </select>
        </label>
        <div class="custom-api-buttons">
          <button class="btn" type="submit" name="mode" value="copy">بارگذاری به‌عنوان قالب</button>
          <button class="btn" type="submit" name="mode" value="edit">ویرایش همان پنل</button>
        </div>
      </form>
    <?php endif ?>
    <?php if ($metrics): ?>
      <div class="card custom-api-form">
        <h2>مشخصات گزارش‌شده در آخرین بررسی</h2>
        <dl class="custom-api-grid">
          <?php foreach ($metrics as $metric => $amount): ?>
            <div><dt><?= $escape(CustomPanelApi::HEALTH_FIELDS[$metric] ?? $metric) ?></dt><dd><?= $escape($amount) ?></dd></div>
          <?php endforeach ?>
        </dl>
      </div>
    <?php endif ?>
    <form class="card custom-api-form" id="customApiEditor" method="post" autocomplete="off">
      <?= Csrf::fx_csrf_field() ?>
      <input type="hidden" name="edit_code" value="<?= $escape($editCode) ?>">
      <fieldset><legend>اتصال به پنل</legend>
        <div class="custom-api-grid">
          <label>نام پنل <input class="form-control" name="name" maxlength="60" required <?= $editCode === '' ? '' : 'readonly' ?> value="<?= $escape($value($data, 'name')) ?>"></label>
          <label>دامنهٔ API <input class="form-control" type="url" name="origin" dir="ltr" required <?= $editCode === '' ? '' : 'readonly' ?> placeholder="https://panel.example.org" value="<?= $escape($value($data, 'origin')) ?>"></label>
          <label>نوع احراز هویت <select class="form-control" name="auth">
            <?php foreach (['bearer'=>'Bearer ثابت', 'x-api-key'=>'X-API-Key', 'login'=>'ورود و دریافت Bearer'] as $auth => $label): ?>
              <option value="<?= $auth ?>" <?= $value($data, 'auth') === $auth ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach ?>
          </select></label>
          <label>کلید API یا رمز ورود <input class="form-control" type="password" dir="ltr" name="api_key" maxlength="500" <?= $editCode === '' ? 'required' : 'placeholder="خالی = مقدار فعلی"' ?>></label>
          <label>شناسهٔ پلن <input class="form-control" name="plan" dir="ltr" maxlength="128" required value="<?= $escape($value($data, 'plan', 'standard')) ?>">
            <?php if ($editCode !== ''): ?><small>شناسهٔ جدید، پیش‌فرض می‌شود. محصولات با شناسهٔ قبلی هم کار می‌کنند.</small><?php endif ?>
          </label>
          <label>فرمت زمان و مقدار نامحدود
            <select class="form-control" name="time_format">
              <option value="iso">ISO 8601 / null</option>
              <option value="unix" <?= $value($data, 'time_format') === 'unix' ? 'selected' : '' ?>>Unix seconds / 0</option>
            </select>
          </label>
        </div>
      </fieldset>
      <?php $loginForm = (array)($data['login'] ?? []); ?>
      <fieldset class="custom-api-login-options"><legend>ورود و تازه‌کردن توکن</legend>
        <p>همهٔ مسیرها روی همان دامنهٔ پنل هستند و با POST فراخوانی می‌شوند. اگر مسیر جدا برای تمدید ندارید، فاکسیما پس از انقضا یا پاسخ ۴۰۱ دوباره وارد می‌شود.</p>
        <div class="custom-api-grid">
          <label>نوع بدنهٔ ورود و تمدید <select class="form-control" name="login[encoding]">
            <option value="json">JSON</option>
            <option value="form" <?= $value($loginForm, 'encoding') === 'form' ? 'selected' : '' ?>>Form URL-encoded</option>
          </select></label>
          <label>نام کاربری پنل <input class="form-control" name="login[username]" dir="ltr" maxlength="500" value="<?= $escape($value($loginForm, 'username')) ?>"></label>
          <?php foreach ([
              'path'=>['مسیر POST ورود','/api/admin/token'],
              'user_field'=>['فیلد نام کاربری','username'],
              'password_field'=>['فیلد رمز','password'],
              'token_field'=>['فیلد توکن در پاسخ','access_token'],
              'expires_field'=>['فیلد مدت اعتبار به ثانیه، اختیاری','expires_in'],
              'refresh_path'=>['مسیر POST تمدید، اختیاری','/api/auth/refresh'],
              'refresh_input'=>['فیلد ارسالی توکن تمدید','refresh_token'],
              'refresh_token_field'=>['فیلد توکن تمدید در پاسخ','refresh_token'],
          ] as $key => [$label,$example]): ?>
            <label><?= $label ?><input class="form-control" name="login[<?= $key ?>]" dir="ltr" placeholder="<?= $example ?>" value="<?= $escape($value($loginForm, $key)) ?>"></label>
          <?php endforeach ?>
          <label>مقادیر ثابت ورود، اختیاری <textarea class="form-control" name="login[constants]" rows="2" dir="ltr" maxlength="8192" placeholder='{"grant_type":"password"}'><?= $escape($value($loginForm,'constants')) ?></textarea></label>
          <label>مقادیر ثابت تمدید، اختیاری <textarea class="form-control" name="login[refresh_constants]" rows="2" dir="ltr" maxlength="8192" placeholder='{"grant_type":"refresh_token"}'><?= $escape($value($loginForm,'refresh_constants')) ?></textarea></label>
        </div>
      </fieldset>
      <fieldset><legend>شناسهٔ سرویس</legend>
        <div class="custom-api-grid">
          <label>شناسه را کدام طرف تعیین می‌کند؟ <select class="form-control" name="identity_mode">
            <option value="local">فاکسیما</option>
            <option value="upstream" <?= $value($data,'identity_mode') === 'upstream' ? 'selected' : '' ?>>پنل مقصد</option>
          </select></label>
        </div>
        <p>در حالت «فاکسیما»، برای سرویس‌های جدید از نامی استفاده می‌شود که در ربات، در مدیریت همین پنل و بخش «ساخت نام کاربری» تعیین می‌کنید.</p>
        <label class="custom-api-check"><input type="checkbox" name="normalize_username" value="1" <?= empty($data['normalize_username']) ? '' : 'checked' ?>>سازگار کردن نام کاربری با پنل‌هایی که فقط حروف کوچک، عدد و زیرخط می‌پذیرند</label>
        <p>در حالت «فاکسیما»، برای سرویس جدید نامی مثل <code dir="ltr">id-leonm-943</code> به <code dir="ltr">id_leonm_943</code> تبدیل می‌شود. محدودیت طول ۳ تا ۳۲ کاراکتر است.</p>
        <div class="custom-api-grid custom-api-upstream-id">
          <label>شناسه در پاسخ ساخت <input class="form-control" name="create_id_field" dir="ltr" placeholder="data.id" value="<?= $escape($value($data,'create_id_field')) ?>"></label>
          <label>مرجع فاکسیما در پاسخ استعلام، اختیاری <input class="form-control" name="read_reference_field" dir="ltr" placeholder="data.external_id" value="<?= $escape($value($data,'read_reference_field')) ?>"></label>
          <label>مدت نگهداری Idempotency-Key در پنل به ثانیه <input class="form-control" name="idempotency_retention" type="number" min="60" max="2592000" dir="ltr" placeholder="86400" value="<?= $escape($value($data,'idempotency_retention')) ?>"></label>
          <label class="custom-api-check"><input type="checkbox" name="upstream_replay_confirm" value="1" <?= empty($data['upstream_replay_confirm']) ? '' : 'checked' ?>>پنل در تکرار همین کلید، همان شناسه را برمی‌گرداند.</label>
        </div>
        <p>با روش «پنل مقصد»، مسیر ساخت یک POST بدون شناسه است. از استعلام به بعد، فاکسیما شناسهٔ ذخیره‌شدهٔ پنل را به‌جای <code>{id}</code> می‌گذارد.</p>
      </fieldset>
      <fieldset><legend>مسیرهای API</legend>
        <p>مسیرها را از مستندات پنل وارد کنید. در مسیرهای مربوط به سرویس، فاکسیما جای <code>{id}</code> را با شناسهٔ همان سرویس پر می‌کند. مسیر تست اتصال باید خواندنی و دارای پاسخ JSON باشد.</p>
        <div class="custom-api-grid">
          <?php foreach (array_diff_key(CustomPanelApi::ROUTES, ['configs' => true]) as $route => $methods): ?>
            <label><?= $escape($routeLabels[$route]) ?>
              <span class="custom-api-route" dir="ltr">
                <select class="form-control" name="method[<?= $route ?>]" aria-label="متد <?= $escape($routeLabels[$route]) ?>">
                  <?php foreach ($methods as $method): ?>
                    <option <?= $method === $value((array)($data['method'] ?? []), $route) ? 'selected' : '' ?>><?= $method ?></option>
                  <?php endforeach ?>
                </select>
                <input class="form-control" name="path[<?= $route ?>]" dir="ltr" maxlength="400" <?= $route !== 'configs' ? 'required' : '' ?>
                  placeholder="<?= $route === 'health' ? '/api/account' : '/api/users/{id}' ?>" value="<?= $escape($value((array)($data['path'] ?? []), $route)) ?>">
              </span>
            </label>
          <?php endforeach ?>
        </div>
      </fieldset>
      <fieldset><legend>نام فیلدهای ساخت و تمدید</legend>
        <div class="custom-api-grid">
          <?php foreach ($inputLabels as $key => $label): ?>
            <label><?= $escape($label) ?><input class="form-control" name="input[<?= $key ?>]" dir="ltr" maxlength="160" placeholder="<?= $key ?>" value="<?= $escape($value((array)($data['input'] ?? []), $key)) ?>"></label>
          <?php endforeach ?>
        </div>
        <p>فیلد تودرتو را با نقطه بنویسید، مثل <code dir="ltr">limits.quota</code>. نام نمایشی و پلن اختیاری‌اند. در حالت شناسهٔ پنل، فیلد شناسهٔ بدنه می‌تواند مرجع فاکسیما باشد.</p>
        <div class="custom-api-grid">
          <label>JSON ثابت ساخت <textarea class="form-control" name="create_json" dir="ltr" rows="3" maxlength="8192" placeholder='{"proxies":{"vless":{}},"inbounds":{}}'><?= $escape($value($data,'create_json')) ?></textarea></label>
          <label>JSON ثابت تمدید <textarea class="form-control" name="renew_json" dir="ltr" rows="3" maxlength="8192"><?= $escape($value($data,'renew_json')) ?></textarea></label>
        </div>
      </fieldset>
      <fieldset><legend>خواندن پاسخ استعلام</legend>
        <p>برای فیلد تودرتو از نقطه استفاده کنید. مثلاً <code dir="ltr">data.status</code>.</p>
        <div class="custom-api-grid">
          <?php foreach ($outputLabels as $key => $label): ?>
            <label><?= $escape($label) ?><input class="form-control" name="output[<?= $key ?>]" dir="ltr" maxlength="160" required placeholder="data.<?= $key ?>" value="<?= $escape($value((array)($data['output'] ?? []), $key, $key)) ?>"></label>
          <?php endforeach ?>
          <?php foreach (['active'=>'فعال', 'disabled'=>'غیرفعال', 'expired'=>'انقضای زمانی', 'limited'=>'پایان حجم'] as $key => $label): ?>
            <label>مقدار وضعیت <?= $label ?><input class="form-control" name="status[<?= $key ?>]" dir="ltr" maxlength="40" required value="<?= $escape($value((array)($data['status'] ?? []), $key, $key)) ?>"></label>
          <?php endforeach ?>
        </div>
      </fieldset>
      <fieldset><legend>تحویل به مشتری</legend>
        <p>همهٔ خروجی‌هایی که پنل می‌دهد را تیک بزنید. مسیر خالی یعنی همان پاسخ استعلام. برای دریافت مستقیم فایل، مسیر جدا بدهید و فیلد پاسخ را خالی بگذارید.</p>
        <?php foreach (CustomPanelApi::DELIVERY as $type => $label): $item = (array)($data['delivery'][$type] ?? []); ?>
          <div class="custom-api-feature">
            <label class="custom-api-check"><input type="checkbox" name="delivery[<?= $type ?>][enabled]" value="1" <?= empty($item['enabled']) ? '' : 'checked' ?>><?= $escape($label) ?></label>
            <div class="custom-api-grid custom-api-option">
              <label>مسیر GET <input class="form-control" name="delivery[<?= $type ?>][path]" dir="ltr" placeholder="<?= $type === 'subscription' ? 'خالی = همان مسیر استعلام' : '/api/users/{id}/config' ?>" value="<?= $escape($value($item, 'path')) ?>"></label>
              <label>فیلد پاسخ <input class="form-control" name="delivery[<?= $type ?>][field]" dir="ltr" placeholder="<?= $type === 'subscription' ? 'subscription_url' : 'data.config' ?>" value="<?= $escape($value($item, 'field')) ?>"></label>
              <?php if ($type === 'subscription'): ?>
                <label>دامنهٔ عمومی اشتراک، اختیاری <input class="form-control" name="subscription_origin" dir="ltr" placeholder="https://sub.example.org" value="<?= $escape($value($data, 'subscription_origin')) ?>"></label>
                <p>دامنهٔ عمومی فقط دامنهٔ لینک اختصاصی هر سرویس را تنظیم می‌کند. مثل <code dir="ltr">https://sub.example.org</code>.</p>
                <div class="custom-api-subscription-policy">
                  <label class="custom-api-check"><input type="checkbox" name="sample_subscription" value="1" <?= empty($data['sample_subscription']) ? '' : 'checked' ?>>ارسال لینک اختصاصی کنار فایل‌های پلن کاربر نمونه</label>
                  <p class="custom-api-policy-off">خاموش · برای پلن‌های کاربر نمونه فقط فایل وایرگارد تحویل داده می‌شود.</p>
                  <p class="custom-api-policy-on">روشن · بعد از ذخیره، لینک اختصاصی همان سرویس کنار فایل‌ها ارائه می‌شود، اگر API لینک را برگرداند.</p>
                  <p>وقتی روشنش کنید که صفحهٔ اشتراک پنل فقط لوکیشن‌های مجاز همان سرویس را نمایش می‌دهد.</p>
                </div>
              <?php endif ?>
              <?php if (in_array($type, ['wireguard','openvpn'], true)): ?>
                <label class="custom-api-check"><input type="checkbox" name="delivery[<?= $type ?>][multiple]" value="1" <?= empty($item['multiple']) ? '' : 'checked' ?>>چند فایل از یک فهرست لوکیشن یا دستگاه</label>
                <div class="custom-api-grid custom-api-file-list">
                  <?php foreach ([
                      'list_path'=>['مسیر GET فهرست همان سرویس','/api/users/{id}/configs'],
                      'list_field'=>['آرایه در پاسخ فهرست، خالی = ریشه','endpoints'],
                      'item_field'=>['کلید شناسهٔ هر عضو، خالی = آیتم ساده','id'],
                      'download_path'=>['مسیر GET فایل با {item}','/api/users/{id}/config?host={item}'],
                      'download_field'=>['فیلد محتوای فایل، خالی = متن مستقیم','data.content'],
                      'filename_field'=>['فیلد نام فایل در فهرست، اختیاری','file'],
                  ] as $key => [$label,$example]): ?>
                    <label><?= $label ?><input class="form-control" name="delivery[<?= $type ?>][<?= $key ?>]" dir="ltr" placeholder="<?= $example ?>" value="<?= $escape($value($item,$key)) ?>"></label>
                  <?php endforeach ?>
                </div>
                <p>نام معتبر فایل از پنل گرفته می‌شود. برای تغییر نام یا کپشن از <a href="filenaming.php">تنظیمات ارسال فایل توسط ربات</a> استفاده کنید.</p>
              <?php endif ?>
            </div>
          </div>
        <?php endforeach ?>
      </fieldset>
      <fieldset><legend>قابلیت‌های اختیاری هنگام ساخت سرویس</legend>
        <p>سقف IP و دستگاه از محصول فاکسیما می‌آیند. سرعت برای این اتصال یک مقدار ثابت است و با همان واحدی فرستاده می‌شود که API پنل می‌خواهد.</p>
        <?php foreach (CustomPanelApi::CREATE_OPTIONS as $key => $label): $item = (array)($data['create_options'][$key] ?? []); ?>
          <div class="custom-api-feature">
            <label class="custom-api-check"><input type="checkbox" name="create_options[<?= $key ?>][enabled]" value="1" <?= empty($item['enabled']) ? '' : 'checked' ?>><?= $escape($label) ?></label>
            <div class="custom-api-grid custom-api-option">
              <label>نام فیلد در ساخت <input class="form-control" name="create_options[<?= $key ?>][field]" dir="ltr" value="<?= $escape($value($item, 'field')) ?>"></label>
              <label>مسیر همین مقدار در استعلام <input class="form-control" name="create_options[<?= $key ?>][check_field]" dir="ltr" value="<?= $escape($value($item, 'check_field')) ?>"></label>
              <?php if ($key === 'on_hold'): ?>
                <label>فیلد وضعیت در ساخت <input class="form-control" name="create_options[<?= $key ?>][state_field]" dir="ltr" value="<?= $escape($value($item, 'state_field')) ?>"></label>
                <label>مقدار وضعیت در انتظار اتصال <input class="form-control" name="create_options[<?= $key ?>][state_value]" dir="ltr" value="<?= $escape($value($item, 'state_value')) ?>"></label>
              <?php elseif (in_array($key, ['speed_limit','upload_speed','download_speed'], true)): ?>
                <label>مقدار <input class="form-control" type="number" min="1" name="create_options[<?= $key ?>][limit]" dir="ltr" value="<?= $escape($item['limit'] ?? '') ?>"></label>
                <label>واحد API <select class="form-control" name="create_options[<?= $key ?>][unit]">
                  <?php foreach (['bps','kbps','Mbps','bytes/s'] as $unit): ?><option <?= $unit === ($item['unit'] ?? '') ? 'selected' : '' ?>><?= $unit ?></option><?php endforeach ?>
                </select></label>
              <?php endif ?>
            </div>
          </div>
        <?php endforeach ?>
      </fieldset>
      <fieldset><legend>عملیات اختیاری بعد از ساخت</legend>
        <p>ریست مصرف، مصرف ترافیک را صفر می‌کند. پاک‌کردن IP ثبت‌شده، فهرست IPهای همان سرویس را در پنل مقصد خالی می‌کند.</p>
        <?php foreach (CustomPanelApi::ACTIONS as $key => $definition): $item = (array)($data['actions'][$key] ?? []); ?>
          <div class="custom-api-feature">
            <label class="custom-api-check"><input type="checkbox" name="actions[<?= $key ?>][enabled]" value="1" <?= empty($item['enabled']) ? '' : 'checked' ?>><?= $escape($definition['title']) ?></label>
            <div class="custom-api-grid custom-api-option">
              <label>متد <select class="form-control" name="actions[<?= $key ?>][method]">
                <?php foreach ($definition['methods'] as $method): ?><option <?= $method === ($item['method'] ?? '') ? 'selected' : '' ?>><?= $method ?></option><?php endforeach ?>
              </select></label>
              <label>مسیر عملیات <input class="form-control" name="actions[<?= $key ?>][path]" dir="ltr" placeholder="/api/users/{id}/action" value="<?= $escape($value($item, 'path')) ?>"></label>
              <?php if ($key === 'set_enabled'): ?>
                <label>فیلد بولی فعال یا غیرفعال <input class="form-control" name="actions[<?= $key ?>][enabled_field]" dir="ltr" value="<?= $escape($value($item, 'enabled_field')) ?>"></label>
              <?php else: ?>
                <label class="custom-api-check"><input type="checkbox" name="actions[<?= $key ?>][replay_safe]" value="1" <?= empty($item['replay_safe']) ? '' : 'checked' ?>>پنل اجرای دوبارهٔ همین درخواست را بی‌خطر می‌کند.</label>
              <?php endif ?>
            </div>
          </div>
        <?php endforeach ?>
      </fieldset>
      <fieldset><legend>مشخصات و پایش پنل</legend>
        <p>فقط برای داده‌هایی که در پاسخ مسیر تست اتصال وجود دارند مسیر فیلد بنویسید. اعداد را با واحد نوشته‌شده در برچسب بدهید.</p>
        <div class="custom-api-grid">
          <?php foreach (CustomPanelApi::HEALTH_FIELDS as $key => $label): ?>
            <label><?= $escape($label) ?><input class="form-control" name="health_fields[<?= $key ?>]" dir="ltr" placeholder="data.<?= $key ?>" value="<?= $escape($value((array)($data['health_fields'] ?? []), $key)) ?>"></label>
          <?php endforeach ?>
        </div>
      </fieldset>
      <fieldset><legend>عیب‌یابی و ثبت خطا</legend>
        <label class="custom-api-check"><input type="checkbox" name="debug" value="1" <?= empty($data['debug']) ? '' : 'checked' ?>>ثبت خطاهای ساخت اشتراک و دریافت کانفیگ</label>
        <p>پس از ذخیره و یک خرید آزمایشی، گزارش‌های همان پنل را پایین فرم ببینید. فقط مرحله، وضعیت HTTP و دلیل ثبت می‌شوند.</p>
        <?php if ($editCode !== ''): ?><a href="#customApiDebugLog">رفتن به گزارش‌های این پنل</a><?php endif ?>
      </fieldset>
      <fieldset><legend>قابلیت اختصاصی پنل</legend>
        <label>قابلیت دیگری در مستندات پنل وجود دارد؟
          <textarea class="form-control" name="other_features" rows="3" maxlength="1000" placeholder="مثلاً انتخاب گروه لوکیشن هنگام ساخت"><?= $escape($value($data, 'other_features')) ?></textarea>
        </label>
        <p>این توضیح همراه قالب ذخیره می‌شود. برای اجرای قابلیتی که در فرم نگاشت ندارد، می‌توانید آن را در آداپتور پیاده کنید.</p>
      </fieldset>
      <label class="custom-api-check"><input type="checkbox" name="contract_confirm" value="1" required <?= empty($data['contract_confirm']) ? '' : 'checked' ?>>
        طبق مستندات پنل، سرویس را می‌توان با شناسهٔ ثبت‌شده استعلام کرد، درخواست تکراری سرویس دوم نمی‌سازد و تمدید حجم کل و تاریخ نهایی را تعیین می‌کند.
      </label>
      <div class="custom-api-buttons">
        <button class="btn" name="intent" value="test">تست اتصال</button>
        <button class="btn btn-primary" name="intent" value="save"><?= $editCode === '' ? 'ثبت پنل' : 'ذخیرهٔ تغییرات' ?></button>
      </div>
    </form>
    <?php if ($editCode !== '' && in_array($editCode, array_column($panels, 'code_panel'), true)): ?>
      <?php if ($sampleSupported): ?>
        <form class="card custom-api-form" id="customApiWireguardSamples" method="post">
          <?= Csrf::fx_csrf_field() ?>
          <div class="card__head"><h2 class="card__title">ساخت پلن وایرگارد از کاربر نمونه</h2></div>
          <?php if (isset($sampleNotice)): ?>
            <p class="alert <?= $sampleNotice['ok'] ? 'alert-success' : 'alert-error' ?>" role="status"><?= $escape($sampleNotice['message']) ?></p>
          <?php endif ?>
          <p>در پنل مقصد تیک لوکیشن‌های کاربر نمونه را ذخیره کنید و نام او را اینجا بنویسید. بعد شناسهٔ این پلن را روی محصول فاکسیما بگذارید. هر مشتری فایل‌های مخصوص خودش را برای همان لوکیشن‌ها می‌گیرد.</p>
          <div class="custom-api-grid">
            <label>نام کاربری نمونه <input class="form-control" name="sample_username" dir="ltr" maxlength="120" required></label>
            <label>شناسهٔ پلن جدید <input class="form-control" name="sample_plan_id" dir="ltr" maxlength="128" placeholder="wg-gaming" required></label>
            <label>نام نمایشی پلن <input class="form-control" name="sample_plan_name" maxlength="60" required></label>
          </div>
          <?php if ($samplePlans !== []): ?>
            <ul>
              <?php foreach ($samplePlans as $sampleId => $sample): ?>
                <li><?= $escape($sample['name']) ?> <code dir="ltr"><?= $escape($sampleId) ?></code> · <?= count($sample['hosts']) ?> لوکیشن</li>
              <?php endforeach ?>
            </ul>
          <?php endif ?>
          <div><button class="btn btn-outline" name="intent" value="import_wireguard_sample">خواندن لوکیشن‌ها و ساخت پلن</button></div>
        </form>
      <?php endif ?>
      <form class="card custom-api-form" id="customApiCreateTest" method="post">
        <?= Csrf::fx_csrf_field() ?>
        <input type="hidden" name="test_panel" value="<?= $escape($editCode) ?>">
        <div class="card__head"><h2 class="card__title">تست ساخت با نام دلخواه</h2></div>
        <?php if (isset($lastTest)): ?>
          <p class="alert <?= $lastTest['ok'] ? 'alert-success' : 'alert-error' ?>" role="status"><?= $escape($lastTest['message']) ?></p>
        <?php endif ?>
        <p>با تنظیمات ذخیره‌شده، یک سرویس واقعی آزمایشی یک‌ساعته با حجم ۱۰ مگابایت در پنل مقصد ساخته می‌شود. از کیف پول کسی کسر نمی‌شود.</p>
        <label>نام کاربری آزمایشی <input class="form-control" name="test_username" dir="ltr" minlength="3" maxlength="32" pattern="[A-Za-z0-9_]{3,32}" placeholder="mmdtestw" required></label>
        <label class="custom-api-check"><input type="checkbox" name="confirm_test_create" value="1" required>ساخت سرویس آزمایشی در پنل مقصد را تأیید می‌کنم.</label>
        <div><button class="btn btn-outline" name="intent" value="test_create">ساخت آزمایشی</button></div>
      </form>
      <section id="customApiDebugLog" class="card custom-api-form" aria-labelledby="customApiDebugTitle">
        <div class="card__head"><h2 class="card__title" id="customApiDebugTitle">آخرین خطاهای این پنل</h2></div>
        <?php if (!$debugRows): ?>
          <p>در گزارش امروز این پنل خطایی پیدا نشد. برای ثبت خطاهای بعدی، عیب‌یابی را فعال و ذخیره کنید.</p>
        <?php else: ?>
          <ul class="custom-api-debug-list">
            <?php foreach ($debugRows as $row): ?>
              <li>
                <strong><?= $escape($debugStages[$row['stage']] ?? $row['stage']) ?></strong>
                <span><?= $escape($debugReasons[$row['reason']] ?? $row['reason']) ?></span>
                <div dir="ltr"><code><?= $escape($row['at']) ?></code>
                  <code><?= $escape($row['trace']) ?></code>
                  <?php if (!empty($row['http'])): ?><code>HTTP <?= (int)$row['http'] ?></code><?php endif ?>
                  <?php if (!empty($row['curl'])): ?><code>cURL <?= (int)$row['curl'] ?></code><?php endif ?>
                </div>
                <?php if (isset($row['upstream_error']['kind'], $upstreamErrorLabels[$row['upstream_error']['kind']])): ?>
                  <span><?= $escape($upstreamErrorLabels[$row['upstream_error']['kind']]) ?></span>
                  <?php if (!empty($row['upstream_error']['fields'])): ?>
                    <div dir="ltr">
                      <?php foreach ($row['upstream_error']['fields'] as $field): ?><code><?= $escape($field) ?></code><?php endforeach ?>
                    </div>
                  <?php endif ?>
                <?php endif ?>
                <?php if (isset($row['request_shape']['id_length'])): $shape = $row['request_shape']; ?>
                  <span>شناسهٔ ارسالی <?= (int)$shape['id_length'] ?> کاراکتر <?= !empty($shape['id_has_hyphen']) ? 'با خط تیره' : 'بدون خط تیره' ?></span>
                  <?php if (isset($shape['configured_id_format'])): ?>
                    <span>قالب شناسهٔ این درخواست <code dir="ltr"><?= $escape($shape['configured_id_format']) ?></code></span>
                  <?php endif ?>
                  <?php if (isset($shape['proxies_has_vless'])): ?>
                    <span>شیء <code dir="ltr">proxies.vless</code> در درخواست <?= $shape['proxies_has_vless'] ? 'وجود دارد.' : 'وجود ندارد.' ?></span>
                  <?php endif ?>
                  <?php if (!empty($shape['fields'])): ?>
                    <div dir="ltr">
                      <?php foreach ($shape['fields'] as $field => $type): ?><code><?= $escape($field) ?> · <?= $escape($type) ?></code><?php endforeach ?>
                    </div>
                  <?php endif ?>
                <?php endif ?>
              </li>
            <?php endforeach ?>
          </ul>
        <?php endif ?>
        <div><a class="btn btn-outline" href="custom_panel_api.php?mode=edit&amp;template=<?= rawurlencode($editCode) ?>#customApiDebugLog">به‌روزرسانی گزارش</a></div>
      </section>
    <?php endif ?>
    <?php if ($ipResetPanels): ?>
    <form class="card custom-api-form" method="post">
      <?= Csrf::fx_csrf_field() ?>
      <h2>پاک‌کردن IPهای ثبت‌شدهٔ یک سرویس</h2>
      <div class="custom-api-grid">
        <label>پنل <select class="form-control" name="reset_panel" required>
          <option value="">انتخاب پنل</option>
          <?php foreach ($ipResetPanels as $row): ?><option value="<?= $escape($row['code_panel']) ?>"><?= $escape($row['name_panel']) ?></option><?php endforeach ?>
        </select></label>
        <label>نام سرویس در فاکسیما <input class="form-control" name="reset_user" maxlength="191" dir="ltr" required></label>
      </div>
      <label class="custom-api-check"><input type="checkbox" name="reset_confirm" value="1" required>پاک‌سازی IPهای ثبت‌شدهٔ همین سرویس را تأیید می‌کنم.</label>
      <button class="btn" name="intent" value="reset_ips">پاک‌کردن IPها</button>
    </form>
    <?php endif ?>
    <?php endif ?>
  </main></section>
</section>
</body>
</html>
