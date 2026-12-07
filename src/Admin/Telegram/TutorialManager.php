<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Core\Database\Db;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Services\Tutorials\TutorialCatalog;
use Faoxima\Telegram\Navigation\Steps;
use Faoxima\Telegram\Support\Replies;
use PDO;
use Throwable;

final class TutorialManager
{
    public const STEP = 'tutorial_input';
    private const PREFIX = 'tut:';
    private const PAGE_SIZE = 30;
    private const TTL = 86400;
    private const ENTRIES = [
        '📚 افزودن آموزش' => 'add',
        '❌ حذف آموزش' => 'delete',
        '✏️ ویرایش آموزش' => 'edit',
        '📥 دریافت پیش‌فرض‌ها' => 'import',
    ];
    private const EDIT_FIELDS = ['t' => 'title', 'd' => 'description', 'm' => 'media', 'c' => 'category', 'l' => 'app_title'];
    private const RETIRED_STEPS = [
        'getnameforedite', 'help_edit', 'changenamehelp', 'changecategoryhelp', 'changedeshelp', 'changemedia',
        'changeapptitlehelp', 'changeapplinkhelp', 'add_name_help', 'getcatgoryhelp', 'add_dec',
        'add_app_title_help', 'add_app_link_help', 'remove_help',
    ];
    private const RETIRED_BUTTONS = ['ویرایش نام آموزش', 'ویرایش توضیحات', 'ویرایش رسانه', 'ویرایش دسته بندی', 'ویرایش لینک برنامه'];
    private const STALE_NOTICE = '⌛ این دکمه یا مرحله دیگر معتبر نیست. دوباره از فهرست انتخاب کنید.';
    private const MISSING_NOTICE = '❌ آموزش انتخاب‌شده پیدا نشد. لطفاً دوباره یک آموزش انتخاب کنید.';

    public static function handleUpdate($from_id, $datain, $text, $update, &$user, bool $authorized): bool
    {
        $callback = is_string($datain) ? $datain : '';
        $label = is_string($text) ? $text : '';
        $update = is_array($update) ? $update : [];
        $step = is_array($user) ? (string) ($user['step'] ?? '') : '';

        $entry = self::ENTRIES[$label] ?? null;
        $ownCallback = str_starts_with($callback, self::PREFIX) || $callback === 'help_skip_app_link';
        $inFlow = $step === self::STEP;
        $retiredStep = in_array($step, self::RETIRED_STEPS, true);
        $retiredButton = (!$inFlow || isset($update['callback_query'])) && self::isRetiredButton($update);

        if ($entry === null && !$ownCallback && !$inFlow && !$retiredStep && !$retiredButton) {
            return false;
        }

        if (!$authorized) {
            if ($inFlow || $retiredStep) {
                self::leave($from_id, $user);
            }
            if ($ownCallback) {
                self::answer('⛔️ فقط ادمین اصلی به این بخش دسترسی دارد.');
                return true;
            }
            return false;
        }

        try {
            if ($entry !== null) {
                self::enter($from_id, $entry, $user);
                return true;
            }
            if ($ownCallback) {
                self::callback($from_id, $callback, $user);
                return true;
            }
            if ($retiredButton) {
                self::leave($from_id, $user);
                self::showEditList($from_id, 1, self::STALE_NOTICE);
                return true;
            }
            if ($retiredStep) {
                return self::recoverRetiredStep($from_id, $callback, $label, $update, $user, $step);
            }
            return self::input($from_id, $callback, $label, $update, $user);
        } catch (Throwable $e) {
            error_log('[tutorial admin] ' . $e->getMessage());
            self::leave($from_id, $user);
            self::showMenu($from_id, '❌ انجام عملیات آموزش ممکن نشد. لطفاً دوباره تلاش کنید.');
            return true;
        }
    }

