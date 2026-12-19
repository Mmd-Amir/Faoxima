<?php

namespace Faoxima\Payments\Gateways\Blufox;

use PDO;
use Throwable;

final class AdminApi
{
    private const MAX_BODY = 16384;
    private const LOGIN_WINDOW_SECONDS = 600;
    private const LOGIN_MAX_ATTEMPTS = 5;
    private const DEPOSIT_PAGE_SIZE = 5;
    private const RECORDS_UNAVAILABLE = 'تشخیص درگاه واریزها ممکن نیست (ساختار پایگاه داده در دسترس نیست). فهرست و شمارش واریزها نمایش داده نمی‌شود.';

    public static function emit(int $http, array $payload): void
    {
        $GLOBALS['__blufox_response_sent'] = true;
        if (!headers_sent()) {
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: no-referrer');
            header('Pragma: no-cache');
        }
        \Faoxima\Api\Runtime\Response::emitJson($http, $payload);
        exit;
    }

    public static function ok(array $data = [], string $message = ''): void
    {
        self::emit(200, ['ok' => true, 'message' => $message, 'data' => $data]);
    }

    public static function fail(int $http, string $code, string $message = ''): void
    {
        self::emit($http, ['ok' => false, 'error' => ['code' => $code, 'message' => $message !== '' ? $message : Connection::errorLabel($code)]]);
    }

    private static function secureRequest(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if (strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https') {
            return true;
        }
        $forwarded = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        if ($forwarded === 'https') {
            return true;
        }
        if ($forwarded === 'http') {
            return false;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return $remote !== '' && filter_var($remote, FILTER_VALIDATE_IP) !== false
            && filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private static function header(string $name): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($_SERVER[$key]) ? trim((string) $_SERVER[$key]) : '';
    }

    private static function authenticate(): array
    {
        $botToken = (string) ($GLOBALS['APIKEY'] ?? '');
        if ($botToken === '') {
            self::fail(503, 'not_configured', 'ربات پیکربندی نشده است.');
        }
        $initData = self::header('X-Telegram-Init-Data');
        if ($initData === '' || strlen($initData) > 8192) {
            self::fail(401, 'auth_required', 'این صفحه فقط از داخل تلگرام و توسط مدیر قابل استفاده است.');
        }
        try {
            $tgUser = \Faoxima\Api\Runtime\Auth::validateInitData($initData, $botToken);
        } catch (Throwable $e) {
            self::fail(401, 'auth_invalid', 'اعتبار نشست تلگرام تأیید نشد. صفحه را ببندید و دوباره از ربات باز کنید.');
        }
        $userId = (int) ($tgUser['id'] ?? 0);
        $admin = $userId > 0 ? \Faoxima\Core\Database\Db::select('admin', '*', 'id_admin', (string) $userId, 'select', ['cache' => false]) : null;
        if (!is_array($admin) || (string) ($admin['rule'] ?? '') !== 'administrator') {
            self::fail(403, 'forbidden', 'دسترسی به بلو فاکس فقط برای مدیر کل مجاز است.');
        }
        return ['id' => (string) $userId, 'admin' => $admin];
    }

    private static function body(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        if (strlen($raw) > self::MAX_BODY) {
            self::fail(413, 'validation', 'حجم درخواست بیش از حد مجاز است.');
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            self::fail(400, 'validation', 'درخواست نامعتبر است.');
        }
        return $data;
    }

    public static function dispatch(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::fail(405, 'validation', 'فقط درخواست POST پذیرفته می‌شود.');
        }
        if (!self::secureRequest()) {
            self::fail(403, 'https_required', 'دسترسی فقط از طریق HTTPS مجاز است.');
        }
        $actor = self::authenticate();
        $pdo = Settings::pdo($GLOBALS['pdo'] ?? null);
        if (!($pdo instanceof PDO)) {
            self::fail(503, 'storage_unavailable', 'پایگاه داده در دسترس نیست.');
        }
        $body = self::body();
        $action = is_string($body['action'] ?? null) ? $body['action'] : '';
        switch ($action) {
            case 'state':
                self::ok(self::state($pdo));
                return;
            case 'refresh':
                self::refresh($pdo);
                return;
            case 'test':
                self::ok(['test' => Connection::test($pdo, self::routeForm($body))]);
                return;
            case 'route_save':
                self::routeSave($pdo, $body);
                return;
            case 'login':
                self::login($pdo, $actor, $body);
                return;
            case 'otp':
                self::otp($pdo, $body);
                return;
            case 'logout':
                self::logout($pdo);
                return;
            case 'accounts':
                self::accounts($pdo);
                return;
            case 'cards':
                self::cards($pdo, $body);
                return;
            case 'select_account':
                self::selectAccount($pdo, $body);
                return;
            case 'settings_save':
                self::settingsSave($pdo, $body);
                return;
            case 'deposits':
                $page = min(intdiv(PHP_INT_MAX, self::DEPOSIT_PAGE_SIZE), max(0, (int) ($body['page'] ?? 0)));
                $filter = is_string($body['filter'] ?? null) ? $body['filter'] : 'all';
                if (!Deposits::ensureSchema($pdo)) {
                    self::fail(503, 'gateway_unknown', self::RECORDS_UNAVAILABLE);
                }
                self::ok(Deposits::list($pdo, $filter, $page * self::DEPOSIT_PAGE_SIZE, self::DEPOSIT_PAGE_SIZE) + ['page' => $page, 'page_size' => self::DEPOSIT_PAGE_SIZE, 'filter' => $filter]);
                return;
            case 'review_open':
                self::reviewOpen($pdo, $actor, (int) ($body['deposit_id'] ?? 0));
                return;
        }
        self::fail(400, 'validation', 'عملیات نامعتبر است.');
    }

