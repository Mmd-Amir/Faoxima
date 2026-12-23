<?php

namespace Faoxima\Admin\Telegram\Handlers;

use Faoxima\Admin\Telegram\AgentCashbackKeyboards;
use Faoxima\Admin\Telegram\Support\SettingsFunctionsHelpers;
use Faoxima\Core\Database\Db;
use Faoxima\Payments\Gateways\Dornapal\Client;
use Faoxima\Telegram\Conversation\ConversationData;
use Faoxima\Telegram\Navigation\Steps;
use Faoxima\Telegram\Support\Replies;

final class DornapalSettings
{
    private const FIELDS = [
        'key' => ['apidornapal', '🔑 کلید پذیرنده'],
        'secret' => ['dornapal_webhook_secret', '🔐 کلید امضای وب‌هوک'],
        'name' => ['dornapal', '🏷 نام نمایشی'],
        'min' => ['minbalancedornapal', '⬇️ کف پرداخت'],
        'max' => ['maxbalancedornapal', '⬆️ سقف پرداخت'],
        'cashback' => ['chashbackdornapal', '💰 کش‌بک'],
        'guide' => ['helpdornapal', '📚 آموزش پرداخت'],
    ];

    public static function keyboard(): string
    {
        $rows = [];
        foreach (self::FIELDS as $field => [, $label]) {
            $rows[] = [['text' => $label, 'callback_data' => 'dornapal_admin:' . $field]];
        }
        $mode = Db::getPaySettingValue('dornapal_display_mode', 'chat') === 'chat' ? 'داخل ربات و مینی‌اپ' : 'صفحهٔ درناپال';
        $rows[] = [['text' => 'نمایش فاکتور: ' . $mode, 'callback_data' => 'dornapal_admin:display']];
        $rows[] = [['text' => 'بازگشت به درگاه‌ها', 'callback_data' => 'paygwprev_0']];
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }

    public static function handle(string $admin, string $callback, string $step, string $text, string $photo, string $video, $messageId, $callbackId): bool
    {
        $prefix = 'dornapal_admin:';
        if (str_starts_with($callback, $prefix)) {
            $action = substr($callback, strlen($prefix));
            if ($callbackId) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callbackId]);
            }
            if ($action === 'display') {
                $mode = Db::getPaySettingValue('dornapal_display_mode', 'chat') === 'chat' ? 'hosted' : 'chat';
                Db::update('PaySetting', 'ValuePay', $mode, 'NamePay', 'dornapal_display_mode');
                $action = 'menu';
            }
            if ($action === 'menu') {
                Steps::step('home', $admin);
                $url = htmlspecialchars(Client::publicUrl(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $status = Client::isReady() ? 'فعال و آمادهٔ پرداخت' : 'غیرفعال یا ناقص';
                Replies::nm_adminInstantReply($admin, "💳 <b>درناپال</b>\nوضعیت: {$status}\nاین آدرس را در تنظیم وب‌هوک درناپال ثبت کنید:\n<code>{$url}</code>", self::keyboard(), 'HTML');
            } elseif (isset(self::FIELDS[$action])) {
                [$key, $label] = self::FIELDS[$action];
                $prompt = match ($action) {
                    'guide' => 'متن، عکس یا ویدئوی آموزش را بفرستید. عدد ۲ نمایش آموزش را غیرفعال می‌کند.',
                    'min', 'max' => 'مبلغ را به تومان بفرستید.',
                    'cashback' => 'درصد کش‌بک را بین صفر و ۱۰۰ بفرستید.',
                    'key', 'secret' => $label . ' را از پنل درناپال بفرستید. وضعیت فعلی: ' .
                        (in_array((string) Db::getPaySettingValue($key, ''), ['', '0'], true) ? 'ثبت نشده' : '••••••••'),
                    default => 'عنوان دکمهٔ پرداخت درناپال را بفرستید.',
                };
                Steps::step('dornapal_setting_' . $action, $admin);
                Replies::nm_adminInstantReply($admin, $prompt, self::inputKeyboard(), 'HTML');
            }
            return true;
        }

        $stepPrefix = 'dornapal_setting_';
        if ($callback !== '' || !str_starts_with($step, $stepPrefix)) {
            return false;
        }
        $action = substr($step, strlen($stepPrefix));
        if (!isset(self::FIELDS[$action])) {
            return false;
        }
        [$key] = self::FIELDS[$action];
        $value = trim($text);
        if ($action === 'guide') {
            $value = match (true) {
                in_array($value, ['2', '۲'], true) => '2',
                $photo !== '' => json_encode(['type' => 'photo', 'photoid' => $photo], JSON_UNESCAPED_UNICODE),
                $video !== '' => json_encode(['type' => 'video', 'videoid' => $video], JSON_UNESCAPED_UNICODE),
                $value !== '' => json_encode(['type' => 'text', 'text' => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')], JSON_UNESCAPED_UNICODE),
                default => '',
            };
        }
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        [$minimum, $maximum] = Client::limits();
        $valid = match ($action) {
            'key', 'secret' => strlen($value) <= 255 && $value !== '0' && preg_match('/\A[\x21-\x7e]+\z/D', $value),
            'min' => $integer !== false && $integer >= Client::MIN_TOMAN && $integer <= $maximum,
            'max' => $integer !== false && $integer >= $minimum && $integer <= Client::MAX_TOMAN,
            'cashback' => $integer !== false && $integer >= 0 && $integer <= 100,
            'name' => $value !== '' && mb_strlen($value) <= 64,
            default => is_string($value) && $value !== '',
        };
        if (!$valid) {
            Replies::nm_adminInstantReply($admin, 'مقدار واردشده معتبر نیست.', self::inputKeyboard(), 'HTML');
            return true;
        }
        if ($action === 'cashback') {
            ConversationData::savedata('clear', 'cashback_percent', (string) $integer);
            ConversationData::savedata('save', 'cashback_key', $key);
            ConversationData::savedata('save', 'cashback_menu', 'dornapal');
            Steps::step('getcashtarget', $admin);
            Replies::nm_adminInstantReply($admin, 'جامعهٔ هدف کش‌بک را انتخاب کنید.', AgentCashbackKeyboards::rx_cashbackTargetKeyboard(), 'HTML');
            return true;
        }
        if ($action === 'name') {
            SettingsFunctionsHelpers::rxAdminSaveGatewayLabel($admin, $value, $key, self::keyboard());
            return true;
        }
        Db::update('PaySetting', 'ValuePay', $value, 'NamePay', $key);
        if (in_array($action, ['key', 'secret'], true)) {
            if ($messageId) {
                deletemessage($admin, $messageId);
            }
            Db::update('PaySetting', 'ValuePay', '0', 'NamePay', 'dornapal_retry_after');
        }
        Steps::step('home', $admin);
        Replies::nm_adminInstantReply($admin, '✅ تنظیم درناپال ذخیره شد.', self::keyboard(), 'HTML');
        return true;
    }

    private static function inputKeyboard(): string
    {
        return json_encode(['inline_keyboard' => [[['text' => 'بازگشت به تنظیمات درناپال', 'callback_data' => 'dornapal_admin:menu']]]], JSON_UNESCAPED_UNICODE);
    }
}
