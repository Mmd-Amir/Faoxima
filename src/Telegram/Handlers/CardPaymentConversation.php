<?php

namespace Faoxima\Telegram\Handlers;

/**
 * Handler stage. Inherited by value: $_rx_payrcpt_styles, $admin_ids, $backuser, $callback_query_id, $connect, $dataget, $datain, $datatextbot, $from_id, $keyboard, $message_id, $pdo, $photo, $photoid, $sendresidcart, $setting, $telegramRoute, $text, $textcart, $update, $user.
 * Inherited or exported by reference: $data, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class CardPaymentConversation
{
    public static function handle(
        $_rx_payrcpt_styles,
        $admin_ids,
        $backuser,
        $callback_query_id,
        $connect,
        &$data,
        $dataget,
        $datain,
        $datatextbot,
        $from_id,
        $keyboard,
        $message_id,
        $pdo,
        $photo,
        $photoid,
        $sendresidcart,
        $setting,
        &$stmt,
        $telegramRoute,
        $text,
        $textcart,
        $update,
        $user
    ) {
        switch ($telegramRoute) {
        case 'card_start':
            $timefivemin = time() - 120;
            $timefivemin = date('Y/m/d H:i:s', intval($timefivemin));
            $sql = "SELECT * FROM Payment_report WHERE id_user = :u AND Payment_Method = 'cart to cart' AND at_updated > :t AND COALESCE(payment_Status, '') NOT IN ('cancelled', 'expire')";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':u' => (string) $from_id, ':t' => $timefivemin]);
            $paymentcount = $stmt->rowCount();
            if ($paymentcount != 0 and !in_array($from_id, $admin_ids)) {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_card_receipt_rate_limited'), null, 'HTML');
                return;
            }
            $payemntcheck = \Faoxima\Core\Database\Db::select("Payment_report", "*", "id_order", $dataget[1], "select", ['cache' => false]);
            if (!is_array($payemntcheck) || (string) ($payemntcheck['id_user'] ?? '') !== (string) $from_id) {
                sendmessage($from_id, \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_errors_data_fetch_restart', '❌ خطایی در هنگام دریافت اطلاعات رخ داده است لطفا مراحل را از اول انجام دهید'), null, 'HTML');
                return;
            }
            if ($payemntcheck['payment_Status'] == "paid") {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_already_confirmed'), null, 'HTML');
                return;
            }
            if ($payemntcheck['payment_Status'] == "expire" || $payemntcheck['payment_Status'] == "cancelled") {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_expired_no_receipt'), null, 'HTML');
                return;
            }
            $_cc_invoice = \Faoxima\Payments\Receipts\CardInvoiceState::find($pdo, $from_id, (string) $payemntcheck['id_order']);
            if ($_cc_invoice !== null && in_array($_cc_invoice['state'], [\Faoxima\Payments\Receipts\CardInvoiceState::SUBMITTED, \Faoxima\Payments\Receipts\CardInvoiceState::UPLOADING], true)) {
                telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'cache_time' => 0]);
                \Faoxima\Telegram\Support\CardInvoiceNotice::show($from_id, 0, $_cc_invoice);
                return;
            }
            if (is_callable([\Faoxima\Payments\Receipts\ReceiptOrders::class, 'receiptGate'])) {
                $_sbv_gate = \Faoxima\Payments\Receipts\ReceiptOrders::receiptGate($pdo, (string) $payemntcheck['id_order']);
                if (empty($_sbv_gate['ok'])) {
                    $_sbv_alert = telegram('answerCallbackQuery', [
                        'callback_query_id' => $callback_query_id,
                        'text' => $_sbv_gate['message'],
                        'show_alert' => true,
                        'cache_time' => 0,
                    ]);
                    if (!is_array($_sbv_alert) || empty($_sbv_alert['ok'])) {
                        sendmessage($from_id, $_sbv_gate['message'], null, 'HTML');
                    }
                    return;
                }
            }
            deletemessage($from_id, $message_id);
            sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_card_ask_receipt_image'), $backuser, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('cart_to_cart_user', $from_id);
            \Faoxima\Core\Database\Db::update("user", "Processing_value", $dataget[1], "id", $from_id);
            break;
        case 'card_select':
            if (!isset($update['callback_query'])) { return; }
            $orderId = (string)($user['Processing_value'] ?? '');
            if ($orderId === '' || $orderId === '0') {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_internal_error_restart'), $keyboard, 'HTML');
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                return;
            }
            if (!self::stillOpen($pdo, $from_id, $orderId)) {
                return;
            }
            if ($datain === 'cv_new') {
                \Faoxima\Telegram\Navigation\Steps::step('card_photo_step', $from_id);
                deletemessage($from_id, $message_id);
                sendmessage($from_id, $datatextbot['dyn_wallet_card_auth_active_notice'] ?? "⚠️ احراز هویت کارت به کارت فعال است

📸 لطفا تصویر کارت فیزیکی خود را که قصد واریز با آن را دارید، ارسال کنید.

🔘 نکته مهم: برای تایید تراکنش، الزامی است که ۴ رقم آخر شماره کارت و نام شما در تصویر کاملاً واضح و خوانا باشد. (سایر اطلاعات را می‌توانید بپوشانید).", (method_exists(\Faoxima\Payments\Receipts\ReceiptRuntime::class, 'rx_sbv_cancel_keyboard') && \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_cancel_keyboard((string) $orderId) !== null) ? \Faoxima\Payments\Receipts\ReceiptRuntime::rx_sbv_cancel_keyboard((string) $orderId) : $backuser, 'HTML');
                return;
            }
            if (preg_match('/^cv_use_(\d{4})$/', $datain, $_cv_m)) {
                $_cv_last4 = $_cv_m[1];
                $_cv_check = $connect->prepare("SELECT id FROM verified_cards WHERE user_id = ? AND last4 = ? LIMIT 1");
                $_cv_check->bind_param("ss", $from_id, $_cv_last4);
                $_cv_check->execute();
                $_cv_check_res = $_cv_check->get_result();
                if ($_cv_check_res->num_rows === 0) {
                    sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_card_invalid_selection'), null, 'HTML');
                    $_cv_check->close();
                    return;
                }
                $_cv_check->close();
                \Faoxima\Core\Database\Db::update("Payment_report", "card_last4", $_cv_last4, "id_order", $orderId);
                deletemessage($from_id, $message_id);
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);

                $_cv_note = "<blockquote>ℹ️ کاربر <code>{$from_id}</code> از کارت تاییدشده **** **** **** {$_cv_last4} استفاده کرده است.</blockquote>\n<blockquote>🛒 کد پیگیری: {$orderId}</blockquote>\nلطفاً ۴ رقم آخر رسید را بررسی کنید.";
                $_cv_receipt_route = \Faoxima\Services\Delivery\ServiceDelivery::rxReceiptDeliveryRoute('paymentreport');
                $_cv_report_group = trim((string)($_cv_receipt_route['chat_id'] ?? ''));
                if (!empty($_cv_receipt_route['topic_enabled']) && $_cv_report_group !== '') {
                    $_cv_topic_payload = ['chat_id' => $_cv_report_group, 'text' => $_cv_note, 'parse_mode' => 'HTML'];
                    if (!empty($_cv_receipt_route['thread_id'])) {
                        $_cv_topic_payload['message_thread_id'] = (int)$_cv_receipt_route['thread_id'];
                    }
                    telegram('sendmessage', $_cv_topic_payload);
                } elseif (empty($_cv_receipt_route['topic_enabled'])) {
                    foreach ($admin_ids as $_cv_adm_id) {
                        sendmessage($_cv_adm_id, $_cv_note, null, 'HTML');
                    }
                }

                self::present($from_id, (string) $orderId, $setting, $datatextbot, $_rx_payrcpt_styles, $keyboard);
                return;
            }
            break;
        case 'card_photo':
            if (!isset($update['message']) && empty($text)) { return; }
            if (!$photo || isset($update['message']['media_group_id'])) {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_card_single_photo_required'), null, 'HTML');
                return;
            }
            $orderId = (string)($user['Processing_value'] ?? '');
            if ($orderId === '' || $orderId === '0') {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_internal_error_restart'), $keyboard, 'HTML');
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                return;
            }
            $payRecord = \Faoxima\Core\Database\Db::select("Payment_report", "*", "id_order", $orderId);
            if ($payRecord === false || (string)($payRecord['id_user'] ?? '') !== (string)$from_id) {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_record_not_found_restart'), $keyboard, 'HTML');
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                return;
            }
            if (!self::stillOpen($pdo, $from_id, $orderId)) {
                return;
            }
            \Faoxima\Core\Database\Db::update("Payment_report", "card_photo_file_id", $photoid, "id_order", $orderId);
            \Faoxima\Telegram\Navigation\Steps::step('card_last4_step', $from_id);
            sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_card_ask_last4'), null, 'HTML');
            break;
        case 'card_last_four':
            if (!isset($update['message']) && empty($text)) { return; }
            $_cl4 = trim((string)($text ?? ''));
            if (!preg_match('/^\d{4}$/', $_cl4)) {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_card_last4_invalid'), null, 'HTML');
                return;
            }
            $orderId = (string)($user['Processing_value'] ?? '');
            if ($orderId === '' || $orderId === '0') {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_internal_error_restart'), $keyboard, 'HTML');
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                return;
            }
            $payRecord = \Faoxima\Core\Database\Db::select("Payment_report", "*", "id_order", $orderId);
            if ($payRecord === false || (string)($payRecord['id_user'] ?? '') !== (string)$from_id) {
                sendmessage($from_id, \Faoxima\Telegram\Support\MessageTemplates::get('payment_record_not_found_restart'), $keyboard, 'HTML');
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                return;
            }
            if (!self::stillOpen($pdo, $from_id, $orderId)) {
                return;
            }
            \Faoxima\Core\Database\Db::update("Payment_report", "card_last4", $_cl4, "id_order", $orderId);
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            self::present($from_id, (string) $orderId, $setting, $datatextbot, $_rx_payrcpt_styles, $keyboard);
            break;
        }

        return true;
    }

    private static function stillOpen($pdo, $fromId, string $orderId): bool
    {
        $invoice = \Faoxima\Payments\Receipts\CardInvoiceState::find($pdo, $fromId, $orderId);
        if ($invoice !== null && $invoice['resumable']) {
            return true;
        }
        \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
        if (!\Faoxima\Telegram\Support\CardInvoiceNotice::showOrder($fromId, 0, $orderId)) {
            sendmessage($fromId, \Faoxima\Telegram\Support\MessageTemplates::get('payment_expired_no_receipt'), null, 'HTML');
        }
        return false;
    }

    private static function present($fromId, string $orderId, $setting, $datatextbot, $styles, $keyboard): void
    {
        $sent = \Faoxima\Payments\Receipts\ReceiptRuntime::rx_card_bot_instructions($fromId, $orderId, (array) $setting, (array) $datatextbot, is_array($styles) ? $styles : [], true);
        if (!$sent) {
            sendmessage($fromId, \Faoxima\Telegram\Support\MessageTemplates::get('payment_internal_error_restart'), $keyboard, 'HTML');
        }
    }
}
