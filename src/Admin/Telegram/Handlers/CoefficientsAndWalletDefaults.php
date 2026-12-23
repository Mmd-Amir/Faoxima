<?php

namespace Faoxima\Admin\Telegram\Handlers;

use Faoxima\Admin\Keyboard\AdminBuildersHelpers;
use Faoxima\Payments\Gateways\CustomGateway\Activation;
use Faoxima\Payments\Gateways\CustomGateway\Store;

/**
 * Handler stage. Inherited by value: $adminAction, $adminExecution, $backadmin, $dataget, $from_id, $message_id, $shopkeyboard, $textbotlang, $update, $user.
 * Inherited or exported by reference: $text, $value, $valuenew.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class CoefficientsAndWalletDefaults
{
    public static function handle(
        $adminAction,
        $adminExecution,
        $backadmin,
        $dataget,
        $from_id,
        $message_id,
        $shopkeyboard,
        &$text,
        $textbotlang,
        $update,
        $user,
        &$value,
        &$valuenew
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        switch ($adminAction) {
        case 9:
            \Faoxima\Telegram\Navigation\Steps::step('admin_nav_finance', $from_id);
            $Bot_Status = \Faoxima\Admin\Keyboard\AdminBuildersHelpers::buildPaymentGatewayKeyboard($textbotlang);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌 از لیست زیر میتوانید درگاه ها را مدیریت کنید.

⚠️ تیم فاکسیما هیچ تضمینی برای درگاه ها نخواهد داشت و استفاده  و تمامی مسئولیت ها به عهده شما می باشد", $Bot_Status, 'HTML');
            break;
        case 10:
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌 مقدار درصدی که می خواهید حساب کاربر بعد از تمدید به عنوان هدیه شارژ شود را ارسال کنید.
⚠️ در صورتی که میخواهید غیرفعال باشد عدد 0 را ارسال کنید", $backadmin, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('getpricecashback', $from_id);
            break;
        case 11:
            if (!ctype_digit($text)) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $textbotlang['Admin']['Product']['Invalidtime'] ?? '❌ زمان نامعتبر است', $backadmin, 'HTML');
                return;
            }
            \Faoxima\Telegram\Conversation\ConversationData::savedata("clear", "price_cashback", $text);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌 نوع کاربری را انتخاب نمایید", \Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_agentGroupKeyboard(false), 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('getagent', $from_id);
            break;
        case 12:
            $text = \Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_resolveAgentGroupFromReplyButton($text, ['f', 'n', 'n2']);
            if ($text === null) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ گروه کاربری نامعتبر است", \Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_agentGroupKeyboard(false), 'HTML');
                return;
            }
            \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "cashback_agent_group", $text);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌 جامعه هدف این کش‌بک را انتخاب نمایید", \Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_cashbackTargetKeyboard(), 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('getrenewcashtarget', $from_id);
            break;
        case 13:
            $resolvedTarget = \Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_resolveCashbackTargetFromReplyButton($text);
            if ($resolvedTarget === null) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ گزینه نامعتبر است، لطفا از دکمه های زیر انتخاب کنید", \Faoxima\Admin\Telegram\AgentCashbackKeyboards::rx_cashbackTargetKeyboard(), 'HTML');
                return;
            }
            if ($resolvedTarget === 'custom') {
                \Faoxima\Telegram\Conversation\ConversationData::savedata("save", "cashback_target", $resolvedTarget);
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "📌 تعداد روز مورد نظر را به صورت عدد وارد کنید (بین 1 تا 365)", $backadmin, 'HTML');
                \Faoxima\Telegram\Navigation\Steps::step("getrenewcashtargetdays", $from_id);
                return;
            }
            $userdata = json_decode($user['Processing_value'], true);
            $agentGroup = $userdata['cashback_agent_group'] ?? 'f';
            if ($agentGroup == "f") {
                \Faoxima\Core\Database\Db::update("shopSetting", "value", $userdata['price_cashback'], "Namevalue", "chashbackextend");
            } else {
                $shop_cashbackagent = json_decode(\Faoxima\Core\Database\Db::select("shopSetting", "*", "Namevalue", "chashbackextend_agent")['value'], true);
                $shop_cashbackagent[$agentGroup] = $userdata['price_cashback'];
                \Faoxima\Core\Database\Db::update("shopSetting", "value", json_encode($shop_cashbackagent), "Namevalue", "chashbackextend_agent");
            }
            \Faoxima\Core\Database\Db::update("shopSetting", "value", $resolvedTarget, "Namevalue", "chashbackextend_target");
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "✅ مبلغ و جامعه هدف با موفقیت تنظیم شد", $shopkeyboard, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 14:
            if (!ctype_digit($text) || (int)$text < 1 || (int)$text > 365) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ لطفا یک عدد صحیح بین 1 تا 365 ارسال کنید", $backadmin, 'HTML');
                return;
            }
            $userdata = json_decode($user['Processing_value'], true);
            $agentGroup = $userdata['cashback_agent_group'] ?? 'f';
            if ($agentGroup == "f") {
                \Faoxima\Core\Database\Db::update("shopSetting", "value", $userdata['price_cashback'], "Namevalue", "chashbackextend");
            } else {
                $shop_cashbackagent = json_decode(\Faoxima\Core\Database\Db::select("shopSetting", "*", "Namevalue", "chashbackextend_agent")['value'], true);
                $shop_cashbackagent[$agentGroup] = $userdata['price_cashback'];
                \Faoxima\Core\Database\Db::update("shopSetting", "value", json_encode($shop_cashbackagent), "Namevalue", "chashbackextend_agent");
            }
            \Faoxima\Core\Database\Db::update("shopSetting", "value", "custom:" . (int)$text, "Namevalue", "chashbackextend_target");
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "✅ مبلغ و جامعه هدف با موفقیت تنظیم شد", $shopkeyboard, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 15:
            $type = $dataget[1];
            $value = $dataget[2];
            if ($type == "Cartstatus") {
                if ($value == "oncard") {
                    $valuenew = "offcard";
                } else {
                    $valuenew = "oncard";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "Cartstatus");
            } elseif ($type == "plisio") {
                if ($value == "onnowpayment") {
                    $valuenew = "offnowpayment";
                } else {
                    $valuenew = "onnowpayment";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "nowpaymentstatus");
            } elseif ($type == "arzireyali2") {
                if ($value == "onternado") {
                    $valuenew = "offternado";
                } else {
                    $valuenew = "onternado";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statustarnado");
            } elseif ($type == "zarinpal") {
                if ($value == "onzarinpal") {
                    $valuenew = "offzarinpal";
                } else {
                    $valuenew = "onzarinpal";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "zarinpalstatus");
            } elseif ($type == "affilnecurrency") {
                if ($value == "ondigi") {
                    $valuenew = "offdigi";
                } else {
                    $valuenew = "ondigi";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "digistatus");
            } elseif ($type == "startelegram") {
                if ($value == "1") {
                    $valuenew = "0";
                } else {
                    $valuenew = "1";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statusstar");
            } elseif ($type == "nowpayment") {
                if ($value == "1") {
                    $valuenew = "0";
                } else {
                    $valuenew = "1";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statusnowpayment");
            } elseif ($type == "tonpay") {
                if ($value == "ontonpay") {
                    $valuenew = "offtonpay";
                } else {
                    $valuenew = "ontonpay";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statustonpay");
            } elseif ($type == "rialit") {
                if ($value == "onrialit") {
                    $valuenew = "offrialit";
                } else {
                    $valuenew = "onrialit";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statusrialit");
            } elseif ($type == "tetraminator") {
                if ($value == "ontetraminator") {
                    $valuenew = "offtetraminator";
                } else {
                    $valuenew = "ontetraminator";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statustetraminator");
            } elseif ($type == "cubepay") {
                if ($value == "oncubepay") {
                    $valuenew = "offcubepay";
                } else {
                    $valuenew = "oncubepay";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statuscubepay");
            } elseif ($type == "variza") {
                if ($value == "onvariza") {
                    $valuenew = "offvariza";
                } else {
                    $valuenew = "onvariza";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statusvariza");
            } elseif ($type == "abangateway") {
                if ($value == "onabangateway") {
                    $valuenew = "offabangateway";
                } else {
                    $valuenew = "onabangateway";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statusabangateway");
            } elseif ($type === 'dornapal') {
                global $adminrulecheck;
                if (($adminrulecheck['rule'] ?? '') !== 'administrator') {
                    return;
                }
                $current = \Faoxima\Core\Database\Db::getPaySettingValue('statusdornapal', 'offdornapal');
                if ($current !== $value) {
                    return;
                }
                if ($current !== 'ondornapal' && (!\Faoxima\Payments\Gateways\Dornapal\Client::canVerify()
                    || in_array(\Faoxima\Payments\Gateways\Dornapal\Client::webhookSecret(), ['', '0'], true))) {
                    \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, 'ابتدا کلید پذیرنده و کلید امضای وب‌هوک درناپال را ثبت کنید.', DornapalSettings::keyboard(), 'HTML');
                    return;
                }
                $valuenew = $current === 'ondornapal' ? 'offdornapal' : 'ondornapal';
                \Faoxima\Core\Database\Db::update('PaySetting', 'ValuePay', $valuenew, 'NamePay', 'statusdornapal');
            } elseif ($type == "residesh") {
                if ($value == "onresidesh") {
                    $valuenew = "offresidesh";
                } else {
                    $valuenew = "onresidesh";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statusresidesh");
            } elseif ($type == "blupal") {
                if ($value == "onblupal") {
                    $valuenew = "offblupal";
                } else {
                    $valuenew = "onblupal";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statusblupal");
            } elseif ($type == "atlaspay") {
                if ($value == "onatlaspay") {
                    $valuenew = "offatlaspay";
                } else {
                    $valuenew = "onatlaspay";
                }
                \Faoxima\Core\Database\Db::update("PaySetting", "ValuePay", $valuenew, "NamePay", "statusatlaspay");
            } elseif ($type == "blufox") {
                $valuenew = $value == "onblufox" ? "offblufox" : "onblufox";
                if (!\Faoxima\Payments\Gateways\Blufox\Settings::setEnabled(null, $valuenew === "onblufox")) {
                    $error = $valuenew === "offblufox"
                        ? 'غیرفعال‌سازی بلو فاکس ذخیره نشد. دوباره تلاش کنید.'
                        : 'فعال‌سازی بلو فاکس انجام نشد. وضعیت حساب دریافت و ذخیرهٔ تنظیمات را بررسی کنید.';
                    \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ " . $error, null, 'HTML');
                }
            }
            $Bot_Status = \Faoxima\Admin\Keyboard\AdminBuildersHelpers::buildPaymentGatewayKeyboard($textbotlang, \Faoxima\Admin\Keyboard\AdminBuildersHelpers::currentPaymentGatewayPage($update));
            Editmessagetext($from_id, $message_id, "📌 از لیست زیر میتوانید درگاه ها را مدیریت کنید.

⚠️ تیم فاکسیما هیچ تضمینی برای درگاه ها نخواهد داشت و استفاده  و تمامی مسئولیت ها به عهده شما می باشد", $Bot_Status);
            break;
        case 16:
            $Bot_Status = \Faoxima\Admin\Keyboard\AdminBuildersHelpers::buildPaymentGatewayKeyboard($textbotlang, (int) $dataget[1]);
            Editmessagetext($from_id, $message_id, "📌 از لیست زیر میتوانید درگاه ها را مدیریت کنید.

⚠️ تیم فاکسیما هیچ تضمینی برای درگاه ها نخواهد داشت و استفاده  و تمامی مسئولیت ها به عهده شما می باشد", $Bot_Status);
            break;
        case 17:
            global $pdo;
            if ($pdo instanceof \PDO) {
                self::changeCustomGatewayStatus($pdo, $dataget, $from_id, $message_id, $textbotlang, $update);
            }
            break;
        }

        return true;
    }

    private static function changeCustomGatewayStatus(\PDO $pdo, array $match, $chatId, $messageId, array $language, $update): void
    {
        $id = (int) $match[1];
        $action = $match[2];
        $page = $action === 'enable' && isset($match[4]) ? (int) $match[4] : AdminBuildersHelpers::currentPaymentGatewayPage($update);
        $notice = 'وضعیت یا تنظیمات درگاه تغییر کرده است. دوباره از فهرست انتخاب کنید.';

        try {
            $gateway = Store::gateway($pdo, $id);
            if ($gateway === null) {
                $notice = 'درگاه پیدا نشد.';
            } elseif ($action === 'off' && $gateway['status'] === 'enabled') {
                if (Store::setStatus($pdo, $id, 'disabled', $gateway)) {
                    $notice = 'درگاه خاموش شد. پرداخت‌های قبلی همچنان قابل پیگیری هستند.';
                }
            } elseif ($action === 'on' && $gateway['status'] !== 'enabled') {
                $version = (int) $gateway['config_version'];
                $buttons = ['inline_keyboard' => [[
                    ['text' => '✅ تأیید فعال‌سازی', 'callback_data' => "cpg_status_{$id}_enable_{$version}_{$page}"],
                    ['text' => 'بازگشت', 'callback_data' => 'paygwnext_' . $page],
                ]]];
                $name = htmlspecialchars((string) $gateway['display_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                Editmessagetext($chatId, $messageId, "فعال‌سازی <b>{$name}</b>\n\n" . Activation::confirmation($gateway), json_encode($buttons));
                return;
            } elseif ($action === 'enable' && $gateway['status'] !== 'enabled'
                && isset($match[4]) && (int) $match[3] === (int) $gateway['config_version']) {
                $problems = Activation::problems($pdo, $gateway);
                if ($problems !== []) {
                    $notice = implode("\n", $problems);
                } elseif (Store::setStatus($pdo, $id, 'enabled', $gateway)) {
                    $notice = 'درگاه روشن شد.';
                }
            }
        } catch (\Throwable $e) {
            error_log('[custom-payment-gateway] Telegram status: ' . get_class($e));
            $notice = 'بررسی یا تغییر وضعیت درگاه انجام نشد. دوباره تلاش کنید.';
        }

        $keyboard = AdminBuildersHelpers::buildPaymentGatewayKeyboard($language, $page);
        $text = htmlspecialchars($notice, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n\n📌 از لیست زیر می‌توانید درگاه‌ها را مدیریت کنید.";
        Editmessagetext($chatId, $messageId, $text, $keyboard);
    }
}
