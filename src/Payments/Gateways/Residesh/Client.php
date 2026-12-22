<?php

namespace Faoxima\Payments\Gateways\Residesh;

/**
 * Residesh: card to card, confirmed automatically, paid into the shop's own card.
 *
 * The bot asks Residesh for an order (POST /api/v1/orders, with this bot's order
 * id as `ref`) and shows the buyer the shop's card and the exact amount. When the
 * payment arrives, Residesh posts a signed notice to payment/residesh.php, and the
 * resideshcheck cron asks about open orders as a second way in. Both end in
 * settle(), which always reads the order from Residesh itself and credits only a
 * paid order with this invoice's ref and at least the billed amount.
 */
final class Client
{
    public static function endpoint()
    {
        $url = rtrim(trim((string) \Faoxima\Core\Database\Db::getPaySettingValue('urlresidesh', '')), '/');
        // https only: the key rides in a header on every call.
        if ($url === '' || stripos($url, 'https://') !== 0 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        return $url;
    }

    public static function apiKey()
    {
        $key = trim((string) \Faoxima\Core\Database\Db::getPaySettingValue('apiresidesh', ''));
        return $key === '0' ? '' : $key;
    }

    public static function isReady()
    {
        return (string) \Faoxima\Core\Database\Db::getPaySettingValue('statusresidesh', 'offresidesh') === 'onresidesh'
            && self::endpoint() !== null && self::apiKey() !== '';
    }

    public static function request(string $method, string $path, ?array $body = null): array
    {
        $endpoint = self::endpoint();
        $key = self::apiKey();
        if ($endpoint === null || $key === '') {
            return ['ok' => false, 'status_code' => 0, 'data' => null, 'message' => 'آدرس فروشگاه یا کلید رسیدش ثبت نشده است'];
        }
        $curl = curl_init();
        $options = [
            CURLOPT_URL => $endpoint . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $key,
            ],
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($curl, $options);
        $raw = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        unset($curl);
        if ($raw === false) {
            return ['ok' => false, 'status_code' => 0, 'data' => null, 'message' => 'خطا در ارتباط با رسیدش'];
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            error_log('[residesh] invalid response ' . $code . ': ' . mb_substr((string) $raw, 0, 300));
            return ['ok' => false, 'status_code' => $code, 'data' => null, 'message' => 'پاسخ نامعتبر از رسیدش'];
        }
        return [
            'ok' => $code >= 200 && $code < 300,
            'status_code' => $code,
            'data' => $data,
            'message' => (string) ($data['detail'] ?? ($data['message'] ?? '')),
        ];
    }

    /** A new order for $amount_toman, with this bot's order id as ref. */
    public static function createPayment($order_id, $amount_toman): array
    {
        $answer = self::request('POST', '/api/v1/orders', [
            'amount_toman' => (int) $amount_toman,
            'ref' => (string) $order_id,
        ]);
        $data = is_array($answer['data']) ? $answer['data'] : [];
        if (!$answer['ok'] || (int) ($data['order_id'] ?? 0) < 1) {
            return [
                'success' => false,
                'message' => $answer['message'] !== '' ? $answer['message'] : 'ساخت سفارش در رسیدش ناموفق بود',
            ];
        }
        if ((string) ($data['ref'] ?? '') !== (string) $order_id) {
            return ['success' => false, 'message' => 'پاسخ نامعتبر از رسیدش'];
        }
        return [
            'success' => true,
            'authority' => (string) (int) $data['order_id'],
            'card' => [
                'number' => (string) ($data['card_number'] ?? ''),
                'holder' => (string) ($data['card_holder'] ?? ''),
                'bank' => (string) ($data['bank'] ?? ''),
            ],
            'payable_rial' => (int) ($data['pay_rial'] ?? 0),
            'payable_toman' => (int) ($data['pay_toman'] ?? 0),
            'minutes_left' => max(1, (int) ceil(((int) ($data['expires_at'] ?? 0) - time()) / 60)),
        ];
    }

    /** True when $signature is the HMAC-SHA256 of $raw with this bot's key. */
    public static function signatureOk(string $raw, string $signature): bool
    {
        $key = self::apiKey();
        return $key !== '' && $signature !== ''
            && hash_equals(hash_hmac('sha256', $raw, $key), strtolower(trim($signature)));
    }

    /**
     * Ask Residesh about one Payment_report row and credit it if it is paid.
     * Returns paid, already, pending, closed or error. Safe to call from the
     * notice and the cron at the same time: the confirmation credits once.
     */
    public static function settle(array $row, string $via = 'notice'): string
    {
        if (($row['Payment_Method'] ?? '') !== 'residesh') {
            return 'error';
        }
        if (($row['payment_Status'] ?? '') === 'paid') {
            return 'already';
        }
        $residId = (int) ($row['dec_not_confirmed'] ?? 0);
        if ($residId < 1) {
            return 'error';
        }
        $answer = self::request('GET', '/api/v1/orders/' . $residId);
        if (!$answer['ok'] || !is_array($answer['data'])) {
            return 'error';
        }
        $order = $answer['data'];
        $status = (string) ($order['status'] ?? '');
        $orderId = (string) $row['id_order'];
        if ($status === 'expired' || $status === 'cancelled') {
            \Faoxima\Payments\Settlement\ConfirmationFunctions::payment_mark_expired($orderId);
            return 'closed';
        }
        $matches = $status === 'paid'
            && (string) ($order['ref'] ?? '') === $orderId
            && (int) ($order['amount_toman'] ?? 0) >= (int) ($row['price'] ?? 0);
        if (!$matches) {
            return 'pending';
        }
        $result = \Faoxima\Payments\Settlement\ConfirmationFunctions::payment_confirm_paid($orderId, 'chashbackresidesh', [
            'method' => 'رسیدش 💳',
            'extra_lines' => array_filter([
                '🔗 شماره سفارش رسیدش: ' . $residId,
                $via === 'cron' ? '🔁 تایید از طریق بررسی خودکار' : '',
            ]),
        ]);
        if (!empty($result['verified'])) {
            return 'paid';
        }
        return ($result['reason'] ?? '') === 'cancelled' ? 'closed' : 'error';
    }
}
