<?php

namespace Faoxima\Admin\Telegram\Handlers;

/**
 * Handler stage. Inherited by value: $adminAction, $adminChannelMenu, $adminExecution, $backadmin, $from_id, $json_list_marzban_panel, $keyboard_shop_manage, $keyboardadmin, $keyboardtimereset, $name_product, $pdo, $setting, $shopkeyboard, $textbotlang.
 * Inherited or exported by reference: $panel, $text, $user.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ReportRouting
{
    public static function handle(
        $adminAction,
        $adminChannelMenu,
        $adminExecution,
        $backadmin,
        $from_id,
        $json_list_marzban_panel,
        $keyboard_shop_manage,
        $keyboardadmin,
        $keyboardtimereset,
        $name_product,
        &$panel,
        $pdo,
        $setting,
        $shopkeyboard,
        &$text,
        $textbotlang,
        &$user
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 1:
            $textreports = "📣 تنظیم گروه گزارشات ربات

در این بخش می‌توانید آیدی عددی گروه موردنظر را برای ارسال اعلان‌ها و گزارشات ربات ثبت نمایید.

آموزش تنظیم گروه:
1 ـ ابتدا یک گروه جدید ایجاد کنید یا گروه موردنظر خود را انتخاب نمایید.
2 ـ از تنظیمات گروه، قابلیت تاپیک را فعال کنید.
3 ـ ربات خود را به گروه اضافه کرده و دسترسی مدیریت موردنیاز را به آن بدهید.
4 ـ سپس داخل همان گروه، یکی از عبارت‌های «آیدی» یا «ایدی» را ارسال کنید.
5 ـ ربات، آیدی عددی گروه را برای شما نمایش می‌دهد. آیدی نمایش‌داده‌شده را کپی کرده و در این بخش برای ربات ارسال نمایید.

⚠️ توجه داشته باشید که قبل از درخواست آیدی، تاپیک گروه باید فعال شده باشد.

آیدی عددی فعلی شما: {$setting['Channel_Report']}";
            \Faoxima\Telegram\Navigation\Steps::step('addchannelid', $from_id);
            if (isset($user) && is_array($user)) {
                $user['step'] = 'addchannelid';
            }
            if (method_exists(\Faoxima\Telegram\Navigation\NavParents::class, 'rxNavSetState')) {
                \Faoxima\Telegram\Navigation\NavParents::rxNavSetState($from_id, 'addchannelid');
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textreports, $backadmin, 'HTML');
            break;
        case 2:
            $text = trim((string) $text);
            if (!preg_match('/^-\d+$/', $text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ آیدی گروه معتبر نیست\n\nلطفاً آیدی عددی نمایش‌داده‌شده توسط ربات در گروه را بدون تغییر ارسال نمایید.", null, 'HTML');
                return;
            }
            $outputcheck = sendmessage($text, $textbotlang['Admin']['Channel']['TestChannel'], null, 'HTML');
            if (empty($outputcheck['ok'])) {
                $errorDescription = 'نامشخص';
                if (is_array($outputcheck) && isset($outputcheck['description'])) {
                    $errorDescription = $outputcheck['description'];
                } elseif (is_string($outputcheck) && $outputcheck !== '') {
                    $errorDescription = $outputcheck;
                }
                $texterror = "❌ اتصال به گروه با موفقیت انجام نشد

خطای دریافتی :  {$errorDescription}";
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $texterror, null, 'HTML');
                return;
            }
            if ($outputcheck['result']['chat']['is_forum'] == false) {
                $texterror = "❌ گروه انتخاب شده درحالت انجمن نیست ابتدا قابلیت تاپیک گروه را روشن کرده سپس آیدی عددی گروه را مجددا تنظیم نمایید";
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $texterror, null, 'HTML');
                return;
            }
            @ignore_user_abort(true);
            @set_time_limit(120);
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "⏳ در حال ساخت تاپیک‌های گزارش... این کار تا حدود یک دقیقه ممکن است طول بکشد، لطفاً صبر کنید.", null, 'HTML');
            $reportTopics = [
                'buyreport'     => "🛍 گزارش های خرید",
                'otherservice'  => "📌 گزارش خرید خدمات",
                'reporttest'    => "🔑 گزارش اکانت تست",
                'otherreport'   => "⚙️ سایر گزارشات",
                'errorreport'   => "❌ گزارش خطا ها",
                'paymentreport' => "💰 گزارش مالی",
                'receiptreport' => "🧾 گزارش رسید",
                'backupfile'    => "🤖 بکاپ ربات نماینده",
            ];

            $extraReportKeys = ['porsantreport', 'reportnight', 'reportcron'];

            foreach ($reportTopics as $reportKey => $reportName) {
                \Faoxima\Core\Database\Db::update("topicid", "idreport", "0", "report", $reportKey);
            }
            foreach ($extraReportKeys as $extraKey) {
                \Faoxima\Core\Database\Db::update("topicid", "idreport", "0", "report", $extraKey);
            }
            \Faoxima\Core\Database\Db::update("setting", "Channel_Report", $text);

            $createdCount = 0;
            foreach ($reportTopics as $reportKey => $reportName) {
                $topicResult = null;
                for ($try = 1; $try <= 3; $try++) {
                    $topicResult = telegram('createForumTopic', [
                        'chat_id' => $text,
                        'name' => $reportName
                    ]);
                    if (!empty($topicResult['ok'])) {
                        break;
                    }
                    $retryAfter = isset($topicResult['parameters']['retry_after']) ? (int)$topicResult['parameters']['retry_after'] : 2;
                    if ($retryAfter < 1) $retryAfter = 1;
                    if ($retryAfter > 10) $retryAfter = 10;
                    sleep($retryAfter);
                }
                if (!empty($topicResult['ok']) && isset($topicResult['result']['message_thread_id'])) {
                    \Faoxima\Core\Database\Db::update("topicid", "idreport", $topicResult['result']['message_thread_id'], "report", $reportKey);
                    $createdCount++;
                    usleep(400000);
                }
            }

            $totalTopics = count($reportTopics);
            if ($createdCount >= $totalTopics) {
                if (method_exists(\Faoxima\Core\Cron\Crontab::class, 'rxEnsureCronRegistered')) {
                    \Faoxima\Core\Cron\Crontab::rxEnsureCronRegistered('report_group_success');
                }
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['Channel']['SetChannelReport'], $adminChannelMenu ?? $keyboardadmin, 'HTML');
                \Faoxima\Telegram\Navigation\Steps::step('channelhub', $from_id);
                if (isset($user) && is_array($user)) {
                    $user['step'] = 'channelhub';
                }
                if (method_exists(\Faoxima\Telegram\Navigation\NavParents::class, 'rxNavSetState')) {
                    \Faoxima\Telegram\Navigation\NavParents::rxNavSetState($from_id, 'channelhub');
                }
            } elseif ($createdCount == 0) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ هیچ تاپیکی ساخته نشد. مطمئن شوید ربات در گروه ادمین است و دسترسی «مدیریت تاپیک‌ها» (Manage Topics) دارد، سپس دوباره تلاش کنید.", null, 'HTML');
            } else {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "⚠️ ساخت تاپیک‌ها کامل نشد ({$createdCount} از {$totalTopics} ساخته شد). علت معمولاً کندی یا محدودیت موقت تلگرام است. چند لحظه صبر کنید و دوباره همین گزینه («📣 گزارشات ربات») را بزنید.", null, 'HTML');
            }
            break;
        case 3:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['users']['selectoption'], $shopkeyboard, 'HTML');
            break;
        case 4:
            \Faoxima\Admin\Telegram\ProductWizard::handleTextInput($from_id, $text, $user);
            break;
        case 5:
            \Faoxima\Admin\Telegram\ProductWizard::recoverLegacyStep($from_id, $user);
            break;
        }

        return true;
    }
}
