<?php

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Gateways\Dornapal\Client;
use Faoxima\Payments\Gateways\Dornapal\Invoices;
use Faoxima\Payments\Gateways\Dornapal\Presentation;

ini_set('display_errors', '0');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../src/bootstrap.php';

function dornapalRespond(int $code, string $status): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['status' => $status]);
    exit;
}

if (!Db::runtimeReady()) {
    dornapalRespond(503, 'not_ready');
}
$pdo = Db::getDatabaseConnection();
if (!($pdo instanceof PDO)) {
    dornapalRespond(503, 'not_ready');
}
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'GET') {
    $order = $_GET['order'] ?? null;
    $authority = $_GET['authority'] ?? null;
    $row = is_string($order) && preg_match('/\A[a-f0-9]{20}\z/D', $order) ? Invoices::find($pdo, $order) : null;
    if ($row === null || !Client::identifier($authority) || Invoices::authority($row) !== $authority) {
        dornapalRespond(404, 'unknown');
    }
    $url = Presentation::botUrl($order);
    if ($url === '') {
        dornapalRespond(503, 'not_ready');
    }
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . $url, true, 303);
    exit;
}
if ($method !== 'POST') {
    header('Allow: GET, POST');
    dornapalRespond(405, 'method_not_allowed');
}

$secret = Client::webhookSecret();
if (in_array($secret, ['', '0'], true)) {
    dornapalRespond(503, 'not_configured');
}
$raw = file_get_contents('php://input', false, null, 0, 65537);
if ($raw === false || $raw === '' || strlen($raw) > 65536) {
    dornapalRespond(400, 'invalid_body');
}
$event = Client::webhookEvent($raw, $_SERVER['HTTP_X_DORNAPAL_TIMESTAMP'] ?? '', $_SERVER['HTTP_X_DORNAPAL_SIGNATURE'] ?? '',
    $_SERVER['HTTP_X_DORNAPAL_EVENT_ID'] ?? '', $secret, time());
if ($event === null) {
    dornapalRespond(400, 'invalid_event');
}

try {
    $payment = $event['payment'];
    $order = $payment['orderId'] ?? null;
    $row = is_string($order) ? Invoices::find($pdo, $order) : null;
    if ($row === null || Invoices::authority($row) !== $payment['authority']) {
        dornapalRespond(404, 'unknown');
    }
    $result = Invoices::settle($pdo, $row, 'webhook');
    dornapalRespond(match ($result) {
        'paid', 'delivery_pending' => 200,
        'mismatch' => 422,
        default => 503,
    }, $result);
} catch (Throwable $e) {
    error_log('[dornapal] webhook processing failed (' . get_class($e) . ')');
    dornapalRespond(503, 'retry');
}
