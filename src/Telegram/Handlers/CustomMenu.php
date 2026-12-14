<?php

namespace Faoxima\Telegram\Handlers;

use Faoxima\Orders\Pricing\CustomServiceQuote;
use Faoxima\Orders\Pricing\ExchangePricing;
use Faoxima\Orders\Discounts\AutoDiscountRules;
use Faoxima\Telegram\Keyboard\CustomMenuSettings;
use Faoxima\Telegram\Support\MessageTemplates;
use PDO;

final class CustomMenu
{
    public const ENTRY = 'cmn_home';
    private const NOOP = 'cmn_n';
    private const STATE_PATTERN = '/^cmn_b_([0-9]{1,10})_([0-9]{1,7})_([0-9]{1,7})_([01])_([sx])(?:_([0-9a-f]{16}))?$/D';
    private const OPTION_PATTERN = '/^cmn_o_([A-Za-z0-9_]{1,32})$/D';
    private const NOTE_PATTERN = '/^cmn_note_([0-9]{1,10})_([0-9]{1,7})_([0-9]{1,7})$/D';
    private const STEP_ADJUST = [-10, -1, 1, 10];
    private const PANEL_COLORS = ['primary', 'success', 'danger'];
    private const QUOTE_TTL_SECONDS = 300;

    public static function handle(
        PDO $pdo,
        &$text,
        &$datain,
        array &$user,
        $from_id,
        $callback_query_id,
        $message_id,
        $Chat_type,
        array $setting,
        array $datatextbot,
        array $textbotlang,
        $keyboard,
        bool $isAdmin
    ): ?bool {
        $data = is_string($datain) ? $datain : '';
        $step = (string) ($user['step'] ?? '');
        $isMessage = empty($callback_query_id);
        if ($data === '') {
            if (!$isMessage || !is_string($text) || $text === '') {
                return true;
            }
            if ($Chat_type === 'private' && self::isEntryText($text, $datatextbot) && (!$isAdmin || in_array($step, ['home', 'none', '', '0'], true) || strpos($step, 'cmn_') === 0)) {
                \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                $user['step'] = 'home';
                self::showMenu($from_id, null, $setting, $user, $textbotlang, $keyboard);
                return null;
            }
            if (preg_match(self::NOTE_PATTERN, $step, $note)) {
                if ($text[0] === '/' || self::isMenuText($text, $datatextbot)
                    || (method_exists(\Faoxima\Telegram\Presentation\Sections::class, 'rx_ui_route') && \Faoxima\Telegram\Presentation\Sections::rx_ui_route('', $text) !== null)) {
                    \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
                    $user['step'] = 'home';
                    return true;
                }
                return self::receiveNote($pdo, $text, $datain, $user, $from_id, $setting, $textbotlang, $keyboard, (int) $note[1], (int) $note[2], (int) $note[3]);
            }
            return true;
        }
        if (strpos($data, 'cmn_') !== 0) {
            return true;
        }
        if ($data === self::NOOP) {
            self::answer($callback_query_id);
            return null;
        }
        if ($data === self::ENTRY) {
            self::answer($callback_query_id);
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            $user['step'] = 'home';
            self::showMenu($from_id, $message_id, $setting, $user, $textbotlang, $keyboard);
            return null;
        }
        if (preg_match(self::OPTION_PATTERN, $data, $match)) {
            return self::openOption($pdo, $match[1], $user, $from_id, $callback_query_id, $message_id, $setting, $textbotlang, $keyboard);
        }
        if (preg_match(self::STATE_PATTERN, $data, $state)) {
            return self::handleState($pdo, $state, $text, $datain, $user, $from_id, $callback_query_id, $message_id, $setting, $textbotlang, $keyboard);
        }
        self::answer($callback_query_id);
        return null;
    }

    public static function isEntryText($text, array $datatextbot): bool
    {
        $label = trim(CustomMenuSettings::entryLabel($datatextbot));
        return $label !== '' && trim((string) $text) === $label;
    }

    private static function isMenuText(string $text, array $datatextbot): bool
    {
        $text = trim($text);
        foreach (['text_usertest', 'text_Purchased_services', 'text_support', 'text_help', 'accountwallet', 'text_sell', 'text_Tariff_list', 'text_affiliates', 'text_wheel_luck', 'text_extend', 'text_miniapp_button', 'textpanelagent', 'textrequestagent'] as $key) {
            $label = trim((string) ($datatextbot[$key] ?? ''));
            if ($label !== '' && $label === $text) {
                return true;
            }
        }
        return false;
    }