    private static function enter($from_id, string $entry, &$user): void
    {
        if ($entry === 'add') {
            $state = [
                'mode' => 'create',
                'id' => 0,
                'await' => 'title',
                'draft' => [
                    'title' => null,
                    'category' => null,
                    'content' => false,
                    'description' => '',
                    'media' => '',
                    'media_type' => 'text',
                    'app_title' => null,
                    'app_link' => null,
                    'link_done' => false,
                ],
            ];
            self::begin($from_id, $state, $user);
            return;
        }
        self::leave($from_id, $user);
        if ($entry === 'edit') {
            self::showEditList($from_id, 1);
            return;
        }
        if ($entry === 'delete') {
            self::showDeleteList($from_id, 1);
            return;
        }
        self::importDefaults($from_id);
    }

    private static function callback($from_id, string $callback, &$user): void
    {
        if ($callback === 'tut:m') {
            self::leave($from_id, $user);
            self::showMenu($from_id, self::lang('users', 'selectoption', 'یک گزینه را انتخاب کنید'));
            return;
        }
        if (preg_match('/^tut:le:(\d{1,6})$/D', $callback, $match)) {
            self::leave($from_id, $user);
            self::showEditList($from_id, (int) $match[1]);
            return;
        }
        if (preg_match('/^tut:ld:(\d{1,6})$/D', $callback, $match)) {
            self::leave($from_id, $user);
            self::showDeleteList($from_id, (int) $match[1]);
            return;
        }
        if (preg_match('/^tut:e:(\d{1,10})$/D', $callback, $match)) {
            self::leave($from_id, $user);
            self::showEditMenu($from_id, (int) $match[1]);
            return;
        }
        if (preg_match('/^tut:f:([tdmcl]):(\d{1,10})$/D', $callback, $match)) {
            self::beginEdit($from_id, self::EDIT_FIELDS[$match[1]], (int) $match[2], $user);
            return;
        }
        if (preg_match('/^tut:x:([a-f0-9]{8}):(\d{1,10})$/D', $callback, $match)) {
            self::delete($from_id, $match[1], (int) $match[2], $user);
            return;
        }
        if (preg_match('/^tut:([sbc]):([a-f0-9]{8})$/D', $callback, $match)) {
            self::flowButton($from_id, $match[1], $match[2], $user);
            return;
        }
        self::leave($from_id, $user);
        self::showEditList($from_id, 1, self::STALE_NOTICE);
    }

    private static function flowButton($from_id, string $action, string $token, &$user): void
    {
        $loaded = self::loadState($from_id);
        $inFlow = is_array($user) && (string) ($user['step'] ?? '') === self::STEP;
        $isFlow = $loaded !== null && in_array($loaded['state']['mode'], ['create', 'edit'], true);
        if (!$inFlow || !$isFlow || !hash_equals((string) $loaded['state']['tok'], $token)) {
            if ($inFlow && $isFlow) {
                self::answer(self::STALE_NOTICE);
                return;
            }
            self::leave($from_id, $user);
            self::showEditList($from_id, 1, self::STALE_NOTICE);
            return;
        }
        $state = $loaded['state'];
        if ($action === 'c') {
            self::cancel($from_id, $state, $user);
            return;
        }
        if ($action === 'b') {
            self::back($from_id, $state, $loaded['raw'], $user);
            return;
        }
        if ($state['mode'] !== 'create' || $state['await'] !== 'app_title') {
            self::answer(self::STALE_NOTICE);
            return;
        }
        $state['draft']['app_title'] = null;
        $state['draft']['app_link'] = null;
        $state['draft']['link_done'] = true;
        self::proceed($from_id, $state, $loaded['raw'], $user);
    }

