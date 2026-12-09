<?php

namespace Faoxima\Admin\Telegram;

use Faoxima\Payments\Gateways\Blufox\Settings;
use Faoxima\Payments\Receipts\GatewayScope;
use PDO;

final class BlufoxAdmin
{
    private const STEPS = ['bfxa_life', 'bfxa_delay', 'bfxa_range', 'bfxa_name', 'bfxa_topic'];

    public static function handle(array $c): bool
    {
        $fromId = (string) ($c['from_id'] ?? '');
        $datain = (string) ($c['datain'] ?? '');
        $update = is_array($c['update'] ?? null) ? $c['update'] : [];
        $user = is_array($c['user'] ?? null) ? $c['user'] : [];
        $rule = (string) ($c['rule'] ?? '');
        $isAdmin = $rule === 'administrator';
        $step = (string) ($user['step'] ?? '');
        $isMessage = isset($update['message']) && !isset($update['callback_query']);
        $isCallback = !$isMessage && strpos($datain, 'bfxa_') === 0;
        $isInput = $isMessage && in_array($step, self::STEPS, true);
        if ($fromId === '' || (!$isCallback && !$isInput)) {
            if (!$isMessage && $datain !== '' && in_array($step, self::STEPS, true)) {
                \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
            }
            return false;
        }
        if (!$isAdmin && $rule !== 'Seller') {
            return false;
        }
        $pdo = Settings::pdo($GLOBALS['pdo'] ?? null);
        if (!($pdo instanceof PDO)) {
            return false;
        }
        $cbq = (string) ($c['callback_query_id'] ?? '');
        $messageId = (int) ($c['message_id'] ?? 0);
        $chat = $update['callback_query']['message']['chat'] ?? [];
        $private = (string) ($chat['type'] ?? '') === 'private';
        $answered = false;
        $answer = static function (string $text = '', bool $alert = false) use ($cbq, &$answered): void {
            if ($answered || $cbq === '') {
                return;
            }
            $answered = true;
            telegram('answerCallbackQuery', ['callback_query_id' => $cbq, 'text' => mb_substr($text, 0, 190, 'UTF-8'), 'show_alert' => $alert]);
        };
        $show = static function (array $view) use ($fromId, $messageId, $private, $isCallback, $answer): void {
            $answer();
            if ($isCallback && $private && $messageId > 0) {
                $edited = Editmessagetext($fromId, $messageId, $view['text'], $view['keyboard'], 'HTML');
                if (is_array($edited) && !empty($edited['ok'])) {
                    return;
                }
            }
            sendmessage($fromId, $view['text'], $view['keyboard'], 'HTML');
        };

        if ($isInput) {
            if (strpos(trim((string) ($update['message']['text'] ?? '')), '/') === 0) {
                \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
                return false;
            }
            if (!$isAdmin) {
                \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
                return true;
            }
            self::input($pdo, $fromId, $step, trim((string) ($update['message']['text'] ?? '')), $show);
            return true;
        }

        if (in_array($step, self::STEPS, true)) {
            \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
        }
        if (preg_match('/^bfxa_q_(\d+)$/', $datain, $m)) {
            $show(ReceiptVerificationAdmin::rx_sbv_queue_view((int) $m[1], GatewayScope::BLUFOX));
            return true;
        }
        if (!$isAdmin) {
            $answer('این بخش فقط برای مدیر کل در دسترس است.', true);
            return true;
        }
        switch ($datain) {
            case 'bfxa_home':
            case 'bfxa_topic':
            case 'bfxa_topic_new':
                $show(self::homeView($pdo));
                return true;
            case 'bfxa_on':
            case 'bfxa_off':
                if ($datain === 'bfxa_on' && !Settings::accountReady(Settings::account($pdo))) {
                    $answer('ابتدا از «اتصال و تنظیمات کامل» حساب و کارت دریافت را انتخاب کنید.', true);
                    return true;
                }
                if (!Settings::setEnabled($pdo, $datain === 'bfxa_on') && $datain === 'bfxa_on') {
                    $answer('❌ فعال نشد: فوراپ و بلو فاکس از یک کارت دریافت استفاده می‌کنند. کارت یکی را تغییر دهید یا تأیید خودکار بلو فاکس را خاموش کنید.', true);
                    return true;
                }
                $show(self::homeView($pdo));
                return true;
            case 'bfxa_ac_on':
            case 'bfxa_ac_off':
                if (!Settings::setAutoConfirm($pdo, $datain === 'bfxa_ac_on') && $datain === 'bfxa_ac_on') {
                    $answer('❌ تأیید خودکار روشن نشد: فوراپ و بلو فاکس از یک کارت دریافت استفاده می‌کنند.', true);
                    return true;
                }
                $show(self::homeView($pdo));
                return true;
            case 'bfxa_rc_on':
            case 'bfxa_rc_off':
                Settings::setReceiptEnabled($pdo, $datain === 'bfxa_rc_on');
                $show(self::homeView($pdo));
                return true;
            case 'bfxa_life':
                self::prompt($fromId, $datain, "⏳ مهلت پرداخت فاکتورهای جدید را به دقیقه وارد کنید (" . Settings::LIFETIME_MIN_MINUTES . " تا " . Settings::LIFETIME_MAX_MINUTES . ").\nمقدار فعلی: " . Settings::lifetimeMinutes($pdo), $show);
                return true;
            case 'bfxa_delay':
                self::prompt($fromId, $datain, "⏱ چند دقیقه پس از ساخت فاکتور ارسال رسید ممکن شود؟ عدد از 0 و کمتر از مهلت پرداخت (" . Settings::lifetimeMinutes($pdo) . " دقیقه).\nمقدار فعلی: " . Settings::receiptDelayMinutes($pdo), $show);
                return true;
            case 'bfxa_range':
                self::prompt($fromId, $datain, "🎯 محدوده پیشنهاد تطبیق را به تومان وارد کنید (" . RX_SBV_SUGGEST_RANGE_MIN_TOMAN . " تا " . RX_SBV_SUGGEST_RANGE_MAX_TOMAN . ").\nمقدار فعلی: ±" . number_format(Settings::suggestRangeToman($pdo)), $show);
                return true;
            case 'bfxa_name':
                self::prompt($fromId, $datain, "🏷 نام نمایشی درگاه برای مشتریان را بفرستید (حداکثر " . Settings::DISPLAY_NAME_MAX_LENGTH . " نویسه). برای بازگشت به نام پیش‌فرض عدد 0 را بفرستید.", $show);
                return true;
            case 'bfxa_match':
                $show(self::matchView($pdo));
                return true;
            case 'bfxa_mode_r':
            case 'bfxa_mode_a':
                Settings::setMatchMode($pdo, $datain === 'bfxa_mode_a' ? Settings::MATCH_AUTO : Settings::MATCH_REVIEW);
                $show(self::matchView($pdo));
                return true;
        }
        $answer();
        return true;
    }

