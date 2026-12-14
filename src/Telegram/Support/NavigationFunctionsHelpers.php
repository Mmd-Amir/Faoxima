<?php

namespace Faoxima\Telegram\Support;

final class NavigationFunctionsHelpers
{
    public static function rxConfigDeliveryNotice(string $status, string $failure = '❌ ارسال فایل کانفیگ ناموفق بود.'): string
{
    return [
        'partial' => '⚠️ بخشی از فایل‌ها یا توضیحات ارسال نشد. برای پیگیری با پشتیبانی تماس بگیرید.',
        'unknown' => '⏳ ارسال همه فایل‌ها یا توضیحات تأیید نشد. برای پیگیری با پشتیبانی تماس بگیرید.',
    ][$status] ?? $failure;
}

    public static function rxBotCanPickDuration($fromId, $user, $duration): bool
{
    if (!in_array($user['step'] ?? '', ['getvolumecustomusername', 'getvolumecustomuser', 'getvolumecustomusernameom', 'getvolumecustomuserom', 'getvolumecustomuserforextend'], true)) {
        return false;
    }
    $state = json_decode((string) $user['Processing_value'], true);
    if (($user['step'] ?? '') === 'getvolumecustomuserforextend') {
        $invoice = \Faoxima\Core\Database\Db::select('invoice', '*', 'id_invoice', $state['id_invoice'] ?? '', 'select');
        if ((string) ($invoice['id_user'] ?? '') !== (string) $fromId) {
            return false;
        }
        $panelName = $invoice['Service_location'];
    } else {
        $panelName = is_array($state) ? ($state['name_panel'] ?? '') : $user['Processing_value'];
    }
    $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $panelName, 'select');
    return is_array($panel) && \Faoxima\Orders\Pricing\CustomDuration::fx_duration_config($panel, $user['agent'])['enabled']
        && isset(\Faoxima\Orders\Pricing\CustomDuration::fx_duration_tariffs($panel, $user['agent'])[(int) $duration]);
}

    public static function rxBotServiceProductButtons(array $products, string $panelCallback): array
    {
        asort($products, SORT_NATURAL | SORT_FLAG_CASE);
        $buttons = [];
        foreach ($products as $key => $label) {
            $buttons[] = [['text' => $label, 'callback_data' => "{$panelCallback}:{$key}:1"]];
        }
        return $buttons;
    }

    public static function rxBotServiceUsernameButtons(array $services, int $requestedPage, string $callbackPrefix, bool $showNotes, array $pageLabels, string $serviceCallbackPrefix = 'quickview_'): array
    {
        [$rows, $pagination] = self::rxBotServiceUsernameButtonRows($services, $requestedPage, $callbackPrefix, $showNotes, $pageLabels, $serviceCallbackPrefix);
        if ($pagination !== []) {
            $rows[] = $pagination;
        }
        return $rows;
    }

    public static function rxBotServiceUsernameButtonRows(array $services, int $requestedPage, string $callbackPrefix, bool $showNotes, array $pageLabels, string $serviceCallbackPrefix = 'quickview_', bool $displayPanelUsername = false): array
    {
        $perPage = 5;
        $totalPages = (int) ceil(count($services) / $perPage);
        $page = max(1, min($requestedPage, $totalPages));
        $buttons = [];
        foreach (array_slice($services, ($page - 1) * $perPage, $perPage) as $service) {
            $note = $showNotes && trim((string) ($service['note'] ?? '')) !== '' ? ' | ' . $service['note'] : '';
            $suffix = \Faoxima\Services\Delivery\ServiceDelivery::rxServiceListStatusSuffix($service);
            $username = (string) ($service['username'] ?? '');
            if ($displayPanelUsername && !empty($service['Service_location'])) {
                $username = \Faoxima\Services\Panels\Drivers\Connector::savedPanelUsername((string) $service['Service_location'], $username);
            }
            $buttons[] = [[
                'text' => '✨' . $username . $note . $suffix . '✨',
                'callback_data' => $serviceCallbackPrefix . $service['id_invoice'],
            ]];
        }

        $pagination = [];
        if ($page > 1) {
            $pagination[] = [
                'text' => $pageLabels['previous'],
                'callback_data' => $callbackPrefix . ':' . ($page - 1),
                '_rxcolor' => 'subscription_list:previous',
            ];
        }
        if ($page < $totalPages) {
            $pagination[] = [
                'text' => $pageLabels['next'],
                'callback_data' => $callbackPrefix . ':' . ($page + 1),
                '_rxcolor' => 'subscription_list:next',
            ];
        }
        return [$buttons, $pagination];
    }

    public static function rxBotResetPendingTransfer($pdo, $fromId, array &$user): void
{
    $stmt = $pdo->prepare("UPDATE user SET Processing_value = '0', Processing_value_one = '', Processing_value_tow = '0' WHERE id = ?");
    $stmt->execute([$fromId]);
    if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCacheRow')) {
        \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('user', 'id', $fromId);
    }
    $user['step'] = 'home';
    $user['Processing_value'] = '0';
    $user['Processing_value_one'] = '';
    $user['Processing_value_tow'] = '0';
    \Faoxima\Telegram\Navigation\Steps::step('home', $fromId);
}
}
