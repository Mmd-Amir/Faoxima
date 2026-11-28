<?php

namespace Faoxima\Admin\Telegram\Handlers;

use PDO;
use Throwable;

/**
 * Handler stage. Inherited by value: $adminAction, $adminExecution, $backadmin, $callback_query_id, $change_product, $cmDel, $connect, $dataget, $from_id, $json_list_marzban_panel, $list_marzban_panel_edit_product, $message_id, $name_product, $paymentreports, $pdo, $setting, $shopkeyboard, $text, $textbotlang, $update, $user, $username.
 * Inherited or exported by reference: $Response, $id_product, $info_product, $json_list_product_list_admin, $location, $panel, $product, $row, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ManualInventoryAndProducts
{
    public static function handle(
        &$Response,
        $adminAction,
        $adminExecution,
        $backadmin,
        $callback_query_id,
        $change_product,
        $cmDel,
        $connect,
        $dataget,
        $from_id,
        &$id_product,
        &$info_product,
        $json_list_marzban_panel,
        &$json_list_product_list_admin,
        $list_marzban_panel_edit_product,
        &$location,
        $message_id,
        $name_product,
        &$panel,
        $paymentreports,
        $pdo,
        &$product,
        &$row,
        $setting,
        $shopkeyboard,
        &$stmt,
        $text,
        $textbotlang,
        $update,
        $user,
        $username
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 1:
            $cmdOrderId = $cmDel[1];
            $cmdRow = \Faoxima\Core\Database\Db::select("Payment_report", "*", "id_order", $cmdOrderId, "select");
            if (!$cmdRow) {
                telegram('answerCallbackQuery', [
                    'callback_query_id' => $callback_query_id,
                    'text' => 'تراکنش یافت نشد یا قبلاً حذف شده',
                    'show_alert' => true,
                    'cache_time' => 5,
                ]);
                return;
            }
            if (($cmdRow['payment_Status'] ?? '') === 'paid') {
                telegram('answerCallbackQuery', [
                    'callback_query_id' => $callback_query_id,
                    'text' => 'این تراکنش قبلاً تایید شده — قابل حذف نیست.',
                    'show_alert' => true,
                    'cache_time' => 0,
                ]);
                return;
            }
            $cmdUserId = (string) ($cmdRow['id_user'] ?? '');
            try {
                $cmdDel = $pdo->prepare("DELETE FROM Payment_report WHERE id_order = :o");
                $cmdDel->execute([':o' => $cmdOrderId]);
            } catch (Throwable $e) {
                telegram('answerCallbackQuery', [
                    'callback_query_id' => $callback_query_id,
                    'text' => 'خطا در حذف. لاگ را بررسی کنید.',
                    'show_alert' => true,
                    'cache_time' => 0,
                ]);
                error_log('[cmdelete] failed: ' . $e->getMessage());
                return;
            }
            if ($cmdUserId !== '' && function_exists('sendmessage')) {
                @sendmessage(
                    $cmdUserId,
                    "🗑️ <b>درخواست بررسی دستی شما لغو و حذف شد</b>\n\n"
                    . "🛒 کد فاکتور: <code>" . htmlspecialchars($cmdOrderId) . "</code>\n\n"
                    . "اگر سوال دارید، با پشتیبانی در ارتباط باشید.",
                    null,
                    'HTML'
                );
            }
            telegram('answerCallbackQuery', [
                'callback_query_id' => $callback_query_id,
                'text' => '✅ حذف شد',
                'cache_time' => 0,
            ]);
            if (!empty($message_id) && function_exists('Editmessagetext')) {
                $cmdOriginal = (string) ($update['callback_query']['message']['text'] ?? '');
                $cmdDoneNote = "\n\n━━━━━━━━━━━━\n🗑️ <b>لغو و حذف شده</b>\n"
                    . "👨‍💼 توسط ادمین: <code>" . htmlspecialchars((string) $from_id) . "</code>\n"
                    . "⏰ " . date('Y/m/d H:i:s');
                @Editmessagetext($from_id, $message_id, $cmdOriginal . $cmdDoneNote, null);
            }
            if (strlen($setting['Channel_Report'] ?? '') > 0 && (string) $setting['Channel_Report'] !== (string) $from_id) {
                @telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $paymentreports,
                    'text' => "🗑️ <b>بررسی دستی پرداخت کریپتو لغو و حذف شد</b>\n\n"
                        . "🛒 کد پیگیری: <code>" . htmlspecialchars($cmdOrderId) . "</code>\n"
                        . "👤 کاربر: <code>" . htmlspecialchars($cmdUserId) . "</code>\n"
                        . "👨‍💼 ادمین: <code>{$from_id}</code> (@{$username})",
                    'parse_mode' => 'HTML',
                ]);
            }
            break;
        case 2:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['Product']['Rmove_location'], $json_list_marzban_panel, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('selectloc', $from_id);
            break;
        case 3:
            $panelResolved = method_exists(\Faoxima\Telegram\Support\AdminInput::class, 'rx_resolvePanelFromInput') ? \Faoxima\Telegram\Support\AdminInput::rx_resolvePanelFromInput($text, $pdo) : null;
            $locValue = is_array($panelResolved) && !empty($panelResolved['name_panel']) ? $panelResolved['name_panel'] : $text;
            $stmt = $pdo->prepare("SELECT name_product FROM product WHERE FIND_IN_SET(?, Location) > 0 OR Location = '/all' ORDER BY id ASC");
            $stmt->execute([$locValue]);
            $productNames = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (!$productNames) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ محصولی برای این پنل یافت نشد.", $shopkeyboard, 'HTML');
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                break;
            }
            $removeKeyboard = ['keyboard' => [], 'resize_keyboard' => true];
            foreach ($productNames as $productName) {
                $removeKeyboard['keyboard'][] = [['text' => (string) $productName]];
            }
            $removeKeyboard['keyboard'][] = [['text' => $textbotlang['Admin']['backadmin']]];
            $json_list_product_list_admin = json_encode($removeKeyboard, JSON_UNESCAPED_UNICODE);
            \Faoxima\Core\Database\Db::update("user", "Processing_value", $locValue, "id", $from_id);
            \Faoxima\Telegram\Navigation\Steps::step('remove-product', $from_id);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['Product']['selectRemoveProduct'], $json_list_product_list_admin, 'HTML');
            break;
        case 4:
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM product WHERE name_product = ? AND (FIND_IN_SET(?, Location) > 0 OR Location = '/all')");
            $stmt->execute([$text, $user['Processing_value']]);
            if ((int) $stmt->fetchColumn() === 0) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['users']['sell']['error-product'], null, 'HTML');
                return;
            }
            $stmt = $pdo->prepare("DELETE FROM product WHERE name_product = ? AND (FIND_IN_SET(?, Location) > 0 OR Location = '/all')");
            $stmt->execute([$text, $user['Processing_value']]);
            \Faoxima\Orders\Catalog\ProductCatalog::bustCaches(['product']);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['Product']['RemoveedProduct'], $shopkeyboard, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        }

        return true;
    }
}