    private static function answer($callbackQueryId, ?string $alert = null): void
    {
        if (empty($callbackQueryId) || !function_exists('telegram')) {
            return;
        }
        $payload = ['callback_query_id' => $callbackQueryId, 'cache_time' => 0];
        if ($alert !== null && $alert !== '') {
            $payload['text'] = $alert;
            $payload['show_alert'] = false;
        }
        @telegram('answerCallbackQuery', $payload);
    }

    private static function deliver($fromId, $messageId, string $message, string $markup): void
    {
        if (!empty($messageId)) {
            Editmessagetext($fromId, $messageId, $message, $markup);
            return;
        }
        sendmessage($fromId, $message, $markup, 'HTML');
    }

    private static function encode(array $rows): string
    {
        return (string) json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }

    private static function button(string $label, string $callback, ?string $style = null): array
    {
        $button = ['text' => $label, 'callback_data' => $callback];
        if ($style !== null && $style !== 'none') {
            $button['style'] = $style;
            $button['_rxpref'] = 1;
        }
        return $button;
    }

    private static function backLabel(array $textbotlang): string
    {
        $label = (string) ($textbotlang['users']['backbtn'] ?? '');
        return trim($label) === '' ? MessageTemplates::plain('common_btn_back') : $label;
    }

    private static function unavailable($fromId, $messageId, string $key, $keyboard): void
    {
        $message = MessageTemplates::get($key);
        if (!empty($messageId)) {
            Editmessagetext($fromId, $messageId, $message, self::encode([]));
            return;
        }
        sendmessage($fromId, $message, $keyboard, 'HTML');
    }

    private static function showMenu($fromId, $messageId, array $setting, array $user, array $textbotlang, $keyboard): void
    {
        $options = CustomMenuSettings::availableOptions($setting, $user);
        if ($options === []) {
            self::unavailable($fromId, $messageId, 'custom_menu_unavailable', $keyboard);
            return;
        }
        $rows = [];
        foreach ($options as $option) {
            $rows[] = [self::button((string) $option['label'], 'cmn_o_' . $option['id'], (string) $option['style'])];
        }
        $rows[] = [self::button(self::backLabel($textbotlang), 'backuser', 'danger')];
        self::deliver($fromId, $messageId, MessageTemplates::get('custom_menu_title'), self::encode($rows));
    }

    private static function openOption(PDO $pdo, string $id, array &$user, $fromId, $callbackQueryId, $messageId, array $setting, array $textbotlang, $keyboard): ?bool
    {
        $config = CustomMenuSettings::load();
        $option = CustomMenuSettings::option($config, $id);
        if (empty($config['enabled']) || $option === null || !CustomMenuSettings::optionAvailable($option, $user)) {
            self::answer($callbackQueryId, MessageTemplates::plain('custom_menu_unavailable'));
            self::showMenu($fromId, $messageId, $setting, $user, $textbotlang, $keyboard);
            return null;
        }
        self::answer($callbackQueryId);
        if (self::requestPhone($fromId, $setting, $user, $textbotlang)) {
            return null;
        }
        $panels = CustomServiceQuote::eligiblePanels($pdo, $user);
        $panelId = (int) array_key_first($panels);
        $bounds = CustomServiceQuote::bounds($panels[$panelId], (string) ($user['agent'] ?? 'f'));
        $days = CustomServiceQuote::dayPresets($bounds, $config['day_presets'])[0];
        $gb = CustomServiceQuote::presets($config['gb_presets'], $bounds['min_gb'], $bounds['max_gb'])[0];
        self::render($fromId, $messageId, $config, $panels, $panelId, $days, $gb, false, $user, $setting, $textbotlang, null);
        return null;
    }