    private static function input($from_id, string $callback, string $label, array $update, &$user): bool
    {
        $backMenu = self::lang('Admin', 'backmenu', '▶️ بازگشت به منوی قبل');
        if ($label === $backMenu && ($callback === '' || $callback === 'backmenu')) {
            $loaded = self::loadState($from_id);
            if ($loaded === null || !in_array($loaded['state']['mode'], ['create', 'edit'], true)) {
                self::leave($from_id, $user);
                self::showMenu($from_id, self::STALE_NOTICE);
                return true;
            }
            self::back($from_id, $loaded['state'], $loaded['raw'], $user);
            return true;
        }

        $message = $update['message'] ?? null;
        if ($callback !== '' || !is_array($message) || $label === self::lang('Admin', 'backadmin', '🏠 بازگشت به منوی مدیریت')) {
            self::leave($from_id, $user);
            return false;
        }
        if (preg_match('~^/[A-Za-z_]+(?:@\w+)?(?:\s|$)~', trim((string) ($message['text'] ?? '')))) {
            self::leave($from_id, $user);
            return false;
        }

        $loaded = self::loadState($from_id);
        if ($loaded === null || !in_array($loaded['state']['mode'], ['create', 'edit'], true)) {
            self::leave($from_id, $user);
            self::showMenu($from_id, self::STALE_NOTICE);
            return true;
        }
        if ($loaded['state']['mode'] === 'create') {
            self::createInput($from_id, $loaded['state'], $loaded['raw'], $message, $user);
        } else {
            self::editInput($from_id, $loaded['state'], $loaded['raw'], $message, $user);
        }
        return true;
    }

    private static function createInput($from_id, array $state, string $raw, array $message, &$user): void
    {
        $value = self::messageText($message);
        switch ($state['await']) {
            case 'title':
                $error = TutorialCatalog::titleError(self::pdo(), $value);
                if ($error === null) {
                    $state['draft']['title'] = $value;
                }
                break;
            case 'category':
                $error = TutorialCatalog::categoryError($value);
                if ($error === null) {
                    $state['draft']['category'] = $value;
                }
                break;
            case 'content':
                $media = self::messageMedia($message);
                $description = $media === null ? $value : (string) ($message['caption'] ?? '');
                $error = $media === null && $value === '' ? '❌ فقط متن، تصویر، ویدیو یا فایل پشتیبانی می‌شود.' : null;
                if ($error === null) {
                    $state['draft']['content'] = true;
                    $state['draft']['description'] = $description;
                    $state['draft']['media'] = $media['id'] ?? '';
                    $state['draft']['media_type'] = $media['type'] ?? 'text';
                }
                break;
            case 'app_title':
                $error = TutorialCatalog::appTitleError($value);
                if ($error === null) {
                    $state['draft']['app_title'] = $value;
                }
                break;
            case 'app_link':
                $error = self::linkError($value);
                if ($error === null) {
                    $state['draft']['app_link'] = $value;
                    $state['draft']['link_done'] = true;
                }
                break;
            default:
                self::leave($from_id, $user);
                self::showMenu($from_id, self::STALE_NOTICE);
                return;
        }
        if ($error !== null) {
            self::prompt($from_id, $state, $error);
            return;
        }
        self::proceed($from_id, $state, $raw, $user);
    }

