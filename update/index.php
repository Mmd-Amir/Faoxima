<?php
/**
 * Faoxima host updater — web entry point (update/).
 *
 * Separate from installer/ on purpose: the installer deletes itself after
 * installation, while this page stays available for future updates behind
 * an admin password. First visit proves ownership with the bot token from
 * config.php, then sets the updater password.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
@ini_set('default_charset', 'UTF-8');

define('FX_UPDATER_RUNNING', true);

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'none'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self'; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cross-Origin-Opener-Policy: same-origin');
}

require_once __DIR__ . '/includes/updater.php';

$root = fx_updater_root();

function fx_updater_is_https(): bool
{
    return (($_SERVER['REQUEST_SCHEME'] ?? 'http') === 'https')
        || (($_SERVER['HTTPS'] ?? 'off') === 'on')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function fx_updater_is_localhost(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:[0-9]+$/', '', $host);
    return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
}

@ini_set('session.use_strict_mode', '1');
@ini_set('session.use_only_cookies', '1');
session_name('FXUPDATER');
$cookiePath = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/update/index.php'))), '/') . '/';
session_set_cookie_params([
    'lifetime' => 0,
    'path' => $cookiePath === '' ? '/' : $cookiePath,
    'secure' => fx_updater_is_https(),
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

if (empty($_SESSION['fx_updater_csrf'])) {
    $_SESSION['fx_updater_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken = $_SESSION['fx_updater_csrf'];

// 30-minute idle timeout and 4-hour absolute session lifetime.
$authenticated = !empty($_SESSION['fx_updater_auth'])
    && (time() - (int) ($_SESSION['fx_updater_auth_at'] ?? 0)) < 1800
    && (time() - (int) ($_SESSION['fx_updater_auth_since'] ?? 0)) < 14400;
if ($authenticated) {
    $_SESSION['fx_updater_auth_at'] = time();
} elseif (!empty($_SESSION['fx_updater_auth'])) {
    unset($_SESSION['fx_updater_auth'], $_SESSION['fx_updater_auth_at'], $_SESSION['fx_updater_auth_since']);
}

$configured = fx_updater_is_configured($root);
$installed = fx_updater_bot_token($root) !== null;
$flash = $_SESSION['fx_updater_flash'] ?? null;
unset($_SESSION['fx_updater_flash']);
$release = $_SESSION['fx_updater_release'] ?? null;

function fx_updater_redirect(array $flash): void
{
    $_SESSION['fx_updater_flash'] = $flash;
    header('Location: index.php');
    exit;
}

function fx_updater_e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function fx_updater_format_bytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' مگابایت';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' کیلوبایت';
    }
    return $bytes . ' بایت';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $csrfValid = isset($_POST['csrf_token']) && hash_equals($csrfToken, (string) $_POST['csrf_token']);
    if (!$csrfValid) {
        fx_updater_redirect(['type' => 'danger', 'text' => 'نشست معتبر نیست؛ صفحه را تازه‌سازی و دوباره تلاش کنید.']);
    }
    if (!fx_updater_is_https() && !fx_updater_is_localhost()) {
        fx_updater_redirect(['type' => 'danger', 'text' => 'آپدیتر فقط روی HTTPS کار می‌کند.']);
    }
    $ip = fx_updater_client_ip();
    $lockout = fx_updater_lockout_remaining($root, $ip);

    if ($action === 'setup' && !$configured) {
        if (!$installed) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'فاکسیما هنوز نصب نشده است؛ اول نصب را با اینستالر کامل کنید.']);
        }
        if ($lockout > 0) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'به‌دلیل تلاش‌های ناموفق، ' . ceil($lockout / 60) . ' دقیقه صبر کنید.']);
        }
        $token = trim((string) ($_POST['bot_token'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');
        if (!hash_equals(hash('sha256', (string) fx_updater_bot_token($root)), hash('sha256', $token))) {
            fx_updater_register_failure($root, $ip);
            fx_updater_redirect(['type' => 'danger', 'text' => 'توکن ربات با config.php مطابقت ندارد.']);
        }
        if (strlen($password) < 12) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'رمز آپدیتر باید حداقل ۱۲ نویسه باشد.']);
        }
        if (!hash_equals($password, $confirm)) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'تکرار رمز با رمز یکسان نیست.']);
        }
        $state = fx_updater_load_state($root);
        $state['password_hash'] = fx_updater_password_hash($password);
        $state['created_at'] = date('c');
        if (!fx_updater_save_state($root, $state)) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'ذخیرهٔ تنظیمات آپدیتر ممکن نشد؛ دسترسی نوشتن پوشهٔ storage را بررسی کنید.']);
        }
        fx_updater_clear_failures($root, $ip);
        fx_updater_log($root, 'updater_activated');
        session_regenerate_id(true);
        $_SESSION['fx_updater_auth'] = true;
        $_SESSION['fx_updater_auth_at'] = time();
        $_SESSION['fx_updater_auth_since'] = time();
        $_SESSION['fx_updater_csrf'] = bin2hex(random_bytes(24));
        fx_updater_redirect(['type' => 'success', 'text' => 'رمز آپدیتر ثبت شد. از این پس با همین رمز وارد شوید.']);
    }

    if ($action === 'login' && $configured) {
        if ($lockout > 0) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'به‌دلیل تلاش‌های ناموفق، ' . ceil($lockout / 60) . ' دقیقه صبر کنید.']);
        }
        $state = fx_updater_load_state($root);
        $password = (string) ($_POST['password'] ?? '');
        if (!password_verify($password, (string) $state['password_hash'])) {
            fx_updater_register_failure($root, $ip);
            fx_updater_redirect(['type' => 'danger', 'text' => 'رمز آپدیتر نادرست است.']);
        }
        fx_updater_clear_failures($root, $ip);
        if (fx_updater_password_needs_rehash((string) $state['password_hash'])) {
            $state['password_hash'] = fx_updater_password_hash($password);
            fx_updater_save_state($root, $state);
        }
        fx_updater_log($root, 'login_success');
        session_regenerate_id(true);
        $_SESSION['fx_updater_auth'] = true;
        $_SESSION['fx_updater_auth_at'] = time();
        $_SESSION['fx_updater_auth_since'] = time();
        $_SESSION['fx_updater_csrf'] = bin2hex(random_bytes(24));
        fx_updater_redirect(['type' => 'success', 'text' => 'خوش آمدید.']);
    }

    if (!$authenticated) {
        fx_updater_redirect(['type' => 'danger', 'text' => 'ابتدا وارد آپدیتر شوید.']);
    }

    if ($action === 'logout') {
        unset($_SESSION['fx_updater_auth'], $_SESSION['fx_updater_auth_at']);
        session_regenerate_id(true);
        fx_updater_redirect(['type' => 'success', 'text' => 'از آپدیتر خارج شدید.']);
    }

    if ($action === 'check') {
        $result = fx_updater_latest_release();
        if (!$result['ok']) {
            fx_updater_redirect(['type' => 'danger', 'text' => $result['error']]);
        }
        if (!preg_match('#^https://github\.com/#', (string) $result['html_url'])) {
            $result['html_url'] = '';
        }
        $_SESSION['fx_updater_release'] = $result;
        $current = fx_updater_current_version($root);
        $newer = version_compare($result['version'], $current, '>');
        fx_updater_redirect([
            'type' => $newer ? 'success' : 'warning',
            'text' => $newer
                ? 'نسخهٔ جدید ' . $result['version'] . ' در دسترس است.'
                : 'نسخهٔ فعلی شما (' . $current . ') به‌روز است؛ آخرین ریلیز ' . $result['version'] . ' است.',
        ]);
    }

    if ($action === 'update_github') {
        if (empty($_POST['confirm'])) {
            fx_updater_redirect(['type' => 'warning', 'text' => 'برای شروع آپدیت، تیک تأیید را بزنید.']);
        }
        $result = fx_updater_latest_release();
        if (!$result['ok'] || $result['download_url'] === '') {
            fx_updater_redirect(['type' => 'danger', 'text' => $result['error'] ?? 'لینک دانلود ریلیز پیدا نشد.']);
        }
        fx_updater_ensure_state_dir($root);
        $zipPath = fx_updater_state_dir($root) . '/tmp/release-' . bin2hex(random_bytes(6)) . '.zip';
        $download = fx_updater_download($result['download_url'], $zipPath);
        if (!$download['ok']) {
            fx_updater_redirect(['type' => 'danger', 'text' => $download['error']]);
        }
        $update = fx_updater_perform_update($root, $zipPath, 'github-release', !empty($_POST['migrate']));
        @unlink($zipPath);
        if (!$update['ok']) {
            fx_updater_redirect(['type' => 'danger', 'text' => $update['error']]);
        }
        unset($_SESSION['fx_updater_release']);
        fx_updater_redirect([
            'type' => 'success',
            'text' => 'آپدیت از ' . $update['from'] . ' به ' . $update['to'] . ' انجام شد. بکاپ فایل‌ها: ' . $update['backup'] . ' — بکاپ دیتابیس: ' . ($update['db_backup'] ?? '—'),
        ]);
    }

    if ($action === 'update_upload') {
        if (empty($_POST['confirm'])) {
            fx_updater_redirect(['type' => 'warning', 'text' => 'برای شروع آپدیت، تیک تأیید را بزنید.']);
        }
        $file = $_FILES['package'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'فایل زیپ به‌درستی آپلود نشد؛ حجم مجاز آپلود هاست را بررسی کنید.']);
        }
        if ((int) $file['size'] > FX_UPDATER_MAX_ZIP_BYTES) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'حجم فایل بیش از حد مجاز است.']);
        }
        $magic = (string) @file_get_contents((string) $file['tmp_name'], false, null, 0, 4);
        if (!in_array($magic, ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true)) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'فایل آپلودشده زیپ معتبر نیست.']);
        }
        fx_updater_ensure_state_dir($root);
        $zipPath = fx_updater_state_dir($root) . '/tmp/upload-' . bin2hex(random_bytes(6)) . '.zip';
        if (!@move_uploaded_file((string) $file['tmp_name'], $zipPath)) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'ذخیرهٔ فایل آپلودشده ممکن نشد.']);
        }
        $update = fx_updater_perform_update($root, $zipPath, 'manual-upload', !empty($_POST['migrate']));
        @unlink($zipPath);
        if (!$update['ok']) {
            fx_updater_redirect(['type' => 'danger', 'text' => $update['error']]);
        }
        fx_updater_redirect([
            'type' => 'success',
            'text' => 'آپدیت از ' . $update['from'] . ' به ' . $update['to'] . ' انجام شد. بکاپ فایل‌ها: ' . $update['backup'] . ' — بکاپ دیتابیس: ' . ($update['db_backup'] ?? '—'),
        ]);
    }

    if ($action === 'rollback') {
        if (empty($_POST['confirm'])) {
            fx_updater_redirect(['type' => 'warning', 'text' => 'برای برگشت به نسخهٔ قبلی، تیک تأیید را بزنید.']);
        }
        $rollback = fx_updater_perform_rollback($root);
        if (!$rollback['ok']) {
            fx_updater_redirect(['type' => 'danger', 'text' => $rollback['error']]);
        }
        fx_updater_redirect([
            'type' => 'success',
            'text' => 'به نسخهٔ ' . $rollback['version'] . ' برگشتید (از بکاپ ' . $rollback['backup'] . ')'
                . (!empty($rollback['db_restored']) ? ' و دیتابیس هم از بکاپ برگردانده شد.' : '.'),
        ]);
    }

    if ($action === 'change_password') {
        if ($lockout > 0) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'به‌دلیل تلاش‌های ناموفق، ' . ceil($lockout / 60) . ' دقیقه صبر کنید.']);
        }
        $state = fx_updater_load_state($root);
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['new_password_confirm'] ?? '');
        if (!password_verify($currentPassword, (string) $state['password_hash'])) {
            fx_updater_register_failure($root, $ip);
            fx_updater_redirect(['type' => 'danger', 'text' => 'رمز فعلی نادرست است.']);
        }
        if (strlen($newPassword) < 12 || !hash_equals($newPassword, $confirm)) {
            fx_updater_redirect(['type' => 'danger', 'text' => 'رمز جدید باید حداقل ۱۲ نویسه باشد و با تکرارش یکسان باشد.']);
        }
        $state['password_hash'] = fx_updater_password_hash($newPassword);
        fx_updater_save_state($root, $state);
        fx_updater_log($root, 'password_changed');
        session_regenerate_id(true);
        $_SESSION['fx_updater_csrf'] = bin2hex(random_bytes(24));
        fx_updater_redirect(['type' => 'success', 'text' => 'رمز آپدیتر تغییر کرد.']);
    }
}

$currentVersion = fx_updater_current_version($root);
$state = fx_updater_load_state($root);
$history = array_reverse((array) ($state['history'] ?? []));
$backups = $authenticated ? fx_updater_list_backups($root) : [];
$assetVersion = (string) @filemtime(__DIR__ . '/assets/updater.css');
$permissionWarnings = [];
if ($authenticated) {
    foreach (['config.php' => 'config.php', 'storage/updater/state.json' => 'state.json'] as $rel => $label) {
        $perms = @fileperms($root . '/' . $rel);
        if ($perms !== false && ($perms & 0004)) {
            $permissionWarnings[] = $label;
        }
    }
}
?>
<!DOCTYPE html>
<html dir="rtl" lang="fa" data-theme="purple">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#07060b">
    <meta name="robots" content="noindex, nofollow">
    <title>به‌روزرسانی فاکسیما</title>
    <link rel="stylesheet" href="assets/updater.css?v=<?php echo rawurlencode($assetVersion); ?>">
</head>
<body>
<div class="ambient ambient-one"></div>
<div class="ambient ambient-two"></div>
<div class="app-shell">
    <header class="app-header">
        <a class="brand" href="./" aria-label="فاکسیما">
            <span class="brand-mark"><img id="fx-logo" src="../logogit.png" alt=""></span>
            <span class="brand-copy"><strong>فاکسیما</strong><small>به‌روزرسانی امن ربات</small></span>
        </a>
        <span class="installer-label">Updater</span>
    </header>
    <main class="app-main">
        <div class="hero">
            <span class="eyebrow">آپدیتر هاست</span>
            <h1>به‌روزرسانی فاکسیما</h1>
            <p>نسخهٔ فعلی: <bdi><?php echo fx_updater_e($currentVersion); ?></bdi> — قبل از هر آپدیت از فایل‌ها و دیتابیس بکاپ خودکار گرفته می‌شود و تنظیمات و داده‌های شما حفظ می‌شوند.</p>
        </div>

        <div class="updater-shell">
            <?php if (is_array($flash)): ?>
                <div class="alert alert-<?php echo fx_updater_e($flash['type'] ?? 'warning'); ?>" role="alert">
                    <div><span><?php echo fx_updater_e($flash['text'] ?? ''); ?></span></div>
                </div>
            <?php endif; ?>

            <?php if ($permissionWarnings): ?>
                <div class="alert alert-warning" role="alert">
                    <div><span>هشدار امنیتی: فایل‌های <?php echo fx_updater_e(implode(' و ', $permissionWarnings)); ?> برای همه قابل خواندن‌اند؛ دسترسی آن‌ها را در هاست به 640 محدود کنید.</span></div>
                </div>
            <?php endif; ?>

            <?php if (!$installed): ?>
                <section class="updater-card">
                    <h2>فاکسیما هنوز نصب نشده است</h2>
                    <p>ابتدا نصب را با اینستالر کامل کنید؛ بعد از نصب، همین صفحه برای آپدیت‌های بعدی در دسترس است.</p>
                </section>
            <?php elseif (!$configured): ?>
                <section class="updater-card">
                    <h2>فعال‌سازی آپدیتر</h2>
                    <p>برای اثبات مالکیت، توکن ربات را وارد کنید (همان توکنی که در نصب استفاده شد) و یک رمز برای آپدیتر تعیین کنید. توکن ذخیره نمی‌شود؛ رمز هم فقط به‌صورت هش نگهداری می‌شود.</p>
                    <form method="post" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?php echo fx_updater_e($csrfToken); ?>">
                        <input type="hidden" name="action" value="setup">
                        <div class="field-grid">
                            <div class="form-field">
                                <label for="bot_token">توکن ربات تلگرام</label>
                                <div class="input-shell"><input id="bot_token" name="bot_token" type="password" required dir="ltr" autocomplete="off"></div>
                            </div>
                            <div class="field-grid two-columns">
                                <div class="form-field">
                                    <label for="password">رمز آپدیتر (حداقل ۱۲ نویسه)</label>
                                    <div class="input-shell"><input id="password" name="password" type="password" required autocomplete="new-password"></div>
                                </div>
                                <div class="form-field">
                                    <label for="password_confirm">تکرار رمز</label>
                                    <div class="input-shell"><input id="password_confirm" name="password_confirm" type="password" required autocomplete="new-password"></div>
                                </div>
                            </div>
                        </div>
                        <div class="panel-actions">
                            <button class="btn btn-primary action-main" type="submit">فعال‌سازی و ورود</button>
                        </div>
                    </form>
                </section>
            <?php elseif (!$authenticated): ?>
                <section class="updater-card">
                    <h2>ورود به آپدیتر</h2>
                    <p>رمز آپدیتر را وارد کنید.</p>
                    <form method="post" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?php echo fx_updater_e($csrfToken); ?>">
                        <input type="hidden" name="action" value="login">
                        <div class="form-field">
                            <label for="login_password">رمز آپدیتر</label>
                            <div class="input-shell"><input id="login_password" name="password" type="password" required autocomplete="current-password"></div>
                        </div>
                        <div class="panel-actions">
                            <button class="btn btn-primary action-main" type="submit">ورود</button>
                        </div>
                    </form>
                </section>
            <?php else: ?>
                <section class="updater-card">
                    <div class="version-grid">
                        <div class="version-box">
                            <span>نسخهٔ فعلی</span>
                            <strong><bdi><?php echo fx_updater_e($currentVersion); ?></bdi></strong>
                        </div>
                        <div class="version-box">
                            <span>آخرین ریلیز گیت‌هاب</span>
                            <strong><bdi><?php echo fx_updater_e($release['version'] ?? '—'); ?></bdi></strong>
                            <?php if (!empty($release['html_url'])): ?>
                                <small><a href="<?php echo fx_updater_e($release['html_url']); ?>" target="_blank" rel="noopener noreferrer">مشاهدهٔ تغییرات ریلیز</a></small>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="updater-actions">
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo fx_updater_e($csrfToken); ?>">
                            <input type="hidden" name="action" value="check">
                            <button class="btn btn-secondary" type="submit">بررسی نسخهٔ جدید</button>
                        </form>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo fx_updater_e($csrfToken); ?>">
                            <input type="hidden" name="action" value="logout">
                            <button class="btn btn-secondary" type="submit">خروج</button>
                        </form>
                    </div>
                </section>

                <section class="updater-card">
                    <h2>آپدیت از گیت‌هاب</h2>
                    <p>آخرین ریلیز رسمی دانلود و نصب می‌شود. فایل‌های <bdi>config.php</bdi>، پوشه‌های <bdi>storage</bdi> و <bdi>logs</bdi> و خود آپدیتر دست‌نخورده می‌مانند.</p>
                    <form method="post" data-confirm="آپدیت شروع شود؟ قبل از آن از فایل‌ها و دیتابیس بکاپ گرفته می‌شود.">
                        <input type="hidden" name="csrf_token" value="<?php echo fx_updater_e($csrfToken); ?>">
                        <input type="hidden" name="action" value="update_github">
                        <label class="check-row"><input type="checkbox" name="migrate" value="1" checked> اجرای مایگریشن دیتابیس بعد از آپدیت (پیشنهادی)</label>
                        <label class="check-row"><input type="checkbox" name="confirm" value="1" required> تأیید می‌کنم؛ از فایل‌ها و دیتابیس نسخهٔ فعلی بکاپ گرفته شود و آپدیت انجام شود</label>
                        <div class="panel-actions">
                            <button class="btn btn-primary action-main" type="submit">دانلود و نصب آخرین نسخه</button>
                        </div>
                    </form>
                </section>

                <section class="updater-card">
                    <h2>آپدیت با فایل زیپ</h2>
                    <p>اگر هاست به گیت‌هاب دسترسی ندارد، زیپ نسخهٔ جدید را دستی آپلود کنید.</p>
                    <form method="post" enctype="multipart/form-data" data-confirm="آپدیت با فایل آپلودشده شروع شود؟">
                        <input type="hidden" name="csrf_token" value="<?php echo fx_updater_e($csrfToken); ?>">
                        <input type="hidden" name="action" value="update_upload">
                        <div class="form-field">
                            <label for="package">فایل زیپ نسخهٔ جدید</label>
                            <div class="input-shell"><input id="package" name="package" type="file" accept=".zip" required></div>
                        </div>
                        <label class="check-row"><input type="checkbox" name="migrate" value="1" checked> اجرای مایگریشن دیتابیس بعد از آپدیت (پیشنهادی)</label>
                        <label class="check-row"><input type="checkbox" name="confirm" value="1" required> تأیید می‌کنم؛ از فایل‌ها و دیتابیس نسخهٔ فعلی بکاپ گرفته شود و آپدیت انجام شود</label>
                        <div class="panel-actions">
                            <button class="btn btn-primary action-main" type="submit">آپلود و نصب</button>
                        </div>
                    </form>
                </section>

                <?php if ($history): ?>
                    <section class="updater-card">
                        <h2>برگشت به نسخهٔ قبلی</h2>
                        <p>آخرین آپدیت: از <bdi><?php echo fx_updater_e($history[0]['from']); ?></bdi> به <bdi><?php echo fx_updater_e($history[0]['to']); ?></bdi> — بکاپ: <bdi><?php echo fx_updater_e($history[0]['backup']); ?></bdi></p>
                        <form method="post" data-confirm="به نسخهٔ قبلی برگردید؟ فایل‌ها و دیتابیس فعلی با بکاپ جایگزین می‌شوند.">
                            <input type="hidden" name="csrf_token" value="<?php echo fx_updater_e($csrfToken); ?>">
                            <input type="hidden" name="action" value="rollback">
                            <label class="check-row"><input type="checkbox" name="confirm" value="1" required> تأیید برگشت به نسخهٔ قبلی</label>
                            <div class="panel-actions">
                                <button class="btn btn-secondary action-main" type="submit">برگشت از بکاپ</button>
                            </div>
                        </form>
                    </section>
                <?php endif; ?>

                <?php if ($backups): ?>
                    <section class="updater-card">
                        <h2>بکاپ‌ها</h2>
                        <p>بکاپ‌ها در <bdi>storage/updater/backups</bdi> نگهداری می‌شوند و از وب قابل دانلود نیستند.</p>
                        <ul class="backup-list">
                            <?php foreach (array_slice($backups, 0, 10) as $backup): ?>
                                <li><bdi><?php echo fx_updater_e($backup['name']); ?></bdi><span><?php echo fx_updater_e(fx_updater_format_bytes($backup['size'])); ?><?php if (!empty($backup['db_name'])): ?> + دیتابیس <?php echo fx_updater_e(fx_updater_format_bytes((int) $backup['db_size'])); ?><?php endif; ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endif; ?>

                <?php if ($history): ?>
                    <section class="updater-card">
                        <h2>تاریخچهٔ آپدیت‌ها</h2>
                        <ul class="backup-list">
                            <?php foreach ($history as $entry): ?>
                                <li>
                                    <span><bdi><?php echo fx_updater_e($entry['from']); ?></bdi> ← <bdi><?php echo fx_updater_e($entry['to']); ?></bdi></span>
                                    <span><?php echo fx_updater_e(date('Y/m/d H:i', strtotime((string) $entry['time']))); ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endif; ?>

                <section class="updater-card">
                    <h2>تغییر رمز آپدیتر</h2>
                    <form method="post" autocomplete="off">
                        <input type="hidden" name="csrf_token" value="<?php echo fx_updater_e($csrfToken); ?>">
                        <input type="hidden" name="action" value="change_password">
                        <div class="field-grid">
                            <div class="form-field">
                                <label for="current_password">رمز فعلی</label>
                                <div class="input-shell"><input id="current_password" name="current_password" type="password" required autocomplete="current-password"></div>
                            </div>
                            <div class="field-grid two-columns">
                                <div class="form-field">
                                    <label for="new_password">رمز جدید</label>
                                    <div class="input-shell"><input id="new_password" name="new_password" type="password" required autocomplete="new-password"></div>
                                </div>
                                <div class="form-field">
                                    <label for="new_password_confirm">تکرار رمز جدید</label>
                                    <div class="input-shell"><input id="new_password_confirm" name="new_password_confirm" type="password" required autocomplete="new-password"></div>
                                </div>
                            </div>
                        </div>
                        <div class="panel-actions">
                            <button class="btn btn-secondary action-main" type="submit">تغییر رمز</button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>
        </div>
    </main>
    <footer class="app-footer"><span>Faoxima Updater</span><span>به‌روزرسانی ساده، امن و قابل برگشت</span></footer>
</div>
<script src="assets/updater.js?v=<?php echo rawurlencode((string) @filemtime(__DIR__ . '/assets/updater.js')); ?>"></script>
</body>
</html>