    private static function requestPhone($fromId, array $setting, array &$user, array $textbotlang): bool
    {
        $required = (($setting['get_number'] ?? '') == 'onAuthenticationphone') || (($setting['iran_number'] ?? '') == 'onAuthenticationiran');
        if (!$required || ($user['number'] ?? 'none') != 'none' || \Faoxima\Telegram\Support\Replies::rx_auth_skip_user($user)) {
            return false;
        }
        sendmessage($fromId, $textbotlang['users']['number']['Confirming'], $GLOBALS['request_contact'] ?? null, 'HTML');
        \Faoxima\Telegram\Navigation\Steps::step('get_number', $fromId);
        $user['step'] = 'get_number';
        return true;
    }

    private static function resolveSelection(PDO $pdo, array $config, array $user, int $panelId, int $days, int $gb, bool $fresh = false): ?array
    {
        $panels = CustomServiceQuote::eligiblePanels($pdo, $user, $fresh);
        if ($panels === []) {
            return null;
        }
        if (empty($config['show_panels']) || !isset($panels[$panelId])) {
            $panelId = (int) array_key_first($panels);
        }
        $bounds = CustomServiceQuote::bounds($panels[$panelId], (string) ($user['agent'] ?? 'f'));
        return [
            'panels' => $panels,
            'panel_id' => $panelId,
            'bounds' => $bounds,
            'days' => CustomServiceQuote::clampDays($bounds, $days),
            'gb' => CustomServiceQuote::clampGb($bounds, $gb),
        ];
    }

    private static function handleState(PDO $pdo, array $state, &$text, &$datain, array &$user, $fromId, $callbackQueryId, $messageId, array $setting, array $textbotlang, $keyboard): ?bool
    {
        $config = CustomMenuSettings::load();
        $option = CustomMenuSettings::option($config, CustomMenuSettings::BUY_OPTION);
        if (empty($config['enabled']) || $option === null || empty($option['enabled'])) {
            self::answer($callbackQueryId, MessageTemplates::plain('custom_menu_unavailable'));
            self::unavailable($fromId, $messageId, 'custom_menu_unavailable', $keyboard);
            return null;
        }
        $requestedPanel = (int) $state[1];
        $requestedDays = (int) $state[2];
        $requestedGb = (int) $state[3];
        $advanced = !empty($config['show_advanced']) && $state[4] === '1';
        $confirming = $state[5] === 'x';
        $selection = self::resolveSelection($pdo, $config, $user, $requestedPanel, $requestedDays, $requestedGb, $confirming);
        if ($selection === null) {
            self::answer($callbackQueryId);
            self::unavailable($fromId, $messageId, 'custom_buy_unavailable', $keyboard);
            return null;
        }
        if ($confirming) {
            $changed = $selection['panel_id'] !== $requestedPanel || $selection['days'] !== $requestedDays || $selection['gb'] !== $requestedGb;
            $panel = $selection['panels'][$selection['panel_id']];
            $reference = $state[6] ?? '';
            $quote = $changed ? null : CustomServiceQuote::quote($panel, $user, $requestedGb, $requestedDays);
            if ($quote === null || $reference === '' || !ExchangePricing::fxQuoteServerAmountMatches(
                $fromId, self::quoteKey($reference, $requestedPanel, $requestedDays, $requestedGb), $quote['final']
            )) {
                self::answer($callbackQueryId, MessageTemplates::plain('custom_buy_changed'));
                self::render($fromId, $messageId, $config, $selection['panels'], $selection['panel_id'], $selection['days'], $selection['gb'], $advanced, $user, $setting, $textbotlang, MessageTemplates::get('custom_buy_changed'));
                return null;
            }
            self::answer($callbackQueryId);
            return self::checkout($pdo, $panel, $selection['days'], $selection['gb'], $text, $datain, $user, $fromId, $setting, $textbotlang);
        }
        self::answer($callbackQueryId);
        self::render($fromId, $messageId, $config, $selection['panels'], $selection['panel_id'], $selection['days'], $selection['gb'], $advanced, $user, $setting, $textbotlang, null);
        return null;
    }

