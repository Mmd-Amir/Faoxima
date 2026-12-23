<?php

namespace Faoxima\Telegram\Support;

use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Payments\Settlement\InvoiceActions;
use PDO;
use Throwable;

final class OpenInvoiceNotice
{
    public static function show(PDO $pdo, $userId, $messageId, array $row, string $retry = '', string $context = ''): void
    {
        $summary = InvoiceActions::summary($pdo, $row);
        $order = $summary['order_id'];
        $rows = self::trackingButtons($row, $summary);
        if ($summary['cancel_eligible']) {
            $key = $summary['cancel_mode'] === 'abandon'
                ? 'payment_btn_' . $summary['method'] . '_cancel_new'
                : ($retry !== '' ? 'payment_open_cancel_new' : 'payment_open_cancel_only');
            $rows[] = [self::button($key, self::callback('ask', $order, $retry, $context))];
        }
        self::deliver($userId, $messageId, self::notice($summary), $rows);
    }

    public static function onStart($userId): void
    {
        global $pdo;
        if (!($pdo instanceof PDO)) {
            return;
        }
        try {
            $stmt = $pdo->prepare("SELECT * FROM Payment_report WHERE id_user = ?
                AND payment_Status IN ('Unpaid','AwaitingHash','pending','waiting','processing','reconciling','manual_review','ManualPending')
                AND COALESCE(direct_payment_done, 0) = 0
                AND Payment_Method NOT IN ('cart to cart','carttocart_pv')
                ORDER BY id DESC LIMIT 20");
            $stmt->execute([(string) $userId]);
            $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $seen = [];
            foreach ($reports as $row) {
                $method = InvoiceActions::method($row);
                $summary = InvoiceActions::summary($pdo, $row);
                $created = strtotime(str_replace('/', '-', (string) $row['time']));
                if (isset($seen[$method])
                    || !empty($row[$method . '_abandoned_at'])
                    || ($method === 'customgw' && $summary['status'] === 'Unpaid' && !$summary['resumable']
                        && \Faoxima\Payments\Gateways\CustomGateway\Store::attempt($pdo, (string) $row['id_order']) === null)
                    || (!$summary['resumable'] && $summary['status'] === 'Unpaid' && $created < time() - 86400)) {
                    continue;
                }
                $seen[$method] = true;
                self::show($pdo, $userId, 0, $row);
            }
        } catch (Throwable $e) {
            error_log('[open invoice notice] ' . $e->getMessage());
        }
    }

    public static function handle(PDO $pdo, $settings, $userId, $messageId, $queryId, array $user, string $action, string $order, string $retry = '', string $context = '', bool $separatePrompt = false): void
    {
        $row = InvoiceActions::find($pdo, (string) $userId, $order);
        if ($row === null) {
            if ($queryId) {
                telegram('answerCallbackQuery', ['callback_query_id' => $queryId, 'text' => MessageTemplates::plain('payment_open_not_found'), 'show_alert' => true]);
            }
            return;
        }
        if ($queryId) {
            telegram('answerCallbackQuery', ['callback_query_id' => $queryId, 'cache_time' => 0]);
        }
        if ($action === 'dismiss') {
            deletemessage($userId, $messageId);
            return;
        }
        $summary = InvoiceActions::summary($pdo, $row);
        if ($action === 'back') {
            self::show($pdo, $userId, $messageId, $row, $retry, $context);
            return;
        }
        if ($action === 'yes') {
            $key = (string) ($user['Processing_value_tow'] ?? '') . '|' . (string) ($user['Processing_value_one'] ?? '');
            $sameRequest = $retry !== '' && $context !== '' && hash_equals($context, self::context($user));
            $checkout = $sameRequest ? Checkout::findForKey($pdo, $userId, $key) : null;
            $result = InvoiceActions::cancel($pdo, $settings, (string) $userId, $order, (string) ($checkout['checkout_id'] ?? ''), true);
            $fresh = InvoiceActions::find($pdo, (string) $userId, $order) ?? $row;
            $rows = self::trackingButtons($fresh, InvoiceActions::summary($pdo, $fresh));
            if ($result['kind'] === 'cancelled' && $sameRequest) {
                $rows = [[self::button('payment_open_replacement', 'payretry:' . $retry . ':' . $context)]];
            } elseif ($result['kind'] === 'cancelled') {
                $rows[] = [self::button('payment_btn_back_account', 'account')];
            } elseif ($result['kind'] !== 'cancelled') {
                $rows[] = [self::button('payment_btn_back', self::callback('back', $order, $retry, $context))];
            }
            self::deliver($userId, $messageId, htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), $rows);
            return;
        }
        if ($action === 'ask' && $summary['cancel_eligible']) {
            $mode = $summary['cancel_mode'];
            $warning = $mode === 'abandon'
                ? 'payment_' . $summary['method'] . '_cancel_confirm' : 'payment_open_confirm_' . $mode;
            $confirm = $mode === 'abandon'
                ? 'payment_btn_' . $summary['method'] . '_confirm_abandon' : 'payment_btn_cancel_confirm_yes';
            self::deliver($userId, $separatePrompt ? 0 : $messageId, self::notice($summary) . "\n\n" . MessageTemplates::get($warning), [
                [self::button($confirm, self::callback('yes', $order, $retry, $context))],
                [self::button('payment_btn_back', self::callback($separatePrompt ? 'dismiss' : 'back', $order, $retry, $context))],
            ]);
            return;
        }
        $states = [
            'unpaid' => 'در انتظار پرداخت',
            'awaitinghash' => empty($row['crypto_tx_hash']) ? 'در انتظار شناسه تراکنش' : 'در انتظار بررسی پرداخت',
            'paid' => 'پرداخت تأیید شد',
            'cancelled' => 'بسته شده',
            'expire' => 'منقضی شده',
            'reject' => 'ناموفق',
        ];
        $text = self::notice($summary) . "\n\n" . MessageTemplates::get('payment_open_status', [
            'status' => $states[strtolower($summary['status'])] ?? 'در حال بررسی',
        ]);
        if ($action === 'ask') {
            $text .= "\n" . MessageTemplates::get('payment_open_cancel_unavailable');
        }
        self::deliver($userId, $messageId, $text, self::trackingButtons($row, $summary, false));
    }

