<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Orders\Catalog\ProductCatalog;
use Faoxima\Orders\Discounts\CodeCatalogSupport;
use Faoxima\Orders\Discounts\DiscountCodeCatalog;
use Faoxima\Wallet\Gifts\GiftCodeCatalog;
use PDO;
use Throwable;

final class CodeManager
{
    public const STEP = 'codemgr_input';
    public const LEGACY_STEPS = [
        'get_code', 'get_price_code', 'getlimitcodedis', 'remove-Discount',
        'get_codesell', 'get_price_codesell', 'getlimitcode', 'gettypecodeagent', 'gettimediscount',
        'getfirstdiscount', 'getuseuser', 'getlocdiscount', 'getproductdiscount', 'remove-Discountsell',
    ];
    private const GIFT_LEGACY_STEPS = ['get_code', 'get_price_code', 'getlimitcodedis', 'remove-Discount'];
    private const ENTRY_CALLBACKS = ['shop_discounts' => 'discount', 'shop_gifts' => 'gift'];
    private const LEGACY_CALLBACKS = [
        'shop_giftadd' => 'gift', 'shop_giftdel' => 'gift',
        'shop_discountadd' => 'discount', 'shop_discountdel' => 'discount',
    ];
    private const ENTRY_LABELS = ['مدیریت کد تخفیف' => 'discount', 'مدیریت کد هدیه' => 'gift'];
    private const LEGACY_LABELS = [
        'ساخت کد هدیه' => 'gift', 'حذف کد هدیه' => 'gift',
        'ساخت کد تخفیف' => 'discount', 'حذف کد تخفیف' => 'discount',
    ];
    private const PROMPT_ACTIONS = ['sq', 'fdd', 'fdr', 'fc', 'fa', 'flc', 'fxc', 'fuc', 'fpr', 'bk'];
    private const TTL = 86400;
    private const LOCK_TTL = 90;
    private const SELECT_MAX = 400;

    private static $toast = null;
    private static $alert = false;

