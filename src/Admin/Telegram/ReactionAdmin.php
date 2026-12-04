<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Telegram\Feedback\ReactionSections;
use Faoxima\Telegram\Feedback\ReactionSettings;
use Faoxima\Telegram\Navigation\Steps;
use Faoxima\Telegram\Support\Replies;
use Throwable;

final class ReactionAdmin
{
    public static function handleUpdate($from_id, $datain, array &$user, bool $authorized, $callbackQueryId): bool
    {
        $callback = is_string($datain) ? $datain : '';
        $isOwnCallback = str_starts_with($callback, 'rxreact_');
        $staleInput = str_starts_with((string) ($user['step'] ?? ''), 'rxreact_');
        if (!$isOwnCallback && !$staleInput) {
            return false;
        }
        if (!$authorized) {
            if ($staleInput) {
                self::leaveInput($from_id, $user);
            }
            if (!$isOwnCallback) {
                return false;
            }
            if (!empty($callbackQueryId)) {
                telegram('answerCallbackQuery', [
                    'callback_query_id' => $callbackQueryId,
                    'text' => 'شما دسترسی تغییر این تنظیم را ندارید.',
                    'show_alert' => true,
                ]);
            }
            return true;
        }

        try {
            if ($staleInput) {
                self::leaveInput($from_id, $user);
            }
            if (!$isOwnCallback) {
                return false;
            }
            self::handleCallback($from_id, $callback);
            return true;
        } catch (Throwable $error) {
            error_log('[reaction admin] ' . $error->getMessage());
            self::leaveInput($from_id, $user);
            Replies::nm_adminInstantReply($from_id, '❌ خواندن یا ذخیرهٔ تنظیمات ری اکشن انجام نشد. لطفاً دوباره تلاش کنید.', self::keyboard([
                [['text' => '🔙 بازگشت به وضعیت قابلیت‌ها', 'callback_data' => 'featcat_main']],
            ]), 'HTML');
            return true;
        }
    }

    private static function handleCallback($from_id, string $callback): void
    {
        if ($callback === 'rxreact_global') {
            ReactionSettings::saveEnabled(!ReactionSettings::enabled());
            self::renderMain($from_id);
            return;
        }
        if (!preg_match('/^rxreact_([a-z]{1,2}):([a-z_]{1,20})(?::([0-9]{1,10}))?$/D', $callback, $match)
            || !ReactionSections::exists($match[2])) {
            self::renderMain($from_id);
            return;
        }
        [, $action, $section] = $match;
        $number = isset($match[3]) ? (int) $match[3] : null;
        if ($action === 't') {
            ReactionSettings::saveSectionEnabled($section, !ReactionSettings::sectionEnabled($section));
        } elseif ($action === 'r') {
            self::renderRegularPicker($from_id, $section);
            return;
        } elseif ($action === 'e') {
            $emoji = ReactionSettings::regularEmojis()[$number ?? -1] ?? '';
            if ($emoji !== '') {
                ReactionSettings::saveRegularEmoji($section, $emoji);
            }
        } elseif ($action === 'cr') {
            ReactionSettings::saveRegularEmoji($section, '');
        }
        self::renderSection($from_id, $section);
    }

    private static function leaveInput($from_id, array &$user): void
    {
        Steps::step('home', $from_id);
        $user['step'] = 'home';
    }

    private static function renderMain($from_id): void
    {
        $enabled = ReactionSettings::enabled();
        $text = "💫 <b>ری اکشن</b>\n\n"
            . '• وضعیت کلی: <b>' . ($enabled ? 'روشن' : 'خاموش') . "</b>\n\n"
            . "💡 هر بخش ری اکشن مستقل خود را دارد. در منوهای شیشه‌ای، پس از ویرایش موفق پیام، ری اکشن بخش مقصد روی همان پیام قرار می‌گیرد؛ در دکمه‌های صفحه‌کلید، /start، تیکت و رسید روی پیام خود کاربر.\n"
            . 'خاموش کردن کلی، همهٔ بخش‌ها را متوقف می‌کند و تنظیمات آن‌ها حفظ می‌شود.';
        $rows = [[['text' => $enabled ? '✅ روشن (برای خاموش کردن بزنید)' : '❌ خاموش (برای روشن کردن بزنید)', 'callback_data' => 'rxreact_global']]];
        foreach (ReactionSections::all() as $section) {
            $rows[] = [['text' => ReactionSections::label($section) . ' | ' . self::summary($section), 'callback_data' => 'rxreact_s:' . $section]];
        }
        $rows[] = [['text' => '🔙 بازگشت', 'callback_data' => 'featcat_main']];
        Replies::nm_adminInstantReply($from_id, $text, self::keyboard($rows), 'HTML');
    }

    private static function summary(string $section): string
    {
        if (!ReactionSettings::sectionEnabled($section)) {
            return '❌ خاموش';
        }
        $regular = ReactionSettings::regularEmoji($section);
        return $regular === '' ? '✅ تنظیم نشده' : '✅ ' . $regular;
    }

    private static function renderSection($from_id, string $section): void
    {
        $enabled = ReactionSettings::sectionEnabled($section);
        $regular = ReactionSettings::regularEmoji($section);
        $text = self::title($section) . "\n\n"
            . '• وضعیت بخش: <b>' . ($enabled ? 'روشن' : 'خاموش') . "</b>\n"
            . '• ری اکشن عادی: ' . ($regular !== '' ? $regular : '<b>تنظیم نشده</b>') . "\n"
            . (ReactionSettings::enabled() ? '' : "\n⚠️ ری اکشن به‌صورت کلی خاموش است.\n");
        $rows = [
            [['text' => $enabled ? '✅ روشن (برای خاموش کردن بزنید)' : '❌ خاموش (برای روشن کردن بزنید)', 'callback_data' => 'rxreact_t:' . $section]],
            [
                ['text' => 'ری اکشن عادی', 'callback_data' => 'rxreact_r:' . $section],
                ['text' => '🗑 پاک کردن', 'callback_data' => 'rxreact_cr:' . $section],
            ],
            [['text' => '🔙 بازگشت', 'callback_data' => 'rxreact_menu']],
        ];
        Replies::nm_adminInstantReply($from_id, $text, self::keyboard($rows), 'HTML');
    }

    private static function renderRegularPicker($from_id, string $section): void
    {
        $current = ReactionSettings::regularEmoji($section);
        $buttons = [];
        foreach (ReactionSettings::regularEmojis() as $index => $emoji) {
            $buttons[] = ['text' => ($current === $emoji ? '✅' : '') . $emoji, 'callback_data' => 'rxreact_e:' . $section . ':' . $index];
        }
        $rows = array_chunk($buttons, 6);
        $rows[] = [['text' => '🔙 بازگشت', 'callback_data' => 'rxreact_s:' . $section]];
        Replies::nm_adminInstantReply($from_id, self::title($section) . "\n\nیکی از ری اکشن‌های پشتیبانی‌شدهٔ تلگرام را انتخاب کنید:", self::keyboard($rows), 'HTML');
    }

    private static function title(string $section): string
    {
        return '💫 <b>ری اکشن | ' . ReactionSections::label($section) . '</b>';
    }

    private static function keyboard(array $rows): string
    {
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }
}
