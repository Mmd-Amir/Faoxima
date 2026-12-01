<?php

namespace Faoxima\Admin\Telegram\Handlers;

use PDO;

/**
 * Handler stage. Inherited by value: $adminAction, $adminExecution, $backadmin, $callback_query_id, $from_id, $keyboardadmin, $pdo, $textday, $user, $userslist.
 * Inherited or exported by reference: $data, $message_id, $panel, $stmt, $text.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class BroadcastQueue
{
    public static function handle(
        $adminAction,
        $adminExecution,
        $backadmin,
        $callback_query_id,
        &$data,
        $from_id,
        $keyboardadmin,
        &$message_id,
        &$panel,
        $pdo,
        &$stmt,
        &$text,
        $textday,
        $user,
        $userslist
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 1:
            $userdata = json_decode($user['Processing_value'], true);
            if (!isset($userdata['typeservice'])) {
                deletemessage($from_id, $message_id);
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ خطایی رخ داده لطفا مراحل ارسال پیام از اول انجام دهید", $keyboardadmin, 'HTML');
                return;
            }
            if ($userdata['typeservice'] == "forwardmessage") {
                \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "message", $message_id);
            } elseif ($userdata['typeservice'] == "xdaynotmessage") {
                if ($text) {
                    \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "message", $text);
                } else {
                    \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌  در بخش کاربرانی که به تعداد روز تعیین شده استفاده نکردند فقط امکان ارسال متن وجود دارد.", $backadmin, 'HTML');
                    return;
                }
            } elseif ($userdata['typeservice'] == "sendmessage") {
                if ($text) {
                    \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "message", $text);
                } else {
                    \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌  در بخش ارسال همگانی فقط امکان ارسال متن وجود دارد.", $backadmin, 'HTML');
                    return;
                }
            }
            $typesend = [
                "xdaynotmessage" => "کاربرانی که به تعداد روز تعیین شده استفاده نکردند",
                "sendmessage" => "ارسال همگانی",
                "forwardmessage" => "فوروارد همگانی",
                "unpinmessage" => "لغو پیام پین شده"
            ][$userdata['typeservice']];
            $typeservice = [
                "all" => "ارسال به همه کاربران",
                "customer" => "مشتریان",
                "nonecustomer" => "کسانی که خرید نداشتند",
            ][$userdata['typeusermessage']];
            if ($userdata['typeservice'] == "xdaynotmessage") {
                $textday = "تعداد روزی که کاربر پیام نداده است : {$userdata['daynoyuse']}";
            } else {
                $textday = "";
            }
            $textconfirm = "📌 شما در حال انجام عملیات مربوط به ارسال پیام هستید با بررسی اطلاعات زیر و تایید دکمه زیر عملیات ارسال شروع خواهد شد.
⚙️ نوع عملیات : $typesend
🎛 نوع سرویس : $typeservice
🗂 نوع کاربری : {$userdata['agent']}
$textday
";
            $startaction = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => "تایید و شروع عملیات", 'callback_data' => 'startaction'],
                    ],
                ]
            ]);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textconfirm, $startaction, 'HTML');
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "با تایید گزینه بالا فرآیند ارسال شروع خواهد شد", $keyboardadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step("home", $from_id);
            break;
        case 2:
            $userdata = json_decode($user['Processing_value'], true);
            if (!isset($userdata['typeservice'])) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ خطایی رخ داده لطفا مراحل ارسال پیام از اول انجام دهید", $keyboardadmin, 'HTML');
                return;
            }
            $agent = $userdata['agent'];
            $typeservice = $userdata['typeservice'];
            $typeusermessage = $userdata['typeusermessage'];
            $text = $userdata['message'];
            $cancelmessage = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => "لغو عملیات", 'callback_data' => 'cancel_sendmessage'],
                    ],
                ]
            ]);

            @set_time_limit(300);

            $rxStartLock = @fopen('cronbot/startaction.lock', 'c');
            if ($rxStartLock && !@flock($rxStartLock, LOCK_EX | LOCK_NB)) {
                @fclose($rxStartLock);
                if (!empty($callback_query_id)) {
                    telegram('answerCallbackQuery', [
                        'callback_query_id' => $callback_query_id,
                        'text'              => '⏳ عملیات در حال آماده‌سازی است.',
                        'show_alert'        => false,
                        'cache_time'        => 0,
                    ]);
                }
                return;
            }
            try {
            if ($typeservice == "unpinmessage") {
                $message_id = Editmessagetext($from_id, $message_id, "✅ عملیات آغاز گردید پس از پایان اطلاع رسانی خواهد شد.", $cancelmessage);
                $dataunpin = json_encode(array(
                    "id_admin" => $from_id,
                    'type' => "unpinmessage",
                    "id_message" => $message_id['result']['message_id']
                ));
                $rxBuilt = \Faoxima\Admin\Telegram\Handlers\BroadcastQueueHelpers::nm_writeBroadcastQueueFromQuery($pdo, "1=1");
                self::rx_publishOrReport($rxBuilt, $dataunpin, $from_id, $keyboardadmin);
            } elseif ($typeservice == "sendmessage") {
                $broadcastStatus = method_exists(\Faoxima\Admin\Telegram\Bootstrap\RuntimeHelpers::class, 'nm_getBroadcastStatus') ? \Faoxima\Admin\Telegram\Bootstrap\RuntimeHelpers::nm_getBroadcastStatus() : null;
                if ($broadcastStatus !== null) {
                    Editmessagetext($from_id, $message_id, \Faoxima\Admin\Telegram\Bootstrap\RuntimeHelpers::nm_buildBroadcastStatusText($broadcastStatus), \Faoxima\Admin\Telegram\Bootstrap\RuntimeHelpers::nm_buildBroadcastStatusKeyboard($broadcastStatus), 'HTML');
                    return;
                }
                $statusMessageId = $message_id;
                $rxAudience = self::rx_audienceFilter($agent, $typeusermessage, $userdata, $panel);
                Editmessagetext($from_id, $statusMessageId, "✅ عملیات آغاز گردید پس از پایان اطلاع رسانی خواهد شد.", $cancelmessage);
                $rxBuilt = self::rx_buildQueue($pdo, $rxAudience, $userslist);
                $data = json_encode(array(
                    "id_admin" => $from_id,
                    'type' => "sendmessage",
                    "id_message" => $statusMessageId,
                    "message" => $userdata['message'],
                    "pingmessage" => $userdata['typepinmessage'],
                    "pinduration" => $userdata['pinduration'] ?? 'none',
                    "btnmessage" => $userdata['btntypemessage'],
                    "status" => "queued",
                    "stats" => array(
                        "total" => max(0, (int) $rxBuilt),
                        "success" => 0,
                        "blocked" => 0,
                        "deleted" => 0,
                        "failed" => 0,
                        "chat_not_found" => 0,
                        "started_at" => time()
                    )
                ));
                $rxInfoWritten = self::rx_publishOrReport($rxBuilt, $data, $from_id, $keyboardadmin);
                $broadcastStatus = ($rxInfoWritten && method_exists(\Faoxima\Admin\Telegram\Bootstrap\RuntimeHelpers::class, 'nm_getBroadcastStatus')) ? \Faoxima\Admin\Telegram\Bootstrap\RuntimeHelpers::nm_getBroadcastStatus() : null;
                if ($broadcastStatus !== null) {
                    Editmessagetext($from_id, $statusMessageId, \Faoxima\Admin\Telegram\Bootstrap\RuntimeHelpers::nm_buildBroadcastStatusText($broadcastStatus), \Faoxima\Admin\Telegram\Bootstrap\RuntimeHelpers::nm_buildBroadcastStatusKeyboard($broadcastStatus), 'HTML');
                }
            } elseif ($typeservice == "forwardmessage") {
                $rxAudience = self::rx_audienceFilter($agent, $typeusermessage, $userdata, $panel);
                $message_id = Editmessagetext($from_id, $message_id, "✅ عملیات آغاز گردید پس از پایان اطلاع رسانی خواهد شد.", $cancelmessage);
                $data = json_encode(array(
                    "id_admin" => $from_id,
                    'type' => "forwardmessage",
                    "id_message" => $message_id['result']['message_id'],
                    "message" => $userdata['message'],
                    "pingmessage" => $userdata['typepinmessage'],
                    "pinduration" => $userdata['pinduration'] ?? 'none',
                ));
                $rxBuilt = self::rx_buildQueue($pdo, $rxAudience, $userslist);
                self::rx_publishOrReport($rxBuilt, $data, $from_id, $keyboardadmin);
            } elseif ($typeservice == "xdaynotmessage") {
                $timedaystamp = intval($userdata['daynoyuse']) * 86400;
                $timenouser = time() - $timedaystamp;
                $rxAudience = self::rx_inactiveAudienceFilter($agent, $typeusermessage, $userdata, $timenouser, $panel);
                $message_id = Editmessagetext($from_id, $message_id, "✅ عملیات آغاز گردید پس از پایان اطلاع رسانی خواهد شد.", $cancelmessage);
                $data = json_encode(array(
                    "id_admin" => $from_id,
                    'type' => "xdaynotmessage",
                    "id_message" => $message_id['result']['message_id'],
                    "message" => $userdata['message'],
                    "pingmessage" => $userdata['typepinmessage'],
                    "pinduration" => $userdata['pinduration'] ?? 'none',
                    "btnmessage" => $userdata['btntypemessage']
                ));
                $rxBuilt = self::rx_buildQueue($pdo, $rxAudience, $userslist);
                self::rx_publishOrReport($rxBuilt, $data, $from_id, $keyboardadmin);
            }
            } finally {
                if ($rxStartLock) { @flock($rxStartLock, LOCK_UN); @fclose($rxStartLock); }
            }
            break;
        }

        return true;
    }

    private static function rx_audienceFilter($agent, $typeusermessage, $userdata, &$panel): ?array
    {
        $agentSql = $agent == "all" ? "" : "u.agent = :rx_agent AND ";
        $agentParams = $agent == "all" ? [] : [':rx_agent' => (string) $agent];
        if ($typeusermessage == "all") {
            if ($agent == "all") {
                return ["u.User_Status = :rx_status", [':rx_status' => 'Active']];
            }
            return ["u.agent = :rx_agent", $agentParams];
        }
        if ($typeusermessage == "customer") {
            if ($userdata['selectpanel'] == "all") {
                return [$agentSql . "EXISTS ( SELECT 1 FROM invoice i WHERE i.id_user = u.id) AND u.User_Status = 'Active'", $agentParams];
            }
            $panel = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "code_panel", $userdata['selectpanel'], "select");
            return [$agentSql . "EXISTS ( SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.Service_location = :rx_panel) AND u.User_Status = 'Active'", $agentParams + [':rx_panel' => (string) ($panel['name_panel'] ?? '')]];
        }
        if ($typeusermessage == "nonecustomer") {
            return [$agentSql . "NOT EXISTS ( SELECT 1 FROM invoice i WHERE i.id_user = u.id) AND u.User_Status = 'Active'", $agentParams];
        }
        return null;
    }

    private static function rx_inactiveAudienceFilter($agent, $typeusermessage, $userdata, int $timenouser, &$panel): ?array
    {
        if ($agent == "all") {
            return ["u.last_message_time < " . $timenouser, []];
        }
        $timeParams = [':rx_time' => (string) $timenouser];
        if ($typeusermessage == "all") {
            return ["u.last_message_time < :rx_time", $timeParams];
        }
        $agentParams = [':rx_agent' => (string) $agent] + $timeParams;
        if ($typeusermessage == "customer") {
            if ($userdata['selectpanel'] == "all") {
                return ["u.agent = :rx_agent AND u.last_message_time < :rx_time AND EXISTS ( SELECT 1 FROM invoice i WHERE i.id_user = u.id)", $agentParams];
            }
            $panel = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "code_panel", $userdata['selectpanel'], "select");
            return ["u.agent = :rx_agent AND u.last_message_time < :rx_time AND EXISTS ( SELECT 1 FROM invoice i WHERE i.id_user = u.id AND i.Service_location = :rx_panel)", $agentParams + [':rx_panel' => (string) ($panel['name_panel'] ?? '')]];
        }
        if ($typeusermessage == "nonecustomer") {
            return ["u.agent = :rx_agent AND u.last_message_time < :rx_time AND NOT EXISTS ( SELECT 1 FROM invoice i WHERE i.id_user = u.id)", $agentParams];
        }
        return null;
    }

    private static function rx_buildQueue($pdo, ?array $audience, $legacyList): int
    {
        if ($audience === null) {
            return (int) \Faoxima\Admin\Telegram\Handlers\BroadcastQueueHelpers::nm_writeBroadcastQueueFromJson($legacyList, true);
        }
        return \Faoxima\Admin\Telegram\Handlers\BroadcastQueueHelpers::nm_writeBroadcastQueueFromQuery($pdo, $audience[0], $audience[1]);
    }

    private static function rx_publishOrReport(int $built, string $infoJson, $from_id, $keyboardadmin): bool
    {
        $buildPresent = is_file(\Faoxima\Admin\Telegram\Handlers\BroadcastQueueHelpers::nm_buildFilePath());
        if ($built >= 0 && $buildPresent && \Faoxima\Admin\Telegram\Handlers\BroadcastQueueHelpers::nm_publishBroadcastQueue($infoJson)) {
            return true;
        }
        \Faoxima\Admin\Telegram\Handlers\BroadcastQueueHelpers::nm_discardBroadcastBuild();
        if ($built < 0 || $buildPresent) {
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ خطایی رخ داده لطفا مراحل ارسال پیام از اول انجام دهید", $keyboardadmin, 'HTML');
        }
        return false;
    }
}