    private static function prompt(string $fromId, string $step, string $text, callable $show): void
    {
        \Faoxima\Telegram\Navigation\Steps::step($step, $fromId);
        $show(['text' => $text, 'keyboard' => ReceiptVerificationAdmin::rx_sbv_kb([[['text' => '❌ انصراف', 'callback_data' => 'bfxa_home']]])]);
    }

    private static function input(PDO $pdo, string $fromId, string $step, string $text, callable $show): void
    {
        if ($step === 'bfxa_topic') {
            \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
            $show(self::homeView($pdo));
            return;
        }
        $cancel = ReceiptVerificationAdmin::rx_sbv_kb([[['text' => '❌ انصراف', 'callback_data' => 'bfxa_home']]]);
        $number = (string) preg_replace('/[\s,٬،]+/u', '', ReceiptVerificationAdmin::rx_sbv_digits($text));
        $valid = ctype_digit($number) && strlen($number) <= 12;
        if ($step === 'bfxa_name') {
            $saved = $text !== '' && Settings::setDisplayName($pdo, $number === '0' ? '' : $text);
            $error = '❌ نام باید متنی و حداکثر ' . Settings::DISPLAY_NAME_MAX_LENGTH . ' نویسه باشد.';
        } elseif ($step === 'bfxa_life') {
            $saved = $valid && Settings::setLifetimeMinutes($pdo, (int) $number);
            $error = '❌ مهلت باید بین ' . Settings::LIFETIME_MIN_MINUTES . ' و ' . Settings::LIFETIME_MAX_MINUTES . ' دقیقه و بیشتر از تأخیر ارسال رسید باشد.';
        } elseif ($step === 'bfxa_delay') {
            $saved = $valid && Settings::setReceiptDelayMinutes($pdo, (int) $number);
            $error = '❌ تأخیر باید عدد صحیح و کمتر از مهلت پرداخت (' . Settings::lifetimeMinutes($pdo) . ' دقیقه) باشد.';
        } else {
            $saved = $valid && Settings::setSuggestRangeToman($pdo, (int) $number);
            $error = '❌ عدد صحیح بین ' . RX_SBV_SUGGEST_RANGE_MIN_TOMAN . ' و ' . RX_SBV_SUGGEST_RANGE_MAX_TOMAN . ' تومان وارد کنید.';
        }
        if (!$saved) {
            $show(['text' => $error, 'keyboard' => $cancel]);
            return;
        }
        \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
        $view = $step === 'bfxa_range' ? self::matchView($pdo) : self::homeView($pdo);
        $view['text'] = "✅ ذخیره شد.\n\n" . $view['text'];
        $show($view);
    }