    private static function editInput($from_id, array $state, string $raw, array $message, &$user): void
    {
        $id = (int) $state['id'];
        if (TutorialCatalog::find(self::pdo(), $id) === null) {
            self::leave($from_id, $user);
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        $value = self::messageText($message);
        $changes = [];
        $success = '';
        switch ($state['await']) {
            case 'title':
                $error = TutorialCatalog::titleError(self::pdo(), $value, $id);
                $changes = ['name_os' => $value];
                $success = '✅ نام آموزش بروزرسانی شد';
                break;
            case 'category':
                $error = TutorialCatalog::categoryError($value);
                $changes = ['category' => $value];
                $success = '✅ نام دسته آموزش بروزرسانی شد';
                break;
            case 'description':
                $error = $value === '' ? '❌ توضیحات جدید را به صورت متن ارسال کنید.' : null;
                $changes = ['Description_os' => $value];
                $success = '✅ توضیحات  آموزش بروزرسانی شد';
                break;
            case 'media':
                $media = self::messageMedia($message);
                $error = $media === null ? '❌ لطفاً یک تصویر، ویدیو یا فایل برای آموزش ارسال کنید.' : null;
                $changes = ['Media_os' => $media['id'] ?? '', 'type_Media_os' => $media['type'] ?? 'text'];
                $success = '✅ رسانهٔ آموزش به‌روزرسانی شد.';
                break;
            case 'app_title':
                $error = TutorialCatalog::appTitleError($value);
                if ($error !== null) {
                    break;
                }
                $state['draft']['app_title'] = $value;
                $state['await'] = 'app_link';
                if (self::advance($from_id, $state, $raw)) {
                    self::prompt($from_id, $state);
                }
                return;
            case 'app_link':
                $error = self::linkError($value);
                $changes = ['app_title' => (string) ($state['draft']['app_title'] ?? ''), 'app_link' => $value];
                $success = '✅ لینک برنامه با موفقیت بروزرسانی گردید.';
                break;
            default:
                self::leave($from_id, $user);
                self::showEditMenu($from_id, $id, self::STALE_NOTICE);
                return;
        }
        if ($error !== null) {
            self::prompt($from_id, $state, $error);
            return;
        }
        if (!self::isAdministrator($from_id)) {
            self::deny($from_id, $user);
            return;
        }
        $status = TutorialCatalog::update(self::pdo(), $id, $changes);
        if ($status === 'ok') {
            self::leave($from_id, $user);
            self::showEditMenu($from_id, $id, $success);
            return;
        }
        if ($status === 'missing') {
            self::leave($from_id, $user);
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        self::prompt($from_id, $state, $status === 'duplicate'
            ? TutorialCatalog::duplicateTitleMessage()
            : '❌ ذخیرهٔ تغییرات آموزش ممکن نشد. لطفاً دوباره تلاش کنید.');
    }

    private static function nextStage(array $draft): ?string
    {
        if ($draft['title'] === null) {
            return 'title';
        }
        if ($draft['category'] === null && TutorialCatalog::categoriesEnabled()) {
            return 'category';
        }
        if (empty($draft['content'])) {
            return 'content';
        }
        if (empty($draft['link_done'])) {
            return $draft['app_title'] === null ? 'app_title' : 'app_link';
        }
        return null;
    }

    private static function proceed($from_id, array $state, string $raw, &$user): void
    {
        $next = self::nextStage($state['draft']);
        $state['await'] = $next ?? 'publish';
        if (!self::advance($from_id, $state, $raw)) {
            return;
        }
        if ($next !== null) {
            self::prompt($from_id, $state);
            return;
        }
        self::publish($from_id, $state, $user);
    }

    private static function publish($from_id, array $state, &$user): void
    {
        if (!self::isAdministrator($from_id)) {
            self::deny($from_id, $user);
            return;
        }
        $draft = $state['draft'];
        $result = TutorialCatalog::create(self::pdo(), [
            'name_os' => (string) $draft['title'],
            'Media_os' => (string) $draft['media'],
            'type_Media_os' => (string) $draft['media_type'],
            'category' => (string) ($draft['category'] ?? ''),
            'Description_os' => (string) $draft['description'],
            'app_title' => $draft['app_link'] === null ? null : (string) $draft['app_title'],
            'app_link' => $draft['app_link'] === null ? null : (string) $draft['app_link'],
        ]);
        if ($result['status'] === 'ok') {
            self::leave($from_id, $user);
            self::reply(
                $from_id,
                self::help('SaveHelp', '✅ آموزش با موفقیت ذخیره شد'),
                $GLOBALS['keyboardadmin'] ?? null
            );
            return;
        }
        if ($result['status'] === 'duplicate') {
            $state['draft']['title'] = null;
            $state['await'] = 'title';
            $error = TutorialCatalog::duplicateTitleMessage();
        } else {
            $state['draft']['app_link'] = null;
            $state['draft']['link_done'] = false;
            $state['await'] = $state['draft']['app_title'] === null ? 'app_title' : 'app_link';
            $error = '❌ ذخیرهٔ آموزش ممکن نشد. لطفاً دوباره تلاش کنید.';
        }
        self::saveState($from_id, $state);
        self::prompt($from_id, $state, $error);
    }

    private static function back($from_id, array $state, string $raw, &$user): void
    {
        $await = (string) $state['await'];
        if ($state['mode'] === 'edit') {
            if ($await !== 'app_link') {
                self::cancel($from_id, $state, $user);
                return;
            }
            $state['draft']['app_title'] = null;
            $state['await'] = 'app_title';
            if (self::advance($from_id, $state, $raw)) {
                self::prompt($from_id, $state);
            }
            return;
        }
        switch ($await) {
            case 'category':
                $state['draft']['title'] = null;
                break;
            case 'content':
                if (TutorialCatalog::categoriesEnabled()) {
                    $state['draft']['category'] = null;
                } else {
                    $state['draft']['title'] = null;
                }
                break;
            case 'app_title':
                $state['draft']['content'] = false;
                break;
            case 'app_link':
                $state['draft']['app_title'] = null;
                break;
            default:
                self::cancel($from_id, $state, $user);
                return;
        }
        self::proceed($from_id, $state, $raw, $user);
    }

    private static function cancel($from_id, array $state, &$user): void
    {
        self::leave($from_id, $user);
        if ($state['mode'] === 'edit') {
            self::showEditMenu($from_id, (int) $state['id'], '❌ ویرایش لغو شد و تغییری ذخیره نشد.');
            return;
        }
        self::showMenu($from_id, '❌ عملیات لغو شد و آموزشی ثبت نشد.');
    }

    private static function beginEdit($from_id, string $field, int $id, &$user): void
    {
        if (TutorialCatalog::find(self::pdo(), $id) === null) {
            self::leave($from_id, $user);
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        $state = ['mode' => 'edit', 'id' => $id, 'await' => $field, 'draft' => ['app_title' => null]];
        self::begin($from_id, $state, $user);
    }

    private static function begin($from_id, array $state, &$user): void
    {
        $state['tok'] = self::token();
        self::saveState($from_id, $state);
        self::setStep($from_id, self::STEP, $user);
        self::prompt($from_id, $state);
    }

    private static function prompt($from_id, array $state, string $error = ''): void
    {
        $creating = $state['mode'] === 'create';
        switch ($state['await']) {
            case 'title':
                $text = $creating
                    ? self::help('GetAddNameHelp', 'برای اضافه کردن آموزش یک نام ارسال کنید')
                    : 'نام جدید آموزش را ارسال کنید';
                break;
            case 'category':
                $text = $creating ? '📌 نام دسته بندی برای آموزش را ارسال نمایید' : 'دسته بندی جدید خود را ارسال کنید';
                break;
            case 'content':
                $text = self::help('GetAddDecHelp', 'توضیحات آموزش را ارسال کنید')
                    . "\n\nℹ️ آموزش تا پایان همه مراحل برای کاربران نمایش داده نمی‌شود.";
                break;
            case 'description':
                $text = 'توضیحات جدید را ارسال کنید';
                break;
            case 'media':
                $text = 'تصویر، ویدیو یا فایل جدید را ارسال کنید';
                break;
            case 'app_title':
                $text = $creating
                    ? '📌 در صورت تمایل متن دکمه لینک دانلود برنامه را برای این آموزش ارسال کنید، یا رد شدن را انتخاب کنید.'
                    : '📌 متن دکمه لینک دانلود برنامه را ارسال کنید';
                break;
            default:
                $text = '📌 لینک دانلود اپ را ارسال نمایید';
                break;
        }
        if ($error !== '') {
            $text = $error . "\n\n" . $text;
        }
        $token = (string) $state['tok'];
        $rows = [];
        if ($creating && $state['await'] === 'app_title') {
            $rows[] = [self::button('⏭ رد شدن (بدون لینک برنامه)', 'tut:s:' . $token)];
        }
        $rows[] = [self::button('🔙 مرحله قبل', 'tut:b:' . $token), self::button('❌ انصراف', 'tut:c:' . $token)];
        self::reply($from_id, $text, self::keyboard($rows));
    }

    private static function showEditList($from_id, int $page, string $notice = ''): void
    {
        [$rows, $empty] = self::listRows(TutorialCatalog::all(self::pdo()), $page, 'tut:e:', 'tut:le:');
        $text = $empty ? 'هنوز آموزشی ثبت نشده است.' : self::help('SelectName', 'نام آموزش را انتخاب کنید');
        self::reply($from_id, $notice === '' ? $text : $notice . "\n\n" . $text, self::keyboard($rows));
    }

    private static function showDeleteList($from_id, int $page, string $notice = ''): void
    {
        $token = self::token();
        self::saveState($from_id, ['tok' => $token, 'mode' => 'delete', 'id' => 0, 'await' => '', 'draft' => []]);
        [$rows, $empty] = self::listRows(TutorialCatalog::all(self::pdo()), $page, 'tut:x:' . $token . ':', 'tut:ld:');
        $text = $empty ? 'هنوز آموزشی ثبت نشده است.' : "❌ حذف آموزش\n" . self::help('SelectName', 'نام آموزش را انتخاب کنید');
        self::reply($from_id, $notice === '' ? $text : $notice . "\n\n" . $text, self::keyboard($rows));
    }

    private static function listRows(array $tutorials, int $page, string $selectPrefix, string $pagePrefix): array
    {
        $pages = max(1, (int) ceil(count($tutorials) / self::PAGE_SIZE));
        $page = max(1, min($page, $pages));
        $rows = [];
        foreach (array_slice($tutorials, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE) as $tutorial) {
            $rows[] = [self::button(self::label($tutorial), $selectPrefix . (int) $tutorial['id'])];
        }
        $navigation = [];
        if ($page > 1) {
            $navigation[] = self::button('◀️ صفحه قبل', $pagePrefix . ($page - 1));
        }
        if ($page < $pages) {
            $navigation[] = self::button('صفحه بعد ▶️', $pagePrefix . ($page + 1));
        }
        if ($navigation !== []) {
            $rows[] = $navigation;
        }
        $rows[] = [self::button('🔙 منوی آموزش', 'tut:m')];
        return [$rows, $tutorials === []];
    }

    private static function showEditMenu($from_id, int $id, string $notice = ''): void
    {
        $tutorial = TutorialCatalog::find(self::pdo(), $id);
        if ($tutorial === null) {
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        $text = '📚 <b>' . htmlspecialchars(self::label($tutorial), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</b>\n"
            . self::lang('users', 'selectoption', 'یک گزینه را انتخاب کنید');
        $rows = [
            [self::button('ویرایش نام آموزش', 'tut:f:t:' . $id), self::button('ویرایش توضیحات', 'tut:f:d:' . $id)],
            [self::button('ویرایش رسانه', 'tut:f:m:' . $id), self::button('ویرایش دسته بندی', 'tut:f:c:' . $id)],
            [self::button('ویرایش لینک برنامه', 'tut:f:l:' . $id)],
            [self::button('🔙 لیست آموزش‌ها', 'tut:le:1'), self::button('منوی آموزش', 'tut:m')],
        ];
        self::reply($from_id, $notice === '' ? $text : $notice . "\n\n" . $text, self::keyboard($rows));
    }

    private static function delete($from_id, string $token, int $id, &$user): void
    {
        $loaded = self::loadState($from_id);
        if ($loaded === null || $loaded['state']['mode'] !== 'delete' || !hash_equals((string) $loaded['state']['tok'], $token)) {
            self::leave($from_id, $user);
            self::showDeleteList($from_id, 1, self::STALE_NOTICE);
            return;
        }
        $state = $loaded['state'];
        $state['mode'] = 'deleting';
        if (!self::advance($from_id, $state, $loaded['raw'])) {
            self::answer('⏳ این درخواست قبلاً ثبت شده است.');
            return;
        }
        if (!self::isAdministrator($from_id)) {
            self::deny($from_id, $user);
            return;
        }
        $tutorial = TutorialCatalog::find(self::pdo(), $id);
        $status = TutorialCatalog::delete(self::pdo(), $id);
        if ($status !== 'ok') {
            self::leave($from_id, $user);
            self::showDeleteList($from_id, 1, $status === 'missing'
                ? '❌ این آموزش پیدا نشد؛ ممکن است قبلاً حذف شده باشد.'
                : '❌ حذف آموزش انجام نشد. لطفاً دوباره تلاش کنید.');
            return;
        }
        self::leave($from_id, $user);
        $name =$tutorial === null ? '' : "\n" . htmlspecialchars(self::label($tutorial), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        self::showMenu($from_id, self::help('RemoveHelp', '✅ آموزش حذف گردید.') . $name);
    }

    private static function importDefaults($from_id): void
    {
        $file = REFACTORED_LEGACY_ROOT . '/default_help.json';
        if (!is_file($file)) {
            self::showMenu($from_id, '❌ فایل default_help.json در سورس ربات یافت نشد.');
            return;
        }
        $items = json_decode((string) file_get_contents($file), true);
        if (!is_array($items) || $items === []) {
            self::showMenu($from_id, '❌ فایل default_help.json معتبر نیست.');
            return;
        }
        $result = TutorialCatalog::importDefaults(self::pdo(), $items);
        if ($result === null) {
            self::showMenu($from_id, '❌ بارگذاری آموزش‌های پیش‌فرض کامل نشد. لطفاً دوباره تلاش کنید.');
            return;
        }
        self::showMenu($from_id, "📥 آموزش‌های پیش‌فرض بارگذاری شد.\n\n✅ اضافه‌شده: {$result['added']}\n↩️ از قبل موجود (دست‌نخورده): {$result['skipped']}");
    }

    private static function recoverRetiredStep($from_id, string $callback, string $label, array $update, &$user, string $step): bool
    {
        self::leave($from_id, $user);
        $navigation = [
            self::lang('Admin', 'backmenu', '▶️ بازگشت به منوی قبل'),
            self::lang('Admin', 'backadmin', '🏠 بازگشت به منوی مدیریت'),
        ];
        if ($step === 'help_edit' || $callback !== '' || !isset($update['message']) || in_array($label, $navigation, true)) {
            return false;
        }
        self::showEditList($from_id, 1, '⌛ روند قبلی ثبت یا ویرایش آموزش دیگر فعال نیست و چیزی ذخیره نشد.');
        return true;
    }

    private static function isRetiredButton(array $update): bool
    {
        $text = (string) ($update['message']['text'] ?? '');
        if ($text !== '' && function_exists('stripReplyStyleEmoji')) {
            $text = stripReplyStyleEmoji($text);
        }
        $callback = (string) ($update['callback_query']['data'] ?? '');
        if (str_starts_with($callback, 'apn:')) {
            $text = substr($callback, 4);
        }
        return in_array($text, self::RETIRED_BUTTONS, true);
    }

    private static function messageText(array $message): string
    {
        $text = (string) ($message['text'] ?? '');
        if ($text !== '' && function_exists('convertPersianNumbersToEnglish')) {
            $text = convertPersianNumbersToEnglish($text);
        }
        return trim($text);
    }

    private static function messageMedia(array $message): ?array
    {
        if (!empty($message['photo']) && is_array($message['photo'])) {
            $photo = end($message['photo']);
            $id = (string) ($photo['file_id'] ?? '');
            return $id === '' ? null : ['id' => $id, 'type' => 'photo'];
        }
        foreach (['video', 'document'] as $type) {
            $id = (string) ($message[$type]['file_id'] ?? '');
            if ($id !== '') {
                return ['id' => $id, 'type' => $type];
            }
        }
        return null;
    }

    private static function linkError(string $link): ?string
    {
        if (filter_var($link, FILTER_VALIDATE_URL)) {
            return null;
        }
        return (string) ($GLOBALS['textbotlang']['Admin']['managepanel']['Invalid-domain'] ?? '❌ آدرس نامعتبر است.');
    }

    private static function label(array $tutorial): string
    {
        $name = trim((string) ($tutorial['name_os'] ?? ''));
        return $name === '' ? 'آموزش #' . (int) $tutorial['id'] : $name;
    }

    private static function loadState($from_id): ?array
    {
        $row = Db::select('user', 'Processing_value', 'id', $from_id, 'select', ['cache' => false]);
        $raw = is_array($row) ? (string) ($row['Processing_value'] ?? '') : '';
        $decoded = json_decode($raw, true);
        $state = is_array($decoded) ? ($decoded['tutorial'] ?? null) : null;
        if (!is_array($state)
            || !isset($state['tok'], $state['mode'], $state['id'], $state['await'], $state['draft'])
            || (int) ($state['ts'] ?? 0) < time() - self::TTL) {
            return null;
        }
        return ['state' => $state, 'raw' => $raw];
    }

    private static function encodeState(array $state): string
    {
        $state['ts'] = time();
        return (string) json_encode(['tutorial' => $state], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function saveState($from_id, array $state): void
    {
        self::storeProcessingValue($from_id, self::encodeState($state));
    }

    private static function advance($from_id, array &$state, string $expectedRaw): bool
    {
        $state['tok'] = self::token();
        $json = self::encodeState($state);
        $stmt = self::pdo()->prepare('UPDATE user SET Processing_value = ? WHERE id = ? AND BINARY Processing_value = ?');
        $stmt->execute([$json, $from_id, $expectedRaw]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        SelectCache::clearSelectCache('user');
        if (isset($GLOBALS['user']) && is_array($GLOBALS['user'])) {
            $GLOBALS['user']['Processing_value'] = $json;
        }
        return true;
    }

    private static function storeProcessingValue($from_id, string $value): void
    {
        Db::update('user', 'Processing_value', $value, 'id', $from_id);
        if (isset($GLOBALS['user']) && is_array($GLOBALS['user'])) {
            $GLOBALS['user']['Processing_value'] = $value;
        }
    }

    private static function leave($from_id, &$user): void
    {
        self::storeProcessingValue($from_id, '0');
        self::setStep($from_id, 'home', $user);
        if (is_array($user)) {
            $user['Processing_value'] = '0';
        }
    }

    private static function setStep($from_id, string $step, &$user): void
    {
        Steps::step($step, $from_id);
        if (is_array($user)) {
            $user['step'] = $step;
        }
    }

    private static function isAdministrator($from_id): bool
    {
        $row = Db::select('admin', '*', 'id_admin', $from_id, 'select', ['cache' => false]);
        return is_array($row) && (string) ($row['rule'] ?? '') === 'administrator';
    }

    private static function deny($from_id, &$user): void
    {
        self::leave($from_id, $user);
        self::reply($from_id, '⛔️ فقط ادمین اصلی به این بخش دسترسی دارد.', null);
    }

    private static function showMenu($from_id, string $text): void
    {
        self::reply($from_id, $text, $GLOBALS['keyboardhelpadmin'] ?? null);
    }

    private static function reply($from_id, string $text, $keyboard): void
    {
        Replies::nm_adminInstantReply($from_id, $text, $keyboard, 'HTML');
    }

    private static function answer(string $alert): void
    {
        $callbackId = $GLOBALS['callback_query_id'] ?? '';
        if (empty($callbackId)) {
            return;
        }
        telegram('answerCallbackQuery', [
            'callback_query_id' => $callbackId,
            'text' => $alert,
            'show_alert' => true,
            'cache_time' => 0,
        ]);
    }

    private static function button(string $text, string $callback): array
    {
        return ['text' => $text, 'callback_data' => $callback, '_rxap' => 1];
    }

    private static function keyboard(array $rows): string
    {
        return (string) json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function help(string $key, string $fallback): string
    {
        return (string) ($GLOBALS['textbotlang']['Admin']['Help'][$key] ?? $fallback);
    }

    private static function lang(string $group, string $key, string $fallback): string
    {
        return (string) ($GLOBALS['textbotlang'][$group][$key] ?? $fallback);
    }

    private static function token(): string
    {
        return bin2hex(random_bytes(4));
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
