<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\Qr;
use Faoxima\Telegram\Support\QrTemplate;

$__qrRootDir = dirname(__DIR__);
require_once $__qrRootDir . '/src/bootstrap.php';
if (is_file($__qrRootDir . '/config.php') && is_file($__qrRootDir . '/function.php')) {
    @require_once $__qrRootDir . '/config.php';
    @require_once $__qrRootDir . '/function.php';
}
if (method_exists(\Faoxima\Telegram\Support\InfoCardRenderer::class, 'isQrDisabled') && \Faoxima\Telegram\Support\InfoCardRenderer::isQrDisabled()) {
    http_response_code(404);
    exit;
} elseif (!method_exists(\Faoxima\Telegram\Support\InfoCardRenderer::class, 'isQrDisabled') && \Faoxima\Core\Database\Db::runtimeReady()) {
    $__qrDisRow = \Faoxima\Core\Database\Db::select("shopSetting", "*", "Namevalue", "qr_disabled", "select");
    if (is_array($__qrDisRow) && ((string)($__qrDisRow['value'] ?? '0')) === '1') {
        http_response_code(404);
        exit;
    }
}

$payload = isset($_GET['d']) ? (string) $_GET['d'] : '';
$payload = substr($payload, 0, 2048);
if ($payload === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'd (data) is required';
    exit;
}

$size = isset($_GET['s']) ? (int) $_GET['s'] : 320;
if ($size < 80) $size = 80;
if ($size > 800) $size = 800;

$style = isset($_GET['style']) ? strtolower((string)$_GET['style']) : 'plain';

$backgroundPath = ($_GET['bg'] ?? '') === '0' ? null : Qr::backgroundPath($__qrRootDir);
$backgroundVersion = $backgroundPath === null ? '' : basename($backgroundPath) . '|' . filemtime($backgroundPath);
if ($backgroundPath !== null && QrTemplate::matches($backgroundPath)) {
    $backgroundVersion .= '|' . QrTemplate::LABEL_STYLE_VERSION . '|' . json_encode(QrTemplate::botLabels());
}
$etag = '"qr-' . md5(($_SERVER['QUERY_STRING'] ?? '') . '|' . $backgroundVersion) . '"';
header('Cache-Control: public, max-age=300, must-revalidate');
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

$autoloadCandidates = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../vendor/autoload.php',
    dirname(__DIR__, 2) . '/vendor/autoload.php',
];
foreach ($autoloadCandidates as $auto) {
    if (is_file($auto)) {
        require_once $auto;
        break;
    }
}

return Qr::handle(
    bBoost: $bBoost ?? null,
    c: $c,
    cur: $cur,
    g: $g,
    needInnerLine: $needInnerLine ?? null,
    opacity: $opacity ?? null,
    payload: $payload ?? null,
    r: $r,
    result: $result,
    size: $size ?? null,
    style: $style ?? null,
    tintB: $tintB ?? null,
    tintG: $tintG ?? null,
    tintR: $tintR ?? null,
    url: $url,
    backgroundPath: $backgroundPath
);
