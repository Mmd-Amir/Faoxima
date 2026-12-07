<?php

namespace Faoxima\Admin\Telegram\Handlers;

/**
 * Handler stage. Inherited by value: $CartManage, $adminAction, $adminExecution, $admin_ids, $adminrulecheck, $backadmin, $callback_query_id, $datain, $from_id, $keyboardadmin, $message_id, $pdo, $photo, $photoid, $setting, $setting_panel, $text, $textbotlang, $update, $video, $videoid.
 * Inherited or exported by reference: $user.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class WorkerSettingsAndCatalogControls
{
    public static function handle(
        $CartManage,
        $adminAction,
        $adminExecution,
        $admin_ids,
        $adminrulecheck,
        $backadmin,
        $callback_query_id,
        $datain,
        $from_id,
        $keyboardadmin,
        $message_id,
        $pdo,
        $photo,
        $photoid,
        $setting,
        $setting_panel,
        $text,
        $textbotlang,
        $update,
        &$user,
        $video,
        $videoid
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 1:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['cronjob']['setdayremove'] . $setting['removedayc'] . "روز", $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step("getdaycron", $from_id);
            break;
        case 2:
            if (!isset($update['message']) && empty($text)) { return; }
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $backadmin, 'HTML');
                return;
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['cronjob']['changeddata'], $setting_panel, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step("home", $from_id);
            \Faoxima\Core\Database\Db::update("setting", "removedayc", $text);
            break;
        case 16:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "برای تمامی کاربران غیرفعال گردید یا کاربران جدید؟
    کاربران جدید 0
    همه کاربران 1
    2 کاربران بجز نمایندگان", null, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('showcardallusers', $from_id);
            break;
        case 17:
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['agent']['invalidvlue'], $backadmin, 'HTML');
                return;
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['SettingnowPayment']['disableshowcardstatus'], null, 'HTML');
            if (intval($text) == "1") {
                \Faoxima\Core\Database\Db::update("user", "cardpayment", "0");
                \Faoxima\Core\Database\Db::update("setting", "showcard", "0");
            } elseif (intval($text) == 2) {
                \Faoxima\Core\Database\Db::update("user", "cardpayment", "0", "agent", "f");
                \Faoxima\Core\Database\Db::update("setting", "showcard", "0");
            } else {
                \Faoxima\Core\Database\Db::update("setting", "showcard", "0");
            }
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            if (isset($CartManage)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['Back-menu'] ?? 'بازگشت', $CartManage, 'HTML');
            }
            break;
        case 18:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['SettingnowPayment']['activeshowcardstatus'], null, 'HTML');
            \Faoxima\Core\Database\Db::update("user", "cardpayment", "1");
            \Faoxima\Core\Database\Db::update("setting", "showcard", "1");
            break;
        case 19:
            $rxReservationAnswer = function ($message = '', $alert = false) use ($callback_query_id) {
                if (!empty($callback_query_id)) {
                    telegram('answerCallbackQuery', array_filter([
                        'callback_query_id' => $callback_query_id,
                        'text' => $message !== '' ? strip_tags($message) : null,
                        'show_alert' => $alert ?: null,
                    ], function ($value) {
                        return $value !== null;
                    }));
                }
            };
            if (!in_array($from_id, $admin_ids) || ($adminrulecheck['rule'] ?? '') != "administrator") {
                $rxReservationAnswer('⛔️', true);
                return;
            }
            $rxReservationParsed = \Faoxima\Services\Renewal\Reservations::rxReservationAdminParse($datain);
            $rxReservationPanel = is_array($rxReservationParsed) ? \Faoxima\Core\Database\Db::select("marzban_panel", "*", "code_panel", $rxReservationParsed['code'], "select") : false;
            if (!is_array($rxReservationParsed) || !is_array($rxReservationPanel) || ($rxReservationPanel['type'] ?? '') === 'Manualsale') {
                $rxReservationAnswer(\Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_outdated'), true);
                return;
            }
            $rxReservationState = $rxReservationParsed['state'];
            $rxReservationAction = $rxReservationParsed['action'];
            if ($rxReservationAction === 'p') {
                $rxReservationState['selected'] = true;
            } elseif (empty($rxReservationState['selected']) && !in_array($rxReservationAction, ['x', 'b'], true)) {
                $rxReservationAnswer(\Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_outdated'), true);
                return;
            }
            if ($rxReservationAction === 'x') {
                $rxReservationAnswer();
                return;
            }
            if ($rxReservationAction === 'b') {
                $rxReservationAnswer(\Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_cancelled'));
                Editmessagetext($from_id, $message_id, \Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_cancelled'), json_encode(['inline_keyboard' => []]));
                \Faoxima\Core\Database\Db::update("user", "Processing_value", $rxReservationPanel['name_panel'], "id", $from_id);
                \Faoxima\Telegram\Navigation\Steps::step('PanelMenu', $from_id);
                \Faoxima\Services\Panels\PanelSetup::outtypepanel($rxReservationPanel['type'], $textbotlang['Admin']['Back-menu']);
                return;
            }
            $rxReservationDateOn = (((int) $rxReservationState['mask'] >> 2) & 1) === 1;
            if ($rxReservationAction === 'e' || ($rxReservationAction === 'c' && $rxReservationParsed['arg'] === 2 && !$rxReservationDateOn)) {
                $rxReservationAnswer();
                $rxReservationState['mask'] = ((int) $rxReservationState['mask'] | 4) & 7;
                \Faoxima\Core\Database\Db::update("user", "Processing_value", $rxReservationPanel['name_panel'], "id", $from_id);
                \Faoxima\Telegram\Navigation\Steps::step(\Faoxima\Services\Renewal\Reservations::rxReservationAdminStepEncode((string) $rxReservationPanel['code_panel'], $rxReservationState), $from_id);
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, \Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_date_prompt', ['tz' => date_default_timezone_get()]), $backadmin ?? null, 'HTML');
                return;
            }
            if ($rxReservationAction === 's') {
                $rxReservationError = \Faoxima\Services\Renewal\Reservations::rxReservationAdminValidate($rxReservationState, time());
                if ($rxReservationError !== null) {
                    $rxReservationAnswer($rxReservationError, true);
                    $rxReservationAdminView = \Faoxima\Services\Renewal\Reservations::rxReservationAdminView($rxReservationPanel, $rxReservationState, $rxReservationError);
                    Editmessagetext($from_id, $message_id, $rxReservationAdminView['text'], $rxReservationAdminView['keyboard'], 'HTML');
                    return;
                }
                \Faoxima\Services\Renewal\ReservationStore::ensureSchema($pdo);
                \Faoxima\Core\Database\Db::update("marzban_panel", "reservation_settings", \Faoxima\Services\Renewal\ReservationCriteria::reservationSettingsJson(\Faoxima\Services\Renewal\Reservations::rxReservationAdminSettingsFromState($rxReservationState)), "code_panel", $rxReservationPanel['code_panel']);
                \Faoxima\Core\Database\Db::update("marzban_panel", "Methodextend", 'رزرو اشتراک', "code_panel", $rxReservationPanel['code_panel']);
                $rxReservationAnswer(\Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_saved'));
                Editmessagetext($from_id, $message_id, \Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_saved') . "\n" . \Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_summary', ['text' => \Faoxima\Services\Renewal\Reservations::rxReservationActivationText(\Faoxima\Services\Renewal\Reservations::rxReservationAdminSettingsFromState($rxReservationState)['conditions'], $rxReservationState['at'])]), json_encode(['inline_keyboard' => []]));
                \Faoxima\Core\Database\Db::update("user", "Processing_value", $rxReservationPanel['name_panel'], "id", $from_id);
                \Faoxima\Telegram\Navigation\Steps::step('PanelMenu', $from_id);
                \Faoxima\Services\Panels\PanelSetup::outtypepanel($rxReservationPanel['type'], $textbotlang['Admin']['Algortimeextend']['SaveData']);
                return;
            }
            $rxReservationState = \Faoxima\Services\Renewal\Reservations::rxReservationAdminApply($rxReservationState, $rxReservationAction, $rxReservationParsed['arg']);
            $rxReservationAnswer();
            $rxReservationAdminView = \Faoxima\Services\Renewal\Reservations::rxReservationAdminView($rxReservationPanel, $rxReservationState);
            Editmessagetext($from_id, $message_id, $rxReservationAdminView['text'], $rxReservationAdminView['keyboard'], 'HTML');
            break;
        case 20:
            if (!isset($update['message']) && empty($text)) { return; }
            $rxReservationDraft = \Faoxima\Services\Renewal\Reservations::rxReservationAdminStepDecode((string) $user['step']);
            $rxReservationPanel = is_array($rxReservationDraft) ? \Faoxima\Core\Database\Db::select("marzban_panel", "*", "code_panel", $rxReservationDraft['code'], "select") : false;
            if (!in_array($from_id, $admin_ids) || ($adminrulecheck['rule'] ?? '') != "administrator" || !is_array($rxReservationDraft) || !is_array($rxReservationPanel)) {
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, \Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_outdated'), $keyboardadmin ?? null, 'HTML');
                return;
            }
            $rxReservationAt = \Faoxima\Services\Renewal\ReservationCriteria::reservationParseDate($text, time());
            if ($rxReservationAt === null) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, \Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_date_invalid'), null, 'HTML');
                return;
            }
            $rxReservationState = $rxReservationDraft['state'];
            $rxReservationState['selected'] = true;
            $rxReservationState['mask'] = ((int) $rxReservationState['mask'] | 4) & 7;
            $rxReservationState['at'] = $rxReservationAt;
            \Faoxima\Telegram\Navigation\Steps::step('PanelMenu', $from_id);
            $rxReservationAdminView = \Faoxima\Services\Renewal\Reservations::rxReservationAdminView($rxReservationPanel, $rxReservationState, \Faoxima\Services\Renewal\RenewalText::rxRenewalText('admin_date_saved', ['date' => \Faoxima\Services\Renewal\RenewalText::rxRenewalFormatExpire($rxReservationAt)]));
            sendmessage($from_id, $rxReservationAdminView['text'], $rxReservationAdminView['keyboard'], 'HTML');
            break;
        }

        return true;
    }
}
