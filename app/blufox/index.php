<?php

declare(strict_types=1);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://telegram.org; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'");

$bfxAsset = static function (string $relative): string {
    $path = __DIR__ . '/../' . $relative;
    $stamp = is_file($path) ? (string) filemtime($path) : '0';
    return htmlspecialchars('../' . $relative . '?v=' . $stamp, ENT_QUOTES, 'UTF-8');
};
?><!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="light">
<meta name="theme-color" content="#f3f7fc">
<title>بلو فاکس</title>
<link rel="stylesheet" href="<?= $bfxAsset('assets/blufox/blufox.css') ?>">
<script src="<?= $bfxAsset('js/telegram-web-app.js') ?>"></script>
</head>
<body>
<div id="bfx-app" class="bfx-app" aria-live="polite">
    <div class="bfx-splash">
        <div class="bfx-logo" aria-hidden="true"></div>
        <p>در حال بارگذاری بلو فاکس…</p>
    </div>
</div>
<script src="<?= $bfxAsset('assets/blufox/blufox.js') ?>" defer></script>
</body>
</html>
