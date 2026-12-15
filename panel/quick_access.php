<?php

require_once __DIR__ . '/../src/bootstrap.php';
\Faoxima\Admin\Web\Pages\QuickAccessRequest::requireHttps();
$adminWebPage = 'quick_access.php';

if (!defined('FAOXIMA_SKIP_BOTAPI_ROUTER')) {
    define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
}

ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_secure', '1');
session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }
require_once __DIR__ . '/lib/csrf.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../jdf.php';

if (\Faoxima\Admin\Web\Pages\QuickAccessRequest::handle(
        pdo: $pdo ?? null,
        qaCsrf: $qaCsrf,
        qaError: $qaError,
        qaMode: $qaMode
    ) !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
$qaAsset = static function (string $relative): string {
    $path = __DIR__ . '/' . $relative;
    $stamp = is_file($path) ? (string) filemtime($path) : '0';
    return htmlspecialchars($relative . '?v=' . $stamp, ENT_QUOTES, 'UTF-8');
};
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark" data-color="blue">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>ورود سریع به پنل مدیریت | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=toman75">
<?php if ($qaMode === 'telegram' && $qaError === ''): ?>
    <script src="<?php echo $qaAsset('../app/js/telegram-web-app.js'); ?>"></script>
<?php endif; ?>
    <script src="<?php echo $qaAsset('js/quick_access.js'); ?>" defer></script>
</head>
<body class="login-page">
    <div class="login-card" id="qaRoot" data-mode="<?php echo htmlspecialchars($qaMode, ENT_QUOTES, 'UTF-8'); ?>" data-csrf="<?php echo htmlspecialchars((string) $qaCsrf, ENT_QUOTES, 'UTF-8'); ?>" data-link-error="<?php echo htmlspecialchars(\Faoxima\Admin\Web\Pages\QuickAccessRequest::message('link_invalid'), ENT_QUOTES, 'UTF-8'); ?>" data-launch-error="<?php echo htmlspecialchars(\Faoxima\Admin\Web\Pages\QuickAccessRequest::message('launch_invalid'), ENT_QUOTES, 'UTF-8'); ?>">
        <div class="login-terminal-bar">
            <span class="terminal__lights"><i></i><i></i><i></i></span>
        </div>

        <div class="login-body">
            <h2>ورود سریع به پنل مدیریت</h2>

            <div id="qaFailure"<?php echo $qaError === '' ? ' hidden' : ''; ?>>
                <div class="alert alert-error">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('circle-exclamation', 'svg-icon'); ?>
                    <span id="qaErrorText"><?php echo $qaError === '' ? '' : htmlspecialchars(\Faoxima\Admin\Web\Pages\QuickAccessRequest::message($qaError), ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <p class="text-muted mt-2">برای تلاش دوباره، در ربات به بخش «پنل تحت وب»، حساب خودتان و سپس «دسترسی سریع» بروید.</p>
                <a href="login.php" class="btn btn-outline btn-block mt-2">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('lock', 'svg-icon'); ?>
                    ورود با نام کاربری و رمز عبور
                </a>
            </div>

<?php if ($qaError === '' && $qaMode === 'telegram'): ?>
            <div id="qaStatus">
                <div class="alert alert-info">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('telegram', 'svg-icon'); ?>
                    <span>در حال تأیید حساب تلگرام شما…</span>
                </div>
            </div>
<?php elseif ($qaError === ''): ?>
            <div id="qaStatus" role="status">
                <div class="alert alert-info">
                    <?php echo \Faoxima\Admin\Web\Support\Icons::icon('lock', 'svg-icon'); ?>
                    <span>در حال ورود به پنل مدیریت…</span>
                </div>
            </div>
            <noscript><p>برای ورود سریع، جاوااسکریپت را فعال کنید یا <a href="login.php">با نام کاربری و رمز عبور وارد شوید</a>.</p></noscript>
            <form method="post" action="quick_access.php" id="qaLinkForm" autocomplete="off" hidden>
                <input type="hidden" name="_csrf" value="<?php echo htmlspecialchars((string) $qaCsrf, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="link">
                <?php if (in_array($_GET['page'] ?? '', ['custom_api', 'custom_gateway', 'payment_connector'], true)): ?><input type="hidden" name="page" value="<?php echo $_GET['page']; ?>"><?php endif; ?>
                <input type="hidden" name="token" value="">
            </form>
<?php endif; ?>
        </div>
    </div>
</body>
</html>