    private static function render($fromId, $messageId, array $config, array $panels, int $panelId, int $days, int $gb, bool $advanced, array $user, array $setting, array $textbotlang, ?string $notice): void
    {
        $agent = (string) ($user['agent'] ?? 'f');
        $panel = $panels[$panelId];
        $bounds = CustomServiceQuote::bounds($panel, $agent);
        $quote = CustomServiceQuote::quote($panel, $user, $gb, $days);
        if ($bounds === null || $quote === null) {
            self::unavailable($fromId, $messageId, 'custom_buy_unavailable', null);
            return;
        }
        $prices = CustomServiceQuote::unitPrices($panel, $agent, $gb, $days);
        $reference = bin2hex(random_bytes(8));
        $stored = ExchangePricing::fxQuotePut(
            $fromId, self::quoteKey($reference, $panelId, $days, $gb), $quote['final'], [], self::QUOTE_TTL_SECONDS
        );
        $balance = is_numeric($user['Balance'] ?? null) ? (float) $user['Balance'] : 0.0;
        $back = count(CustomMenuSettings::availableOptions($setting, $user)) > 1 ? self::ENTRY : 'backuser';
        $rows = self::purchaseRows($config, $panels, $panelId, $days, $gb, $advanced, $bounds, $quote, $prices, $balance, $stored ? $reference : '', $back, self::backLabel($textbotlang), $agent);
        $message = MessageTemplates::get('custom_buy_title');
        if ($notice !== null && $notice !== '') {
            $message = $notice . "\n\n" . $message;
        }
        self::deliver($fromId, $messageId, $message, self::encode($rows));
    }

    public static function previewRows(array $config, array $panels): array
    {
        $bounds = ['min_days' => 0, 'max_days' => 9999999, 'min_gb' => 1, 'max_gb' => 9999999, 'duration' => false];
        $days = in_array(30, $config['day_presets'], true) ? 30 : $config['day_presets'][0];
        $gb = in_array(100, $config['gb_presets'], true) ? 100 : $config['gb_presets'][0];
        $panelId = (int) array_key_first($panels);
        $prices = ['per_day' => 250, 'per_gb' => 5500];
        $data = $gb * $prices['per_gb'];
        $list = $days * $prices['per_day'] + $data;
        $offer = AutoDiscountRules::bestOffer('buy', 'custom', 0, (string) ($panels[$panelId]['code_panel'] ?? ''), $gb, $list, $data);
        $final = (int) round($list - $offer['amount']);
        $quote = ['list' => $list, 'final' => $final, 'savings' => $list - $final];
        $config['show_panels'] = $config['show_advanced'] = $config['show_savings'] = true;
        return self::purchaseRows($config, $panels, $panelId, $days, $gb, true, $bounds, $quote, $prices, 0, 'preview', self::ENTRY, MessageTemplates::plain('common_btn_back'), null);
    }

