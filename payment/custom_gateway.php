<?php
ini_set('error_log', 'error_log');
ini_set('display_errors', '0');
ignore_user_abort(true);
if (function_exists('set_time_limit')) {
    @set_time_limit(60);
}

if (!headers_sent()) {
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

$customGatewayMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
$customGatewayKey = isset($_GET['gw']) && is_string($_GET['gw']) ? trim($_GET['gw']) : '';
if ($customGatewayKey === '' || preg_match('/^[a-z][a-z0-9_]{2,31}$/D', $customGatewayKey) !== 1) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'invalid gateway';
    return;
}
if ($customGatewayMethod !== 'GET' && $customGatewayMethod !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'method not allowed';
    return;
}
$customGatewayRaw = '';
if ($customGatewayMethod === 'POST') {
    $customGatewayRaw = (string) file_get_contents('php://input', false, null, 0, 262145);
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../keyboard.php';
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}
require_once __DIR__ . '/../src/bootstrap.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'unavailable';
    return;
}

$setting = \Faoxima\Core\Database\Db::select('setting', '*');
if (class_exists('ManagePanel')) {
    $ManagePanel = new ManagePanel();
}

try {
    $customGatewayOutcome = \Faoxima\Payments\Gateways\CustomGateway\Webhook::handle(
        $pdo,
        $setting,
        $customGatewayKey,
        $customGatewayMethod,
        $customGatewayRaw,
        \Faoxima\Payments\Gateways\CustomGateway\Webhook::headers($_SERVER),
        $_GET
    );
} catch (Throwable $e) {
    \Faoxima\Payments\Gateways\CustomGateway\Http::log('CUSTOM_GATEWAY_ENDPOINT_FAILED', $e->getMessage());
    $customGatewayOutcome = ['http' => 500, 'body' => 'failed'];
}

http_response_code((int) ($customGatewayOutcome['http'] ?? 500));
if (empty($customGatewayOutcome['page'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo (string) ($customGatewayOutcome['body'] ?? 'failed');
    return;
}

$customGatewayState = (string) ($customGatewayOutcome['state'] ?? '');
$customGatewayTitle = $customGatewayState === 'paid' ? 'پرداخت تأیید شد' : ($customGatewayState === 'unknown' || (int) ($customGatewayOutcome['http'] ?? 0) >= 400 ? 'پرداخت پیدا نشد' : 'پرداخت در حال بررسی است');
$customGatewayText = $customGatewayState === 'paid'
    ? 'پرداخت شما تأیید شد. نتیجهٔ سفارش در ربات برای شما ارسال می‌شود.'
    : ($customGatewayTitle === 'پرداخت پیدا نشد'
        ? 'این پرداخت در فاکسیما پیدا نشد. به ربات برگردید و وضعیت سفارش را بررسی کنید.'
        : 'نتیجهٔ پرداخت مستقیماً از درگاه بررسی می‌شود. اگر پرداخت را کامل کرده‌اید، چند لحظه بعد در ربات «بررسی وضعیت» را بزنید. دوباره پرداخت نکنید.');
$customGatewayBot = trim((string) ($GLOBALS['usernamebot'] ?? ''), " @\t\n\r\0\x0B");
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= htmlspecialchars($customGatewayTitle, ENT_QUOTES, 'UTF-8') ?></title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:Vazirmatn,Tahoma,sans-serif;background:#0f172a;color:#e2e8f0}
main{max-width:420px;margin:16px;padding:28px 24px;border-radius:16px;background:#1e293b;text-align:center;line-height:1.9}
h1{font-size:1.2rem;margin:0 0 12px}
a{display:inline-block;margin-top:16px;padding:10px 18px;border-radius:10px;background:#3b82f6;color:#fff;text-decoration:none}
</style>
</head>
<body>
<main>
<h1><?= htmlspecialchars($customGatewayTitle, ENT_QUOTES, 'UTF-8') ?></h1>
<p><?= htmlspecialchars($customGatewayText, ENT_QUOTES, 'UTF-8') ?></p>
<?php if ($customGatewayBot !== '' && preg_match('/^[A-Za-z0-9_]{3,64}$/D', $customGatewayBot)): ?>
<a href="https://t.me/<?= htmlspecialchars($customGatewayBot, ENT_QUOTES, 'UTF-8') ?>">بازگشت به ربات</a>
<?php endif ?>
</main>
</body>
</html>
