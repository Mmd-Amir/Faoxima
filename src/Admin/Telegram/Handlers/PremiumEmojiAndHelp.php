<?php

namespace Faoxima\Admin\Telegram\Handlers;

/**
 * Handler stage. Inherited by value: $adminAction, $adminExecution, $backadmin, $caption, $connect, $dataget, $document, $fileid, $from_id, $keyboardadmin, $keyboardhelpadmin, $message_id, $pdo, $photo, $photoid, $rxPemPackInputStep, $setting, $text, $textbotlang, $update, $user, $video, $videoid.
 * Inherited or exported by reference: $Response, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class PremiumEmojiAndHelp
{
    public static function handle(
        &$Response,
        $adminAction,
        $adminExecution,
        $backadmin,
        $caption,
        $connect,
        $dataget,
        $document,
        $fileid,
        $from_id,
        $keyboardadmin,
        $keyboardhelpadmin,
        $message_id,
        $pdo,
        $photo,
        $photoid,
        $rxPemPackInputStep,
        $setting,
        &$stmt,
        $text,
        $textbotlang,
        $update,
        $user,
        $video,
        $videoid
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 1:
            if (!isset($update['message']) || !is_array($update['message'])) { return; }
            $rxPemPackPanel = isset($rxPemPackInputStep[1]) ? max(1, (int)$rxPemPackInputStep[1]) : 1;
            $rxPemPackBackCb = ($rxPemPackPanel > 1) ? "premium_emoji_settings_{$rxPemPackPanel}" : "premium_emoji_settings";
            $rxPemPackErrKb = json_encode([
                'inline_keyboard' => [
                    [['text' => "🔙 بازگشت به لیست", 'callback_data' => $rxPemPackBackCb]],
                ],
            ], JSON_UNESCAPED_UNICODE);
            $rxPemPackInput = trim((string)($update['message']['text'] ?? $update['message']['caption'] ?? ''));
            $rxPemPackName = method_exists(\Faoxima\Admin\Telegram\PremiumEmoji::class, 'rxPremiumEmojiPackParseLink') ? \Faoxima\Admin\Telegram\PremiumEmoji::rxPremiumEmojiPackParseLink($rxPemPackInput) : null;
            if ($rxPemPackName === null) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ لینک ارسال‌شده معتبر نیست.\n\n📌 لینک پک ایموجی را به این شکل ارسال کنید:\n<code>https://t.me/addemoji/kockrlandrandomemojipack3</code>", $rxPemPackErrKb, 'HTML');
                return;
            }
            $rxPemPackFetched = method_exists(\Faoxima\Admin\Telegram\PremiumEmoji::class, 'rxPremiumEmojiPackFetch') ? \Faoxima\Admin\Telegram\PremiumEmoji::rxPremiumEmojiPackFetch($rxPemPackName) : ['ok' => false, 'error' => "❌ خطا در دریافت اطلاعات پک."];
            if (empty($rxPemPackFetched['ok'])) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, (string)($rxPemPackFetched['error'] ?? "❌ خطا در دریافت اطلاعات پک."), $rxPemPackErrKb, 'HTML');
                return;
            }
            if (method_exists(\Faoxima\Admin\Telegram\PremiumEmoji::class, 'rxRenderPremiumEmojiPackPage')) {
                if (\Faoxima\Admin\Telegram\PremiumEmoji::rxRenderPremiumEmojiPackPage($from_id, $rxPemPackName, 1, $rxPemPackPanel, $rxPemPackFetched)) {
                    \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                }
            }
            break;
        case 2:
            $iduser = $dataget[1];
            \Faoxima\Telegram\Conversation\ConversationData::savedata("clear", "iduser", $iduser);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌 متن یا تصویر خود را ارسال نمایید", $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('sendmessagetext', $from_id);
            break;
        case 3:
            if ($photo) {
                \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "type", "photo");
                \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "photoid", $photoid);
                \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "text", $caption);
            } else {
                \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "text", $text);
                \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "type", "text");
            }
            $textb = "📌 کاربر بتواند پاسخ دهد یاخیر ؟
1 - بله  پاسخ دهد
2 - خیر پاسخ ندهد
پاسخ را به عدد ارسال کنید";
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textb, $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('sendmessagetid', $from_id);
            break;
        case 4:
            $userdata = json_decode($user['Processing_value'], true);
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $backadmin, 'HTML');
                return;
            }
            $textsendadmin = "
👤 یک پیام از طرف ادمین ارسال شده است
متن پیام:

{$userdata['text']}";
            if (intval($text) == "1") {
                $Response = json_encode([
                    'inline_keyboard' => [
                        [
                            ['text' => $textbotlang['users']['support']['answermessage'], 'callback_data' => 'Responseuser'],
                        ],
                    ]
                ]);
                if ($userdata['type'] == "photo") {
                    telegram('sendphoto', [
                        'chat_id' => $userdata['iduser'],
                        'photo' => $userdata['photoid'],
                        'caption' => $textsendadmin,
                        'reply_markup' => $Response,
                        'parse_mode' => "HTML",
                    ]);
                } else {
                    sendmessage($userdata['iduser'], $textsendadmin, $Response, 'HTML');
                }
            } else {
                if ($userdata['type'] == "photo") {
                    telegram('sendphoto', [
                        'chat_id' => $userdata['iduser'],
                        'photo' => $userdata['photoid'],
                        'caption' => $textsendadmin,
                        'parse_mode' => "HTML",
                    ]);
                } else {
                    sendmessage($userdata['iduser'], $textsendadmin, null, 'HTML');
                }
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['ManageUser']['MessageSent'], $keyboardadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 5:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['ManageUser']['GetText'], $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('getmessageforward', $from_id);
            break;
        case 6:
            \Faoxima\Telegram\Conversation\ConversationData::savedata("clear", "messageid", $message_id);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['ManageUser']['GetIDMessage'], $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('getbtnresponseforward', $from_id);
            break;
        case 7:
            $userdata = json_decode($user['Processing_value'], true);
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $backadmin, 'HTML');
                return;
            }
            forwardMessage($from_id, $userdata['messageid'], $text);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['ManageUser']['MessageSent'], $keyboardadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 8:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['users']['selectoption'], $keyboardhelpadmin, 'HTML');
            break;
        }

        return true;
    }
}