    private static function purchaseRows(
        array $config, array $panels, int $panelId, int $days, int $gb, bool $advanced, array $bounds,
        array $quote, array $prices, float $balance, string $reference, string $back, string $backLabel, ?string $agent
    ): array {
        $button = static function (string $key, string $label, string $callback, string $default = 'none', string $automatic = '') use ($config, $agent): array {
            $fallback = $automatic !== '' && !empty($config['auto_panel_colors']) ? $automatic : $default;
            $style = $config['buy_styles'][$key] ?? $fallback;
            if ($agent === null) {
                return ['key' => $key, 'text' => $label, 'style' => $style, 'default' => $default, 'automatic' => $automatic];
            }
            return ['text' => $label, 'callback_data' => $callback, 'style' => $style, '_rxpref' => 1];
        };
        $state = static function (int $p, int $d, int $g, bool $a, string $op = 's'): string {
            return 'cmn_b_' . $p . '_' . $d . '_' . $g . '_' . ($a ? '1' : '0') . '_' . $op;
        };
        $pick = static function (bool $same, string $callback): string {
            return $same ? self::NOOP : $callback;
        };
        $chunk = static function (array $buttons, int $size): array {
            return array_chunk($buttons, $size);
        };
        $rows = [];
        if (!empty($config['show_panels'])) {
            $rows[] = [$button('panel_title', MessageTemplates::plain('custom_buy_btn_panels'), self::NOOP, 'primary')];
            $panelButtons = [];
            foreach ($panels as $id => $row) {
                $candidateBounds = $agent === null ? null : CustomServiceQuote::bounds($row, $agent);
                $target = $candidateBounds === null ? $state((int) $id, $days, $gb, $advanced) : $state((int) $id, CustomServiceQuote::clampDays($candidateBounds, $days), CustomServiceQuote::clampGb($candidateBounds, $gb), $advanced);
                $automatic = self::PANEL_COLORS[(int) $id % count(self::PANEL_COLORS)];
                $panelButtons[] = $button('panel_' . $id, ((int) $id === $panelId ? '✅ ' : '') . (string) $row['name_panel'], $pick((int) $id === $panelId, $target), 'none', $automatic);
            }
            foreach ($chunk($panelButtons, 3) as $line) {
                $rows[] = $line;
            }
        }
        $dayTitle = $prices['per_day'] !== null
            ? MessageTemplates::plain('custom_buy_btn_days_title', ['price' => number_format((float) $prices['per_day'])])
            : MessageTemplates::plain('custom_buy_btn_days_title_tariff');
        $rows[] = [$button('day_title', $dayTitle, self::NOOP, 'primary')];
        $dayButtons = [];
        foreach (CustomServiceQuote::dayPresets($bounds, $config['day_presets']) as $value) {
            $dayLabel = $value === 0
                ? MessageTemplates::plain('custom_buy_btn_day_unlimited')
                : MessageTemplates::plain('custom_buy_btn_day', ['value' => $value]);
            $dayButtons[] = $button('day_' . $value, ($value === $days ? '✅ ' : '') . $dayLabel, $pick($value === $days, $state($panelId, $value, $gb, $advanced)));
        }
        foreach ($chunk($dayButtons, 3) as $line) {
            $rows[] = $line;
        }
        $selectedDayLabel = $days === 0
            ? MessageTemplates::plain('custom_buy_btn_days_selected_unlimited')
            : MessageTemplates::plain('custom_buy_btn_days_selected', ['value' => $days]);
        $rows[] = [$button('day_selected', $selectedDayLabel, self::NOOP)];
        $gbTitle = MessageTemplates::plain('custom_buy_btn_gb_title', ['price' => number_format((float) ($prices['per_gb'] ?? 0))]);
        $rows[] = [$button('gb_title', $gbTitle, self::NOOP, 'primary')];
        $gbButtons = [];
        foreach (CustomServiceQuote::presets($config['gb_presets'], $bounds['min_gb'], $bounds['max_gb']) as $value) {
            $gbButtons[] = $button('gb_' . $value, ($value === $gb ? '✅ ' : '') . MessageTemplates::plain('custom_buy_btn_gb', ['value' => $value]), $pick($value === $gb, $state($panelId, $days, $value, $advanced)));
        }
        foreach ($chunk($gbButtons, 3) as $line) {
            $rows[] = $line;
        }
        $rows[] = [$button('gb_selected', MessageTemplates::plain('custom_buy_btn_gb_selected', ['value' => $gb]), self::NOOP)];
        if (!empty($config['show_advanced'])) {
            if ($advanced) {
                $dayLine = [$button('day_label', MessageTemplates::plain('custom_buy_btn_days_label'), self::NOOP, 'primary')];
                $gbLine = [$button('gb_label', MessageTemplates::plain('custom_buy_btn_gb_label'), self::NOOP, 'primary')];
                foreach (self::STEP_ADJUST as $delta) {
                    $label = ($delta < 0 ? '➖ ' : '➕ ') . abs($delta);
                    $nextDays = CustomServiceQuote::adjustDays($bounds, $days, $delta);
                    $nextGb = CustomServiceQuote::clampGb($bounds, $gb + $delta);
                    $dayLine[] = $button('day_step_' . $delta, $label, $pick($nextDays === $days, $state($panelId, $nextDays, $gb, true)));
                    $gbLine[] = $button('gb_step_' . $delta, $label, $pick($nextGb === $gb, $state($panelId, $days, $nextGb, true)));
                }
                $rows[] = $dayLine;
                $rows[] = $gbLine;
            }
            $rows[] = [$button('advanced', MessageTemplates::plain($advanced ? 'custom_buy_btn_advanced_close' : 'custom_buy_btn_advanced_open'), $state($panelId, $days, $gb, !$advanced))];
        }
        if (!empty($config['show_savings']) && ($agent === null || $quote['savings'] >= 1)) {
            $rows[] = [$button('savings', MessageTemplates::plain('custom_buy_btn_savings', [
                'list' => number_format($quote['list']),
                'final' => number_format($quote['final']),
                'savings' => number_format($quote['savings']),
            ]), self::NOOP, 'primary')];
        }
        $payKey = $quote['final'] > 0 && $balance >= $quote['final'] ? 'custom_buy_btn_balance' : 'custom_buy_btn_pay';
        if ($reference !== '') {
            $rows[] = [$button('pay', MessageTemplates::plain($payKey, ['price' => number_format($quote['final'])]), $state($panelId, $days, $gb, $advanced, 'x') . '_' . $reference, 'success')];
        } else {
            $rows[] = [$button('pay', MessageTemplates::plain('custom_buy_retry_quote'), $state($panelId, $days, $gb, $advanced), 'primary')];
        }
        $rows[] = [$button('back', $backLabel, $back, 'danger')];
        return $rows;
    }

