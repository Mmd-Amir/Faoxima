<?php

namespace Faoxima\Telegram\Routing;

use PDO;
use Throwable;

final class DeepLinkEntry
{
    private const PAYMENT_VIEWS = [
        'tonpay' => 'tpc_view_',
        'atlaspay' => 'apc_view_',
        'rialit' => 'rl_view_',
        'tetraminator' => 'tm_view_',
        'blufox' => 'bfx_view_',
    ];
    private const OPEN_PAYMENT_STATUSES = ['Unpaid', 'pending', 'waiting', 'processing', 'reconciling'];
    private const PHONE_TTL = 1800;

    private static string $catalogView = '';
    private static array $sourceCache = [];

    public static function showsProductsDirectly(): bool
    {
        return self::$catalogView === 'products';
    }

    public static function classify(PDO $pdo, $payload): array
    {
        $payload = trim((string) $payload);
        if (strpos($payload, DeepLinks::PREFIX) === 0) {
            if (self::isRecordedSource($pdo, $payload)) {
                return ['kind' => 'legacy'];
            }
            $route = DeepLinks::fromPayload($payload);
            return $route === null ? ['kind' => 'invalid'] : ['kind' => 'route', 'route' => $route];
        }
        $route = DeepLinks::fromPayload($payload);
        return $route === null ? ['kind' => 'legacy'] : ['kind' => 'route', 'route' => $route];
    }

    private static function isRecordedSource(PDO $pdo, string $payload): bool
    {
        if (isset(self::$sourceCache[$payload])) {
            return self::$sourceCache[$payload];
        }
        try {
            $stmt = $pdo->prepare('SELECT 1 FROM user WHERE `source` = ? LIMIT 1');
            $stmt->execute([$payload]);
            $found = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();
        } catch (Throwable $e) {
            error_log('[route_source] ' . $e->getMessage());
            $found = false;
        }
        return self::$sourceCache[$payload] = $found;
    }

    public static function unavailableReason(?string $feature, array $setting, ?array $user = null): ?string
    {
        if ($feature === null || $feature === '') {
            return null;
        }
        $layout = (string) ($setting['keyboardmain'] ?? '');
        if (strpos($feature, 'kb:') === 0) {
            return \Faoxima\Telegram\Support\Transport::check_active_btn($layout, substr($feature, 3)) ? null : 'button_disabled';
        }
        if ($feature === 'affiliates') {
            if (!\Faoxima\Telegram\Support\Transport::check_active_btn($layout, 'text_affiliates')) {
                return 'button_disabled';
            }
            return ($setting['affiliatesstatus'] ?? '') === 'offaffiliates' ? 'feature_disabled' : null;
        }
        if ($feature === 'agent') {
            if (($setting['statusagentrequest'] ?? '') !== 'onrequestagent') {
                return 'feature_disabled';
            }
            return $user !== null && ($user['agent'] ?? 'f') !== 'f' ? 'not_applicable' : null;
        }
        if ($feature === 'crypto') {
            try {
                $wallets = \Faoxima\Payments\Crypto\ManualCrypto::crypto_active_wallets();
            } catch (Throwable $e) {
                $wallets = [];
            }
            return empty($wallets) ? 'feature_disabled' : null;
        }
        return null;
    }

    public static function availability(array $setting): array
    {
        $result = [];
        foreach (DeepLinks::fixed() as $id => $definition) {
            $result[$id] = self::unavailableReason($definition['feature'] ?? null, $setting);
        }
        foreach (DeepLinks::parametric() as $id => $definition) {
            $result[$id] = self::unavailableReason($definition['feature'] ?? null, $setting);
        }
        return $result;
    }

    public static function invalidLink(array $datatextbot): array
    {
        return self::missing($datatextbot);
    }

    public static function persistenceFailure(array $datatextbot): array
    {
        return self::response(
            self::message($datatextbot, 'dyn_deeplink_state_failed', '⚠️ ثبت درخواست شما انجام نشد. لطفاً چند لحظه بعد دوباره لینک را باز کنید یا از فروشگاه انتخاب کنید.'),
            self::catalogBack($datatextbot)
        );
    }

    public static function reopenNotice(array $datatextbot): string
    {
        return self::message($datatextbot, 'dyn_deeplink_reopen_after', 'ℹ️ پس از تکمیل این مرحله، لینک اصلی را دوباره باز کنید تا به مقصد برسید.');
    }

    public static function open(
        PDO $pdo,
        array $route,
        $fromId,
        array $setting,
        array &$user,
        &$text,
        &$datain,
        array $datatextbot,
        array $textbotlang
    ): ?array {
        self::$catalogView = '';
        $previous = RouteIntents::find($pdo, $fromId, RouteIntents::CATALOG, true);
        if ($previous !== null) {
            RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $previous['ref']);
        }
        $id = (string) ($route['id'] ?? '');
        $params = is_array($route['params'] ?? null) ? $route['params'] : [];
        $fixed = DeepLinks::fixed();
        $parametric = DeepLinks::parametric();

