<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Core\Database\Db;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Services\Tutorials\TutorialCatalog;
use Faoxima\Telegram\Navigation\Steps;
use Faoxima\Telegram\Presentation\TutorialMessage;
use Faoxima\Telegram\Support\Replies;
use PDO;
use Throwable;

final class TutorialManager
{
    public const STEP = 'tutorial_input';
    private const PREFIX = 'tut:';
    private const PAGE_SIZE = 30;
    private const TTL = 86400;
    private const BUSY_TTL = 60;
    private const FLOW_MODES = ['create', 'edit', 'button_add', 'button_edit', 'button_remove', 'button_order'];
    private const BUSY_STAGES = ['publish', 'saving'];
    private const ENTRIES = [
        '📚 افزودن آموزش' => 'add',
        '❌ حذف آموزش' => 'delete',
        '✏️ ویرایش آموزش' => 'edit',
        '📥 دریافت پیش‌فرض‌ها' => 'import',
    ];
    private const EDIT_FIELDS = ['t' => 'title', 'd' => 'description', 'm' => 'media', 'c' => 'category'];
    private const RETIRED_STEPS = [
        'getnameforedite', 'help_edit', 'changenamehelp', 'changecategoryhelp', 'changedeshelp', 'changemedia',
        'changeapptitlehelp', 'changeapplinkhelp', 'add_name_help', 'getcatgoryhelp', 'add_dec',
        'add_app_title_help', 'add_app_link_help', 'remove_help',
    ];
    private const RETIRED_BUTTONS = ['ویرایش نام آموزش', 'ویرایش توضیحات', 'ویرایش رسانه', 'ویرایش دسته بندی', 'ویرایش لینک برنامه'];
    private const STALE_NOTICE = '⌛ این دکمه یا مرحله دیگر معتبر نیست. دوباره از فهرست انتخاب کنید.';
    private const MISSING_NOTICE = '❌ آموزش انتخاب‌شده پیدا نشد. لطفاً دوباره یک آموزش انتخاب کنید.';
    private const MISSING_BUTTON_NOTICE = '❌ این دکمه دیگر وجود ندارد. فهرست فعلی را ببینید.';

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
                    'count' => null,
                    'buttons' => [],
                    'label' => null,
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
        if ($callback === 'tut:n') {
            self::answer();
            return;
        }
        if ($callback === 'tut:pv') {
            self::answer('این دکمه در پیش‌نمایش غیرفعال است.');
            return;
        }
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
            if ($match[1] === 'l') {
                self::leave($from_id, $user);
                self::showButtons($from_id, (int) $match[2]);
                return;
            }
            self::beginEdit($from_id, self::EDIT_FIELDS[$match[1]], (int) $match[2], $user);
            return;
        }
        if (preg_match('/^tut:(bm|ba|bo):(\d{1,10})$/D', $callback, $match)) {
            $id = (int) $match[2];
            if ($match[1] === 'ba') {
                self::beginButtonAdd($from_id, $id, $user);
            } elseif ($match[1] === 'bo') {
                self::beginButtonOrder($from_id, $id, $user);
            } else {
                self::leave($from_id, $user);
                self::showButtons($from_id, $id);
            }
            return;
        }
        if (preg_match('/^tut:(bs|bl|bu|bb|bd):(\d{1,10}):([a-f0-9]{8})$/D', $callback, $match)) {
            $id = (int) $match[2];
            if ($match[1] === 'bs') {
                self::leave($from_id, $user);
                self::showButton($from_id, $id, $match[3]);
                return;
            }
            self::beginButtonChange($from_id, $match[1], $id, $match[3], $user);
            return;
        }
        if (preg_match('/^tut:x:([a-f0-9]{8}):(\d{1,10})$/D', $callback, $match)) {
            self::delete($from_id, $match[1], (int) $match[2], $user);
            return;
        }
        if (preg_match('/^tut:mv:([a-f0-9]{8}):([a-f0-9]{8}):([ud])$/D', $callback, $match)) {
            self::moveButton($from_id, $match[1], $match[2], $match[3], $user);
            return;
        }
        if (preg_match('/^tut:(s|b|c|ok|pr):([a-f0-9]{8})$/D', $callback, $match)) {
            self::flowButton($from_id, $match[1], $match[2], $user);
            return;
        }
        self::leave($from_id, $user);
        self::showEditList($from_id, 1, self::STALE_NOTICE);
    }

    private static function currentFlow($from_id, string $token, &$user): ?array
    {
        $loaded = self::loadState($from_id);
        $inFlow = is_array($user) && (string) ($user['step'] ?? '') === self::STEP;
        $isFlow = $loaded !== null && in_array($loaded['state']['mode'], self::FLOW_MODES, true);
        if ($inFlow && $isFlow && hash_equals((string) $loaded['state']['tok'], $token)) {
            return $loaded;
        }
        if ($inFlow && $isFlow) {
            self::answer(self::STALE_NOTICE);
            return null;
        }
        self::leave($from_id, $user);
        self::showEditList($from_id, 1, self::STALE_NOTICE);
        return null;
    }

    private static function flowButton($from_id, string $action, string $token, &$user): void
    {
        $loaded = self::currentFlow($from_id, $token, $user);
        if ($loaded === null) {
            return;
        }
        $state = $loaded['state'];
        $raw = $loaded['raw'];
        $stage = $state['mode'] . ':' . $state['await'];
        if ($action === 'c') {
            self::cancel($from_id, $state, $user);
            return;
        }
        if ($action === 'b') {
            self::back($from_id, $state, $raw, $user);
            return;
        }
        if ($action === 's' && $stage === 'create:count') {
            $state['draft']['count'] = 0;
            $state['draft']['buttons'] = [];
            self::proceed($from_id, $state, $raw);
            return;
        }
        if ($action === 'pr' && $stage === 'create:confirm') {
            self::answer();
            self::showPreview($from_id, $state);
            return;
        }
        if ($action === 'ok' && $stage === 'create:confirm') {
            self::publish($from_id, $state, $raw, $user);
            return;
        }
        if ($action === 'ok' && $stage === 'button_remove:confirm') {
            self::removeButton($from_id, $state, $raw, $user);
            return;
        }
        if ($action === 'ok' && $stage === 'button_order:order') {
            self::saveButtonOrder($from_id, $state, $raw, $user);
            return;
        }
        self::answer(self::STALE_NOTICE);
    }

    private static function input($from_id, string $callback, string $label, array $update, &$user): bool
    {
        $backMenu = self::lang('Admin', 'backmenu', '▶️ بازگشت به منوی قبل');
        if ($label === $backMenu && ($callback === '' || $callback === 'backmenu')) {
            $loaded = self::loadState($from_id);
            if ($loaded === null || !in_array($loaded['state']['mode'], self::FLOW_MODES, true)) {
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
        if ($loaded === null || !in_array($loaded['state']['mode'], self::FLOW_MODES, true)) {
            self::leave($from_id, $user);
            self::showMenu($from_id, self::STALE_NOTICE);
            return true;
        }
        $state = $loaded['state'];
        if (in_array($state['await'], self::BUSY_STAGES, true)) {
            if ((int) $state['ts'] < time() - self::BUSY_TTL) {
                self::leave($from_id, $user);
                self::showEditList($from_id, 1, self::STALE_NOTICE);
            }
            return true;
        }
        if ($state['mode'] === 'create') {
            self::createInput($from_id, $state, $loaded['raw'], $message, $user);
        } elseif ($state['mode'] === 'edit') {
            self::editInput($from_id, $state, $loaded['raw'], $message, $user);
        } elseif ($state['mode'] === 'button_add' || $state['mode'] === 'button_edit') {
            self::buttonInput($from_id, $state, $loaded['raw'], $message, $user);
        } else {
            self::render($from_id, $state, 'برای ادامه از دکمه‌های زیر استفاده کنید.');
        }
        return true;
    }

    private static function createInput($from_id, array $state, string $raw, array $message, &$user): void
    {
        $value = self::messageText($message);
        $error = null;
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
            case 'count':
                $error = TutorialCatalog::buttonCountError($value);
                if ($error === null) {
                    $state['draft']['count'] = (int) $value;
                    $state['draft']['buttons'] = array_slice($state['draft']['buttons'], 0, (int) $value);
                }
                break;
            case 'label':
                $error = TutorialCatalog::buttonLabelError($value);
                if ($error === null) {
                    $state['draft']['label'] = $value;
                }
                break;
            case 'url':
                $error = TutorialCatalog::buttonUrlError($value);
                if ($error === null) {
                    $state['draft']['buttons'][] = [
                        'id' => TutorialCatalog::newButtonId(),
                        'label' => (string) $state['draft']['label'],
                        'url' => $value,
                    ];
                    $state['draft']['label'] = null;
                }
                break;
            case 'confirm':
                self::showPreview($from_id, $state, 'برای انتشار یا تغییر از دکمه‌های زیر استفاده کنید.');
                return;
            default:
                self::leave($from_id, $user);
                self::showMenu($from_id, self::STALE_NOTICE);
                return;
        }
        if ($error !== null) {
            self::render($from_id, $state, $error);
            return;
        }
        self::proceed($from_id, $state, $raw);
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
            default:
                self::leave($from_id, $user);
                self::showEditMenu($from_id, $id, self::STALE_NOTICE);
                return;
        }
        if ($error !== null) {
            self::render($from_id, $state, $error);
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
        self::render($from_id, $state, $status === 'duplicate'
            ? TutorialCatalog::duplicateTitleMessage()
            : '❌ ذخیرهٔ تغییرات آموزش ممکن نشد. لطفاً دوباره تلاش کنید.');
    }

    private static function buttonInput($from_id, array $state, string $raw, array $message, &$user): void
    {
        $id = (int) $state['id'];
        $tutorial = TutorialCatalog::find(self::pdo(), $id);
        if ($tutorial === null) {
            self::leave($from_id, $user);
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        $adding = $state['mode'] === 'button_add';
        if (!$adding && self::findButton($tutorial, (string) $state['draft']['button']) === null) {
            self::leave($from_id, $user);
            self::showButtons($from_id, $id, self::MISSING_BUTTON_NOTICE);
            return;
        }
        $value = self::messageText($message);
        if ($state['await'] === 'label') {
            $error = TutorialCatalog::buttonLabelError($value);
            if ($error !== null) {
                self::render($from_id, $state, $error);
                return;
            }
            if ($adding || !empty($state['draft']['both'])) {
                $state['draft']['label'] = $value;
                $state['await'] = 'url';
                if (self::advance($from_id, $state, $raw)) {
                    self::render($from_id, $state);
                }
                return;
            }
            self::saveButton($from_id, $state, $raw, ['label' => $value], $user);
            return;
        }
        if ($state['await'] === 'url') {
            $error = TutorialCatalog::buttonUrlError($value);
            if ($error !== null) {
                self::render($from_id, $state, $error);
                return;
            }
            $changes = ['url' => $value];
            if ($state['draft']['label'] !== null) {
                $changes['label'] = (string) $state['draft']['label'];
            }
            self::saveButton($from_id, $state, $raw, $changes, $user);
            return;
        }
        self::leave($from_id, $user);
        self::showButtons($from_id, $id, self::STALE_NOTICE);
    }

    private static function saveButton($from_id, array $state, string $raw, array $changes, &$user): void
    {
        $stage = $state['await'];
        $state['await'] = 'saving';
        if (!self::advance($from_id, $state, $raw)) {
            return;
        }
        if (!self::isAdministrator($from_id)) {
            self::deny($from_id, $user);
            return;
        }
        $id = (int) $state['id'];
        $buttonId = (string) $state['draft']['button'];
        $adding = $state['mode'] === 'button_add';
        $status = $adding
            ? TutorialCatalog::addButton(self::pdo(), $id, ['id' => $buttonId] + $changes)
            : TutorialCatalog::updateButton(self::pdo(), $id, $buttonId, $changes);
        if ($status === 'failed') {
            $state['await'] = $stage;
            self::saveState($from_id, $state);
            self::render($from_id, $state, '❌ ذخیرهٔ دکمه ممکن نشد. لطفاً دوباره تلاش کنید.');
            return;
        }
        self::finishButtonChange($from_id, $id, $status, $adding ? '✅ دکمه اضافه شد.' : '✅ دکمه بروزرسانی شد.', $user);
    }

    private static function removeButton($from_id, array $state, string $raw, &$user): void
    {
        $state['await'] = 'saving';
        if (!self::advance($from_id, $state, $raw)) {
            return;
        }
        if (!self::isAdministrator($from_id)) {
            self::deny($from_id, $user);
            return;
        }
        $id = (int) $state['id'];
        $status = TutorialCatalog::removeButton(self::pdo(), $id, (string) $state['draft']['button']);
        self::finishButtonChange($from_id, $id, $status, '✅ دکمه حذف شد.', $user);
    }

    private static function saveButtonOrder($from_id, array $state, string $raw, &$user): void
    {
        $state['await'] = 'saving';
        if (!self::advance($from_id, $state, $raw)) {
            return;
        }
        if (!self::isAdministrator($from_id)) {
            self::deny($from_id, $user);
            return;
        }
        $id = (int) $state['id'];
        $status = TutorialCatalog::reorderButtons(self::pdo(), $id, $state['draft']['order'], $state['draft']['base']);
        self::finishButtonChange($from_id, $id, $status, '✅ ترتیب دکمه‌ها ذخیره شد.', $user);
    }

    private static function finishButtonChange($from_id, int $id, string $status, string $success, &$user): void
    {
        self::leave($from_id, $user);
        if ($status === 'missing') {
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        $notices = [
            'ok' => $success,
            'missing_button' => self::MISSING_BUTTON_NOTICE,
            'full' => '❌ حداکثر ' . TutorialCatalog::MAX_BUTTONS . ' دکمه برای هر آموزش مجاز است.',
            'changed' => '❌ فهرست دکمه‌ها در این فاصله تغییر کرده است. دوباره مرتب کنید.',
        ];
        self::showButtons($from_id, $id, $notices[$status] ?? '❌ ذخیرهٔ تغییرات دکمه‌ها ممکن نشد. لطفاً دوباره تلاش کنید.');
    }

    private static function moveButton($from_id, string $token, string $buttonId, string $direction, &$user): void
    {
        $loaded = self::currentFlow($from_id, $token, $user);
        if ($loaded === null) {
            return;
        }
        $state = $loaded['state'];
        if ($state['mode'] !== 'button_order' || $state['await'] !== 'order') {
            self::answer(self::STALE_NOTICE);
            return;
        }
        $order = array_values($state['draft']['order']);
        $position = array_search($buttonId, $order, true);
        $target = $position === false ? false : $position + ($direction === 'u' ? -1 : 1);
        if ($target === false || !isset($order[$target])) {
            self::answer('این دکمه در همین جهت جابه‌جا نمی‌شود.');
            return;
        }
        [$order[$position], $order[$target]] = [$order[$target], $order[$position]];
        $state['draft']['order'] = $order;
        if (self::advance($from_id, $state, $loaded['raw'])) {
            self::render($from_id, $state);
        }
    }

    private static function nextStage(array $draft): string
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
        if ($draft['count'] === null) {
            return 'count';
        }
        if (count($draft['buttons']) < (int) $draft['count']) {
            return $draft['label'] === null ? 'label' : 'url';
        }
        return 'confirm';
    }

    private static function proceed($from_id, array $state, string $raw): void
    {
        $state['await'] = self::nextStage($state['draft']);
        if (!self::advance($from_id, $state, $raw)) {
            return;
        }
        if ($state['await'] === 'confirm') {
            self::answer();
            self::showPreview($from_id, $state);
            return;
        }
        self::render($from_id, $state);
    }

    private static function publish($from_id, array $state, string $raw, &$user): void
    {
        $state['await'] = 'publish';
        if (!self::advance($from_id, $state, $raw)) {
            return;
        }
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
            'buttons' => $draft['buttons'],
        ]);
        if ($result['status'] === 'ok') {
            self::leave($from_id, $user);
            self::reply($from_id, self::help('SaveHelp', '✅ آموزش با موفقیت ذخیره شد'), $GLOBALS['keyboardadmin'] ?? null);
            return;
        }
        if ($result['status'] === 'duplicate') {
            $state['draft']['title'] = null;
            $state['await'] = 'title';
            self::saveState($from_id, $state);
            self::render($from_id, $state, TutorialCatalog::duplicateTitleMessage());
            return;
        }
        $state['await'] = 'confirm';
        self::saveState($from_id, $state);
        self::answer();
        self::showPreview($from_id, $state, '❌ ذخیرهٔ آموزش ممکن نشد. لطفاً دوباره تلاش کنید.');
    }

    private static function showPreview($from_id, array $state, string $notice = ''): void
    {
        $draft = $state['draft'];
        $sent = TutorialMessage::send($from_id, [
            'Media_os' => (string) $draft['media'],
            'type_Media_os' => (string) $draft['media_type'],
            'Description_os' => (string) $draft['description'],
            'link_buttons' => TutorialCatalog::encodeButtons($draft['buttons']),
        ], $GLOBALS['textbotlang'], 'tut:pv');

        $summary = 'نام: <b>' . self::escape((string) $draft['title']) . "</b>\n";
        if ((string) ($draft['category'] ?? '') !== '') {
            $summary .= 'دسته: ' . self::escape((string) $draft['category']) . "\n";
        }
        $summary .= 'دکمه‌های لینک: ' . count($draft['buttons']);
        $text = $sent
            ? "👁 پیش‌نمایش بالا همان چیزی است که کاربر می‌بیند.\n\n" . $summary . "\n\nبرای انتشار تأیید کنید."
            : "❌ ارسال پیش‌نمایش ناموفق بود. متن (تگ‌های HTML)، رسانه و لینک‌ها را بررسی کنید.\n\n" . $summary;
        if ($notice !== '') {
            $text = $notice . "\n\n" . $text;
        }
        $token = (string) $state['tok'];
        $rows = [[$sent
            ? self::button('✅ تأیید و انتشار', 'tut:ok:' . $token)
            : self::button('🔄 پیش‌نمایش دوباره', 'tut:pr:' . $token)]];
        $rows[] = self::navigationRow($token);
        sendmessage($from_id, $text, self::keyboard($rows), 'HTML');
    }

    private static function back($from_id, array $state, string $raw, &$user): void
    {
        $await = (string) $state['await'];
        if (in_array($await, self::BUSY_STAGES, true)) {
            return;
        }
        if ($state['mode'] !== 'create') {
            $twoStep = $state['mode'] === 'button_add' || !empty($state['draft']['both']);
            if ($await !== 'url' || !$twoStep) {
                self::cancel($from_id, $state, $user);
                return;
            }
            $state['draft']['label'] = null;
            $state['await'] = 'label';
            if (self::advance($from_id, $state, $raw)) {
                self::render($from_id, $state);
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
            case 'count':
                $state['draft']['content'] = false;
                $state['draft']['count'] = null;
                break;
            case 'url':
                $state['draft']['label'] = null;
                break;
            case 'label':
            case 'confirm':
                $previous = array_pop($state['draft']['buttons']);
                if ($previous === null) {
                    $state['draft']['count'] = null;
                } else {
                    $state['draft']['label'] = (string) $previous['label'];
                }
                break;
            default:
                self::cancel($from_id, $state, $user);
                return;
        }
        self::proceed($from_id, $state, $raw);
    }

    private static function cancel($from_id, array $state, &$user): void
    {
        self::leave($from_id, $user);
        if ($state['mode'] === 'create') {
            self::showMenu($from_id, '❌ عملیات لغو شد و آموزشی ثبت نشد.');
            return;
        }
        if ($state['mode'] === 'edit') {
            self::showEditMenu($from_id, (int) $state['id'], '❌ ویرایش لغو شد و تغییری ذخیره نشد.');
            return;
        }
        self::showButtons($from_id, (int) $state['id'], '❌ عملیات لغو شد و تغییری ذخیره نشد.');
    }

    private static function beginEdit($from_id, string $field, int $id, &$user): void
    {
        if (TutorialCatalog::find(self::pdo(), $id) === null) {
            self::leave($from_id, $user);
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        $state = ['mode' => 'edit', 'id' => $id, 'await' => $field, 'draft' => []];
        self::begin($from_id, $state, $user);
    }

    private static function beginButtonAdd($from_id, int $id, &$user): void
    {
        $tutorial = TutorialCatalog::find(self::pdo(), $id);
        if ($tutorial === null) {
            self::leave($from_id, $user);
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        if (count(TutorialCatalog::buttons($tutorial)) >= TutorialCatalog::MAX_BUTTONS) {
            self::finishButtonChange($from_id, $id, 'full', '', $user);
            return;
        }
        $state = [
            'mode' => 'button_add',
            'id' => $id,
            'await' => 'label',
            'draft' => ['button' => TutorialCatalog::newButtonId(), 'label' => null],
        ];
        self::begin($from_id, $state, $user);
    }

    private static function beginButtonChange($from_id, string $action, int $id, string $buttonId, &$user): void
    {
        $tutorial = TutorialCatalog::find(self::pdo(), $id);
        if ($tutorial === null) {
            self::leave($from_id, $user);
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        if (self::findButton($tutorial, $buttonId) === null) {
            self::finishButtonChange($from_id, $id, 'missing_button', '', $user);
            return;
        }
        $state = [
            'mode' => $action === 'bd' ? 'button_remove' : 'button_edit',
            'id' => $id,
            'await' => $action === 'bd' ? 'confirm' : ($action === 'bu' ? 'url' : 'label'),
            'draft' => ['button' => $buttonId, 'label' => null, 'both' => $action === 'bb'],
        ];
        self::begin($from_id, $state, $user);
    }

    private static function beginButtonOrder($from_id, int $id, &$user): void
    {
        $tutorial = TutorialCatalog::find(self::pdo(), $id);
        if ($tutorial === null) {
            self::leave($from_id, $user);
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        $ids = array_column(TutorialCatalog::buttons($tutorial), 'id');
        if (count($ids) < 2) {
            self::leave($from_id, $user);
            self::showButtons($from_id, $id, 'برای تغییر ترتیب حداقل دو دکمه لازم است.');
            return;
        }
        $state = ['mode' => 'button_order', 'id' => $id, 'await' => 'order', 'draft' => ['base' => $ids, 'order' => $ids]];
        self::begin($from_id, $state, $user);
    }

    private static function begin($from_id, array $state, &$user): void
    {
        $state['tok'] = self::token();
        self::saveState($from_id, $state);
        self::setStep($from_id, self::STEP, $user);
        self::render($from_id, $state);
    }

    private static function render($from_id, array $state, string $error = ''): void
    {
        if ($state['mode'] === 'button_remove') {
            self::renderRemoval($from_id, $state, $error);
            return;
        }
        if ($state['mode'] === 'button_order') {
            self::renderOrder($from_id, $state, $error);
            return;
        }
        if ($state['await'] === 'confirm') {
            self::showPreview($from_id, $state, $error);
            return;
        }
        $text = self::promptText($state);
        if ($error !== '') {
            $text = $error . "\n\n" . $text;
        }
        $token = (string) $state['tok'];
        $rows = [];
        if ($state['mode'] === 'create' && $state['await'] === 'count') {
            $rows[] = [self::button('⏭ بدون دکمه لینک (0)', 'tut:s:' . $token)];
        }
        $rows[] = self::navigationRow($token);
        self::reply($from_id, $text, self::keyboard($rows));
    }

    private static function promptText(array $state): string
    {
        $mode = $state['mode'];
        $draft = $state['draft'];
        switch ($state['await']) {
            case 'title':
                return $mode === 'create'
                    ? self::help('GetAddNameHelp', 'برای اضافه کردن آموزش یک نام ارسال کنید')
                    : 'نام جدید آموزش را ارسال کنید';
            case 'category':
                return $mode === 'create' ? '📌 نام دسته بندی برای آموزش را ارسال نمایید' : 'دسته بندی جدید خود را ارسال کنید';
            case 'content':
                return self::help('GetAddDecHelp', 'توضیحات آموزش را ارسال کنید')
                    . "\n\nℹ️ آموزش تا تأیید نهایی برای کاربران نمایش داده نمی‌شود.";
            case 'description':
                return 'توضیحات جدید را ارسال کنید';
            case 'media':
                return 'تصویر، ویدیو یا فایل جدید را ارسال کنید';
            case 'count':
                return '📌 چند دکمه لینک اضافه شود؟ عددی بین 0 تا ' . TutorialCatalog::MAX_BUTTONS . ' ارسال کنید.';
        }
        $isUrl = $state['await'] === 'url';
        if ($mode === 'create') {
            $progress = 'دکمه ' . (count($draft['buttons']) + 1) . ' از ' . (int) $draft['count'];
            return $isUrl
                ? '📌 ' . $progress . ": لینک را ارسال کنید\nمتن دکمه: " . self::escape((string) $draft['label'])
                : '📌 ' . $progress . ': متن دکمه را ارسال کنید';
        }
        if ($mode === 'button_add') {
            return $isUrl ? '📌 لینک دکمه جدید را ارسال کنید' : '📌 متن دکمه جدید را ارسال کنید';
        }
        return $isUrl ? '📌 لینک جدید دکمه را ارسال کنید' : '📌 متن جدید دکمه را ارسال کنید';
    }

    private static function renderRemoval($from_id, array $state, string $error): void
    {
        $tutorial = TutorialCatalog::find(self::pdo(), (int) $state['id']);
        $button = $tutorial === null ? null : self::findButton($tutorial, (string) $state['draft']['button']);
        if ($button === null) {
            self::reply($from_id, self::MISSING_BUTTON_NOTICE, self::keyboard([[self::button('🔙 لیست دکمه‌ها', 'tut:bm:' . (int) $state['id'])]]));
            return;
        }
        $text = "آیا این دکمه حذف شود؟\n\n<b>" . self::escape(TutorialCatalog::buttonLabel($button)) . "</b>\n" . self::escape($button['url']);
        $token = (string) $state['tok'];
        self::reply($from_id, $error === '' ? $text : $error . "\n\n" . $text, self::keyboard([
            [self::button('✅ بله، حذف شود', 'tut:ok:' . $token)],
            [self::button('❌ انصراف', 'tut:c:' . $token)],
        ]));
    }

    private static function renderOrder($from_id, array $state, string $error): void
    {
        $id = (int) $state['id'];
        $tutorial = TutorialCatalog::find(self::pdo(), $id);
        $byId = $tutorial === null ? [] : array_column(TutorialCatalog::buttons($tutorial), null, 'id');
        $order = $state['draft']['order'];
        if (count($byId) !== count($order) || array_diff($order, array_keys($byId)) !== []) {
            self::reply($from_id, '❌ فهرست دکمه‌ها تغییر کرده است.', self::keyboard([[self::button('🔙 لیست دکمه‌ها', 'tut:bm:' . $id)]]));
            return;
        }
        $token = (string) $state['tok'];
        $rows = [];
        foreach ($order as $position => $buttonId) {
            $rows[] = [
                self::button(($position + 1) . '. ' . self::shorten(TutorialCatalog::buttonLabel($byId[$buttonId]), 24), 'tut:n'),
                self::button('⬆️', 'tut:mv:' . $token . ':' . $buttonId . ':u'),
                self::button('⬇️', 'tut:mv:' . $token . ':' . $buttonId . ':d'),
            ];
        }
        $rows[] = [self::button('✅ ذخیره ترتیب', 'tut:ok:' . $token), self::button('❌ انصراف', 'tut:c:' . $token)];
        $text = '↕️ ترتیب دکمه‌ها را تنظیم کنید و سپس ذخیره را بزنید.';
        self::reply($from_id, $error === '' ? $text : $error . "\n\n" . $text, self::keyboard($rows));
    }

    private static function showButtons($from_id, int $id, string $notice = ''): void
    {
        $tutorial = TutorialCatalog::find(self::pdo(), $id);
        if ($tutorial === null) {
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        $buttons = TutorialCatalog::buttons($tutorial);
        $text = '🔗 <b>دکمه‌های لینک: ' . self::escape(self::label($tutorial)) . "</b>\n"
            . 'تعداد: ' . count($buttons) . ' از ' . TutorialCatalog::MAX_BUTTONS;
        $rows = [];
        foreach ($buttons as $position => $button) {
            $number = ($position + 1) . '. ';
            $text .= "\n\n" . $number . self::escape(self::shorten(TutorialCatalog::buttonLabel($button), 60))
                . "\n" . self::escape(self::shorten($button['url'], 100));
            $rows[] = [self::button($number . self::shorten(TutorialCatalog::buttonLabel($button), 40), 'tut:bs:' . $id . ':' . $button['id'])];
        }
        if (count($buttons) < TutorialCatalog::MAX_BUTTONS) {
            $rows[] = [self::button('➕ افزودن دکمه', 'tut:ba:' . $id)];
        }
        if (count($buttons) > 1) {
            $rows[] = [self::button('↕️ تغییر ترتیب', 'tut:bo:' . $id)];
        }
        $rows[] = [self::button('🔙 بازگشت به آموزش', 'tut:e:' . $id)];
        self::reply($from_id, $notice === '' ? $text : $notice . "\n\n" . $text, self::keyboard($rows));
    }

    private static function showButton($from_id, int $id, string $buttonId): void
    {
        $tutorial = TutorialCatalog::find(self::pdo(), $id);
        if ($tutorial === null) {
            self::showEditList($from_id, 1, self::MISSING_NOTICE);
            return;
        }
        $button = self::findButton($tutorial, $buttonId);
        if ($button === null) {
            self::showButtons($from_id, $id, self::MISSING_BUTTON_NOTICE);
            return;
        }
        $target = $id . ':' . $buttonId;
        $text = '🔗 <b>' . self::escape(TutorialCatalog::buttonLabel($button)) . "</b>\n" . self::escape($button['url']);
        self::reply($from_id, $text, self::keyboard([
            [self::button('✏️ ویرایش متن', 'tut:bl:' . $target), self::button('🔗 ویرایش لینک', 'tut:bu:' . $target)],
            [self::button('✏️ ویرایش متن و لینک', 'tut:bb:' . $target)],
            [self::button('❌ حذف دکمه', 'tut:bd:' . $target)],
            [self::button('🔙 لیست دکمه‌ها', 'tut:bm:' . $id)],
        ]));
    }

    private static function findButton(array $tutorial, string $buttonId): ?array
    {
        foreach (TutorialCatalog::buttons($tutorial) as $button) {
            if ($button['id'] === $buttonId) {
                return $button;
            }
        }
        return null;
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
        $text = '📚 <b>' . self::escape(self::label($tutorial)) . "</b>\n"
            . 'دکمه‌های لینک: ' . count(TutorialCatalog::buttons($tutorial)) . "\n"
            . self::lang('users', 'selectoption', 'یک گزینه را انتخاب کنید');
        $rows = [
            [self::button('ویرایش نام آموزش', 'tut:f:t:' . $id), self::button('ویرایش توضیحات', 'tut:f:d:' . $id)],
            [self::button('ویرایش رسانه', 'tut:f:m:' . $id), self::button('ویرایش دسته بندی', 'tut:f:c:' . $id)],
            [self::button('🔗 مدیریت دکمه‌های لینک', 'tut:bm:' . $id)],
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
        $name = $tutorial === null ? '' : "\n" . self::escape(self::label($tutorial));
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

    private static function label(array $tutorial): string
    {
        $name = trim((string) ($tutorial['name_os'] ?? ''));
        return $name === '' ? 'آموزش #' . (int) $tutorial['id'] : $name;
    }

    private static function shorten(string $text, int $length): string
    {
        return mb_strlen($text, 'UTF-8') <= $length ? $text : mb_substr($text, 0, $length - 1, 'UTF-8') . '…';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function loadState($from_id): ?array
    {
        $row = Db::select('user', 'Processing_value', 'id', $from_id, 'select', ['cache' => false]);
        $raw = is_array($row) ? (string) ($row['Processing_value'] ?? '') : '';
        $decoded = json_decode($raw, true);
        $state = is_array($decoded) ? ($decoded['tutorial'] ?? null) : null;
        if (!is_array($state)
            || !isset($state['tok'], $state['mode'], $state['id'], $state['await'], $state['draft'])
            || (int) ($state['ts'] ?? 0) < time() - self::TTL
            || ($state['mode'] === 'create' && !isset($state['draft']['buttons']))) {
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

    private static function answer(?string $alert = null): void
    {
        $callbackId = $GLOBALS['callback_query_id'] ?? '';
        if (empty($callbackId)) {
            return;
        }
        $payload = ['callback_query_id' => $callbackId, 'cache_time' => 0];
        if ($alert !== null) {
            $payload['text'] = $alert;
            $payload['show_alert'] = true;
        }
        telegram('answerCallbackQuery', $payload);
    }

    private static function navigationRow(string $token): array
    {
        return [self::button('🔙 مرحله قبل', 'tut:b:' . $token), self::button('❌ انصراف', 'tut:c:' . $token)];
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