    private static function homeView(PDO $pdo): array
    {
        $h = static function ($value): string {
            return ReceiptVerificationAdmin::rx_sbv_h($value);
        };
        $enabled = Settings::enabled($pdo);
        $auto = Settings::autoConfirm($pdo);
        $receipt = Settings::receiptEnabled($pdo);
        $queue = \Faoxima\Payments\Receipts\DepositMatching::reviewQueue($pdo, 0, 1, GatewayScope::BLUFOX);
        $text = "🦊 <b>" . $h(Settings::displayName($pdo)) . "</b>\n\n"
            . "وضعیت درگاه: " . ($enabled ? '✅ فعال' : '❌ غیرفعال') . "\n"
            . "تأیید خودکار: " . ($auto ? '✅ فعال' : '❌ غیرفعال') . "\n"
            . "⏳ مهلت پرداخت: " . Settings::lifetimeMinutes($pdo) . " دقیقه\n"
            . "📤 ارسال رسید: " . ($receipt ? '✅ فعال' : '❌ غیرفعال') . "\n"
            . "⏱ تأخیر ارسال رسید: " . Settings::receiptDelayMinutes($pdo) . " دقیقه\n"
            . "🎯 محدوده پیشنهاد: ±" . number_format(Settings::suggestRangeToman($pdo)) . " تومان\n"
            . "🧭 اختلاف مبلغ: " . (Settings::matchMode($pdo) === Settings::MATCH_AUTO ? '🤖 تأیید خودکار در محدوده' : '👁 بررسی ادمین') . "\n"
            . "📥 واریزهای نیازمند بررسی: " . (int) $queue['total'];
        $rows = [
            [['text' => $enabled ? '❌ غیرفعال‌سازی' : '✅ فعال‌سازی', 'callback_data' => $enabled ? 'bfxa_off' : 'bfxa_on']],
            [['text' => '🤖 تأیید خودکار: ' . ($auto ? '✅ فعال' : '❌ غیرفعال'), 'callback_data' => $auto ? 'bfxa_ac_off' : 'bfxa_ac_on']],
            [['text' => '⏳ مهلت پرداخت', 'callback_data' => 'bfxa_life']],
            [['text' => '📤 ارسال رسید: ' . ($receipt ? '✅ فعال' : '❌ غیرفعال'), 'callback_data' => $receipt ? 'bfxa_rc_off' : 'bfxa_rc_on']],
            [['text' => '⏱ تأخیر ارسال رسید', 'callback_data' => 'bfxa_delay']],
            [['text' => '🎯 محدوده پیشنهادها', 'callback_data' => 'bfxa_match']],
            [['text' => '📥 واریزهای تطبیق‌نیافته', 'callback_data' => 'bfxa_q_0']],
            [['text' => '🏷 نام نمایشی', 'callback_data' => 'bfxa_name']],
        ];
        $host = rtrim((string) preg_replace('#^https?://#i', '', (string) ($GLOBALS['domainhosts'] ?? '')), '/');
        if ($host !== '') {
            $rows[] = [['text' => '⚙️ اتصال و تنظیمات کامل', 'web_app' => ['url' => 'https://' . $host . '/app/blufox/index.php']]];
        }
        $rows[] = [['text' => '🔄 بروزرسانی', 'callback_data' => 'bfxa_home']];
        return ['text' => $text, 'keyboard' => ReceiptVerificationAdmin::rx_sbv_kb($rows)];
    }

    private static function matchView(PDO $pdo): array
    {
        $range = Settings::suggestRangeToman($pdo);
        $auto = Settings::matchMode($pdo) === Settings::MATCH_AUTO;
        $text = "🎯 <b>محدوده پیشنهادها و تطبیق واریز</b>\n\n"
            . "📏 محدوده فعلی: ±" . number_format($range) . " تومان\n"
            . "🧭 حالت فعلی: " . ($auto ? '🤖 تأیید خودکار در محدوده' : '👁 بررسی ادمین') . "\n\n"
            . "👁 <b>بررسی ادمین</b> (پیش‌فرض)\nواریز دقیق طبق تنظیم «تأیید خودکار» عمل می‌کند؛ واریز دارای اختلاف با فاکتورهای پیشنهادی به تاپیک گزارش مالی می‌رود.\n\n"
            . "🤖 <b>تأیید خودکار در محدوده</b>\nوقتی تأیید خودکار روشن است، واریز کارت‌به‌کارت فقط اگر دقیقاً با یک فاکتور واجد شرایط همین حساب، در محدوده مبلغ و مهلت پرداخت، جور باشد تسویه می‌شود. موارد مبهم، دیرهنگام یا نامعتبر بررسی می‌شوند.\n\n"
            . "ℹ️ این محدوده مستقل از کارمزد شناسایی و تنظیمات ForApp است.";
        $rows = [
            [['text' => '🎯 تنظیم مبلغ محدوده (±' . number_format($range) . ')', 'callback_data' => 'bfxa_range']],
            [['text' => ($auto ? '' : '✅ ') . '👁 بررسی ادمین', 'callback_data' => 'bfxa_mode_r']],
            [['text' => ($auto ? '✅ ' : '') . '🤖 تأیید خودکار', 'callback_data' => 'bfxa_mode_a']],
            [['text' => '🔙 بازگشت', 'callback_data' => 'bfxa_home']],
        ];
        return ['text' => $text, 'keyboard' => ReceiptVerificationAdmin::rx_sbv_kb($rows)];
    }
}