    private static function quoteKey(string $reference, int $panelId, int $days, int $gb): string
    {
        return ExchangePricing::fxQuoteContextKey('custom_menu_buy', "$reference:$panelId:$days:$gb");
    }

    private static function checkout(PDO $pdo, array $panel, int $days, int $gb, &$text, &$datain, array &$user, $fromId, array $setting, array $textbotlang): ?bool
    {
        if (self::requestPhone($fromId, $setting, $user, $textbotlang)) {
            return null;
        }
        if (\Faoxima\Telegram\Bootstrap\LocalizationHelpers::purchaseNotesEnabled($setting, $user)) {
            $noteStep = 'cmn_note_' . (int) $panel['id'] . '_' . $days . '_' . $gb;
            sendmessage($fromId, $textbotlang['users']['sell']['notestep'], $GLOBALS['backuser'] ?? null, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step($noteStep, $fromId);
            $user['step'] = $noteStep;
            return null;
        }
        \Faoxima\Telegram\Conversation\ConversationData::rx_write_conversation_data($fromId, $user, 'clear', 'name_panel', (string) $panel['name_panel']);
        return self::handoff($panel, $days, $gb, $text, $datain, $user, $fromId, $textbotlang);
    }

    private static function receiveNote(PDO $pdo, &$text, &$datain, array &$user, $fromId, array $setting, array $textbotlang, $keyboard, int $panelId, int $days, int $gb): ?bool
    {
        $config = CustomMenuSettings::load();
        $option = CustomMenuSettings::option($config, CustomMenuSettings::BUY_OPTION);
        $selection = !empty($config['enabled']) && $option !== null && !empty($option['enabled'])
            ? self::resolveSelection($pdo, $config, $user, $panelId, $days, $gb, true) : null;
        if ($selection === null || $selection['panel_id'] !== $panelId || $selection['days'] !== $days || $selection['gb'] !== $gb
            || CustomServiceQuote::quote($selection['panels'][$panelId], $user, $gb, $days) === null) {
            \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
            $user['step'] = 'home';
            sendmessage($fromId, MessageTemplates::get($selection === null ? 'custom_buy_unavailable' : 'custom_buy_changed'), $keyboard, 'HTML');
            return null;
        }
        $panel = $selection['panels'][$panelId];
        \Faoxima\Telegram\Conversation\ConversationData::rx_write_conversation_data($fromId, $user, 'clear', 'nameconfig', (string) $text);
        \Faoxima\Telegram\Conversation\ConversationData::rx_write_conversation_data($fromId, $user, 'save', 'name_panel', (string) $panel['name_panel']);
        return self::handoff($panel, $days, $gb, $text, $datain, $user, $fromId, $textbotlang);
    }

    private static function handoff(array $panel, int $days, int $gb, &$text, &$datain, array &$user, $fromId, array $textbotlang): bool
    {
        $volume = (string) $gb;
        \Faoxima\Core\Database\Db::update('user', 'Processing_value_one', $volume, 'id', $fromId);
        $user['Processing_value_one'] = $volume;
        $needsUsername = \Faoxima\Telegram\Support\FeatureFunctionsHelpers::rxPurchaseNeedsUsername((string) ($panel['MethodUsername'] ?? ''), (string) ($textbotlang['users']['customusername'] ?? ''));
        $nextStep = $needsUsername ? 'getvolumecustomusername' : 'getvolumecustomuser';
        \Faoxima\Telegram\Navigation\Steps::step($nextStep, $fromId);
        $user['step'] = $nextStep;
        $text = (string) $days;
        $datain = '';
        return true;
    }
}