    private static function refresh(PDO $pdo): void
    {
        $error = '';
        if (Settings::accountReady(Settings::account($pdo))) {
            if (!Requirements::ok()) {
                $error = Connection::errorLabel('capability_missing');
            } else {
                $built = BluClient::fromSettings($pdo, 8);
                if ($built['client'] instanceof BluClient) {
                    $check = Connection::accountCheck($pdo, $built['client']);
                    if (empty($check['ok'])) {
                        $error = (string) $check['message'];
                    }
                } else {
                    $error = Connection::errorLabel($built['error']);
                }
            }
        }
        self::ok(self::state($pdo) + ['refresh_error' => $error]);
    }

    private static function state(PDO $pdo): array
    {
        $account = Settings::account($pdo);
        [$feeMin, $feeMax] = Settings::feeRange($pdo);
        [$amountMin, $amountMax] = Settings::amountRange($pdo);
        $recordsAvailable = Deposits::ensureSchema($pdo);
        $recent = $recordsAvailable ? Deposits::list($pdo, 'all', 0, self::DEPOSIT_PAGE_SIZE) : ['rows' => [], 'total' => 0];
        return [
            'overview' => Connection::overview($pdo),
            'account' => [
                'ready' => Settings::accountReady($account),
                'deposit_number_masked' => Settings::maskAccount($account['deposit_number']),
                'deposit_number' => $account['deposit_number'],
                'iban' => $account['iban'],
                'card_masked' => Settings::maskCard($account['card_number']),
                'card_number' => $account['card_number'],
                'card_holder' => $account['card_holder'],
                'card_verified' => $account['card_verified_at'] > 0,
                'owner' => $account['owner'],
                'linked_at' => $account['linked_at'],
                'open_invoices' => self::openInvoiceCount($pdo, $account['scope']),
            ],
            'settings' => [
                'enabled' => Settings::enabled($pdo),
                'auto_confirm' => Settings::autoConfirm($pdo),
                'lifetime_min' => Settings::lifetimeMinutes($pdo),
                'lifetime_bounds' => [Settings::LIFETIME_MIN_MINUTES, Settings::LIFETIME_MAX_MINUTES],
                'fee_min' => $feeMin,
                'fee_max' => $feeMax,
                'fee_bounds' => [RX_SBV_FEE_MIN, RX_SBV_FEE_MAX],
                'amount_min' => $amountMin,
                'amount_max' => $amountMax,
                'display_name' => Settings::displayName($pdo),
                'display_name_max' => Settings::DISPLAY_NAME_MAX_LENGTH,
                'receipt_enabled' => Settings::receiptEnabled($pdo),
                'receipt_delay_min' => Settings::receiptDelayMinutes($pdo),
                'suggest_range_toman' => Settings::suggestRangeToman($pdo),
                'match_mode' => Settings::matchMode($pdo),
                'cashback' => Settings::cashback($pdo),
                'cashback_scope_options' => \Faoxima\Cashback\Eligibility::cashbackScopeOptionMap(),
                'route' => Settings::route($pdo),
                'proxy_profiles' => Settings::proxyProfiles($pdo),
                'secret_store' => Settings::secretStoreAvailable(),
            ],
            'records_error' => $recordsAvailable ? '' : self::RECORDS_UNAVAILABLE,
            'counts' => Deposits::counts($pdo),
            'recent' => $recent['rows'],
            'recent_total' => $recent['total'],
            'server_now' => time(),
        ];
    }