    public static function context(array $user): string
    {
        $keys = ['step', 'Processing_value', 'Processing_value_one', 'Processing_value_tow', 'Processing_value_four'];
        $values = array_map(static fn ($key) => (string) ($user[$key] ?? ''), $keys);
        return substr(hash('sha256', serialize($values)), 0, 12);
    }

    private static function trackingButtons(array $row, array $summary, bool $fallback = true): array
    {
        global $domainhosts;
        $method = $summary['method'];
        $order = $summary['order_id'];
        $label = $summary['resumable'] ? 'payment_btn_gateway_invoice_continue' : 'payment_open_status_btn';
        $prefix = match ($method) {
            'atlaspay' => ($row['atlaspay_gateway_mode'] ?? '') === 'custom' ? 'apc_view_' : '',
            'tonpay' => ($row['tonpay_gateway_mode'] ?? '') === 'custom' ? 'tpc_view_' : '',
            'rialit' => 'rl_view_',
            'tetraminator' => 'tm_view_',
            'blufox' => 'bfx_view_',
            'customgw' => $summary['resumable'] ? 'cgw_view_' : 'cgw_chk_',
            'cart to cart', 'carttocart_pv' => $summary['resumable'] ? 'ccresume_' : '',
            default => '',
        };
        $rows = [];
        if ($prefix !== '' && strlen($prefix . $order) <= 64) {
            $rows[] = [self::button($label, $prefix . $order)];
        } elseif (($url = InvoiceActions::link($row)) !== '') {
            $rows[] = [['text' => MessageTemplates::plain($label), 'url' => $url]];
        }
        if ($method === 'dornapal' && in_array(strtolower($summary['status']), ['unpaid', 'cancelled', 'expire'], true)) {
            $rows[] = [self::button('payment_open_status_btn', 'dornapal_check:' . $order)];
        }
        $url = 'https://' . trim((string) $domainhosts) . '/app/#/watch/' . rawurlencode($order);
        if (!empty($domainhosts) && filter_var($url, FILTER_VALIDATE_URL)) {
            $rows[] = [[
                'text' => MessageTemplates::plain($rows === [] ? $label : 'payment_open_status_btn'),
                'web_app' => ['url' => $url . ($rows === [] && $summary['resumable'] ? '' : '/status')],
            ]];
        } elseif ($rows === [] && $fallback) {
            $rows[] = [self::button('payment_open_status_btn', self::callback('view', $order))];
        }
        return $rows;
    }

    private static function callback(string $action, string $order, string $retry = '', string $context = ''): string
    {
        $base = 'payinv:' . $action . ':' . $order;
        $data = $base . ':' . $retry . ':' . $context;
        return $retry !== '' && strlen($data) <= 64 ? $data : $base;
    }

    private static function button(string $template, string $data): array
    {
        return ['text' => MessageTemplates::plain($template), 'callback_data' => $data];
    }

    private static function notice(array $summary): string
    {
        return MessageTemplates::get('payment_open_notice', [
            'gateway' => $summary['method_label'], 'order_id' => $summary['order_id'], 'amount' => number_format($summary['amount']),
        ]);
    }

    private static function deliver($userId, $messageId, string $text, array $rows): void
    {
        $keyboard = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
        if ((int) $messageId > 0) {
            $edited = Editmessagetext($userId, $messageId, $text, $keyboard, 'HTML');
            if (is_array($edited) && !empty($edited['ok'])) {
                return;
            }
        }
        sendmessage($userId, $text, $keyboard, 'HTML');
    }
}
