<?php

namespace Faoxima\Telegram\Handlers;

use Faoxima\Orders\Pricing\ExchangePricing;
use Faoxima\Services\Renewal\Plans;
use Faoxima\Telegram\Keyboard\LayoutFunctions;
use Faoxima\Telegram\Media\SectionMedia;
use Faoxima\Telegram\Support\NavigationFunctionsHelpers;
use Faoxima\Telegram\Support\ServiceProductIdentity;
use PDO;

/**
 * Handler stage. Inherited by value: $_rx_nav_styles, $datatextbot, $from_id, $message_id, $pdo, $statusnote, $telegramRoute, $textbotlang.
 * Inherited or exported by reference: $datain.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class RenewalList
{
    private const ELIGIBLE_STATUSES = ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold'];

    public static function handle(
        $_rx_nav_styles,
        &$datain,
        $datatextbot,
        $from_id,
        $message_id,
        $pdo,
        $statusnote,
        $telegramRoute,
        $textbotlang
    ) {
        if (!in_array($telegramRoute, ['renewal_list', 'renewal_next', 'renewal_previous', 'renewal_page'], true)) {
            return true;
        }

        $isEntry = $telegramRoute === 'renewal_list';
        $panelKey = $productKey = null;
        $requestedPage = 1;
        if ($telegramRoute === 'renewal_page' && preg_match('/^rn:([a-f0-9]{20})(?::([a-f0-9]{20}|trial):([0-9]{1,10}))?$/D', (string) $datain, $selection)) {
            $panelKey = $selection[1];
            $productKey = $selection[2] ?? null;
            $requestedPage = (int) ($selection[3] ?? 1);
        }

        $customLabel = trim((string) ($textbotlang['users']['customsellvolume']['title'] ?? '')) ?: 'سرویس دلخواه';
        $customNames = ['', $customLabel, '🛍 حجم دلخواه', '⚙️ سرویس دلخواه', 'سرویس سفارشی'];
        $panels = $products = $groupRows = [];

        try {
            $snapshotColumn = ExchangePricing::fxTableHasColumn('invoice', 'pricing_snapshot') ? ', pricing_snapshot' : '';
            $placeholders = implode(',', array_fill(0, count(self::ELIGIBLE_STATUSES), '?'));
            $list = $pdo->prepare("SELECT id_invoice, username, note, Status, Service_location, name_product{$snapshotColumn}
                FROM invoice WHERE id_user = ? AND Status IN ({$placeholders})
                ORDER BY time_sell DESC, id_invoice ASC");
            if ($list === false || !$list->execute(array_merge([(string) $from_id], self::ELIGIBLE_STATUSES))) {
                $details = $list === false ? $pdo->errorInfo() : $list->errorInfo();
                throw new \RuntimeException('Could not read renewable services: ' . ($details[2] ?? 'unknown error'));
            }
            $identity = null;
            while (($invoice = $list->fetch(PDO::FETCH_ASSOC)) !== false) {
                $identity ??= new ServiceProductIdentity($pdo, (string) $from_id);
                $name = trim((string) $invoice['name_product']);
                $product = $identity->productForInvoice($invoice);

                $panel = (string) $invoice['Service_location'];
                $key = substr(hash('sha256', $panel), 0, 20);
                $panels[$key] = trim($panel) !== '' ? $panel : 'پنل نامشخص';
                if ($key !== $panelKey) {
                    continue;
                }

                $isCustom = $product === null && (in_array($name, $customNames, true) || Plans::renewalIsCustomCode($name));
                $isTrial = $product === null && !$isCustom && $name === RX_TEST_PRODUCT_NAME;
                $label = $isCustom ? $customLabel : ($product !== null && $product['name'] !== '' ? $product['name'] : $name);
                $group = $isTrial ? 'trial' : substr(hash('sha256', 'name:' . $label), 0, 20);
                if ($productKey === null) {
                    $products[$group] = $label;
                } else {
                    $groupRows[$group][] = $invoice;
                }
            }
        } catch (\Throwable $error) {
            error_log('[RenewalList] ' . str_replace(["\r", "\n"], ' ', $error->getMessage()));
            sendmessage($from_id, '❌ دریافت فهرست سرویس‌های قابل تمدید ممکن نشد. لطفاً دوباره تلاش کنید.', null, 'HTML');
            return;
        }
        if ($panels === []) {
            sendmessage($from_id, $textbotlang['users']['extend']['emptyServiceforExtend'], null, 'html');
            return;
        }

        if ($isEntry) {
            SectionMedia::rx_section_media_enter('extend', $from_id, $datain, $message_id, ['extendbtn']);
        }

        $backToMain = LayoutFunctions::rx_kb_style(
            ['text' => $textbotlang['users']['backbtn'], 'callback_data' => 'backuser'],
            'backuser',
            is_array($_rx_nav_styles) ? $_rx_nav_styles : []
        );
        $backLabel = $textbotlang['users']['stateus']['backlist'];
        $message = $textbotlang['users']['extend']['selectOrderDirect'];

        if ($panelKey === null) {
            asort($panels, SORT_NATURAL | SORT_FLAG_CASE);
            $buttons = [];
            foreach ($panels as $key => $name) {
                $buttons[] = [['text' => $name, 'callback_data' => "rn:$key"]];
            }
            $message .= "\n\nابتدا پنل مورد نظر را انتخاب کنید.";
        } elseif (!isset($panels[$panelKey])) {
            self::notFound($from_id, $message_id, $datatextbot, [['text' => $backLabel, 'callback_data' => 'rn:home']], $backToMain);
            return;
        } elseif ($productKey === null) {
            $buttons = NavigationFunctionsHelpers::rxBotServiceProductButtons($products, "rn:$panelKey");
            $buttons[] = [['text' => $backLabel, 'callback_data' => 'rn:home']];
            $message = '♻️ تمدید سرویس — ' . htmlspecialchars($panels[$panelKey], ENT_QUOTES, 'UTF-8') . "\n\nبرای مشاهده نام‌های کاربری، محصول مورد نظر را انتخاب کنید.";
        } elseif (($groupRows[$productKey] ?? []) !== []) {
            $buttons = NavigationFunctionsHelpers::rxBotServiceUsernameButtons(
                $groupRows[$productKey], $requestedPage, "rn:$panelKey:$productKey", (bool) $statusnote, $textbotlang['users']['page'], 'extend_'
            );
            $buttons[] = [['text' => $backLabel, 'callback_data' => "rn:$panelKey"]];
        } else {
            self::notFound($from_id, $message_id, $datatextbot, [['text' => $backLabel, 'callback_data' => "rn:$panelKey"]], $backToMain);
            return;
        }

        $buttons[] = [$backToMain];
        $keyboardJson = json_encode(['inline_keyboard' => $buttons]);
        $banner = $isEntry
            ? SectionMedia::rx_section_banner_enter('extend', $from_id, $datain, $message_id, $message, $keyboardJson, 'html', ['extendbtn'])
            : null;
        if ($banner === null) {
            if ($isEntry) {
                sendmessage($from_id, $message, $keyboardJson, 'html');
            } else {
                Editmessagetext($from_id, $message_id, $message, $keyboardJson);
            }
        }
        \Faoxima\Telegram\Feedback\Reactions::accepted();

        return true;
    }

    private static function notFound($fromId, $messageId, $datatextbot, array $back, array $backToMain): void
    {
        $text = $datatextbot['dyn_errors_service_not_found'] ?? "❌ سرویس مورد نظر پیدا نشد.";
        \Faoxima\Telegram\Feedback\Reactions::rejected();
        Editmessagetext($fromId, $messageId, $text, json_encode(['inline_keyboard' => [$back, [$backToMain]]]));
    }
}