    private static function openInvoiceCount(PDO $pdo, string $scope): int
    {
        if ($scope === '' || !\Faoxima\Payments\Receipts\Settings::hasSchema($pdo)) {
            return 0;
        }
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM card_sms_payment WHERE scope = ? AND state IN ('open', 'matched', 'review')");
            $stmt->execute([$scope]);
            return (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    private static function routeForm(array $body): array
    {
        $form = is_array($body['route'] ?? null) ? $body['route'] : [];
        return [
            'mode' => ($form['mode'] ?? '') === 'socks5' ? 'socks5' : 'direct',
            'source' => ($form['source'] ?? '') === 'profile' ? 'profile' : 'custom',
            'profile_id' => (int) ($form['profile_id'] ?? 0),
            'host' => is_string($form['host'] ?? null) ? $form['host'] : '',
            'port' => is_scalar($form['port'] ?? null) ? (string) $form['port'] : '',
            'username' => is_string($form['username'] ?? null) ? $form['username'] : '',
            'password' => is_string($form['password'] ?? null) ? $form['password'] : '',
            'keep_password' => !empty($form['keep_password']),
            'clear_password' => !empty($form['clear_password']),
        ];
    }

    private static function routeSave(PDO $pdo, array $body): void
    {
        $saved = Settings::saveRoute($pdo, self::routeForm($body));
        if (empty($saved['ok'])) {
            $reason = (string) ($saved['reason'] ?? 'validation');
            $fields = is_array($saved['errors'] ?? null) ? $saved['errors'] : [];
            self::emit(422, ['ok' => false, 'error' => [
                'code' => $reason,
                'message' => Connection::errorLabel($reason) . ($fields !== [] ? ' ' . implode(' ', array_map('strval', $fields)) : ''),
                'fields' => $fields,
            ]]);
        }
        $resolved = Settings::routeEndpoint($pdo);
        self::ok(['route' => $saved['route'], 'label' => $resolved['label']], 'مسیر اتصال ذخیره شد؛ مینی‌اپ و همگام‌سازی زمان‌بندی‌شده از همین مسیر استفاده می‌کنند.');
    }

    private static function client(PDO $pdo): BluClient
    {
        $built = BluClient::fromSettings($pdo);
        if (!$built['client'] instanceof BluClient) {
            $code = (string) $built['error'];
            self::fail(409, $code, Connection::errorLabel($code) . ' حالت SOCKS5 همچنان انتخاب‌شده باقی می‌ماند؛ پراکسی را اصلاح کنید یا حالت مستقیم را ذخیره کنید.');
        }
        return $built['client'];
    }

    private static function clientFail(array $res): void
    {
        $code = (string) ($res['error'] ?? 'internal_error');
        $detail = trim((string) ($res['message'] ?? ''));
        $http = 422;
        if (Connection::isNetworkError($code)) {
            $http = 502;
        } elseif ($code === 'busy') {
            $http = 409;
        } elseif ($code === 'capability_missing' || $code === 'session_store_unavailable' || $code === 'crypto_unavailable') {
            $http = 503;
        }
        self::fail($http, $code, Connection::errorLabel($code) . ($detail !== '' ? ' (' . $detail . ')' : ''));
    }

    private static function loginAllowed(PDO $pdo): bool
    {
        $data = Settings::getJson($pdo, 'blufox_login_attempts');
        $now = time();
        $list = array_values(array_filter(is_array($data['at'] ?? null) ? $data['at'] : [], static function ($t) use ($now) {
            return is_int($t) && $t > $now - self::LOGIN_WINDOW_SECONDS;
        }));
        if (count($list) >= self::LOGIN_MAX_ATTEMPTS) {
            return false;
        }
        $list[] = $now;
        Settings::setJson($pdo, 'blufox_login_attempts', ['at' => $list]);
        return true;
    }

    private static function login(PDO $pdo, array $actor, array $body): void
    {
        $username = is_string($body['username'] ?? null) ? trim($body['username']) : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        if ($username === '' || strlen($username) > 64 || preg_match('/[\x00-\x1F\s]/', $username) || $password === '' || strlen($password) > 128) {
            self::fail(422, 'validation', 'نام کاربری و رمز عبور بلو را وارد کنید.');
        }
        if (!self::loginAllowed($pdo)) {
            self::fail(429, 'rate_limited', 'تعداد تلاش‌های ورود زیاد است؛ ۱۰ دقیقه دیگر دوباره تلاش کنید.');
        }
        $res = self::client($pdo)->login($username, $password);
        $password = '';
        if (empty($res['ok'])) {
            self::clientFail($res);
        }
        if (!empty($res['otp_required'])) {
            Settings::setAuthState($pdo, 'otp_required');
            self::ok(['otp_required' => true], 'کد تأیید ارسال‌شده از طرف بلو را وارد کنید.');
        }
        Settings::setAuthState($pdo, 'connected');
        Settings::log('LOGIN', 'Blu session established', ['admin' => $actor['id']]);
        self::ok(['otp_required' => false], 'ورود به حساب بلو انجام شد.');
    }

    private static function otp(PDO $pdo, array $body): void
    {
        $code = is_string($body['code'] ?? null) ? TransactionParser::digits(trim($body['code'])) : '';
        if (!preg_match('/^\d{4,8}$/', $code)) {
            self::fail(422, 'validation', 'کد تأیید باید ۴ تا ۸ رقم باشد.');
        }
        $res = self::client($pdo)->verifyOtp($code);
        if (empty($res['ok'])) {
            self::clientFail($res);
        }
        Settings::setAuthState($pdo, 'connected');
        self::ok(['connected' => true], 'حساب بلو با موفقیت متصل شد.');
    }

    private static function logout(PDO $pdo): void
    {
        $cleared = (new BluClient($pdo, new BluTransport(null)))->disconnect();
        Settings::setAuthState($pdo, 'disconnected');
        self::ok(['cleared' => $cleared], $cleared ? 'نشست بلو و اطلاعات ورود از سرور حذف شد. برای ادامه همگام‌سازی دوباره وارد شوید.' : 'حذف نشست ذخیره‌شده ناموفق بود.');
    }

    private static function accounts(PDO $pdo): void
    {
        $res = self::client($pdo)->deposits();
        if (empty($res['ok'])) {
            self::clientFail($res);
        }
        $list = [];
        foreach ($res['accounts'] as $item) {
            $item['deposit_number_masked'] = Settings::maskAccount($item['deposit_number']);
            $list[] = $item;
        }
        self::ok(['accounts' => $list]);
    }

    private static function cards(PDO $pdo, array $body): void
    {
        $deposit = preg_replace('/\D+/', '', (string) ($body['deposit_number'] ?? ''));
        if ($deposit === '') {
            self::fail(422, 'validation', 'حساب را انتخاب کنید.');
        }
        $res = self::client($pdo)->cards($deposit);
        if (empty($res['ok'])) {
            self::ok(['cards' => [], 'available' => false, 'message' => Connection::errorLabel((string) $res['error'])]);
        }
        self::ok(['cards' => $res['cards'], 'available' => true]);
    }

    private static function selectAccount(PDO $pdo, array $body): void
    {
        $deposit = preg_replace('/\D+/', '', (string) ($body['deposit_number'] ?? ''));
        $card = preg_replace('/\D+/', '', TransactionParser::digits((string) ($body['card_number'] ?? '')));
        $current = Settings::account($pdo);
        if ($current['deposit_number'] !== '' && $current['deposit_number'] !== $deposit && self::openInvoiceCount($pdo, $current['scope']) > 0) {
            self::fail(409, 'open_invoices_exist', 'برای حساب فعلی فاکتور باز وجود دارد؛ تا پایان مهلت آن‌ها امکان تغییر حساب دریافت نیست.');
        }
        $client = self::client($pdo);
        $res = $client->deposits();
        if (empty($res['ok'])) {
            self::clientFail($res);
        }
        $selected = null;
        foreach ($res['accounts'] as $item) {
            if ($item['deposit_number'] === $deposit) {
                $selected = $item;
                break;
            }
        }
        if ($selected === null) {
            self::fail(422, 'account_missing', Connection::errorLabel('account_missing'));
        }
        $cards = $client->cards($deposit);
        $known = !empty($cards['ok']) ? array_column($cards['cards'], 'card_number') : [];
        $keptPrevious = false;
        if ($known !== []) {
            if (!in_array($card, $known, true)) {
                self::fail(422, 'card_unverified', 'کارت انتخاب‌شده در فهرست کارت‌های این حساب در بلو نیست و ذخیره نشد.');
            }
            $verifiedAt = time();
        } elseif ($current['deposit_number'] === $deposit && $current['card_number'] !== '' && $current['card_verified_at'] > 0) {
            $card = $current['card_number'];
            $verifiedAt = $current['card_verified_at'];
            $keptPrevious = true;
        } else {
            self::fail(422, 'card_unverified', 'بلو فهرست کارت‌های این حساب را برنگرداند' . (!empty($cards['ok']) ? '' : ' (' . Connection::errorLabel((string) ($cards['error'] ?? '')) . ')') . '؛ تا تأیید کارت توسط بلو، کارت جدید ذخیره نمی‌شود. بعداً دوباره تلاش کنید.');
        }
        $holder = is_string($body['card_holder'] ?? null) ? trim($body['card_holder']) : '';
        $saved = Settings::saveAccount($pdo, [
            'deposit_number' => $deposit,
            'iban' => $selected['iban'],
            'cards' => $known !== [] ? $known : ($keptPrevious ? $current['cards'] : []),
            'card_number' => $card,
            'card_holder' => $holder !== '' ? $holder : ($keptPrevious && $current['card_holder'] !== '' ? $current['card_holder'] : $selected['owner']),
            'owner' => $selected['owner'],
            'card_verified_at' => $verifiedAt,
        ]);
        if (empty($saved['ok'])) {
            if ((string) $saved['reason'] === \Faoxima\Payments\Receipts\AccountSeparation::REASON) {
                self::fail(409, 'shared_receiving_account', \Faoxima\Payments\Receipts\AccountSeparation::MESSAGE);
            }
            self::fail(422, 'validation', 'ذخیره حساب دریافت ناموفق بود (' . (string) $saved['reason'] . ').');
        }
        Settings::setJson($pdo, 'blufox_balance', [
            'available_rial' => $selected['available_rial'],
            'current_rial' => $selected['current_rial'],
            'at' => time(),
        ]);
        self::ok(['account' => self::state($pdo)['account']], $keptPrevious ? 'فهرست کارت‌ها از بلو دریافت نشد؛ کارت تأییدشده قبلی حفظ شد.' : 'حساب و کارت دریافت ذخیره شد.');
    }

    private static function settingsSave(PDO $pdo, array $body): void
    {
        $cashback = array_key_exists('cashback', $body) ? self::validateCashback($body['cashback']) : null;
        $lifetime = array_key_exists('lifetime_min', $body) ? (int) $body['lifetime_min'] : Settings::lifetimeMinutes($pdo);
        $delay = array_key_exists('receipt_delay_min', $body) ? (int) $body['receipt_delay_min'] : Settings::receiptDelayMinutes($pdo);
        if ($lifetime < Settings::LIFETIME_MIN_MINUTES || $lifetime > Settings::LIFETIME_MAX_MINUTES) {
            self::fail(422, 'validation', 'مهلت پرداخت باید بین ' . Settings::LIFETIME_MIN_MINUTES . ' و ' . Settings::LIFETIME_MAX_MINUTES . ' دقیقه باشد.');
        }
        if ($delay < 0 || $delay >= $lifetime) {
            self::fail(422, 'validation', 'تأخیر ارسال رسید باید صفر یا بیشتر و کمتر از مهلت پرداخت باشد.');
        }
        $range = array_key_exists('suggest_range_toman', $body) ? (int) $body['suggest_range_toman'] : null;
        if ($range !== null && ($range < RX_SBV_SUGGEST_RANGE_MIN_TOMAN || $range > RX_SBV_SUGGEST_RANGE_MAX_TOMAN)) {
            self::fail(422, 'validation', 'محدوده پیشنهاد باید بین ' . RX_SBV_SUGGEST_RANGE_MIN_TOMAN . ' و ' . RX_SBV_SUGGEST_RANGE_MAX_TOMAN . ' تومان باشد.');
        }
        $name = array_key_exists('display_name', $body) && is_string($body['display_name']) ? trim($body['display_name']) : null;
        if ($name !== null && mb_strlen($name, 'UTF-8') > Settings::DISPLAY_NAME_MAX_LENGTH) {
            self::fail(422, 'validation', 'نام نمایشی حداکثر ' . Settings::DISPLAY_NAME_MAX_LENGTH . ' نویسه است.');
        }
        $change = [];
        if (array_key_exists('enabled', $body)) {
            $change['blufox_on'] = !empty($body['enabled']);
        }
        if (array_key_exists('auto_confirm', $body)) {
            $change['blufox_auto'] = !empty($body['auto_confirm']);
        }
        if ((!empty($change['blufox_on']) || !empty($change['blufox_auto'])) && !\Faoxima\Payments\Receipts\AccountSeparation::configurationAllowed($pdo, $change)) {
            self::fail(409, 'shared_receiving_account', \Faoxima\Payments\Receipts\AccountSeparation::MESSAGE);
        }
        if (!Settings::setTiming($pdo, $lifetime, $delay)) {
            self::fail(422, 'validation', 'ذخیره زمان‌بندی ناموفق بود.');
        }
        if (array_key_exists('fee_min', $body) || array_key_exists('fee_max', $body)) {
            [$curMin, $curMax] = Settings::feeRange($pdo);
            if (!Settings::setFeeRange($pdo, (int) ($body['fee_min'] ?? $curMin), (int) ($body['fee_max'] ?? $curMax))) {
                self::fail(422, 'validation', 'بازه کارمزد شناسایی باید بین ' . RX_SBV_FEE_MIN . ' و ' . RX_SBV_FEE_MAX . ' تومان و حداقل ۱۰ مقدار متفاوت باشد.');
            }
        }
        if (array_key_exists('amount_min', $body) || array_key_exists('amount_max', $body)) {
            [$curMin, $curMax] = Settings::amountRange($pdo);
            if (!Settings::setAmountRange($pdo, (int) ($body['amount_min'] ?? $curMin), (int) ($body['amount_max'] ?? $curMax))) {
                self::fail(422, 'validation', 'حداقل و حداکثر مبلغ معتبر نیست.');
            }
        }
        if ($range !== null) {
            Settings::setSuggestRangeToman($pdo, $range);
        }
        if ($name !== null && $name !== Settings::displayName($pdo)) {
            Settings::setDisplayName($pdo, $name);
        }
        if (array_key_exists('match_mode', $body)) {
            Settings::setMatchMode($pdo, (string) $body['match_mode']);
        }
        if (array_key_exists('receipt_enabled', $body)) {
            Settings::setReceiptEnabled($pdo, !empty($body['receipt_enabled']));
        }
        if (array_key_exists('enabled', $body) && empty($body['enabled']) && !Settings::setEnabled($pdo, false)) {
            self::fail(500, 'settings_write_failed', 'غیرفعال‌سازی بلو فاکس ذخیره نشد.');
        }
        if (array_key_exists('auto_confirm', $body) && !Settings::setAutoConfirm($pdo, !empty($body['auto_confirm']))) {
            self::fail(500, 'settings_write_failed', 'وضعیت تأیید خودکار ذخیره نشد.');
        }
        if (!empty($body['enabled'])) {
            if (!Settings::accountReady(Settings::account($pdo))) {
                self::fail(409, 'account_missing', 'ابتدا حساب و کارت دریافت را انتخاب کنید.');
            }
            if (!Settings::setEnabled($pdo, true)) {
                self::fail(500, 'settings_write_failed', 'فعال‌سازی بلو فاکس ذخیره نشد.');
            }
        }
        if ($cashback !== null && $cashback !== Settings::cashback($pdo) && !Settings::setCashback($pdo, $cashback)) {
            self::fail(500, 'settings_write_failed', 'ذخیره تنظیمات کش‌بک ناموفق بود.');
        }
        self::ok(['settings' => self::state($pdo)['settings']], 'تنظیمات ذخیره شد.');
    }

    private static function validateCashback($input): array
    {
        $percent = is_array($input) ? ($input['percent'] ?? null) : null;
        if (!is_int($percent) || $percent < 0 || $percent > 100) {
            self::fail(422, 'validation', 'درصد کش‌بک باید یک عدد صحیح بین ۰ تا ۱۰۰ باشد.');
        }
        $target = $input['target'] ?? null;
        if (!is_string($target) || !preg_match('/\A(?:all|firstpurchase|custom:[1-9][0-9]{0,3})\z/', $target)) {
            self::fail(422, 'validation', 'جامعه هدف کش‌بک یا تعداد روزهای ثبت‌نام معتبر نیست.');
        }
        $scopes = $input['scopes'] ?? null;
        $options = \Faoxima\Cashback\Eligibility::cashbackScopeDefault();
        if (!is_array($scopes) || $scopes === [] || count($scopes) > count($options)) {
            self::fail(422, 'validation', 'حداقل یک نوع پرداخت را برای کش‌بک انتخاب کنید.');
        }
        foreach ($scopes as $scope) {
            if (!in_array($scope, $options, true)) {
                self::fail(422, 'validation', 'نوع پرداخت انتخاب‌شده برای کش‌بک معتبر نیست.');
            }
        }
        return ['percent' => $percent, 'target' => $target, 'scopes' => array_values(array_intersect($options, $scopes))];
    }

    private static function reviewOpen(PDO $pdo, array $actor, int $depositId): void
    {
        $dep = \Faoxima\Payments\Receipts\ReceiptOrders::deposit($pdo, $depositId);
        if (!is_array($dep) || !Settings::isBlufoxScope((string) ($dep['scope'] ?? ''))) {
            self::fail(404, 'validation', 'واریز پیدا نشد.');
        }
        $row = Deposits::present($dep);
        $keyboard = ['inline_keyboard' => [[['text' => '🔎 بررسی واریز و تطبیق دستی', 'callback_data' => 'sbv_d_' . $depositId]]]];
        if ($row['order_id'] !== '') {
            $keyboard['inline_keyboard'][] = [['text' => '🧾 بررسی پرداخت ' . $row['order_id'], 'callback_data' => 'sbv_o_' . $row['order_id']]];
        }
        $text = "🦊 <b>بررسی واریز بلو فاکس</b>\n\n"
            . "<blockquote>💰 مبلغ: " . number_format((int) $row['amount_rial']) . " ریال</blockquote>\n"
            . "<blockquote>🕒 زمان بانکی: " . htmlspecialchars($row['bank_at'] ? \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_clock((int) $row['bank_at'], true) : '—', ENT_QUOTES, 'UTF-8') . "</blockquote>\n"
            . "<blockquote>📌 وضعیت: " . htmlspecialchars($row['note_label'] !== '' ? $row['note_label'] : $row['state'], ENT_QUOTES, 'UTF-8') . "</blockquote>";
        if (!function_exists('sendmessage')) {
            self::fail(503, 'not_configured', 'ارسال پیام در این محیط ممکن نیست.');
        }
        sendmessage($actor['id'], $text, json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'HTML');
        self::ok([], 'کارت بررسی در چت ربات برای شما ارسال شد.');
    }
}
