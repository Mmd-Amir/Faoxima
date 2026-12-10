<?php

namespace Faoxima\Telegram\Handlers;

/**
 * Handler stage. Inherited by value: $_rx_nav_styles, $dataget, $datatextbot, $from_id, $json_list_helpـcategory, $message_id, $setting, $telegramRoute, $textbotlang.
 * Inherited or exported by reference: $datain.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class Help
{
    public static function handle(
        $_rx_nav_styles,
        $dataget,
        &$datain,
        $datatextbot,
        $from_id,
        $json_list_helpـcategory,
        $message_id,
        $setting,
        $telegramRoute,
        $textbotlang
    ) {
        switch ($telegramRoute) {
        case 'help_menu':
            if (!\Faoxima\Telegram\Support\Transport::check_active_btn($setting['keyboardmain'], "text_help")) {
                sendmessage($from_id, $textbotlang['users']['help']['disablehelp'], null, 'HTML');
                return;
            }
            \Faoxima\Telegram\Media\SectionMedia::rx_section_media_enter('help', $from_id, $datain, $message_id, ['helpmenubtn'], ['helpmenubtn']);
            if ($setting['categoryhelp'] == "1") {
                $rxSelectCategoryTxt = $datatextbot['dyn_tickets_select_category'] ?? "📌 یک دسته را انتخاب نمایید";
                $rxHelpBanner = \Faoxima\Telegram\Media\SectionMedia::rx_section_banner_enter('help', $from_id, $datain, $message_id, $rxSelectCategoryTxt, $json_list_helpـcategory, 'HTML', ['helpmenubtn'], ['helpmenubtn']);
                if ($rxHelpBanner === null) {
                    if ($datain == "helpbtns" || $datain == "helpmenubtn") {
                        Editmessagetext($from_id, $message_id, $rxSelectCategoryTxt, $json_list_helpـcategory, 'HTML');
                    } else {
                        sendmessage($from_id, $rxSelectCategoryTxt, $json_list_helpـcategory, 'HTML');
                    }
                }
            } else {
                $helplist = \Faoxima\Services\Tutorials\TutorialCatalog::published(\Faoxima\Core\Database\Db::getDatabaseConnection());
                $helpidos = ['inline_keyboard' => \Faoxima\Telegram\Support\FeatureFunctionsHelpers::rxHelpTopicButtons($helplist)];
                $_rx_nav_s = (isset($_rx_nav_styles) && is_array($_rx_nav_styles)) ? $_rx_nav_styles : [];
                $helpidos['inline_keyboard'][] = [
                    \Faoxima\Telegram\Keyboard\LayoutFunctions::rx_kb_style(['text' => $textbotlang['users']['backmenu'], 'callback_data' => "backuser"], 'backuser', $_rx_nav_s),
                ];
                $json_list_help = json_encode($helpidos);
                $rxHelpBanner = \Faoxima\Telegram\Media\SectionMedia::rx_section_banner_enter('help', $from_id, $datain, $message_id, $textbotlang['users']['selectoption'], $json_list_help, 'HTML', ['helpmenubtn'], ['helpmenubtn']);
                if ($rxHelpBanner === null) {
                    if ($datain == "helpbtns" || $datain == "helpmenubtn") {
                        Editmessagetext($from_id, $message_id, $textbotlang['users']['selectoption'], $json_list_help, 'HTML');
                    } else {
                        sendmessage($from_id, $textbotlang['users']['selectoption'], $json_list_help, 'HTML');
                    }
                }
            }
            \Faoxima\Telegram\Feedback\Reactions::accepted();
            break;
        case 'help_category':
            $helplist = \Faoxima\Services\Tutorials\TutorialCatalog::published(\Faoxima\Core\Database\Db::getDatabaseConnection(), (string) $dataget[1]);
            $helpTopicRows = \Faoxima\Telegram\Support\FeatureFunctionsHelpers::rxHelpTopicButtons($helplist);
            $helpItems = $helpTopicRows === [] ? [] : ['topics' => $helpTopicRows];
            $helpItems['back'] = ['text' => $textbotlang['users']['backmenu'], 'callback_data' => "helpbtns", '_rxcolor' => 'navigation:help_back'];
            $helpidos = ['inline_keyboard' => \Faoxima\Telegram\Keyboard\ButtonLayouts::arrange('help_topics', $helpItems, [['topics'], ['back']])];
            $json_list_help = json_encode($helpidos);
            Editmessagetext($from_id, $message_id, $textbotlang['users']['selectoption'], $json_list_help, 'HTML');
            break;
        case 'help_topic':
            deletemessage($from_id, $message_id);
            $backinfoss = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['stateus']['backinfo'], 'callback_data' => "helpbtns", '_rxcolor' => 'navigation:help_back'],
                    ]
                ]
            ]);
            $helpid = ctype_digit((string) $dataget[1]) ? (int) $dataget[1] : 0;
            try {
                $helpdata = \Faoxima\Services\Tutorials\TutorialCatalog::find(\Faoxima\Core\Database\Db::getDatabaseConnection(), $helpid);
            } catch (\Throwable $e) {
                error_log('[tutorial view] ' . $e->getMessage());
                $helpdata = null;
            }
            if ($helpdata === null || !\Faoxima\Services\Tutorials\TutorialCatalog::isPublished($helpdata)) {
                sendmessage($from_id, $textbotlang['users']['help']['unavailable'] ?? '❌ این آموزش دیگر در دسترس نیست. از دکمه زیر فهرست فعلی آموزش‌ها را ببینید.', $backinfoss, 'HTML');
            } else {
                \Faoxima\Telegram\Presentation\TutorialMessage::send($from_id, $helpdata, $textbotlang);
            }
            break;
        }

        return true;
    }
}