        if (isset($fixed[$id])) {
            $definition = $fixed[$id];
            if (self::unavailableReason($definition['feature'] ?? null, $setting, $user) !== null) {
                return self::unavailable($datatextbot);
            }
            if (($definition['entry'] ?? '') === 'catalog') {
                return self::catalog($pdo, $route, $fromId, $setting, $user, $text, $datain, $datatextbot, $textbotlang, null);
            }
            self::apply(['text' => $definition['text'] ?? '', 'datain' => $definition['datain'] ?? ''], $fromId, $user, $text, $datain);
            return null;
        }
        if (!isset($parametric[$id])) {
            return self::missing($datatextbot);
        }
        if (self::unavailableReason($parametric[$id]['feature'] ?? null, $setting, $user) !== null) {
            return self::unavailable($datatextbot);
        }
        if ($id === 'category' || $id === 'product') {
            return self::catalog($pdo, $route, $fromId, $setting, $user, $text, $datain, $datatextbot, $textbotlang, null);
        }
        $result = self::personalTarget($pdo, $id, (string) ($params[0] ?? ''), $fromId, $setting, $datatextbot);
        if (isset($result['response'])) {
            return $result['response'];
        }
        if (isset($result['miniapp'])) {
            return self::miniAppResponse($result['miniapp'], $datatextbot);
        }
        self::apply($result['target'], $fromId, $user, $text, $datain);
        return null;
    }

    private static function miniAppResponse(array $miniapp, array $datatextbot): array
    {
        $url = \Faoxima\Telegram\Conversation\MiniAppRedirect::url($GLOBALS['domainhosts'] ?? '', (string) $miniapp['path']);
        if ($url === null) {
            return self::unavailable($datatextbot);
        }
        $exact = !empty($miniapp['exact']);
        $message = $exact
            ? self::message($datatextbot, 'dyn_deeplink_miniapp_ticket', 'ℹ️ مشاهده این تیکت از طریق مینی‌اپ انجام می‌شود.')
            : self::message($datatextbot, 'dyn_deeplink_miniapp_support', 'ℹ️ در حالت فعلی ثبت تیکت فقط از طریق مینی‌اپ انجام می‌شود و انتخاب مستقیم دپارتمان از این لینک ممکن نیست؛ پس از باز کردن مینی‌اپ، دپارتمان را انتخاب کنید.');
        $label = $exact
            ? self::message($datatextbot, 'dyn_deeplink_miniapp_ticket_btn', '🚀 باز کردن تیکت در مینی‌اپ')
            : self::message($datatextbot, 'dyn_deeplink_miniapp_support_btn', '🚀 باز کردن پشتیبانی در مینی‌اپ');
        $keyboard = json_encode(['inline_keyboard' => [[['text' => $label, 'web_app' => ['url' => $url]]]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return self::response($message, null, $keyboard === false ? null : $keyboard);
    }

    public static function phoneRequestRef(string $step): ?string
    {
        return preg_match('/^rtphone_([0-9a-f]{8})$/D', $step, $matches) ? $matches[1] : null;
    }

    public static function resumeAfterPhone(PDO $pdo, $fromId, array $setting, $phone, string $ref): array
    {
        $request = RouteIntents::find($pdo, $fromId, RouteIntents::CATALOG, true);
        $datatextbot = is_array($GLOBALS['datatextbot'] ?? null) ? $GLOBALS['datatextbot'] : [];
        if ($request === null || $request['ref'] !== $ref || $request['stage'] !== 'phone') {
            return ['response' => self::stale($pdo, $fromId, $datatextbot, null)];
        }
        $textbotlang = is_array($GLOBALS['textbotlang'] ?? null) ? $GLOBALS['textbotlang'] : [];
        if ($request['expired']) {
            return ['response' => self::stale($pdo, $fromId, $datatextbot, $request['ref'])];
        }
        $route = RouteIntents::route($pdo, $request);
        if ($route === null || !RouteIntents::consume($pdo, $fromId, RouteIntents::CATALOG, $request['ref'], 'phone')) {
            return ['response' => self::stale($pdo, $fromId, $datatextbot, null)];
        }
        $user = &$GLOBALS['user'];
        $user['number'] = (string) $phone;
        $user['step'] = 'home';
        $text = &$GLOBALS['text'];
        $datain = &$GLOBALS['datain'];
        $response = self::catalog($pdo, $route, $fromId, $setting, $user, $text, $datain, $datatextbot, $textbotlang, null);
        return $response === null ? ['dispatched' => true] : ['response' => $response];
    }

    public static function resumeCatalog(
        PDO $pdo,
        $fromId,
        array $setting,
        array &$user,
        &$text,
        &$datain,
        array $datatextbot,
        array $textbotlang,
        bool $isMessage
    ): ?array {
        $callback = is_string($datain) ? $datain : '';
        $notes = \Faoxima\Telegram\Bootstrap\LocalizationHelpers::purchaseNotesEnabled($setting, $user);

        if (preg_match('/^(rtback|rtgo|rtreopen)_([0-9a-f]{8})$/', $callback, $match)) {
            return self::control($pdo, $match[1], $match[2], $fromId, $setting, $user, $text, $datain, $datatextbot, $textbotlang, $notes);
        }
        if (strpos($callback, 'rtloc_') === 0 || strpos($callback, 'rtgo_') === 0 || strpos($callback, 'rtback_') === 0 || strpos($callback, 'rtreopen_') === 0) {
            if (!preg_match('/^rtloc_([0-9a-f]{8})_([0-9]{1,10})$/', $callback, $match)) {
                return self::stale($pdo, $fromId, $datatextbot, null);
            }
            return self::pickPanel($pdo, $match[1], (int) $match[2], $fromId, $setting, $user, $text, $datain, $datatextbot, $textbotlang, $notes);
        }

        if (!preg_match('/^rtnote_([0-9a-f]{8})$/', (string) ($user['step'] ?? ''), $noteMatch) || $callback !== '' || !$isMessage) {
            return ['continue' => true];
        }
        $request = RouteIntents::find($pdo, $fromId, RouteIntents::CATALOG, true);
        \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
        $user['step'] = 'home';
        if (is_string($text) && trim($text) !== '' && \Faoxima\Telegram\Presentation\Sections::rx_ui_route('', $text) !== null) {
            if ($request !== null && $request['ref'] === $noteMatch[1]) {
                RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $request['ref']);
            }
            return ['continue' => true];
        }
        if ($request === null || $request['ref'] !== $noteMatch[1] || $request['stage'] !== 'name' || $request['expired']) {
            return self::stale($pdo, $fromId, $datatextbot, $noteMatch[1]);
        }
        $name = is_string($text) ? trim($text) : '';
        if ($name === '') {
            \Faoxima\Telegram\Navigation\Steps::step('rtnote_' . $request['ref'], $fromId);
            $user['step'] = 'rtnote_' . $request['ref'];
            return self::response(self::message($datatextbot, 'dyn_deeplink_note_text', '❌ لطفاً نام سرویس را به صورت متن ارسال کنید.'));
        }
        $route = RouteIntents::route($pdo, $request);
        if ($route === null) {
            RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $request['ref']);
            return self::stale($pdo, $fromId, $datatextbot, null);
        }
        return self::catalog($pdo, $route, $fromId, $setting, $user, $text, $datain, $datatextbot, $textbotlang, ['ref' => $request['ref'], 'name' => $name]);
    }

    private static function control(
        PDO $pdo,
        string $action,
        string $ref,
        $fromId,
        array $setting,
        array &$user,
        &$text,
        &$datain,
        array $datatextbot,
        array $textbotlang,
        bool $notes
    ): ?array {
        $request = RouteIntents::find($pdo, $fromId, RouteIntents::CATALOG, true);
        if ($request === null || $request['ref'] !== $ref) {
            return self::stale($pdo, $fromId, $datatextbot, null);
        }
        if ($action === 'rtreopen') {
            $route = RouteIntents::route($pdo, $request);
            if ($route === null || !RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $ref)) {
                return self::stale($pdo, $fromId, $datatextbot, null);
            }
            return self::open($pdo, $route, $fromId, $setting, $user, $text, $datain, $datatextbot, $textbotlang);
        }
        if ($request['expired']) {
            return self::stale($pdo, $fromId, $datatextbot, $ref);
        }
        if ($action === 'rtback') {
            if (!RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $ref)) {
                return self::stale($pdo, $fromId, $datatextbot, null);
            }
            $datain = $request['stage'] === 'panel' && $notes ? 'buyback' : 'backuser';
            return ['continue' => true];
        }
        if ($request['stage'] !== 'go') {
            return self::stale($pdo, $fromId, $datatextbot, null);
        }
        $route = RouteIntents::route($pdo, $request);
        if ($route === null || self::unavailableReason('kb:text_sell', $setting, $user) !== null) {
            RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $ref);
            return self::unavailable($datatextbot, self::catalogBack($datatextbot));
        }
        $panelId = (string) ($request['extra']['panel'] ?? '');
        $chosen = null;
        foreach (self::panelsFor($pdo, $route, $fromId, (string) ($user['agent'] ?? 'f'), (int) ($route['params'][0] ?? 0)) ?? [] as $panel) {
            if ((string) $panel['id'] === $panelId) {
                $chosen = $panel;
                break;
            }
        }
        if ($chosen === null) {
            RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $ref);
            return self::unavailable($datatextbot, self::catalogBack($datatextbot));
        }
        if (!RouteIntents::consume($pdo, $fromId, RouteIntents::CATALOG, $ref, 'go')) {
            return self::stale($pdo, $fromId, $datatextbot, null);
        }
        return self::enter($pdo, $route, $chosen, $fromId, $user, $text, $datain, $textbotlang, $notes, $datatextbot);
    }

    private static function pickPanel(
        PDO $pdo,
        string $ref,
        int $panelId,
        $fromId,
        array $setting,
        array &$user,
        &$text,
        &$datain,
        array $datatextbot,
        array $textbotlang,
        bool $notes
    ): ?array {
        $request = RouteIntents::find($pdo, $fromId, RouteIntents::CATALOG, true);
        if ($request === null || $request['ref'] !== $ref || $request['stage'] !== 'panel') {
            return self::stale($pdo, $fromId, $datatextbot, null);
        }
        if ($request['expired']) {
            return self::stale($pdo, $fromId, $datatextbot, $ref);
        }
        $route = RouteIntents::route($pdo, $request);
        if ($route === null) {
            RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $ref);
            return self::stale($pdo, $fromId, $datatextbot, null);
        }
        if (self::unavailableReason('kb:text_sell', $setting, $user) !== null) {
            RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $ref);
            return self::unavailable($datatextbot, self::catalogBack($datatextbot));
        }
        $chosen = null;
        foreach (self::panelsFor($pdo, $route, $fromId, (string) ($user['agent'] ?? 'f'), (int) ($route['params'][0] ?? 0)) ?? [] as $panel) {
            if ((int) $panel['id'] === $panelId) {
                $chosen = $panel;
                break;
            }
        }
        if ($chosen === null) {
            RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $ref);
            return self::unavailable($datatextbot, self::catalogBack($datatextbot));
        }
        if (!RouteIntents::consume($pdo, $fromId, RouteIntents::CATALOG, $ref, 'panel')) {
            return self::stale($pdo, $fromId, $datatextbot, null);
        }
        return self::enter($pdo, $route, $chosen, $fromId, $user, $text, $datain, $textbotlang, $notes, $datatextbot);
    }

    private static function apply(array $target, $fromId, array &$user, &$text, &$datain): void
    {
        if (empty($GLOBALS['callback_query_id'])) {
            $GLOBALS['message_id'] = 0;
        }
        $text = (string) ($target['text'] ?? '');
        $datain = (string) ($target['datain'] ?? '');
        \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
        $user['step'] = 'home';
    }

    private static function message(array $datatextbot, string $key, string $fallback): string
    {
        return (string) ($datatextbot[$key] ?? $fallback);
    }

    private static function missing(array $datatextbot, ?array $button = null): array
    {
        return self::response(self::message($datatextbot, 'dyn_deeplink_missing', '❌ این لینک معتبر نیست یا دیگر در دسترس نیست.'), $button);
    }

    private static function unavailable(array $datatextbot, ?array $button = null): array
    {
        return self::response(self::message($datatextbot, 'dyn_deeplink_unavailable', '❌ این بخش در حال حاضر در دسترس نیست.'), $button);
    }

    private static function stale(PDO $pdo, $fromId, array $datatextbot, ?string $ref): array
    {
        $button = self::catalogBack($datatextbot);
        if ($ref !== null) {
            $request = RouteIntents::find($pdo, $fromId, RouteIntents::CATALOG, true);
            if ($request !== null && $request['ref'] === $ref && $request['expired'] && RouteIntents::route($pdo, $request) !== null) {
                $button = [self::message($datatextbot, 'dyn_deeplink_reopen_btn', '🔄 باز کردن دوباره مقصد'), 'rtreopen_' . $ref];
            }
        }
        return self::response(
            self::message($datatextbot, 'dyn_deeplink_expired', '⌛ این انتخاب منقضی شده، قبلاً استفاده شده یا با درخواست جدیدتری جایگزین شده است.'),
            $button
        );
    }

    private static function response(string $message, ?array $button = null, ?string $keyboard = null): array
    {
        if ($keyboard === null && $button !== null) {
            $encoded = json_encode(['inline_keyboard' => [[['text' => $button[0], 'callback_data' => $button[1]]]]], JSON_UNESCAPED_UNICODE);
            $keyboard = $encoded === false ? null : $encoded;
        }
        return ['message' => $message, 'keyboard' => $keyboard];
    }

    private static function catalogBack(array $datatextbot): array
    {
        return [self::message($datatextbot, 'text_sell', 'خرید سرویس'), 'buy'];
    }

    private static function personalTarget(PDO $pdo, string $id, string $ref, $fromId, array $setting, array $datatextbot): array
    {
        $missing = static fn (?array $button = null) => ['response' => self::missing($datatextbot, $button)];
        switch ($id) {
            case 'help_topic':
                $topic = \Faoxima\Services\Tutorials\TutorialCatalog::find($pdo, (int) $ref);
                if (!is_array($topic) || !\Faoxima\Services\Tutorials\TutorialCatalog::isPublished($topic)) {
                    return $missing([self::message($datatextbot, 'text_help', 'آموزش'), 'helpbtns']);
                }
                return ['target' => ['datain' => 'helpos_' . (int) $topic['id']]];
            case 'ticket_department':
                $stmt = $pdo->prepare('SELECT id FROM departman WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => (int) $ref]);
                $department = $stmt->fetchColumn();
                $stmt->closeCursor();
                if ($department === false) {
                    return $missing([self::message($datatextbot, 'text_support', 'پشتیبانی'), 'supportbtns']);
                }
                if (\Faoxima\Telegram\Conversation\MiniAppRedirect::tickets($setting)) {
                    return ['target' => ['datain' => 'ticketnew'], 'miniapp' => ['path' => \Faoxima\Telegram\Conversation\MiniAppRedirect::ticketPath('department', (string) $department), 'exact' => \Faoxima\Telegram\Conversation\MiniAppRedirect::supportsDepartment()]];
                }
                return ['target' => ['datain' => 'departman_' . (int) $department]];
            case 'transactions_range':
                return in_array($ref, DeepLinks::TRANSACTION_RANGES, true) ? ['target' => ['datain' => 'tx_' . $ref]] : $missing();
            case 'renew_service':
                $backServices = [self::message($datatextbot, 'text_Purchased_services', 'سرویس‌های من'), 'myservicesbtn'];
                if (!preg_match('/^\w+$/', $ref)) {
                    return $missing($backServices);
                }
                $stmt = $pdo->prepare('SELECT Status FROM invoice WHERE id_invoice = :invoice AND id_user = :user LIMIT 1');
                $stmt->execute([':invoice' => $ref, ':user' => (string) $fromId]);
                $status = $stmt->fetchColumn();
                $stmt->closeCursor();
                if ($status === false) {
                    return $missing($backServices);
                }
                if (!in_array((string) $status, \Faoxima\Telegram\Handlers\RenewalList::ELIGIBLE_STATUSES, true)) {
                    return ['response' => self::response(self::message($datatextbot, 'dyn_deeplink_not_renewable', '❌ این سرویس دیگر قابل تمدید نیست.'), $backServices)];
                }
                return ['target' => ['datain' => 'extend_' . $ref]];
            case 'payment':
                $backPending = [self::message($datatextbot, 'dyn_deeplink_pending_payments', '⏳ پرداخت‌های در انتظار'), 'tpc_list'];
                $stmt = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = :order AND id_user = :user LIMIT 1');
                $stmt->execute([':order' => $ref, ':user' => (string) $fromId]);
                $report = $stmt->fetch(PDO::FETCH_ASSOC);
                $stmt->closeCursor();
                if (!is_array($report)) {
                    return $missing($backPending);
                }
                if (!in_array((string) ($report['payment_Status'] ?? ''), self::OPEN_PAYMENT_STATUSES, true)) {
                    return ['response' => self::response(self::message($datatextbot, 'dyn_deeplink_payment_resolved', 'ℹ️ این پرداخت قبلاً نهایی شده است و نیاز به پیگیری ندارد.'), $backPending)];
                }
                $method = (string) ($report['Payment_Method'] ?? '');
                $prefix = self::PAYMENT_VIEWS[$method] ?? null;
                $custom = !in_array($method, ['tonpay', 'atlaspay'], true) || (string) ($report[$method . '_gateway_mode'] ?? '') === 'custom';
                if ($prefix === null || !$custom || !preg_match('/^\w+$/', $ref)) {
                    return ['response' => self::response(self::message($datatextbot, 'dyn_deeplink_payment_no_detail', 'ℹ️ صفحه جزئیات این پرداخت در دسترس نیست؛ از فهرست پرداخت‌های در انتظار پیگیری کنید.'), $backPending)];
                }
                return ['target' => ['datain' => $prefix . $ref]];
            case 'ticket':
                $backTickets = [self::message($datatextbot, 'dyn_deeplink_my_tickets', '🎫 تیکت‌های من'), 'supporttickets'];
                $stmt = $pdo->prepare('SELECT 1 FROM support_message WHERE Tracking = :tracking AND iduser = :user LIMIT 1');
                $stmt->execute([':tracking' => $ref, ':user' => (string) $fromId]);
                $owned = $stmt->fetchColumn();
                $stmt->closeCursor();
                if ($owned === false) {
                    return $missing($backTickets);
                }
                if (\Faoxima\Telegram\Conversation\MiniAppRedirect::tickets($setting)) {
                    return ['target' => ['datain' => 'ticketopen_' . $ref], 'miniapp' => ['path' => \Faoxima\Telegram\Conversation\MiniAppRedirect::ticketPath('ticket', $ref), 'exact' => true]];
                }
                return ['target' => ['datain' => 'ticketopen_' . $ref]];
        }
        return $missing();
    }

    private static function phoneRequired(array $setting, array $user): bool
    {
        return (($setting['get_number'] ?? '') == 'onAuthenticationphone' || ($setting['iran_number'] ?? '') == 'onAuthenticationiran')
            && ($user['number'] ?? 'none') == 'none'
            && !\Faoxima\Telegram\Support\Replies::rx_auth_skip_user($user);
    }

    private static function catalog(
        PDO $pdo,
        array $route,
        $fromId,
        array $setting,
        array &$user,
        &$text,
        &$datain,
        array $datatextbot,
        array $textbotlang,
        ?array $resume
    ): ?array {
        $id = (string) $route['id'];
        $param = (int) ($route['params'][0] ?? 0);
        $agent = (string) ($user['agent'] ?? 'f');
        $back = self::catalogBack($datatextbot);
        $payload = DeepLinks::payloadForRoute($route);
        if ($payload === null) {
            return self::missing($datatextbot, $back);
        }
        $release = static function () use ($pdo, $fromId, $resume): void {
            if ($resume !== null) {
                RouteIntents::release($pdo, $fromId, RouteIntents::CATALOG, $resume['ref']);
            }
        };
        if (self::unavailableReason('kb:text_sell', $setting, $user) !== null) {
            $release();
            return self::unavailable($datatextbot, $back);
        }
        if (self::phoneRequired($setting, $user)) {
            $release();
            $ref = RouteIntents::begin($pdo, $fromId, RouteIntents::CATALOG, $payload, 'phone', [], self::PHONE_TTL);
            if ($ref === null) {
                return self::persistenceFailure($datatextbot);
            }
            $step = 'rtphone_' . $ref;
            \Faoxima\Telegram\Navigation\Steps::step($step, $fromId);
            $user['step'] = $step;
            $contactKeyboard = $GLOBALS['request_contact'] ?? null;
            return self::response(
                (string) ($textbotlang['users']['number']['Confirming'] ?? 'برای ادامه شماره تماس خود را ارسال کنید.'),
                null,
                is_string($contactKeyboard) ? $contactKeyboard : null
            );
        }
        $panels = self::panelsFor($pdo, $route, $fromId, $agent, $param);
        if ($panels === null) {
            $release();
            return self::missing($datatextbot, $back);
        }
        if (empty($panels)) {
            $release();
            return self::unavailable($datatextbot, $back);
        }
        $notes = \Faoxima\Telegram\Bootstrap\LocalizationHelpers::purchaseNotesEnabled($setting, $user);
        if ($resume === null && $notes) {
            $ref = RouteIntents::begin($pdo, $fromId, RouteIntents::CATALOG, $payload, 'name');
            if ($ref === null) {
                return self::persistenceFailure($datatextbot);
            }
            \Faoxima\Telegram\Navigation\Steps::step('rtnote_' . $ref, $fromId);
            $user['step'] = 'rtnote_' . $ref;
            return self::response(
                (string) ($textbotlang['users']['sell']['notestep'] ?? 'نام سرویس را وارد کنید:'),
                [(string) ($textbotlang['users']['backbtn'] ?? '🔙'), 'rtback_' . $ref]
            );
        }
        if (count($panels) === 1) {
            if ($resume !== null) {
                if (!RouteIntents::consume($pdo, $fromId, RouteIntents::CATALOG, $resume['ref'], 'name')) {
                    return self::stale($pdo, $fromId, $datatextbot, null);
                }
                \Faoxima\Telegram\Conversation\ConversationData::rx_write_conversation_data($fromId, $user, 'clear', 'nameconfig', $resume['name']);
            }
            return self::enter($pdo, $route, $panels[0], $fromId, $user, $text, $datain, $textbotlang, $notes, $datatextbot);
        }
        if ($resume !== null) {
            $ref = $resume['ref'];
            if (!RouteIntents::advance($pdo, $fromId, RouteIntents::CATALOG, $ref, 'name', 'panel')) {
                return self::stale($pdo, $fromId, $datatextbot, null);
            }
            \Faoxima\Telegram\Conversation\ConversationData::rx_write_conversation_data($fromId, $user, 'clear', 'nameconfig', $resume['name']);
        } else {
            $ref = RouteIntents::begin($pdo, $fromId, RouteIntents::CATALOG, $payload, 'panel');
            if ($ref === null) {
                return self::persistenceFailure($datatextbot);
            }
        }
        $rows = [];
        foreach ($panels as $panel) {
            $rows[] = [['text' => (string) $panel['name_panel'], 'callback_data' => 'rtloc_' . $ref . '_' . $panel['id']]];
        }
        $rows[] = [['text' => (string) ($textbotlang['users']['backbtn'] ?? '🔙'), 'callback_data' => 'rtback_' . $ref]];
        \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
        $user['step'] = 'home';
        return [
            'message' => self::message($datatextbot, 'textselectlocation', '📍 لطفاً لوکیشن (سرور) مورد نظر را انتخاب کنید:'),
            'keyboard' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE),
        ];
    }

    private static function enter(
        PDO $pdo,
        array $route,
        array $panel,
        $fromId,
        array &$user,
        &$text,
        &$datain,
        array $textbotlang,
        bool $notes,
        array $datatextbot
    ): ?array {
        $id = (string) $route['id'];
        if ($id === 'categories') {
            $agent = (string) ($user['agent'] ?? 'f');
            $location = (string) $panel['name_panel'];
            $hasCategories = \Faoxima\Services\Panels\PanelFeatures::panel_feature_enabled($location, 'categorygeneral')
                && (!is_callable([\Faoxima\Orders\Catalog\Categories::class, 'nmHasSellableCategories']) || \Faoxima\Orders\Catalog\Categories::nmHasSellableCategories($pdo, $location, $agent));
            if (!$hasCategories) {
                $ref = RouteIntents::begin($pdo, $fromId, RouteIntents::CATALOG, DeepLinks::payloadFor('products') ?? '', 'go', ['panel' => (int) $panel['id']]);
                if ($ref === null) {
                    return self::persistenceFailure($datatextbot);
                }
                return self::response(
                    self::message($datatextbot, 'dyn_deeplink_no_categories', 'ℹ️ نمای دسته‌بندی برای این سرور در دسترس نیست. می‌توانید محصولات را مستقیماً مرور کنید.'),
                    [self::message($datatextbot, 'dyn_deeplink_browse_products', '🛍 مرور محصولات'), 'rtgo_' . $ref]
                );
            }
        }
        \Faoxima\Telegram\Conversation\ConversationData::rx_write_conversation_data($fromId, $user, $notes ? 'save' : 'clear', 'name_panel', $panel['name_panel']);
        if ($id === 'categories' || $id === 'products') {
            self::$catalogView = $id === 'products' ? 'products' : '';
            if (isset($route['days'])) {
                \Faoxima\Telegram\Conversation\ConversationData::rx_write_conversation_data($fromId, $user, 'save', 'rtview', 'products');
                \Faoxima\Telegram\Conversation\ConversationData::rx_write_conversation_data($fromId, $user, 'save', 'monthproduct', $route['days']);
                self::apply(['datain' => 'productmonth_' . $route['days']], $fromId, $user, $text, $datain);
                return null;
            }
            self::apply(['datain' => 'location_' . $panel['code_panel']], $fromId, $user, $text, $datain);
            return null;
        }
        $param = (int) ($route['params'][0] ?? 0);
        if ($id === 'category') {
            self::apply(['datain' => 'categorynames_' . $param], $fromId, $user, $text, $datain);
            return null;
        }
        $needsUsername = \Faoxima\Telegram\Support\FeatureFunctionsHelpers::rxPurchaseNeedsUsername($panel['MethodUsername'] ?? '', $textbotlang['users']['customusername'] ?? '');
        self::apply(['datain' => ($needsUsername ? 'prodcutservices_' : 'prodcutservice_') . 'pid:' . $param], $fromId, $user, $text, $datain);
        return null;
    }

    private static function panelsFor(PDO $pdo, array $route, $fromId, string $agent, int $param): ?array
    {
        $id = (string) $route['id'];
        $panels = self::eligiblePanels($pdo, $fromId, $agent, $route['panel'] ?? null);
        if ($id === 'category') {
            $category = \Faoxima\Core\Database\Db::select('category', '*', 'id', $param, 'select');
            if (!is_array($category) || empty($category)) {
                return null;
            }
            return array_values(array_filter($panels, static fn ($panel) => self::panelSellsCategory($pdo, $panel, $category, $agent)));
        }
        if ($id === 'product') {
            $stmt = $pdo->prepare('SELECT * FROM product WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $param]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!is_array($product)) {
                return null;
            }
            return array_values(array_filter($panels, static fn ($panel) => self::panelSellsProduct($product, $panel, $agent)));
        }
        if (isset($route['days']) && $panels !== [] && !self::panelSellsDuration($pdo, $panels[0], $agent, $route['days'])) {
            return [];
        }
        return $panels;
    }

    private static function panelSellsDuration(PDO $pdo, array $panel, string $agent, string $days): bool
    {
        $stmt = $pdo->prepare("SELECT * FROM product WHERE Service_time = :days AND (FIND_IN_SET(:panel, Location) > 0 OR Location = '/all')");
        $stmt->execute([':days' => $days, ':panel' => $panel['name_panel']]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
            if (self::panelSellsProduct($product, $panel, $agent)) {
                return true;
            }
        }
        return false;
    }

    private static function eligiblePanels(PDO $pdo, $fromId, string $agent, ?string $panelId): array
    {
        $sql = "SELECT * FROM marzban_panel WHERE status = 'active' AND (agent = :agent OR agent = 'all')";
        $params = [':agent' => $agent];
        if ($panelId !== null) {
            $sql .= ' AND id = :panel';
            $params[':panel'] = $panelId;
        }
        $stmt = $pdo->prepare($sql . ' ORDER BY (position = 0) ASC, position ASC, id ASC');
        $stmt->execute($params);
        $panels = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $panel) {
            $hidden = json_decode((string) ($panel['hide_user'] ?? ''), true);
            if (is_array($hidden) && in_array($fromId, $hidden)) {
                continue;
            }
            if (($panel['type'] ?? '') === 'Manualsale') {
                $stock = $pdo->prepare("SELECT 1 FROM manualsell WHERE codepanel = :code AND status = 'active' LIMIT 1");
                $stock->execute([':code' => $panel['code_panel']]);
                $hasStock = $stock->fetchColumn() !== false;
                $stock->closeCursor();
                if (!$hasStock) {
                    continue;
                }
            }
            if (\Faoxima\Services\Panels\PanelLimits::panel_creation_limit_reached($panel)) {
                continue;
            }
            $panels[] = $panel;
        }
        return $panels;
    }

    private static function panelSellsCategory(PDO $pdo, array $panel, array $category, string $agent): bool
    {
        if (is_callable([\Faoxima\Orders\Catalog\Categories::class, 'nmSellableCategoryRows'])) {
            foreach (\Faoxima\Orders\Catalog\Categories::nmSellableCategoryRows($pdo, $panel['name_panel'], $agent) as $row) {
                if ((string) ($row['id'] ?? '') === (string) $category['id']) {
                    return true;
                }
            }
            return false;
        }
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM product WHERE (FIND_IN_SET(:location, Location) > 0 OR Location = '/all')"
            . " AND (FIND_IN_SET(:agent, REPLACE(agent, ' ', '')) > 0 OR agent IN ('all', 'allusers'))"
            . ' AND (FIND_IN_SET(:category_name, category) > 0 OR FIND_IN_SET(:category_id, category) > 0)'
        );
        $stmt->execute([
            ':location' => $panel['name_panel'],
            ':agent' => $agent,
            ':category_name' => (string) ($category['remark'] ?? ''),
            ':category_id' => (string) ($category['id'] ?? ''),
        ]);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $count > 0;
    }

    private static function panelSellsProduct(array $product, array $panel, string $agent): bool
    {
        $locations = array_map('trim', explode(',', (string) ($product['Location'] ?? '')));
        if (!in_array('/all', $locations, true) && !in_array((string) $panel['name_panel'], $locations, true)) {
            return false;
        }
        if (!is_callable([\Faoxima\Admin\Telegram\AgentCashbackKeyboards::class, 'rx_product_allows_agent'])
            || !\Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_product_allows_agent($product, $agent)) {
            return false;
        }
        $hidden = json_decode((string) ($product['hide_panel'] ?? ''), true);
        if (is_array($hidden) && in_array((string) $panel['name_panel'], array_map('strval', $hidden), true)) {
            return false;
        }
        if (is_callable([\Faoxima\Services\Fulfillment\Inventory::class, 'nmPanelNationalEnabled'])
            && is_callable([\Faoxima\Services\Fulfillment\StockPresentation::class, 'nmStockHasAvailableForProduct'])
            && \Faoxima\Services\Fulfillment\Inventory::nmPanelNationalEnabled($panel)
            && !\Faoxima\Services\Fulfillment\StockPresentation::nmStockHasAvailableForProduct($panel, $product)) {
            return false;
        }
        return is_callable([\Faoxima\Admin\Keyboard\SharedCatalogLookupHelpers::class, 'rxResolveProductForPanel'])
            ? (bool) \Faoxima\Admin\Keyboard\SharedCatalogLookupHelpers::rxResolveProductForPanel('pid:' . $product['id'], $panel['name_panel'], $agent)
            : true;
    }
}
