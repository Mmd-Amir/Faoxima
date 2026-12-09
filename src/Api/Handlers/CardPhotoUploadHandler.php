<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use CURLFile;
use Throwable;

final class CardPhotoUploadHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    public function handle(): void
    {
        $this->requireMethod('POST');

        $orderId = \Faoxima\Api\Runtime\Input::string($_POST, 'order_id');
        if ($orderId === '') {
            \Faoxima\Api\Runtime\Response::badRequest('order_id is required');
        }

        if (!isset($_FILES['photo']) || !is_array($_FILES['photo'])) {
            \Faoxima\Api\Runtime\Response::badRequest('photo file is required');
        }
        $f = $_FILES['photo'];
        if ((int)($f['error'] ?? 99) !== UPLOAD_ERR_OK) {
            \Faoxima\Api\Runtime\Response::badRequest('photo upload error: ' . ($f['error'] ?? 'unknown'));
        }
        if ((int)($f['size'] ?? 0) > 8 * 1024 * 1024) {
            \Faoxima\Api\Runtime\Response::badRequest('photo too large (max 8 MB)');
        }
        $tmp = (string)($f['tmp_name'] ?? '');
        if ($tmp === '' || !is_readable($tmp)) {
            \Faoxima\Api\Runtime\Response::badRequest('photo not accessible on server');
        }

        $payment = \Faoxima\Api\Runtime\Db::fetchOne(
            "SELECT * FROM Payment_report
              WHERE id_order = :o AND id_user = :u AND payment_Status = 'Unpaid'
              LIMIT 1",
            [':o' => $orderId, ':u' => $this->user['id']]
        );
        if ($payment === null || (string) ($payment['Payment_Method'] ?? '') === \Faoxima\Payments\Gateways\Blufox\Settings::METHOD) {
            \Faoxima\Api\Runtime\Response::notFound('Payment record not found or already processed');
        }

        global $APIKEY;
        $apiKey = is_string($APIKEY ?? null) ? $APIKEY : '';
        if ($apiKey === '') {
            $rowKey = \Faoxima\Core\Database\Db::select('setting', 'token_bot', null, null, 'select');
            $apiKey = is_array($rowKey) ? (string)($rowKey['token_bot'] ?? '') : '';
        }
        if ($apiKey === '') {
            \Faoxima\Api\Runtime\Response::fail(503, '❌ توکن ربات روی سرور تنظیم نشده است.');
        }

        $fileId = $this->uploadPhotoGetFileId($apiKey, $this->user['id'], $tmp, (string)($f['type'] ?? 'image/jpeg'));
        if ($fileId === null) {
            \Faoxima\Api\Runtime\Response::fail(502, '❌ آپلود تصویر کارت به سرور تلگرام ناموفق بود. لطفاً دوباره تلاش کنید.');
        }

        $cardLast4 = \Faoxima\Api\Runtime\Input::string($_POST, 'card_last4');
        if ($cardLast4 !== '' && !preg_match('/^\d{4}$/', $cardLast4)) {
            \Faoxima\Api\Runtime\Response::badRequest('card_last4 must be exactly 4 digits');
        }

        try {
            $pdo = \Faoxima\Api\Runtime\Db::pdo();
            if ($cardLast4 !== '') {
                $stmt = $pdo->prepare(
                    "UPDATE Payment_report SET card_photo_file_id = :fid, card_last4 = :l4
                      WHERE id_order = :o AND id_user = :u AND payment_Status = 'Unpaid'"
                );
                $stmt->execute([':fid' => $fileId, ':l4' => $cardLast4, ':o' => $orderId, ':u' => $this->user['id']]);
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE Payment_report SET card_photo_file_id = :fid
                      WHERE id_order = :o AND id_user = :u AND payment_Status = 'Unpaid'"
                );
                $stmt->execute([':fid' => $fileId, ':o' => $orderId, ':u' => $this->user['id']]);
            }
        } catch (Throwable $e) {
            \Faoxima\Api\Runtime\Logger::warn('card_photo_file_id update failed', ['err' => $e->getMessage()]);
            \Faoxima\Api\Runtime\Response::fail(500, '❌ خطا در ثبت اطلاعات. لطفاً دوباره تلاش کنید.');
        }

        $sbvView = method_exists(\Faoxima\Payments\Receipts\ReceiptRuntime::class, 'rx_sbv_public_view') ? \Faoxima\Payments\Receipts\ReceiptOrders::publicView(\Faoxima\Api\Runtime\Db::pdo(), $orderId) : null;
        $destination = \Faoxima\Payments\Receipts\CardDestination::payload(
            \Faoxima\Payments\Receipts\CardDestination::resolve(\Faoxima\Api\Runtime\Db::pdo(), $payment),
            $sbvView === null || !empty($sbvView['receipt_enabled'])
        );

        \Faoxima\Api\Runtime\Response::ok($destination + [
            'order_id'      => $orderId,
            'amount'        => (int)($payment['price'] ?? 0),
            'amount_rial'   => (int)($payment['price'] ?? 0) * 10,
            'message'       => $destination['destination_unavailable'] ? $destination['destination_note'] : '✅ عکس کارت ثبت شد. حالا مبلغ را واریز کنید.',
        ]);
    }

    private function uploadPhotoGetFileId(string $apiKey, $userId, string $localPath, string $mime): ?string
    {
        $tg = telegram('sendPhoto', [
            'chat_id' => (string) $userId,
            'caption' => '🪪 عکس کارت بانکی شما برای این پرداخت ثبت شد.',
            'parse_mode' => 'HTML',
            'photo' => new CURLFile($localPath, $mime, 'card.jpg'),
            '_rx_curl_timeout' => 30,
        ], $apiKey);
        if (empty($tg['ok'])) {
            \Faoxima\Api\Runtime\Logger::warn('CardPhotoUpload sendPhoto rejected', ['desc' => $tg['description'] ?? '']);
            return null;
        }
        $sizes = $tg['result']['photo'] ?? [];
        if (!is_array($sizes) || !$sizes) { return null; }
        $best = end($sizes);
        return is_array($best) ? (string) ($best['file_id'] ?? '') : null;
    }
}
