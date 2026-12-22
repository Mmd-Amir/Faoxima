<?php
/**
 * Residesh payment notice. Residesh POSTs here when an order is paid:
 *   {"event":"order.paid","order_id":41,"ref":"<id_order>",...}
 *   header X-Residesh-Signature = hex(HMAC-SHA256(API key, raw body))
 *
 * The notice only names an order. Client::settle() then asks Residesh for that
 * order and credits it only when it is paid, carries this invoice's ref and is
 * not below the billed price, so a forged notice cannot pay anything. The
 * resideshcheck cron is a second way in when a notice is late or lost.
 */
ini_set('error_log', 'error_log');
ini_set('display_errors', '0');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}
require_once __DIR__ . '/../src/bootstrap.php';

use Faoxima\Payments\Gateways\Residesh\Client;

function residesh_notice_answer(int $code, string $status)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => $status], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    residesh_notice_answer(405, 'POST only');
}
if (!\Faoxima\Core\Database\Db::runtimeReady()) {
    residesh_notice_answer(503, 'not ready');
}
$raw = (string) file_get_contents('php://input');
$signature = (string) ($_SERVER['HTTP_X_RESIDESH_SIGNATURE'] ?? '');
if ($raw === '' || !Client::signatureOk($raw, $signature)) {
    residesh_notice_answer(401, 'invalid signature');
}
$data = json_decode($raw, true);
if (!is_array($data)) {
    residesh_notice_answer(400, 'invalid json');
}
if (($data['event'] ?? '') !== 'order.paid') {
    residesh_notice_answer(200, 'ignored');
}
$ref = substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($data['ref'] ?? '')), 0, 64);
$row = $ref !== '' ? \Faoxima\Core\Database\Db::select('Payment_report', '*', 'id_order', $ref, 'select') : null;
if (!is_array($row) || ($row['Payment_Method'] ?? '') !== 'residesh') {
    // 200, not 404: an order this bot does not know never becomes known, and a
    // non-2xx answer makes Residesh keep retrying it for hours.
    residesh_notice_answer(200, 'unknown order');
}
$result = Client::settle($row, 'notice');
if ($result === 'error') {
    // Not 2xx, so Residesh tries again later; the cron is a second way in.
    residesh_notice_answer(502, 'could not confirm with Residesh');
}
residesh_notice_answer(200, $result);
