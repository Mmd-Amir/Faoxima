<?php

namespace Faoxima\Telegram\Keyboard;

/**
 * Handler stage. Inherited by value: $_rx_pay_styles, $datatextbot, $from_id, $pdo, $users.
 * Inherited or exported by reference: $step_payment, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class PaymentMethods
{
    public static function forWalletCharge(?string $keyboard, $pdo, $userId, int $amount): ?string
    {
        $layout = json_decode($keyboard ?? '', true);
        if (!is_array($layout['inline_keyboard'] ?? null)) {
            return $keyboard;
        }

        $eligibleCallbacks = [];
        foreach (\Faoxima\Payments\Gateways\CustomGateway\Checkout::enabledGateways($pdo, $userId) as $gateway) {
            if (\Faoxima\Payments\Gateways\CustomGateway\Checkout::admissible($gateway, $amount, '') === '') {
                $eligibleCallbacks['cgw_pay_' . $gateway['gateway_key']] = true;
            }
        }

        $rows = [];
        foreach ($layout['inline_keyboard'] as $row) {
            $buttons = array_filter($row, static function (array $button) use ($eligibleCallbacks): bool {
                $callback = (string) ($button['callback_data'] ?? '');
                return !str_starts_with($callback, 'cgw_pay_') || isset($eligibleCallbacks[$callback]);
            });
            if ($buttons !== []) {
                $rows[] = array_values($buttons);
            }
        }
        $layout['inline_keyboard'] = $rows;
        return json_encode($layout, JSON_THROW_ON_ERROR);
    }

    public static function handle(
        $_rx_pay_styles,
        $datatextbot,
        $from_id,
        $pdo,
        &$step_payment,
        &$stmt,
        $users
    ) {
        $PaySettingcard = \Faoxima\Core\Database\Db::getPaySettingValue("Cartstatus");
        $PaySettingnow = \Faoxima\Core\Database\Db::getPaySettingValue("nowpaymentstatus");
        $PaySettingpv = \Faoxima\Core\Database\Db::getPaySettingValue("Cartstatuspv");
        $trnadoo = \Faoxima\Core\Database\Db::getPaySettingValue("statustarnado");
        $tonpayStatus = \Faoxima\Core\Database\Db::getPaySettingValue("statustonpay");
        $rialitStatus = \Faoxima\Core\Database\Db::getPaySettingValue("statusrialit");
        $tetraminatorStatus = \Faoxima\Core\Database\Db::getPaySettingValue("statustetraminator");
        $cubepayStatus = \Faoxima\Core\Database\Db::getPaySettingValue("statuscubepay");
        $blupalStatus = \Faoxima\Core\Database\Db::getPaySettingValue("statusblupal");
        $varizaStatus = \Faoxima\Core\Database\Db::getPaySettingValue("statusvariza");
        $abangatewayStatus = \Faoxima\Core\Database\Db::getPaySettingValue("statusabangateway");
        $resideshStatus = \Faoxima\Core\Database\Db::getPaySettingValue("statusresidesh");
        $abangatewayUrl = trim((string) \Faoxima\Core\Database\Db::getPaySettingValue("urlabangateway"));
        $resideshUrl = trim((string) \Faoxima\Core\Database\Db::getPaySettingValue("urlresidesh"));
        $abangatewayKey = trim((string) \Faoxima\Core\Database\Db::getPaySettingValue("apiabangateway"));
        $resideshKey = trim((string) \Faoxima\Core\Database\Db::getPaySettingValue("apiresidesh"));
        $atlaspayStatus = \Faoxima\Core\Database\Db::getPaySettingValue("statusatlaspay");
        $paymentverify = \Faoxima\Core\Database\Db::getPaySettingValue("checkpaycartfirst");
        $stmt = $pdo->prepare("SELECT * FROM Payment_report WHERE id_user = '$from_id' AND payment_Status = 'paid' ");
        $stmt->execute();
        $paymentexits = $stmt->rowCount();
        $zarinpal = \Faoxima\Core\Database\Db::getPaySettingValue("zarinpalstatus");
        $affilnecurrency = \Faoxima\Core\Database\Db::getPaySettingValue("digistatus");
        $paymentstatussnotverify = \Faoxima\Core\Database\Db::getPaySettingValue("paymentstatussnotverify");
        $paymentsstartelegram = \Faoxima\Core\Database\Db::getPaySettingValue("statusstar");
        $payment_status_nowpayment = \Faoxima\Core\Database\Db::getPaySettingValue("statusnowpayment");
        $gatewayRows = [];
           if($PaySettingcard == "oncard" && intval($users['cardpayment']) == 1){
                if($PaySettingpv == "oncardpv"){
                $gatewayRows['cart'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['carttocart'] ?: '💳 کارت به کارت', 'callback_data' => 'cart_pv_link'], 'cart_to_offline', $_rx_pay_styles),
            ];
                }else{
                    $gatewayRows['cart'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['carttocart'] ?: '💳 کارت به کارت', 'callback_data' => "cart_to_offline"], 'cart_to_offline', $_rx_pay_styles),
            ];
                }
            }
            if(($paymentexits == 0 && $paymentverify == "onpayverify"))unset($gatewayRows['cart']);
           if($PaySettingnow == "onnowpayment"){
                $gatewayRows['plisio'] = [
            \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['textnowpayment'] ?: '💵 پرداخت ارزی (Plisio)', 'callback_data' => "plisio"], 'plisio', $_rx_pay_styles)
            ];
            }
            if($payment_status_nowpayment == "1"){
                $gatewayRows['nowpayment'] = [
            \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['textsnowpayment'] ?: 'NowPayments', 'callback_data' => "nowpayment"], 'nowpayment', $_rx_pay_styles)
            ];
            }
           if($affilnecurrency == "ondigi"){
                $gatewayRows['digitaltron'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['textnowpaymenttron'] ?: '💵 واریز رمزارز ترون', 'callback_data' => "digitaltron"], 'digitaltron', $_rx_pay_styles)
            ];
            }
           if($trnadoo == "onternado"){
                $gatewayRows['iranpay2'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['iranpay3'] ?: 'ترونادو', 'callback_data' => "iranpay2"], 'iranpay2', $_rx_pay_styles)
            ];
            }
           if($tonpayStatus == "ontonpay"){
                $gatewayRows['tonpay'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['tonpay'] ?: '💠 تون‌پی', 'callback_data' => "tonpay"], 'tonpay', $_rx_pay_styles)
            ];
            }
           if($rialitStatus == "onrialit"){
                $gatewayRows['rialit'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['rialit'] ?: '💚 ریالیت', 'callback_data' => "rialit"], 'rialit', $_rx_pay_styles)
            ];
            }
           if($tetraminatorStatus == "ontetraminator"){
                $gatewayRows['tetraminator'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['tetraminator'] ?: '💎 تترامیناتور', 'callback_data' => "tetraminator"], 'tetraminator', $_rx_pay_styles)
            ];
            }
           if (\Faoxima\Payments\Gateways\Blufox\PaymentOrders::available($pdo)) {
                $gatewayRows['blufox'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => \Faoxima\Payments\Gateways\Blufox\Settings::displayName($pdo), 'callback_data' => "blufox"], 'blufox', $_rx_pay_styles)
            ];
            }
           if($cubepayStatus == "oncubepay"){
                $gatewayRows['cubepay'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['cubepay'] ?: '🟦 کیوب‌پی', 'callback_data' => "cubepay"], 'cubepay', $_rx_pay_styles)
            ];
            }
           if($blupalStatus == "onblupal"){
                $gatewayRows['blupal'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['blupal'] ?: '💙 بلوپال', 'callback_data' => "blupal"], 'blupal', $_rx_pay_styles)
            ];
            }
           if($varizaStatus == "onvariza"){
                $gatewayRows['variza'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['variza'] ?: '💳 واریزا', 'callback_data' => "variza"], 'variza', $_rx_pay_styles)
            ];
            }
           // Offered only when it can take money: on, with an https address and a key.
           if($abangatewayStatus == "onabangateway" && stripos($abangatewayUrl, 'https://') === 0 && $abangatewayKey !== '' && $abangatewayKey !== '0'){
                $gatewayRows['abangateway'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['abangateway'] ?: '💳 آبان گیت وی', 'callback_data' => "abangateway"], 'abangateway', $_rx_pay_styles)
            ];
            }
           if (\Faoxima\Payments\Gateways\Dornapal\Client::isReady()) {
                $gatewayRows['dornapal'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['dornapal'] ?? '💳 درناپال', 'callback_data' => 'dornapal'], 'dornapal', $_rx_pay_styles)
                ];
           }
           if($resideshStatus == "onresidesh" && stripos($resideshUrl, 'https://') === 0 && $resideshKey !== '' && $resideshKey !== '0'){
                $gatewayRows['residesh'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['residesh'] ?: '💳 رسیدش', 'callback_data' => "residesh"], 'residesh', $_rx_pay_styles)
            ];
            }
           if($atlaspayStatus == "onatlaspay"){
                $gatewayRows['atlaspay'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['atlaspay'] ?: '🌐 اطلس‌پی', 'callback_data' => "atlaspay"], 'atlaspay', $_rx_pay_styles)
            ];
            }
            if($zarinpal == "onzarinpal"){
                $gatewayRows['zarinpal'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['zarinpal'] ?: '🟡 زرین پال', 'callback_data' => "zarinpal"], 'zarinpal', $_rx_pay_styles)
            ];
            }
            if($paymentstatussnotverify == "onverifypay"){
                $gatewayRows['paymentnotverify'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['textpaymentnotverify'] ?: 'درگاه ریالی', 'callback_data' => "paymentnotverify"], 'paymentnotverify', $_rx_pay_styles)
            ];
            }
            foreach (\Faoxima\Payments\Gateways\CustomGateway\Checkout::enabledGateways($pdo, $from_id) as $customGateway) {
                $customGatewayKey = 'cgw_pay_' . $customGateway['gateway_key'];
                $gatewayRows[$customGatewayKey] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => '💳 ' . $customGateway['def']['name'] . ((string) $customGateway['status'] === 'draft' ? ' (آزمایشی)' : ''), 'callback_data' => $customGatewayKey], 'customgw', $_rx_pay_styles)
            ];
            }
            if(intval($paymentsstartelegram) == 1){
             $gatewayRows['startelegrams'] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $datatextbot['text_star_telegram'] ?: '💫 Star Telegram', 'callback_data' => "startelegrams"], 'startelegrams', $_rx_pay_styles)
            ];
            }
            $step_payment = [
                'inline_keyboard' => \Faoxima\Payments\GatewayOrder::sortRows($gatewayRows)
            ];
            $step_payment['inline_keyboard'][] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => \Faoxima\Telegram\Support\MessageTemplates::plain('common_btn_close_list'), 'callback_data' => "colselist"], 'colselist', $_rx_pay_styles)
            ];
            $step_payment = json_encode($step_payment);

        return 1;
    }
}
