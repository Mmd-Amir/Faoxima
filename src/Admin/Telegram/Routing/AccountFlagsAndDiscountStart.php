<?php

namespace Faoxima\Admin\Telegram\Routing;

/**
 * Handler stage. Inherited by value: $ManagePanel, $_toggle_notice, $adminExecution, $connect, $datain, $from_id, $keyboard, $keyboardadmin, $message_id, $setting, $text_inline, $textbotlang.
 * Inherited or exported by reference: $Response, $adminAction, $adminRouteMatched, $dataget, $info_product, $username.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class AccountFlagsAndDiscountStart
{
    public static function handle(
        $ManagePanel,
        &$Response,
        $_toggle_notice,
        &$adminAction,
        $adminExecution,
        &$adminRouteMatched,
        $connect,
        &$dataget,
        $datain,
        $from_id,
        &$info_product,
        $keyboard,
        $keyboardadmin,
        $message_id,
        $setting,
        $text_inline,
        $textbotlang,
        &$username
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        $adminAction = null;
        if ($adminRouteMatched) {
            return true;
        }

        if (preg_match('/^toggleusercard_(\d+)_(\d+)$/', $datain, $dataget)) {
            $adminAction = 1;
        } elseif (preg_match('/unbanuserr_(\w+)/', $datain, $dataget)) {
            $adminAction = 2;
        } elseif (preg_match('/confirmnumber_(\w+)/', $datain, $dataget)) {
            $adminAction = 3;
        } elseif (preg_match('/viewpaymentuser_(\w+)/', $datain, $dataget)) {
            $adminAction = 4;
        } elseif (preg_match('/affiliates-(\w+)/', $datain, $dataget)) {
            $adminAction = 5;
        } elseif (preg_match('/removeaffiliate-(\w+)/', $datain, $dataget)) {
            $adminAction = 6;
        } elseif (preg_match('/removeaffiliateuser-(\w+)/', $datain, $dataget)) {
            $adminAction = 7;
        } elseif (preg_match('/removeservice-(.*)/', $datain, $dataget)) {
            $adminAction = 8;
        } elseif (preg_match('/removeserviceandback-(\w+)/', $datain, $dataget)) {
            $adminAction = 9;
        }

        if (!isset($adminAction)) {
            return true;
        }
        $adminRouteMatched = true;

        return \Faoxima\Admin\Telegram\Handlers\AccountFlagsAndDiscountStart::handle(
            ManagePanel: $ManagePanel ?? null,
            Response: $Response,
            _toggle_notice: $_toggle_notice ?? null,
            adminAction: $adminAction ?? null,
            adminExecution: $adminExecution ?? null,
            connect: $connect ?? null,
            dataget: $dataget ?? null,
            from_id: $from_id ?? null,
            info_product: $info_product,
            keyboard: $keyboard ?? null,
            keyboardadmin: $keyboardadmin ?? null,
            message_id: $message_id ?? null,
            setting: $setting ?? null,
            text_inline: $text_inline ?? null,
            textbotlang: $textbotlang ?? null,
            username: $username
        );
    }
}