    public static function handleUpdate($from_id, $datain, $text, &$user, $isAdministrator): bool
    {
        self::$toast = null;
        self::$alert = false;
        $callback = is_string($datain) ? trim($datain) : '';
        $step = is_array($user) ? (string) ($user['step'] ?? '') : '';

        if ($callback !== '') {
            $kind = self::ENTRY_CALLBACKS[$callback] ?? self::LEGACY_CALLBACKS[$callback] ?? null;
            if ($kind === null && preg_match('/^(discounttype|discountlimitbuy)_\w+$/', $callback)) {
                $kind = 'discount';
            }
            $isOwn = $kind !== null || strpos($callback, 'cm:') === 0;
            if (!$isOwn) {
                if ($step === self::STEP) {
                    self::setStep($user, $from_id, 'home');
                }
                return false;
            }
            if (!$isAdministrator) {
                if ($kind !== null) {
                    return false;
                }
                self::answer('⛔️ فقط ادمین اصلی به این بخش دسترسی دارد.', true);
                return true;
            }
            try {
                if ($kind !== null) {
                    self::enter($from_id, $kind, $user);
                    self::answer(null, false);
                } else {
                    self::dispatchCallback($from_id, $callback, $user);
                }
            } catch (Throwable $e) {
                error_log('[CodeManager] callback ' . $callback . ' failed: ' . $e->getMessage());
                self::answer('⚠️ خطای داخلی رخ داد. دوباره تلاش کنید.', true);
            }
            return true;
        }

        if (!$isAdministrator || !is_string($text) || trim($text) === '') {
            return false;
        }
        $label = \Faoxima\Telegram\Support\AdminInput::rx_cleanEmojiAndSymbols($text);
        $kind = self::ENTRY_LABELS[$label] ?? self::LEGACY_LABELS[$label] ?? null;
        if ($kind === null) {
            return false;
        }
        try {
            self::enter($from_id, $kind, $user);
        } catch (Throwable $e) {
            error_log('[CodeManager] entry failed: ' . $e->getMessage());
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, '⚠️ خطای داخلی رخ داد. دوباره تلاش کنید.', null, 'HTML');
        }
        return true;
    }

    public static function handleTextInput($from_id, $text, &$user): void
    {
        try {
            $loaded = self::loadState($from_id);
            if ($loaded === null || (string) ($loaded['state']['await'] ?? '') === '') {
                self::setStep($user, $from_id, 'home');
                self::sendShopMenu($from_id, '⌛ پیش‌نویس منقضی شده یا ورودی در انتظار نیست. از «🏷 مدیریت کد تخفیف» یا «🎁 مدیریت کد هدیه» دوباره شروع کنید.');
                return;
            }
            $state = $loaded['state'];
            if (!empty($state['lock']) && time() - (int) $state['lock'] < self::LOCK_TTL) {
                return;
            }
            if (!self::isAdministrator($from_id)) {
                self::clearState($from_id, $user);
                self::sendShopMenu($from_id, '⛔️ فقط ادمین اصلی به این بخش دسترسی دارد.');
                return;
            }
            self::deleteInputMessage($from_id);
            $field = (string) $state['await'];
            $value = is_string($text) ? CodeCatalogSupport::normalizeText($text) : '';
            if ($value === '') {
                self::promptField($from_id, $state, $field, $user, 'لطفاً فقط متن یا عدد ارسال کنید.');
                return;
            }
            $error = self::applyInput($state, $field, $value);
            if ($error !== null) {
                self::promptField($from_id, $state, $field, $user, $error);
                return;
            }
            self::afterInput($from_id, $state, $field, $user);
        } catch (Throwable $e) {
            error_log('[CodeManager] input failed: ' . $e->getMessage());
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, '⚠️ خطای داخلی رخ داد. دوباره تلاش کنید.', null, 'HTML');
        }
    }

    public static function recoverLegacyStep($from_id, &$user): void
    {
        $legacyStep = is_array($user) ? (string) ($user['step'] ?? '') : '';
        $kind = in_array($legacyStep, self::GIFT_LEGACY_STEPS, true) ? 'gift' : 'discount';
        try {
            self::setStep($user, $from_id, 'home');
            \Faoxima\Core\Database\Db::update('user', 'Processing_value', '0', 'id', $from_id);
            if (isset($GLOBALS['user']) && is_array($GLOBALS['user'])) {
                $GLOBALS['user']['Processing_value'] = '0';
            }
            $state = self::newState($kind);
            $total = self::catalogCount($kind);
            $view = CodeManagerView::hub($state, $total, "⚠️ روند قدیمی ساخت یا حذف کد دیگر فعال نیست و داده‌ای ذخیره یا حذف نشد.\nاز منوی جدید ادامه دهید.");
            $holder = ['mid' => 0];
            self::render($from_id, $holder, $view['text'], $view['rows']);
            $state['mid'] = (int) ($holder['mid'] ?? 0);
            self::saveState($from_id, $state);
        } catch (Throwable $e) {
            error_log('[CodeManager] legacy recovery failed: ' . $e->getMessage());
            self::sendShopMenu($from_id, "⚠️ روند قدیمی ساخت یا حذف کد دیگر فعال نیست.\nاز منوی فروشگاه، مدیریت کد تخفیف یا کد هدیه را انتخاب کنید.");
        }
    }

    private static function enter($from_id, string $kind, array &$user): void
    {
        if ((string) ($user['step'] ?? '') === self::STEP) {
            self::setStep($user, $from_id, 'home');
        }
        $state = self::newState($kind);
        self::showHub($from_id, $state);
    }

    private static function dispatchCallback($from_id, string $callback, array &$user): void
    {
        $parts = explode(':', $callback);
        $token = (string) ($parts[1] ?? '');
        $action = (string) ($parts[2] ?? '');
        $args = array_slice($parts, 3);

        $loaded = self::loadState($from_id);
        if ($loaded === null || !hash_equals((string) $loaded['state']['tok'], $token)) {
            self::toast('⌛ این پنل منقضی شده است. از منوی تنظیمات فروشگاه دوباره شروع کنید.', true);
            self::retireMessage($from_id);
            self::answer(self::$toast, self::$alert);
            return;
        }
        $state = $loaded['state'];
        $raw = $loaded['raw'];
        if (!empty($state['lock']) && time() - (int) $state['lock'] < self::LOCK_TTL) {
            self::toast('⏳ عملیات قبلی در حال انجام است.', true);
            self::answer(self::$toast, self::$alert);
            return;
        }
        if (!self::isAdministrator($from_id)) {
            self::toast('⛔️ فقط ادمین اصلی به این بخش دسترسی دارد.', true);
            self::answer(self::$toast, self::$alert);
            return;
        }
        if (!in_array($action, self::PROMPT_ACTIONS, true)) {
            $state['await'] = '';
            if ((string) ($user['step'] ?? '') === self::STEP) {
                self::setStep($user, $from_id, 'home');
            }
        }

        self::route($from_id, $state, $raw, $action, $args, $user);
        self::answer(self::$toast, self::$alert);
    }

    private static function route($from_id, array &$state, string $raw, string $action, array $args, array &$user): void
    {
        $discount = CodeManagerView::isDiscount($state);
        switch ($action) {
            case 'hm':
                self::showHub($from_id, $state);
                return;
            case 'nw':
                self::startCreate($from_id, $state, $user);
                return;
            case 'ls':
                self::showList($from_id, $state, (int) ($args[0] ?? 1));
                return;
            case 'op':
                self::showDetail($from_id, $state, (int) ($args[0] ?? 0));
                return;
            case 'ed':
                self::startEdit($from_id, $state, (int) ($args[0] ?? 0), $user);
                return;
            case 'sq':
                self::promptField($from_id, $state, 'search', $user);
                return;
            case 'fm':
                self::present($from_id, $state, CodeManagerView::filterMenu($state));
                return;
            case 'fp':
                self::applyFilter($from_id, $state, ['dpreset' => (string) ($args[0] ?? '')]);
                return;
            case 'fdd':
                self::promptField($from_id, $state, 'fdays', $user);
                return;
            case 'fdr':
                self::promptField($from_id, $state, 'frange', $user);
                return;
            case 'fcl':
                $state['list']['q'] = '';
                $state['list']['from'] = null;
                $state['list']['to'] = null;
                $state['list']['flabel'] = '';
                self::showList($from_id, $state, 1);
                return;
            case 'sm':
                $state['selmode'] = empty($state['selmode']);
                $state['sel'] = [];
                self::showList($from_id, $state, (int) ($args[0] ?? 1));
                return;
            case 'sk':
                self::toggleSelection($from_id, $state, (int) ($args[0] ?? 0), (int) ($args[1] ?? 1));
                return;
            case 'spg':
                self::selectPage($from_id, $state, (int) ($args[0] ?? 1));
                return;
            case 'scl':
                $state['sel'] = [];
                self::showList($from_id, $state, (int) ($args[0] ?? 1));
                return;
            case 'bd':
                self::confirmBulk($from_id, $state);
                return;
            case 'bdy':
                self::executeBulk($from_id, $state, $raw);
                return;
            case 'fdel':
                self::confirmFilterDelete($from_id, $state);
                return;
            case 'fdy':
                self::executeFilterDelete($from_id, $state, $raw);
                return;
            case 'dl':
                self::confirmDelete($from_id, $state, (int) ($args[0] ?? 0));
                return;
            case 'dly':
                self::executeDelete($from_id, $state, $raw, (int) ($args[0] ?? 0));
                return;
            case 'rs':
                if (!$discount) {
                    self::toast('⚠️ درخواست نامعتبر است.', true);
                    return;
                }
                self::confirmReset($from_id, $state, (int) ($args[0] ?? 0));
                return;
            case 'rsy':
                if (!$discount) {
                    self::toast('⚠️ درخواست نامعتبر است.', true);
                    return;
                }
                self::executeReset($from_id, $state, $raw, (int) ($args[0] ?? 0));
                return;
        }

        if (!self::hasDraft($state)) {
            self::toast('⌛ پیش‌نویس منقضی یا لغو شده است. از منوی مدیریت دوباره شروع کنید.', true);
            self::retireMessage($from_id);
            return;
        }

        switch ($action) {
            case 'rv':
                self::showReview($from_id, $state, $user);
                return;
            case 'sv':
                self::save($from_id, $state, $raw, $user);
                return;
            case 'cx':
                self::present($from_id, $state, CodeManagerView::cancelConfirm($state));
                return;
            case 'cy':
                self::cancel($from_id, $state, $user);
                return;
            case 'bk':
                self::stepBack($from_id, $state, $user);
                return;
            case 'fc':
                self::promptField($from_id, $state, 'code', $user);
                return;
            case 'fv':
                if (!$discount) {
                    break;
                }
                self::present($from_id, $state, CodeManagerView::vtype($state));
                return;
            case 'fvs':
                if (!$discount) {
                    break;
                }
                self::setValueType($from_id, $state, (string) ($args[0] ?? ''), $user);
                return;
            case 'fa':
                if (!$discount) {
                    break;
                }
                if ($state['draft']['vtype'] === 'free') {
                    self::toast('ℹ️ برای نوع «رایگان» مقدار لازم نیست.', true);
                    return;
                }
                self::promptField($from_id, $state, 'value', $user);
                return;
            case 'fpr':
                if ($discount) {
                    break;
                }
                self::promptField($from_id, $state, 'price', $user);
                return;
            case 'fl':
                self::stepScreen($from_id, $state, 'limit', $user);
                return;
            case 'fls':
                self::setLimit($from_id, $state, (string) ($args[0] ?? ''), $user);
                return;
            case 'flc':
                self::promptField($from_id, $state, 'limit', $user);
                return;
            case 'fx':
                self::stepScreen($from_id, $state, 'exp', $user);
                return;
            case 'fxs':
                self::setExpiryDays($from_id, $state, (string) ($args[0] ?? ''), $user);
                return;
            case 'fxc':
                self::promptField($from_id, $state, 'days', $user);
                return;
            case 'fxk':
                self::keepExpiry($from_id, $state, $user);
                return;
            case 'fus':
                self::stepScreen($from_id, $state, 'target', $user);
                return;
            case 'fuk':
                $state['draft']['target'] = '';
                self::afterChoice($from_id, $state, 'target', $user);
                return;
            case 'fuc':
                self::promptField($from_id, $state, 'target', $user);
                return;
        }

        if ($discount) {
            switch ($action) {
                case 'fsec':
                    self::present($from_id, $state, CodeManagerView::sections($state));
                    return;
                case 'fsek':
                    self::toggleSection($from_id, $state, (string) ($args[0] ?? ''));
                    return;
                case 'fag':
                    self::present($from_id, $state, CodeManagerView::agents($state));
                    return;
                case 'fagk':
                    self::toggleAgent($from_id, $state, (string) ($args[0] ?? ''));
                    return;
                case 'ftm':
                    self::present($from_id, $state, CodeManagerView::targeting($state, self::context()));
                    return;
                case 'ftms':
                    self::setTargetingMode($from_id, $state, (string) ($args[0] ?? ''));
                    return;
                case 'fcat':
                    self::present($from_id, $state, CodeManagerView::categories($state, ProductCatalog::listCategories(self::pdo()), (int) ($args[0] ?? 1)));
                    return;
                case 'fcatk':
                    self::toggleCategory($from_id, $state, (int) ($args[0] ?? 0), (int) ($args[1] ?? 1));
                    return;
                case 'fcatx':
                    self::removeMissingCategory($from_id, $state, (int) ($args[0] ?? -1), (int) ($args[1] ?? 1));
                    return;
                case 'fcatc':
                    $state['draft']['categories'] = [];
                    self::present($from_id, $state, CodeManagerView::categories($state, ProductCatalog::listCategories(self::pdo()), (int) ($args[0] ?? 1)));
                    return;
                case 'fpn':
                    self::present($from_id, $state, CodeManagerView::panels($state, ProductCatalog::listPanels(self::pdo()), (int) ($args[0] ?? 1)));
                    return;
                case 'fpnk':
                    self::togglePanel($from_id, $state, (int) ($args[0] ?? 0), (int) ($args[1] ?? 1));
                    return;
                case 'fpnx':
                    self::removeMissingPanel($from_id, $state, (int) ($args[0] ?? -1), (int) ($args[1] ?? 1));
                    return;
                case 'fpnc':
                    $state['draft']['panels'] = [];
                    self::present($from_id, $state, CodeManagerView::panels($state, ProductCatalog::listPanels(self::pdo()), (int) ($args[0] ?? 1)));
                    return;
                case 'ffr':
                    $state['draft']['first'] = empty($state['draft']['first']);
                    self::showReview($from_id, $state, $user);
                    return;
                case 'fon':
                    $state['draft']['once'] = empty($state['draft']['once']);
                    self::showReview($from_id, $state, $user);
                    return;
            }
        }

        self::toast('⚠️ درخواست نامعتبر است.', true);
    }

    private static function hasDraft(array $state): bool
    {
        return in_array((string) ($state['mode'] ?? ''), ['create', 'edit'], true) && !empty($state['draft']);
    }

    private static function showHub($from_id, array &$state, string $banner = ''): void
    {
        $state['id'] = null;
        $state['base'] = null;
        $state['mode'] = '';
        $state['draft'] = [];
        $state['orig'] = null;
        $state['pend'] = null;
        $state['await'] = '';
        $state['quick'] = false;
        $state['selmode'] = false;
        $state['sel'] = [];
        self::present($from_id, $state, CodeManagerView::hub($state, self::catalogCount((string) $state['kind']), $banner));
    }

    private static function catalogCount(string $kind): int
    {
        try {
            return $kind === 'discount'
                ? DiscountCodeCatalog::countMatching(self::pdo(), [])
                : GiftCodeCatalog::countMatching(self::pdo(), []);
        } catch (Throwable $e) {
            return 0;
        }
    }

    private static function criteria(array $state): array
    {
        $list = $state['list'];
        return [
            'q' => CodeCatalogSupport::normalizeText($list['q'] ?? ''),
            'from' => isset($list['from']) ? (int) $list['from'] : null,
            'to' => isset($list['to']) ? (int) $list['to'] : null,
        ];
    }

    private static function showList($from_id, array &$state, int $page): void
    {
        $state['id'] = null;
        $state['base'] = null;
        $state['mode'] = '';
        $state['draft'] = [];
        $state['pend'] = null;
        $criteria = self::criteria($state);
        $pdo = self::pdo();
        $result = CodeManagerView::isDiscount($state)
            ? DiscountCodeCatalog::page($pdo, $criteria, $page, CodeManagerView::PAGE_SIZE)
            : GiftCodeCatalog::page($pdo, $criteria, $page, CodeManagerView::PAGE_SIZE);
        $state['list']['page'] = (int) $result['page'];
        self::present($from_id, $state, CodeManagerView::listing($state, $result, CodeCatalogSupport::criteriaActive($criteria)));
    }

    private static function showDetail($from_id, array &$state, int $id): void
    {
        $state['mode'] = '';
        $state['draft'] = [];
        $state['pend'] = null;
        $row = self::findRow($state, $id);
        if ($row === null) {
            self::toast('⚠️ این مورد دیگر وجود ندارد؛ ممکن است حذف شده باشد.', true);
            self::showList($from_id, $state, (int) ($state['list']['page'] ?? 1));
            return;
        }
        self::present($from_id, $state, CodeManagerView::detail($state, $row, self::context()['panelNames']));
    }

    private static function findRow(array $state, int $id): ?array
    {
        return CodeManagerView::isDiscount($state)
            ? DiscountCodeCatalog::find(self::pdo(), $id)
            : GiftCodeCatalog::find(self::pdo(), $id);
    }

    private static function context(): array
    {
        $names = [];
        try {
            foreach (ProductCatalog::listPanels(self::pdo()) as $panel) {
                $names[(string) $panel['code_panel']] = (string) $panel['name_panel'];
            }
        } catch (Throwable $e) {
        }
        return ['panelNames' => $names];
    }

    private static function applyFilter($from_id, array &$state, array $source): void
    {
        $range = \Faoxima\Admin\Web\Support\DateFilter::fx_date_filter_resolve_from($source);
        if (empty($range['active'])) {
            self::toast('⚠️ فیلتر نامعتبر است.', true);
            return;
        }
        $state['list']['from'] = (int) $range['from'];
        $state['list']['to'] = (int) $range['to'];
        $state['list']['flabel'] = (string) $range['label'];
        self::showList($from_id, $state, 1);
    }

    private static function toggleSelection($from_id, array &$state, int $id, int $page): void
    {
        $selected = array_map('intval', (array) ($state['sel'] ?? []));
        if ($id <= 0) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        if (in_array($id, $selected, true)) {
            $selected = array_values(array_diff($selected, [$id]));
        } elseif (count($selected) >= self::SELECT_MAX) {
            self::toast('⚠️ حداکثر ' . self::SELECT_MAX . ' مورد را می‌توان با هم انتخاب کرد.', true);
        } else {
            $selected[] = $id;
        }
        $state['sel'] = $selected;
        self::showList($from_id, $state, $page);
    }

    private static function selectPage($from_id, array &$state, int $page): void
    {
        $criteria = self::criteria($state);
        $pdo = self::pdo();
        $result = CodeManagerView::isDiscount($state)
            ? DiscountCodeCatalog::page($pdo, $criteria, $page, CodeManagerView::PAGE_SIZE)
            : GiftCodeCatalog::page($pdo, $criteria, $page, CodeManagerView::PAGE_SIZE);
        $selected = array_map('intval', (array) ($state['sel'] ?? []));
        foreach ($result['rows'] as $row) {
            $id = (int) $row['id'];
            if (!in_array($id, $selected, true) && count($selected) < self::SELECT_MAX) {
                $selected[] = $id;
            }
        }
        $state['sel'] = $selected;
        self::showList($from_id, $state, $page);
    }

    private static function confirmBulk($from_id, array &$state): void
    {
        $selected = array_map('intval', (array) ($state['sel'] ?? []));
        if (!$selected) {
            self::toast('⚠️ موردی انتخاب نشده است.', true);
            return;
        }
        $pdo = self::pdo();
        $live = CodeCatalogSupport::existingIds($pdo, self::table($state), $selected);
        if (!$live) {
            $state['sel'] = [];
            self::toast('⚠️ موارد انتخاب‌شده دیگر وجود ندارند.', true);
            self::showList($from_id, $state, (int) ($state['list']['page'] ?? 1));
            return;
        }
        $state['sel'] = $live;
        $state['pend'] = ['type' => 'bulk', 'ids' => $live];
        $rows = [];
        foreach (array_slice($live, 0, 10) as $id) {
            $row = self::findRow($state, $id);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        self::present($from_id, $state, CodeManagerView::confirmBulk($state, $rows, count($live)));
    }

    private static function executeBulk($from_id, array &$state, string $raw): void
    {
        $pend = $state['pend'] ?? null;
        if (!is_array($pend) || ($pend['type'] ?? '') !== 'bulk' || empty($pend['ids'])) {
            self::toast('⚠️ این درخواست قبلاً انجام شده یا منقضی شده است.', true);
            self::showList($from_id, $state, (int) ($state['list']['page'] ?? 1));
            return;
        }
        if (!self::lockState($from_id, $state, $raw)) {
            return;
        }
        $ids = array_map('intval', $pend['ids']);
        $pdo = self::pdo();
        $live = CodeCatalogSupport::existingIds($pdo, self::table($state), $ids);
        if (count($live) !== count($ids)) {
            $state['lock'] = 0;
            $state['sel'] = $live;
            $state['pend'] = null;
            self::toast('⚠️ فهرست انتخاب تغییر کرده است.', true);
            self::present($from_id, $state, CodeManagerView::notice($state, '⚠️ برخی از موارد انتخاب‌شده در این فاصله حذف شده‌اند و هیچ موردی حذف نشد. انتخاب به‌روزرسانی شد؛ دوباره بررسی و تأیید کنید.'));
            return;
        }
        $outcome = CodeManagerView::isDiscount($state) ? DiscountCodeCatalog::deleteMany($pdo, $ids) : GiftCodeCatalog::deleteMany($pdo, $ids);
        $state['lock'] = 0;
        $state['pend'] = null;
        $state['sel'] = [];
        $state['selmode'] = false;
        self::toast($outcome['failed'] ? '❌ حذف انجام نشد.' : '✅ حذف شد.', $outcome['failed']);
        self::present($from_id, $state, CodeManagerView::notice($state, self::deleteSummary($outcome['requested'], $outcome['deleted'], $outcome['failed'])));
    }

    private static function confirmFilterDelete($from_id, array &$state, string $banner = ''): void
    {
        $criteria = self::criteria($state);
        if (!CodeCatalogSupport::criteriaActive($criteria)) {
            self::toast('⚠️ برای حذف همه نتایج ابتدا یک جستجو یا فیلتر فعال کنید.', true);
            self::showList($from_id, $state, 1);
            return;
        }
        $ids = CodeCatalogSupport::matchingIds(self::pdo(), self::table($state), self::codeColumn($state), self::expiryColumn($state), $criteria);
        if (!$ids) {
            self::toast('ℹ️ نتیجه‌ای برای حذف وجود ندارد.', true);
            self::showList($from_id, $state, 1);
            return;
        }
        if (count($ids) > CodeCatalogSupport::DELETE_SCOPE_MAX) {
            self::toast('⚠️ تعداد نتایج بیش از حد مجاز است؛ فیلتر را دقیق‌تر کنید.', true);
            return;
        }
        $state['pend'] = ['type' => 'fdel', 'hash' => CodeCatalogSupport::scopeHash($ids), 'count' => count($ids)];
        self::present($from_id, $state, CodeManagerView::confirmFilterDelete($state, count($ids), CodeManagerView::criteriaText($state['list']), $banner));
    }

    private static function executeFilterDelete($from_id, array &$state, string $raw): void
    {
        $pend = $state['pend'] ?? null;
        if (!is_array($pend) || ($pend['type'] ?? '') !== 'fdel') {
            self::toast('⚠️ این درخواست قبلاً انجام شده یا منقضی شده است.', true);
            self::showList($from_id, $state, (int) ($state['list']['page'] ?? 1));
            return;
        }
        $criteria = self::criteria($state);
        if (!CodeCatalogSupport::criteriaActive($criteria)) {
            self::toast('⚠️ فیلتر فعال نیست.', true);
            self::showList($from_id, $state, 1);
            return;
        }
        $pdo = self::pdo();
        $ids = CodeCatalogSupport::matchingIds($pdo, self::table($state), self::codeColumn($state), self::expiryColumn($state), $criteria);
        if (!$ids || count($ids) > CodeCatalogSupport::DELETE_SCOPE_MAX || !hash_equals((string) $pend['hash'], CodeCatalogSupport::scopeHash($ids))) {
            $state['pend'] = null;
            self::toast('⚠️ نتایج فیلتر تغییر کرده است.', true);
            if ($ids && count($ids) <= CodeCatalogSupport::DELETE_SCOPE_MAX) {
                self::confirmFilterDelete($from_id, $state, '⚠️ نتایج فیلتر پس از نمایش تغییر کرد و چیزی حذف نشد. تعداد جدید را بررسی و دوباره تأیید کنید.');
            } else {
                self::present($from_id, $state, CodeManagerView::notice($state, '⚠️ نتایج فیلتر تغییر کرده است و چیزی حذف نشد.'));
            }
            return;
        }
        if (!self::lockState($from_id, $state, $raw)) {
            return;
        }
        $outcome = CodeManagerView::isDiscount($state) ? DiscountCodeCatalog::deleteMany($pdo, $ids) : GiftCodeCatalog::deleteMany($pdo, $ids);
        $state['lock'] = 0;
        $state['pend'] = null;
        self::toast($outcome['failed'] ? '❌ حذف انجام نشد.' : '✅ حذف شد.', $outcome['failed']);
        self::present($from_id, $state, CodeManagerView::notice($state, self::deleteSummary($outcome['requested'], $outcome['deleted'], $outcome['failed'])));
    }

    private static function deleteSummary(int $requested, int $deleted, bool $failed): string
    {
        if ($failed) {
            return '❌ حذف به‌دلیل خطای پایگاه داده انجام نشد و هیچ موردی حذف نشد.';
        }
        if ($deleted <= 0) {
            return '⚠️ هیچ موردی حذف نشد؛ ممکن است قبلاً حذف شده باشند.';
        }
        if ($deleted < $requested) {
            return '⚠️ از ' . $requested . ' مورد، ' . $deleted . ' مورد حذف شد و ' . ($requested - $deleted) . ' مورد قابل حذف نبود.';
        }
        return '✅ ' . $deleted . ' مورد با موفقیت حذف شد.';
    }

    private static function confirmDelete($from_id, array &$state, int $id): void
    {
        $row = self::findRow($state, $id);
        if ($row === null) {
            self::toast('⚠️ این مورد دیگر وجود ندارد.', true);
            self::showList($from_id, $state, (int) ($state['list']['page'] ?? 1));
            return;
        }
        $state['pend'] = ['type' => 'del', 'id' => $id, 'base' => self::fingerprint($state, $row)];
        self::present($from_id, $state, CodeManagerView::confirmDelete($state, $row));
    }

    private static function executeDelete($from_id, array &$state, string $raw, int $id): void
    {
        $pend = $state['pend'] ?? null;
        if (!is_array($pend) || ($pend['type'] ?? '') !== 'del' || (int) ($pend['id'] ?? 0) !== $id) {
            self::toast('⚠️ این درخواست قبلاً انجام شده یا منقضی شده است.', true);
            self::showList($from_id, $state, (int) ($state['list']['page'] ?? 1));
            return;
        }
        if (!self::lockState($from_id, $state, $raw)) {
            return;
        }
        $pdo = self::pdo();
        $result = CodeManagerView::isDiscount($state)
            ? DiscountCodeCatalog::delete($pdo, $id, (string) $pend['base'])
            : GiftCodeCatalog::delete($pdo, $id, (string) $pend['base']);
        $state['lock'] = 0;
        $state['pend'] = null;
        if (!empty($result['ok'])) {
            self::toast('✅ حذف شد.');
            self::present($from_id, $state, CodeManagerView::notice($state, '✅ ' . CodeManagerView::titles($state)['noun'] . ' <code>' . CodeManagerView::e($result['label']) . '</code> حذف شد.'));
            return;
        }
        if ($result['code'] === 'stale') {
            self::toast('⚠️ اطلاعات تغییر کرده است.', true);
            self::showDetail($from_id, $state, $id);
            return;
        }
        self::toast('❌ حذف انجام نشد.', true);
        self::present($from_id, $state, CodeManagerView::notice($state, '⚠️ ' . CodeManagerView::e($result['message'])));
    }

    private static function confirmReset($from_id, array &$state, int $id): void
    {
        $row = DiscountCodeCatalog::find(self::pdo(), $id);
        if ($row === null) {
            self::toast('⚠️ این مورد دیگر وجود ندارد.', true);
            self::showList($from_id, $state, (int) ($state['list']['page'] ?? 1));
            return;
        }
        $state['pend'] = ['type' => 'rs', 'id' => $id, 'base' => DiscountCodeCatalog::fingerprint($row)];
        self::present($from_id, $state, CodeManagerView::confirmReset($state, $row));
    }

    private static function executeReset($from_id, array &$state, string $raw, int $id): void
    {
        $pend = $state['pend'] ?? null;
        if (!is_array($pend) || ($pend['type'] ?? '') !== 'rs' || (int) ($pend['id'] ?? 0) !== $id) {
            self::toast('⚠️ این درخواست قبلاً انجام شده یا منقضی شده است.', true);
            self::showDetail($from_id, $state, $id);
            return;
        }
        if (!self::lockState($from_id, $state, $raw)) {
            return;
        }
        $result = DiscountCodeCatalog::resetUsage(self::pdo(), $id, (string) $pend['base']);
        $state['lock'] = 0;
        $state['pend'] = null;
        if (!empty($result['ok'])) {
            self::toast('✅ شمارنده صفر شد.');
            self::showDetail($from_id, $state, $id);
            return;
        }
        if ($result['code'] === 'stale') {
            self::toast('⚠️ اطلاعات تغییر کرده است.', true);
            self::showDetail($from_id, $state, $id);
            return;
        }
        self::toast('❌ بازنشانی انجام نشد.', true);
        self::present($from_id, $state, CodeManagerView::notice($state, '⚠️ ' . CodeManagerView::e($result['message'])));
    }

    private static function startCreate($from_id, array &$state, array &$user): void
    {
        $discount = CodeManagerView::isDiscount($state);
        $draft = $discount ? DiscountCodeCatalog::defaults() : GiftCodeCatalog::defaults();
        $state['mode'] = 'create';
        $state['id'] = null;
        $state['base'] = null;
        $state['draft'] = $draft;
        $state['orig'] = null;
        $state['legacy'] = false;
        $state['pend'] = null;
        $state['quick'] = true;
        $state['qs'] = 'code';
        self::promptField($from_id, $state, 'code', $user);
    }

    private static function startEdit($from_id, array &$state, int $id, array &$user): void
    {
        $row = self::findRow($state, $id);
        if ($row === null) {
            self::toast('⚠️ این مورد دیگر وجود ندارد؛ ممکن است حذف شده باشد.', true);
            self::showList($from_id, $state, (int) ($state['list']['page'] ?? 1));
            return;
        }
        $discount = CodeManagerView::isDiscount($state);
        $draft = $discount ? DiscountCodeCatalog::draftFromRow($row) : GiftCodeCatalog::draftFromRow($row);
        $state['mode'] = 'edit';
        $state['id'] = $id;
        $state['base'] = self::fingerprint($state, $row);
        $state['draft'] = $draft;
        $state['orig'] = $draft;
        $state['legacy'] = $discount ? (bool) DiscountCodeCatalog::targetingOf($row)['legacy_scope'] : false;
        $state['pend'] = null;
        $state['quick'] = false;
        self::showReview($from_id, $state, $user);
    }

    private static function showReview($from_id, array &$state, array &$user, string $banner = ''): void
    {
        $state['await'] = '';
        $state['quick'] = false;
        if ((string) ($user['step'] ?? '') === self::STEP) {
            self::setStep($user, $from_id, 'home');
        }
        $id = $state['id'] !== null ? (int) $state['id'] : null;
        $errors = self::validate($state, $id);
        $changed = ($state['mode'] ?? 'create') === 'create' || $state['draft'] != $state['orig'];
        self::present($from_id, $state, CodeManagerView::review($state, $errors, $changed, self::context(), $banner));
    }

    private static function validate(array $state, ?int $id): array
    {
        $pdo = self::pdo();
        return CodeManagerView::isDiscount($state)
            ? DiscountCodeCatalog::validate($pdo, $state['draft'], $id)
            : GiftCodeCatalog::validate($pdo, $state['draft'], $id);
    }

    private static function promptField($from_id, array &$state, string $field, array &$user, string $error = ''): void
    {
        $state['await'] = $field;
        self::setStep($user, $from_id, self::STEP);
        self::present($from_id, $state, CodeManagerView::prompt($state, $field, $error));
    }

    private static function sequence(array $state): array
    {
        return CodeManagerView::isDiscount($state)
            ? ['code', 'vtype', 'value', 'limit', 'exp']
            : ['code', 'price', 'limit', 'exp', 'target'];
    }

    private static function nextStep(array $state, string $current): ?string
    {
        $sequence = self::sequence($state);
        $index = array_search($current, $sequence, true);
        if ($index === false) {
            return null;
        }
        $next = $sequence[$index + 1] ?? null;
        if ($next === 'value' && ($state['draft']['vtype'] ?? '') === 'free') {
            $next = $sequence[$index + 2] ?? null;
        }
        return $next;
    }

    private static function previousStep(array $state, string $current): ?string
    {
        $sequence = self::sequence($state);
        $index = array_search($current, $sequence, true);
        if ($index === false || $index === 0) {
            return null;
        }
        $previous = $sequence[$index - 1];
        if ($previous === 'value' && ($state['draft']['vtype'] ?? '') === 'free') {
            $previous = $sequence[$index - 2] ?? null;
        }
        return $previous;
    }

    private static function stepScreen($from_id, array &$state, string $step, array &$user): void
    {
        $state['qs'] = $step;
        if (in_array($step, ['vtype', 'limit', 'exp', 'target'], true)) {
            $state['await'] = '';
            if ((string) ($user['step'] ?? '') === self::STEP) {
                self::setStep($user, $from_id, 'home');
            }
        }
        switch ($step) {
            case 'code':
                self::promptField($from_id, $state, 'code', $user);
                return;
            case 'vtype':
                self::present($from_id, $state, CodeManagerView::vtype($state));
                return;
            case 'value':
                self::promptField($from_id, $state, 'value', $user);
                return;
            case 'price':
                self::promptField($from_id, $state, 'price', $user);
                return;
            case 'limit':
                self::present($from_id, $state, CodeManagerView::limit($state));
                return;
            case 'exp':
                self::present($from_id, $state, CodeManagerView::expiry($state));
                return;
            case 'target':
                self::present($from_id, $state, CodeManagerView::user($state));
                return;
        }
        self::showReview($from_id, $state, $user);
    }

    private static function afterChoice($from_id, array &$state, string $step, array &$user): void
    {
        if (!empty($state['quick'])) {
            $next = self::nextStep($state, $step);
            if ($next !== null) {
                self::stepScreen($from_id, $state, $next, $user);
                return;
            }
        }
        self::showReview($from_id, $state, $user);
    }

    private static function stepBack($from_id, array &$state, array &$user): void
    {
        $current = (string) ($state['qs'] ?? '');
        $previous = !empty($state['quick']) && $current !== '' ? self::previousStep($state, $current) : null;
        if ($previous === null) {
            self::showReview($from_id, $state, $user);
            return;
        }
        $state['await'] = '';
        self::stepScreen($from_id, $state, $previous, $user);
    }

    private static function afterInput($from_id, array &$state, string $field, array &$user): void
    {
        $state['await'] = '';
        $map = ['code' => 'code', 'value' => 'value', 'price' => 'price', 'limit' => 'limit', 'days' => 'exp', 'target' => 'target'];
        if (isset($map[$field])) {
            self::afterChoice($from_id, $state, $map[$field], $user);
            return;
        }
        self::setStep($user, $from_id, 'home');
        self::showList($from_id, $state, 1);
    }

    private static function applyInput(array &$state, string $field, string $value): ?string
    {
        switch ($field) {
            case 'code':
            case 'value':
            case 'price':
                $candidate = $state['draft'];
                $candidate[$field] = $field === 'code' ? $value : CodeCatalogSupport::normalizeNumber($value);
                $id = $state['id'] !== null ? (int) $state['id'] : null;
                $pdo = self::pdo();
                $errors = CodeManagerView::isDiscount($state)
                    ? DiscountCodeCatalog::validate($pdo, $candidate, $id)
                    : GiftCodeCatalog::validate($pdo, $candidate, $id);
                foreach ($errors as $error) {
                    if (($error['field'] ?? '') === $field) {
                        return (string) $error['message'];
                    }
                }
                $state['draft'][$field] = $candidate[$field];
                return null;
            case 'limit':
                $number = CodeCatalogSupport::parseInteger($value, 0, CodeCatalogSupport::LIMIT_MAX);
                if ($number === null) {
                    return 'عددی بین ۰ تا ' . CodeCatalogSupport::LIMIT_MAX . ' ارسال کنید (۰ = نامحدود).';
                }
                $state['draft']['limit'] = $number;
                return null;
            case 'days':
                $number = CodeCatalogSupport::parseInteger($value, 1, CodeCatalogSupport::EXPIRY_DAYS_MAX);
                if ($number === null) {
                    return 'عددی بین ۱ تا ' . CodeCatalogSupport::EXPIRY_DAYS_MAX . ' ارسال کنید.';
                }
                $state['draft']['exp'] = CodeCatalogSupport::expiryFromDays($number);
                $state['draft']['exp_set'] = true;
                return null;
            case 'target':
                $id = CodeCatalogSupport::parseUserId($value);
                if ($id === null) {
                    return 'آیدی عددی تلگرام معتبر ارسال کنید (فقط رقم).';
                }
                $state['draft']['target'] = $id;
                return null;
            case 'search':
                $state['list']['q'] = mb_substr($value, 0, 64, 'UTF-8');
                return null;
            case 'fdays':
                $number = CodeCatalogSupport::parseInteger($value, 1, 3650);
                if ($number === null) {
                    return 'عددی بین ۱ تا ۳۶۵۰ ارسال کنید.';
                }
                return self::setRange($state, ['ddays' => (string) $number]);
            case 'frange':
                if (!function_exists('jmktime')) {
                    return 'فیلتر تاریخ شمسی در دسترس نیست.';
                }
                $normalized = \Faoxima\Orders\Pricing\ExchangePricing::fxAsciiDigits($value);
                if (preg_match_all('/\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}/', $normalized, $matches) !== 2 || count($matches[0]) !== 2) {
                    return 'دو تاریخ شمسی با قالب 1404/02/10 را با فاصله ارسال کنید.';
                }
                return self::setRange($state, ['dfrom' => $matches[0][0], 'dto' => $matches[0][1]]);
        }
        return 'ورودی نامعتبر است.';
    }

    private static function setRange(array &$state, array $source): ?string
    {
        $range = \Faoxima\Admin\Web\Support\DateFilter::fx_date_filter_resolve_from($source);
        if (empty($range['active'])) {
            return 'بازه تاریخ نامعتبر است؛ تاریخ شروع باید قبل از پایان باشد.';
        }
        $state['list']['from'] = (int) $range['from'];
        $state['list']['to'] = (int) $range['to'];
        $state['list']['flabel'] = (string) $range['label'];
        return null;
    }

    private static function setValueType($from_id, array &$state, string $type, array &$user): void
    {
        if (!in_array($type, DiscountCodeCatalog::VALUE_TYPES, true)) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $changed = $state['draft']['vtype'] !== $type;
        $state['draft']['vtype'] = $type;
        if ($type === 'free') {
            $state['draft']['value'] = '';
        } elseif ($changed) {
            $state['draft']['value'] = '';
            if (empty($state['quick'])) {
                self::promptField($from_id, $state, 'value', $user);
                return;
            }
        }
        self::afterChoice($from_id, $state, 'vtype', $user);
    }

    private static function setLimit($from_id, array &$state, string $value, array &$user): void
    {
        $number = CodeCatalogSupport::parseInteger($value, 0, CodeCatalogSupport::LIMIT_MAX);
        if ($number === null) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $state['draft']['limit'] = $number;
        self::afterChoice($from_id, $state, 'limit', $user);
    }

    private static function setExpiryDays($from_id, array &$state, string $value, array &$user): void
    {
        $days = CodeCatalogSupport::parseInteger($value, 0, CodeCatalogSupport::EXPIRY_DAYS_MAX);
        if ($days === null) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $state['draft']['exp'] = CodeCatalogSupport::expiryFromDays($days);
        $state['draft']['exp_set'] = true;
        self::afterChoice($from_id, $state, 'exp', $user);
    }

    private static function keepExpiry($from_id, array &$state, array &$user): void
    {
        if (!isset($state['orig']) || !is_array($state['orig'])) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $state['draft']['exp'] = (int) $state['orig']['exp'];
        $state['draft']['exp_set'] = false;
        self::afterChoice($from_id, $state, 'exp', $user);
    }

    private static function toggleSection($from_id, array &$state, string $key): void
    {
        if (!array_key_exists($key, DiscountCodeCatalog::sectionOptions())) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $selected = $state['draft']['sections'];
        if ($key === 'all') {
            $selected = ['all'];
        } else {
            $selected = array_values(array_diff($selected, ['all']));
            if (in_array($key, $selected, true)) {
                $selected = array_values(array_diff($selected, [$key]));
            } else {
                $selected[] = $key;
            }
            if (!$selected) {
                $selected = ['all'];
            }
        }
        $state['draft']['sections'] = $selected;
        self::present($from_id, $state, CodeManagerView::sections($state));
    }

    private static function toggleAgent($from_id, array &$state, string $key): void
    {
        if (!array_key_exists($key, DiscountCodeCatalog::agentOptions())) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $selected = $state['draft']['agents'];
        if ($key === 'allusers') {
            $selected = ['allusers'];
        } else {
            $selected = array_values(array_diff($selected, ['allusers']));
            if (in_array($key, $selected, true)) {
                $selected = array_values(array_diff($selected, [$key]));
            } else {
                $selected[] = $key;
            }
            if (!$selected) {
                $selected = ['allusers'];
            }
        }
        $state['draft']['agents'] = $selected;
        self::present($from_id, $state, CodeManagerView::agents($state));
    }

    private static function setTargetingMode($from_id, array &$state, string $mode): void
    {
        if (!in_array($mode, DiscountCodeCatalog::TARGETING_MODES, true)) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $state['draft']['tmode'] = $mode;
        if ($mode === 'category') {
            self::present($from_id, $state, CodeManagerView::categories($state, ProductCatalog::listCategories(self::pdo()), 1));
            return;
        }
        if ($mode === 'panel') {
            self::present($from_id, $state, CodeManagerView::panels($state, ProductCatalog::listPanels(self::pdo()), 1));
            return;
        }
        self::present($from_id, $state, CodeManagerView::targeting($state, self::context()));
    }

    private static function toggleCategory($from_id, array &$state, int $id, int $page): void
    {
        $remark = null;
        foreach (ProductCatalog::listCategories(self::pdo()) as $row) {
            if ($row['id'] === $id) {
                $remark = (string) $row['remark'];
                break;
            }
        }
        if ($remark === null) {
            self::toast('⚠️ این دسته‌بندی دیگر وجود ندارد.', true);
        } else {
            $selected = $state['draft']['categories'];
            if (in_array($remark, $selected, true)) {
                $selected = array_values(array_diff($selected, [$remark]));
            } else {
                $selected[] = $remark;
            }
            $state['draft']['categories'] = $selected;
        }
        self::present($from_id, $state, CodeManagerView::categories($state, ProductCatalog::listCategories(self::pdo()), $page));
    }

    private static function removeMissingCategory($from_id, array &$state, int $index, int $page): void
    {
        $known = [];
        foreach (ProductCatalog::listCategories(self::pdo()) as $row) {
            $known[] = (string) $row['remark'];
        }
        $missing = array_values(array_filter($state['draft']['categories'], static function ($name) use ($known): bool {
            return !in_array($name, $known, true);
        }));
        if (!isset($missing[$index])) {
            self::toast('⚠️ این گزینه دیگر معتبر نیست.', true);
        } else {
            $state['draft']['categories'] = array_values(array_diff($state['draft']['categories'], [$missing[$index]]));
        }
        self::present($from_id, $state, CodeManagerView::categories($state, ProductCatalog::listCategories(self::pdo()), $page));
    }

    private static function togglePanel($from_id, array &$state, int $id, int $page): void
    {
        $code = null;
        foreach (ProductCatalog::listPanels(self::pdo()) as $row) {
            if ($row['id'] === $id) {
                $code = (string) $row['code_panel'];
                break;
            }
        }
        if ($code === null || $code === '') {
            self::toast('⚠️ این پنل دیگر وجود ندارد.', true);
        } else {
            $selected = $state['draft']['panels'];
            if (in_array($code, $selected, true)) {
                $selected = array_values(array_diff($selected, [$code]));
            } else {
                $selected[] = $code;
            }
            $state['draft']['panels'] = $selected;
        }
        self::present($from_id, $state, CodeManagerView::panels($state, ProductCatalog::listPanels(self::pdo()), $page));
    }

    private static function removeMissingPanel($from_id, array &$state, int $index, int $page): void
    {
        $known = [];
        foreach (ProductCatalog::listPanels(self::pdo()) as $row) {
            $known[] = (string) $row['code_panel'];
        }
        $missing = array_values(array_filter($state['draft']['panels'], static function ($code) use ($known): bool {
            return !in_array($code, $known, true);
        }));
        if (!isset($missing[$index])) {
            self::toast('⚠️ این گزینه دیگر معتبر نیست.', true);
        } else {
            $state['draft']['panels'] = array_values(array_diff($state['draft']['panels'], [$missing[$index]]));
        }
        self::present($from_id, $state, CodeManagerView::panels($state, ProductCatalog::listPanels(self::pdo()), $page));
    }

    private static function save($from_id, array &$state, string $raw, array &$user): void
    {
        $id = $state['id'] !== null ? (int) $state['id'] : null;
        $errors = self::validate($state, $id);
        if ($errors) {
            self::toast('⚠️ ابتدا موارد نیازمند اصلاح را برطرف کنید.', true);
            self::showReview($from_id, $state, $user);
            return;
        }
        if (!self::lockState($from_id, $state, $raw)) {
            return;
        }
        $pdo = self::pdo();
        $discount = CodeManagerView::isDiscount($state);
        if ($id === null) {
            $result = $discount ? DiscountCodeCatalog::create($pdo, $state['draft']) : GiftCodeCatalog::create($pdo, $state['draft']);
        } else {
            $baseline = (string) ($state['base'] ?? '');
            $result = $discount
                ? DiscountCodeCatalog::update($pdo, $id, $state['draft'], $baseline)
                : GiftCodeCatalog::update($pdo, $id, $state['draft'], $baseline);
        }

        if (!empty($result['ok'])) {
            $fresh = self::newState((string) $state['kind']);
            $fresh['mid'] = (int) ($state['mid'] ?? 0);
            $fresh['list'] = $state['list'];
            $context = $fresh;
            $context['mode'] = $state['mode'];
            $context['draft'] = $state['draft'];
            $view = CodeManagerView::saved($context, (int) $result['id'], !empty($result['renamed']));
            self::present($from_id, $fresh, $view);
            self::setStep($user, $from_id, 'home');
            self::toast($id !== null ? '✅ ذخیره شد.' : '✅ ساخته شد.');
            $state = $fresh;
            return;
        }

        $state['lock'] = 0;
        $code = (string) $result['code'];
        if ($code === 'not_found') {
            $state['mode'] = '';
            $state['draft'] = [];
            self::toast('⚠️ مورد مورد نظر دیگر وجود ندارد.', true);
            self::present($from_id, $state, CodeManagerView::notice($state, '⚠️ ' . CodeManagerView::e($result['message'])));
            return;
        }
        if ($code === 'stale') {
            self::present($from_id, $state, CodeManagerView::stale($state, (string) $result['message']));
            self::toast('⚠️ اطلاعات تغییر کرده است.', true);
            return;
        }
        self::showReview($from_id, $state, $user, '❌ ' . CodeManagerView::e($result['message']));
        self::toast('❌ ذخیره انجام نشد.', true);
    }

    private static function cancel($from_id, array &$state, array &$user): void
    {
        $edit = ($state['mode'] ?? '') === 'edit';
        $id = $state['id'] !== null ? (int) $state['id'] : null;
        $state['mode'] = '';
        $state['draft'] = [];
        $state['orig'] = null;
        $state['await'] = '';
        $state['quick'] = false;
        self::setStep($user, $from_id, 'home');
        if ($edit && $id !== null && self::findRow($state, $id) !== null) {
            self::showDetail($from_id, $state, $id);
            self::toast('❌ ویرایش لغو شد و تغییری ذخیره نشد.');
            return;
        }
        self::showHub($from_id, $state, '❌ عملیات لغو شد و تغییری اعمال نشد.');
        self::toast('❌ لغو شد.');
    }

    private static function fingerprint(array $state, array $row): string
    {
        return CodeManagerView::isDiscount($state) ? DiscountCodeCatalog::fingerprint($row) : GiftCodeCatalog::fingerprint($row);
    }

    private static function table(array $state): string
    {
        return CodeManagerView::isDiscount($state) ? DiscountCodeCatalog::TABLE : GiftCodeCatalog::TABLE;
    }

    private static function codeColumn(array $state): string
    {
        return CodeManagerView::isDiscount($state) ? 'codeDiscount' : 'code';
    }

    private static function expiryColumn(array $state): string
    {
        return CodeManagerView::isDiscount($state) ? 'time' : 'expire_at';
    }

    private static function lockState($from_id, array &$state, string $raw): bool
    {
        $locked = $state;
        $locked['lock'] = time();
        if (!self::compareAndSet($from_id, $raw, $locked)) {
            self::toast('⏳ این درخواست قبلاً ثبت شده یا در حال پردازش است.', true);
            return false;
        }
        $state = $locked;
        return true;
    }

    private static function newState(string $kind): array
    {
        return [
            'v' => 1,
            'tok' => bin2hex(random_bytes(3)),
            'kind' => $kind === 'gift' ? 'gift' : 'discount',
            'list' => ['q' => '', 'from' => null, 'to' => null, 'flabel' => '', 'page' => 1],
            'sel' => [],
            'selmode' => false,
            'mode' => '',
            'id' => null,
            'base' => null,
            'draft' => [],
            'orig' => null,
            'legacy' => false,
            'pend' => null,
            'await' => '',
            'quick' => false,
            'qs' => '',
            'mid' => 0,
            'lock' => 0,
            'ts' => time(),
        ];
    }

    private static function loadState($from_id): ?array
    {
        $row = \Faoxima\Core\Database\Db::select('user', 'Processing_value', 'id', $from_id, 'select', ['cache' => false]);
        $raw = is_array($row) ? (string) ($row['Processing_value'] ?? '') : '';
        if ($raw === '' || $raw[0] !== '{') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['codemgr']) || !is_array($decoded['codemgr'])) {
            return null;
        }
        $state = $decoded['codemgr'];
        if (empty($state['tok']) || !in_array($state['kind'] ?? '', ['discount', 'gift'], true)) {
            return null;
        }
        if ((int) ($state['ts'] ?? 0) < time() - self::TTL) {
            return null;
        }
        $base = self::newState((string) $state['kind']);
        $state = array_merge($base, $state);
        $state['list'] = array_merge($base['list'], (array) $state['list']);
        $state['id'] = isset($state['id']) && $state['id'] !== null ? (int) $state['id'] : null;
        $defaults = $state['kind'] === 'discount' ? DiscountCodeCatalog::defaults() : GiftCodeCatalog::defaults();
        if (!empty($state['draft']) && is_array($state['draft'])) {
            $state['draft'] = array_merge($defaults, $state['draft']);
        }
        if (isset($state['orig']) && is_array($state['orig'])) {
            $state['orig'] = array_merge($defaults, $state['orig']);
        } else {
            $state['orig'] = null;
        }
        if (($state['mode'] ?? '') === 'edit' && ($state['id'] === null || $state['orig'] === null)) {
            $state['mode'] = '';
            $state['draft'] = [];
        }
        return ['state' => $state, 'raw' => $raw];
    }

    private static function encodeState(array $state): string
    {
        $state['ts'] = time();
        return (string) json_encode(['codemgr' => $state], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function saveState($from_id, array $state): void
    {
        $json = self::encodeState($state);
        \Faoxima\Core\Database\Db::update('user', 'Processing_value', $json, 'id', $from_id);
        if (isset($GLOBALS['user']) && is_array($GLOBALS['user'])) {
            $GLOBALS['user']['Processing_value'] = $json;
        }
    }

    private static function compareAndSet($from_id, string $expectedRaw, array $state): bool
    {
        $pdo = self::pdo();
        $json = self::encodeState($state);
        $stmt = $pdo->prepare('UPDATE user SET Processing_value = ? WHERE id = ? AND BINARY Processing_value = ?');
        $stmt->execute([$json, $from_id, $expectedRaw]);
        $updated = $stmt->rowCount() === 1;
        if ($updated) {
            \Faoxima\Core\Database\SelectCache::clearSelectCache('user');
            if (isset($GLOBALS['user']) && is_array($GLOBALS['user'])) {
                $GLOBALS['user']['Processing_value'] = $json;
            }
        }
        return $updated;
    }

    private static function clearState($from_id, array &$user): void
    {
        \Faoxima\Core\Database\Db::update('user', 'Processing_value', '0', 'id', $from_id);
        if (isset($GLOBALS['user']) && is_array($GLOBALS['user'])) {
            $GLOBALS['user']['Processing_value'] = '0';
        }
        self::setStep($user, $from_id, 'home');
    }

    private static function setStep(&$user, $from_id, string $step): void
    {
        \Faoxima\Telegram\Navigation\Steps::step($step, $from_id);
        if (is_array($user)) {
            $user['step'] = $step;
        }
    }

    private static function isAdministrator($from_id): bool
    {
        $row = \Faoxima\Core\Database\Db::select('admin', '*', 'id_admin', $from_id, 'select', ['cache' => false]);
        return is_array($row) && (string) ($row['rule'] ?? '') === 'administrator';
    }

    private static function sendShopMenu($from_id, string $message): void
    {
        $keyboard = $GLOBALS['shopkeyboard'] ?? null;
        \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $message, $keyboard, 'HTML');
    }

    private static function present($from_id, array &$state, array $view): void
    {
        $holder = ['mid' => (int) ($state['mid'] ?? 0)];
        self::render($from_id, $holder, $view['text'], $view['rows']);
        $state['mid'] = (int) ($holder['mid'] ?? 0);
        self::saveState($from_id, $state);
    }

    private static function render($from_id, array &$holder, string $text, array $rows): void
    {
        $keyboard = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
        $isCallback = !empty($GLOBALS['callback_query_id']);
        $target = 0;
        if ($isCallback && !empty($GLOBALS['message_id'])) {
            $target = (int) $GLOBALS['message_id'];
        } elseif (!empty($holder['mid'])) {
            $target = (int) $holder['mid'];
        }
        if ($target > 0) {
            $result = Editmessagetext($from_id, $target, $text, $keyboard, 'HTML');
            if (is_array($result) && (!empty($result['ok']) || stripos((string) ($result['description'] ?? ''), 'message is not modified') !== false)) {
                $newId = is_array($result['result'] ?? null) ? (int) ($result['result']['message_id'] ?? 0) : 0;
                $holder['mid'] = $newId > 0 ? $newId : $target;
                return;
            }
        }
        $sent = sendmessage($from_id, $text, $keyboard, 'HTML');
        $newId = is_array($sent) && is_array($sent['result'] ?? null) ? (int) ($sent['result']['message_id'] ?? 0) : 0;
        if ($newId > 0) {
            $holder['mid'] = $newId;
        }
    }

    private static function deleteInputMessage($from_id): void
    {
        $inputId = (int) ($GLOBALS['update']['message']['message_id'] ?? 0);
        if ($inputId <= 0 || !function_exists('deletemessage')) {
            return;
        }
        try {
            deletemessage($from_id, $inputId);
        } catch (Throwable $e) {
        }
    }

    private static function retireMessage($from_id): void
    {
        $messageId = (int) ($GLOBALS['message_id'] ?? 0);
        if ($messageId <= 0 || empty($GLOBALS['callback_query_id'])) {
            return;
        }
        try {
            Editmessagetext($from_id, $messageId, '⌛ این پنل دیگر معتبر نیست.', json_encode(['inline_keyboard' => []]), 'HTML');
        } catch (Throwable $e) {
        }
    }

    private static function toast(string $message, bool $alert = false): void
    {
        self::$toast = $message;
        self::$alert = $alert;
    }

    private static function answer(?string $toast = null, bool $alert = false): void
    {
        $callbackId = $GLOBALS['callback_query_id'] ?? '';
        if (empty($callbackId)) {
            return;
        }
        $payload = ['callback_query_id' => $callbackId, 'cache_time' => 0];
        if ($toast !== null && $toast !== '') {
            $payload['text'] = $toast;
            $payload['show_alert'] = $alert;
        }
        try {
            telegram('answerCallbackQuery', $payload);
        } catch (Throwable $e) {
        }
    }

    private static function pdo(): PDO
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!$pdo instanceof PDO) {
            throw new \RuntimeException('database unavailable');
        }
        return $pdo;
    }
}
