<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Orders\Catalog\ProductCatalog;
use PDO;
use Throwable;

final class ProductWizard
{
    public const STEP = 'prodwiz_input';
    public const LEGACY_STEPS = [
        'get_limit', 'get_agent', 'get_location', 'getcategory', 'get_time',
        'get_price', 'gettimereset', 'getnote', 'endstep',
    ];
    private const QUICK_ORDER = ['name', 'volume', 'duration', 'price'];
    private const TTL = 86400;
    private const LOCK_TTL = 90;
    private const PICKER_PAGE = 8;

    private static $toast = null;
    private static $alert = false;

    public static function handleUpdate($from_id, $datain, $text, &$user, $isAdministrator): bool
    {
        self::$toast = null;
        self::$alert = false;
        $callback = is_string($datain) ? trim($datain) : '';
        $step = is_array($user) ? (string) ($user['step'] ?? '') : '';

        if ($callback !== '') {
            $isEntry = $callback === 'shopitem_add' || $callback === 'shopitem_edit';
            $isOwn = $isEntry || strpos($callback, 'pw:') === 0 || strpos($callback, 'pwl:') === 0 || strpos($callback, 'pwe:') === 0;
            if (!$isOwn) {
                if ($step === self::STEP) {
                    self::setStep($user, $from_id, 'home');
                }
                return false;
            }
            if (!$isAdministrator) {
                if ($isEntry) {
                    return false;
                }
                self::answer('⛔️ فقط ادمین اصلی به این بخش دسترسی دارد.', true);
                return true;
            }
            try {
                self::dispatchCallback($from_id, $callback, $user);
            } catch (Throwable $e) {
                error_log('[ProductWizard] callback ' . $callback . ' failed: ' . $e->getMessage());
                self::answer('⚠️ خطای داخلی رخ داد. دوباره تلاش کنید.', true);
            }
            return true;
        }

        if (!$isAdministrator || !is_string($text) || trim($text) === '') {
            return false;
        }
        $label = \Faoxima\Telegram\Support\AdminInput::rx_cleanEmojiAndSymbols($text);
        if ($label !== 'افزودن محصول' && $label !== 'ویرایش محصول') {
            return false;
        }
        try {
            if ($label === 'افزودن محصول') {
                self::startCreate($from_id, $user);
            } else {
                self::showPicker($from_id, 1, $user);
            }
        } catch (Throwable $e) {
            error_log('[ProductWizard] entry failed: ' . $e->getMessage());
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
                self::showProductsMenu($from_id, '⌛ پیش‌نویس محصول منقضی شده یا ورودی در انتظار نیست. از «افزودن محصول» یا «ویرایش محصول» دوباره شروع کنید.');
                return;
            }
            $state = $loaded['state'];
            if (!empty($state['lock']) && time() - (int) $state['lock'] < self::LOCK_TTL) {
                return;
            }
            self::deleteInputMessage($from_id);
            $field = (string) $state['await'];
            $value = is_string($text) ? trim($text) : '';
            if ($value === '') {
                self::promptField($from_id, $state, $field, $user, 'لطفاً فقط متن یا عدد ارسال کنید.');
                return;
            }
            if ($field === 'newcat') {
                $error = self::addCategoryInput($state, $value);
                if ($error !== null) {
                    self::promptField($from_id, $state, $field, $user, $error);
                    return;
                }
                $state['await'] = '';
                self::setStep($user, $from_id, 'home');
                self::showCategories($from_id, $state, 1);
                return;
            }
            $error = self::applyValue($state, $field, $value);
            if ($error !== null) {
                self::promptField($from_id, $state, $field, $user, $error);
                return;
            }
            self::afterInput($from_id, $state, $field, $user);
        } catch (Throwable $e) {
            error_log('[ProductWizard] input failed: ' . $e->getMessage());
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, '⚠️ خطای داخلی رخ داد. دوباره تلاش کنید.', null, 'HTML');
        }
    }

    public static function recoverLegacyStep($from_id, &$user): void
    {
        self::setStep($user, $from_id, 'home');
        \Faoxima\Core\Database\Db::update('user', 'Processing_value', '0', 'id', $from_id);
        if (isset($GLOBALS['user']) && is_array($GLOBALS['user'])) {
            $GLOBALS['user']['Processing_value'] = '0';
        }
        self::showProductsMenu($from_id, "⚠️ روند قدیمی افزودن محصول دیگر فعال نیست و داده‌ای ذخیره نشد.\n\nبرای ساخت محصول از «🛍 افزودن محصول» دوباره شروع کنید.");
    }

    private static function dispatchCallback($from_id, string $callback, array &$user): void
    {
        if ($callback === 'shopitem_add') {
            self::startCreate($from_id, $user);
        } elseif ($callback === 'shopitem_edit') {
            self::showPicker($from_id, 1, $user);
        } elseif (strpos($callback, 'pwl:') === 0) {
            self::showPicker($from_id, (int) substr($callback, 4), $user);
        } elseif (strpos($callback, 'pwe:') === 0) {
            self::startEdit($from_id, (int) substr($callback, 4), $user);
        } else {
            self::handleDraftCallback($from_id, $callback, $user);
        }
        self::answer(self::$toast, self::$alert);
    }

    private static function handleDraftCallback($from_id, string $callback, array &$user): void
    {
        $parts = explode(':', $callback);
        $token = (string) ($parts[1] ?? '');
        $action = (string) ($parts[2] ?? '');
        $args = array_slice($parts, 3);

        $loaded = self::loadState($from_id);
        if ($loaded === null || !hash_equals((string) $loaded['state']['tok'], $token)) {
            self::toast('⌛ این پیش‌نویس منقضی یا لغو شده است. از منوی مدیریت محصولات دوباره شروع کنید.', true);
            self::retireMessage($from_id);
            return;
        }
        $state = $loaded['state'];
        $raw = $loaded['raw'];
        if (!empty($state['lock']) && time() - (int) $state['lock'] < self::LOCK_TTL) {
            self::toast('⏳ ذخیره‌سازی در حال انجام است.', true);
            return;
        }

        $promptActions = ['en', 'ev', 'ed', 'ep', 'nt', 'ca', 'lc', 'sc', 'bk', 'vu'];
        if (!in_array($action, $promptActions, true)) {
            $state['await'] = '';
            if ((string) ($user['step'] ?? '') === self::STEP) {
                self::setStep($user, $from_id, 'home');
            }
        }

        switch ($action) {
            case 'rv':
                self::showReview($from_id, $state, $user);
                return;
            case 'en':
                self::promptField($from_id, $state, 'name', $user);
                return;
            case 'ev':
                self::promptField($from_id, $state, 'volume', $user);
                return;
            case 'ed':
                self::promptField($from_id, $state, 'duration', $user);
                return;
            case 'ep':
                self::promptField($from_id, $state, 'price', $user);
                return;
            case 'nt':
                self::promptField($from_id, $state, 'note', $user);
                return;
            case 'bk':
                $index = array_search((string) $state['await'], self::QUICK_ORDER, true);
                if (!empty($state['quick']) && $index !== false && $index > 0) {
                    self::promptField($from_id, $state, self::QUICK_ORDER[$index - 1], $user);
                } else {
                    self::showReview($from_id, $state, $user);
                }
                return;
            case 'vu':
                $state['draft']['volume'] = '0';
                self::afterInput($from_id, $state, 'volume', $user);
                return;
            case 'nk':
            case 'nd':
                $state['draft']['note'] = '';
                self::showReview($from_id, $state, $user);
                return;
            case 'pl':
                self::showPanels($from_id, $state, (int) ($args[0] ?? 1));
                return;
            case 'pa':
                $state['draft']['panels'] = ['/all'];
                self::showPanels($from_id, $state, (int) ($args[0] ?? 1));
                return;
            case 'pt':
                self::togglePanel($from_id, $state, (int) ($args[0] ?? 0), (int) ($args[1] ?? 1));
                return;
            case 'px':
                self::removeMissingPanel($from_id, $state, (int) ($args[0] ?? -1), (int) ($args[1] ?? 1));
                return;
            case 'gp':
                self::present($from_id, $state, ProductWizardView::group($state));
                return;
            case 'gs':
                self::selectGroup($from_id, $state, (string) ($args[0] ?? ''), $user);
                return;
            case 'cl':
                self::showCategories($from_id, $state, (int) ($args[0] ?? 1));
                return;
            case 'ct':
                self::toggleCategory($from_id, $state, (int) ($args[0] ?? 0), (int) ($args[1] ?? 1));
                return;
            case 'cn':
                self::removePendingCategory($from_id, $state, (int) ($args[0] ?? -1), (int) ($args[1] ?? 1));
                return;
            case 'cc':
                $state['draft']['categories'] = [];
                self::showCategories($from_id, $state, (int) ($args[0] ?? 1));
                return;
            case 'ca':
                self::promptField($from_id, $state, 'newcat', $user);
                return;
            case 'lp':
                self::showLimit($from_id, $state, (string) ($args[0] ?? ''));
                return;
            case 'ls':
                self::setLimit($from_id, $state, (string) ($args[0] ?? ''), (string) ($args[1] ?? ''), $user);
                return;
            case 'lc':
                $code = (string) ($args[0] ?? '');
                $lcFieldMap = ['ip' => 'ip', 'hw' => 'hwid', 'bd' => 'bwd', 'bu' => 'bwu'];
                if (!isset($lcFieldMap[$code])) {
                    self::toast('⚠️ درخواست نامعتبر است.', true);
                    return;
                }
                self::promptField($from_id, $state, $lcFieldMap[$code], $user);
                return;
            case 'sy':
                self::present($from_id, $state, ProductWizardView::symbolic($state));
                return;
            case 'so':
                $state['draft']['sym_on'] = false;
                $state['draft']['sym_users'] = 0;
                self::present($from_id, $state, ProductWizardView::symbolic($state));
                return;
            case 'sn':
                $state['draft']['sym_on'] = true;
                self::present($from_id, $state, ProductWizardView::symbolic($state));
                return;
            case 'ss':
                $users = ProductCatalog::parseInteger($args[0] ?? '', 1, ProductCatalog::LIMIT_MAX);
                if ($users === null) {
                    self::toast('⚠️ تعداد نامعتبر است.', true);
                    return;
                }
                $state['draft']['sym_on'] = true;
                $state['draft']['sym_users'] = $users;
                self::showReview($from_id, $state, $user);
                return;
            case 'sc':
                self::promptField($from_id, $state, 'sym', $user);
                return;
            case 'sv':
                self::save($from_id, $state, $raw, $user);
                return;
            case 'cx':
                self::present($from_id, $state, ProductWizardView::cancelConfirm($state));
                return;
            case 'cy':
                self::cancel($from_id, $user);
                return;
            default:
                self::toast('⚠️ درخواست نامعتبر است.', true);
                return;
        }
    }

    private static function startCreate($from_id, array &$user): void
    {
        $state = self::newState('create', null, null, ProductCatalog::defaults());
        $state['quick'] = true;
        self::promptField($from_id, $state, 'name', $user);
    }

    private static function startEdit($from_id, int $productId, array &$user): void
    {
        $row = ProductCatalog::findProduct(self::pdo(), $productId);
        if ($row === null) {
            self::toast('⚠️ محصول یافت نشد؛ ممکن است حذف شده باشد.', true);
            self::showPicker($from_id, 1, $user);
            return;
        }
        $state = self::newState('edit', $productId, ProductCatalog::fingerprint($row), ProductCatalog::draftFromRow($row));
        self::showReview($from_id, $state, $user);
    }

    private static function showPicker($from_id, int $page, array &$user): void
    {
        if ((string) ($user['step'] ?? '') === self::STEP) {
            self::setStep($user, $from_id, 'home');
        }
        $listing = ProductCatalog::listProducts(self::pdo(), $page, self::PICKER_PAGE);
        $view = ProductWizardView::picker($listing);
        $holder = ['mid' => 0];
        self::render($from_id, $holder, $view['text'], $view['rows']);
    }

    private static function showReview($from_id, array &$state, array &$user, string $banner = ''): void
    {
        $state['await'] = '';
        $state['quick'] = false;
        if ((string) ($user['step'] ?? '') === self::STEP) {
            self::setStep($user, $from_id, 'home');
        }
        $pdo = self::pdo();
        $productId = $state['pid'] !== null ? (int) $state['pid'] : null;
        $errors = ProductCatalog::validate($pdo, $state['draft'], $productId);
        $changed = ($state['mode'] ?? 'create') === 'create' || $state['draft'] != $state['orig'];
        $view = ProductWizardView::review($state, ProductCatalog::listPanels($pdo), ProductCatalog::listCategories($pdo), $errors, $changed, $banner);
        self::present($from_id, $state, $view);
    }

    private static function promptField($from_id, array &$state, string $field, array &$user, string $error = ''): void
    {
        $state['await'] = $field;
        self::setStep($user, $from_id, self::STEP);
        self::present($from_id, $state, ProductWizardView::prompt($state, $field, $error));
    }

    private static function afterInput($from_id, array &$state, string $field, array &$user): void
    {
        $state['await'] = '';
        if (!empty($state['quick'])) {
            $index = array_search($field, self::QUICK_ORDER, true);
            if ($index !== false && $index < count(self::QUICK_ORDER) - 1) {
                self::promptField($from_id, $state, self::QUICK_ORDER[$index + 1], $user);
                return;
            }
        }
        self::showReview($from_id, $state, $user);
    }

    private static function applyValue(array &$state, string $field, string $value): ?string
    {
        switch ($field) {
            case 'name':
                $candidate = $state['draft'];
                $candidate['name'] = $value;
                $productId = $state['pid'] !== null ? (int) $state['pid'] : null;
                foreach (ProductCatalog::validate(self::pdo(), $candidate, $productId) as $error) {
                    if (($error['field'] ?? '') === 'name') {
                        return (string) $error['message'];
                    }
                }
                $state['draft']['name'] = $value;
                return null;
            case 'volume':
                $number = ProductCatalog::parseDecimal($value);
                if ($number === null) {
                    return 'حجم باید یک عدد معتبر (۰ یا بیشتر) باشد.';
                }
                $state['draft']['volume'] = $number;
                return null;
            case 'duration':
                $number = ProductCatalog::parseDecimal($value);
                if ($number === null || strpos($number, '.') !== false) {
                    return 'مدت باید یک عدد صحیح (۰ یا بیشتر) باشد.';
                }
                $state['draft']['duration'] = $number;
                return null;
            case 'price':
                $number = ProductCatalog::parseDecimal($value);
                if ($number === null || strpos($number, '.') !== false) {
                    return 'قیمت باید یک عدد صحیح (۰ یا بیشتر) به تومان باشد.';
                }
                $state['draft']['price'] = $number;
                return null;
            case 'note':
                if (mb_strlen($value, 'UTF-8') > ProductCatalog::NOTE_MAX) {
                    return 'یادداشت باید حداکثر ' . ProductCatalog::NOTE_MAX . ' کاراکتر باشد.';
                }
                $state['draft']['note'] = $value;
                return null;
            case 'ip':
            case 'hwid':
                $number = ProductCatalog::parseInteger($value, 0, ProductCatalog::LIMIT_MAX);
                if ($number === null) {
                    return 'عددی بین ۰ تا ' . ProductCatalog::LIMIT_MAX . ' ارسال کنید.';
                }
                $state['draft'][$field] = $number;
                return null;
            case 'bwd':
            case 'bwu':
                $number = ProductCatalog::parseInteger($value, 0, ProductCatalog::BW_MAX);
                if ($number === null) {
                    return 'عددی بین ۰ تا ' . ProductCatalog::BW_MAX . ' ارسال کنید.';
                }
                $state['draft'][$field === 'bwd' ? 'bw_down' : 'bw_up'] = $number;
                return null;
            case 'sym':
                $number = ProductCatalog::parseInteger($value, 1, ProductCatalog::LIMIT_MAX);
                if ($number === null) {
                    return 'عددی بین ۱ تا ' . ProductCatalog::LIMIT_MAX . ' ارسال کنید.';
                }
                $state['draft']['sym_on'] = true;
                $state['draft']['sym_users'] = $number;
                return null;
        }
        return 'ورودی نامعتبر است.';
    }

    private static function addCategoryInput(array &$state, string $value): ?string
    {
        $name = ProductCatalog::cleanCategoryName($value);
        $match = null;
        foreach (ProductCatalog::listCategories(self::pdo()) as $row) {
            if (\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals((string) $row['remark'], $name)) {
                $match = (string) $row['remark'];
                break;
            }
        }
        if ($match === null) {
            $error = ProductCatalog::categoryNameError($name);
            if ($error !== null) {
                return $error;
            }
            $match = $name;
        }
        self::selectCategory($state, $match);
        return null;
    }

    private static function selectCategory(array &$state, string $name): void
    {
        foreach ($state['draft']['categories'] as $selected) {
            if (\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals((string) $selected, $name)) {
                return;
            }
        }
        $state['draft']['categories'][] = $name;
    }

    private static function deselectCategory(array &$state, string $name): void
    {
        $kept = [];
        foreach ($state['draft']['categories'] as $selected) {
            if (!\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals((string) $selected, $name)) {
                $kept[] = $selected;
            }
        }
        $state['draft']['categories'] = $kept;
    }

    private static function showPanels($from_id, array &$state, int $page): void
    {
        self::present($from_id, $state, ProductWizardView::panels($state, ProductCatalog::listPanels(self::pdo()), $page));
    }

    private static function togglePanel($from_id, array &$state, int $panelId, int $page): void
    {
        $name = null;
        foreach (ProductCatalog::listPanels(self::pdo()) as $panel) {
            if ($panel['id'] === $panelId) {
                $name = $panel['name_panel'];
                break;
            }
        }
        if ($name === null) {
            self::toast('⚠️ این پنل دیگر وجود ندارد.', true);
            self::showPanels($from_id, $state, $page);
            return;
        }
        $panels = $state['draft']['panels'];
        if (in_array('/all', $panels, true)) {
            $panels = [$name];
        } elseif (in_array($name, $panels, true)) {
            $panels = array_values(array_diff($panels, [$name]));
        } else {
            $panels[] = $name;
        }
        $state['draft']['panels'] = $panels ?: ['/all'];
        self::showPanels($from_id, $state, $page);
    }

    private static function removeMissingPanel($from_id, array &$state, int $index, int $page): void
    {
        $known = [];
        foreach (ProductCatalog::listPanels(self::pdo()) as $panel) {
            $known[] = $panel['name_panel'];
        }
        $missing = [];
        foreach ($state['draft']['panels'] as $name) {
            if ($name !== '/all' && !in_array($name, $known, true)) {
                $missing[] = $name;
            }
        }
        if (!isset($missing[$index])) {
            self::toast('⚠️ این گزینه دیگر معتبر نیست.', true);
        } else {
            $panels = array_values(array_diff($state['draft']['panels'], [$missing[$index]]));
            $state['draft']['panels'] = $panels ?: ['/all'];
        }
        self::showPanels($from_id, $state, $page);
    }

    private static function selectGroup($from_id, array &$state, string $code, array &$user): void
    {
        if ($code === 'k') {
            $original = isset($state['orig']) && is_array($state['orig']) ? (string) $state['orig']['group'] : '';
            if ($original === '') {
                self::toast('⚠️ درخواست نامعتبر است.', true);
                return;
            }
            $state['draft']['group'] = $original;
        } elseif (in_array($code, ProductCatalog::GROUPS, true)) {
            $state['draft']['group'] = $code;
        } else {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        self::showReview($from_id, $state, $user);
    }

    private static function showCategories($from_id, array &$state, int $page): void
    {
        self::present($from_id, $state, ProductWizardView::categories($state, ProductCatalog::listCategories(self::pdo()), $page));
    }

    private static function toggleCategory($from_id, array &$state, int $categoryId, int $page): void
    {
        $remark = null;
        foreach (ProductCatalog::listCategories(self::pdo()) as $row) {
            if ($row['id'] === $categoryId) {
                $remark = $row['remark'];
                break;
            }
        }
        if ($remark === null) {
            self::toast('⚠️ این دسته‌بندی دیگر وجود ندارد.', true);
            self::showCategories($from_id, $state, $page);
            return;
        }
        $selected = false;
        foreach ($state['draft']['categories'] as $name) {
            if (\Faoxima\Orders\Catalog\NameCascades::rxCategoryNameEquals((string) $name, $remark)) {
                $selected = true;
                break;
            }
        }
        if ($selected) {
            self::deselectCategory($state, $remark);
        } else {
            self::selectCategory($state, $remark);
        }
        self::showCategories($from_id, $state, $page);
    }

    private static function removePendingCategory($from_id, array &$state, int $index, int $page): void
    {
        $pending = ProductWizardView::pendingCategories($state['draft']['categories'], ProductCatalog::listCategories(self::pdo()));
        if (!isset($pending[$index])) {
            self::toast('⚠️ این گزینه دیگر معتبر نیست.', true);
        } else {
            self::deselectCategory($state, $pending[$index]);
        }
        self::showCategories($from_id, $state, $page);
    }

    private static function showLimit($from_id, array &$state, string $code): void
    {
        if ($code !== 'ip' && $code !== 'hw' && $code !== 'bw') {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $support = ProductCatalog::limitSupport(ProductCatalog::listPanels(self::pdo()), $state['draft']['panels']);
        if ($code === 'bw') {
            self::present($from_id, $state, ProductWizardView::bandwidth($state, $support));
            return;
        }
        self::present($from_id, $state, ProductWizardView::limit($state, $code, $support));
    }

    private static function setLimit($from_id, array &$state, string $code, string $value, array &$user): void
    {
        $map = ['ip' => 'ip', 'hw' => 'hwid', 'bd' => 'bw_down', 'bu' => 'bw_up'];
        if (!isset($map[$code])) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $max = ($code === 'bd' || $code === 'bu') ? ProductCatalog::BW_MAX : ProductCatalog::LIMIT_MAX;
        $number = ProductCatalog::parseInteger($value, 0, $max);
        if ($number === null) {
            self::toast('⚠️ درخواست نامعتبر است.', true);
            return;
        }
        $state['draft'][$map[$code]] = $number;
        if ($code === 'bd' || $code === 'bu') {
            $support = ProductCatalog::limitSupport(ProductCatalog::listPanels(self::pdo()), $state['draft']['panels']);
            self::present($from_id, $state, ProductWizardView::bandwidth($state, $support));
            return;
        }
        self::showReview($from_id, $state, $user);
    }

    private static function save($from_id, array &$state, string $raw, array &$user): void
    {
        $pdo = self::pdo();
        $productId = $state['pid'] !== null ? (int) $state['pid'] : null;
        $errors = ProductCatalog::validate($pdo, $state['draft'], $productId);
        if ($errors) {
            self::toast('⚠️ ابتدا موارد نیازمند اصلاح را برطرف کنید.', true);
            self::showReview($from_id, $state, $user);
            return;
        }
        $locked = $state;
        $locked['lock'] = time();
        if (!self::compareAndSet($from_id, $raw, $locked)) {
            self::toast('⏳ این درخواست قبلاً ثبت شده یا در حال پردازش است.', true);
            return;
        }
        $state = $locked;

        $result = ProductCatalog::save($pdo, $state['draft'], $productId, $productId !== null ? ($state['base'] ?? null) : null);
        if (!empty($result['ok'])) {
            $view = ProductWizardView::saved($state, (int) $result['id'], (array) $result['created_categories']);
            self::clearState($from_id, $user);
            $holder = ['mid' => (int) ($state['mid'] ?? 0)];
            self::render($from_id, $holder, $view['text'], $view['rows']);
            if (method_exists(\Faoxima\Telegram\Navigation\NavParents::class, 'rxNavSetState')) {
                \Faoxima\Telegram\Navigation\NavParents::rxNavSetState($from_id, 'products');
            }
            self::toast($productId !== null ? '✅ ذخیره شد.' : '✅ محصول ساخته شد.');
            return;
        }

        $state['lock'] = 0;
        $code = (string) $result['code'];
        if ($code === 'not_found') {
            self::clearState($from_id, $user);
            self::showProductsMenu($from_id, '⚠️ ' . (string) $result['message']);
            return;
        }
        if ($code === 'stale') {
            self::present($from_id, $state, ProductWizardView::stale($state, (string) $result['message']));
            self::toast('⚠️ محصول تغییر کرده است.', true);
            return;
        }
        $banner = '❌ ' . ProductWizardView::e($result['message']);
        self::showReview($from_id, $state, $user, $banner);
        self::toast('❌ ذخیره انجام نشد.', true);
    }

    private static function cancel($from_id, array &$user): void
    {
        self::clearState($from_id, $user);
        self::showProductsMenu($from_id, '❌ عملیات لغو شد و هیچ تغییری در کاتالوگ اعمال نشد.');
    }

    private static function showProductsMenu($from_id, string $message): void
    {
        $keyboard = $GLOBALS['keyboard_shop_manage'] ?? null;
        \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $message, $keyboard, 'HTML');
    }

    private static function newState(string $mode, ?int $productId, ?string $baseline, array $draft): array
    {
        return [
            'v' => 1,
            'tok' => bin2hex(random_bytes(3)),
            'mode' => $mode,
            'pid' => $productId,
            'base' => $baseline,
            'draft' => $draft,
            'orig' => $mode === 'edit' ? $draft : null,
            'await' => '',
            'quick' => false,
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
        if (!is_array($decoded) || !isset($decoded['prodwiz']) || !is_array($decoded['prodwiz'])) {
            return null;
        }
        $state = $decoded['prodwiz'];
        if (empty($state['tok']) || !isset($state['draft']) || !is_array($state['draft'])) {
            return null;
        }
        if ((int) ($state['ts'] ?? 0) < time() - self::TTL) {
            return null;
        }
        $state['draft'] = array_merge(ProductCatalog::defaults(), $state['draft']);
        $state['pid'] = isset($state['pid']) && $state['pid'] !== null ? (int) $state['pid'] : null;
        $state['mode'] = ($state['mode'] ?? 'create') === 'edit' ? 'edit' : 'create';
        $state['await'] = (string) ($state['await'] ?? '');
        $state['orig'] = isset($state['orig']) && is_array($state['orig']) ? array_merge(ProductCatalog::defaults(), $state['orig']) : null;
        if ($state['mode'] === 'edit' && ($state['pid'] === null || $state['orig'] === null)) {
            return null;
        }
        return ['state' => $state, 'raw' => $raw];
    }

    private static function encodeState(array $state): string
    {
        $state['ts'] = time();
        return (string) json_encode(['prodwiz' => $state], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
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

    private static function present($from_id, array &$state, array $view): void
    {
        self::render($from_id, $state, $view['text'], $view['rows']);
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
            Editmessagetext($from_id, $messageId, '⌛ این پیش‌نویس دیگر معتبر نیست.', json_encode(['inline_keyboard' => []]), 'HTML');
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
