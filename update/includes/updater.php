<?php
/**
 * Faoxima host updater — core logic.
 *
 * Standalone on purpose: the installer (installer/) deletes itself after a
 * successful install, so this updater lives in its own update/ folder and
 * must not depend on installer files. State and backups are kept under
 * storage/updater/ because storage/ already ships with a deny-all
 * .htaccess and the root .htaccess also blocks *.json / *.zip downloads.
 */

if (!defined('FX_UPDATER_RUNNING')) {
    http_response_code(404);
    exit('Not Found');
}

const FX_UPDATER_REPO = 'Mmd-Amir/Faoxima';
const FX_UPDATER_MAX_ZIP_BYTES = 209715200;      // 200 MB download / upload
const FX_UPDATER_MAX_UNPACKED_BYTES = 524288000; // 500 MB extracted
const FX_UPDATER_MAX_ENTRIES = 20000;
const FX_UPDATER_MAX_FAILURES = 5;
const FX_UPDATER_LOCKOUT_SECONDS = 900;          // 15 minutes

/** Paths inside the project that an update must never overwrite. */
function fx_updater_preserved_paths(): array
{
    return ['config.php', 'users.json', '.env'];
}

/** Top-level directories an update must never write into. */
function fx_updater_preserved_dirs(): array
{
    return ['storage', 'logs', 'update', '.git'];
}

function fx_updater_root(): string
{
    $env = getenv('FX_UPDATER_ROOT');
    if (is_string($env) && $env !== '') {
        return rtrim($env, '/\\');
    }
    return dirname(__DIR__, 2);
}

function fx_updater_state_dir(string $root): string
{
    return $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'updater';
}

function fx_updater_ensure_state_dir(string $root): string
{
    $dir = fx_updater_state_dir($root);
    foreach ([$dir, $dir . '/backups', $dir . '/tmp'] as $path) {
        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }
    }
    // Defence in depth if storage/.htaccess was removed by the host owner.
    $deny = $dir . '/.htaccess';
    if (!is_file($deny)) {
        @file_put_contents($deny, "Require all denied\nOptions -Indexes\n");
    }
    $index = $dir . '/index.html';
    if (!is_file($index)) {
        @file_put_contents($index, '');
    }
    return $dir;
}

function fx_updater_state_path(string $root): string
{
    return fx_updater_state_dir($root) . DIRECTORY_SEPARATOR . 'state.json';
}

function fx_updater_load_state(string $root): array
{
    $path = fx_updater_state_path($root);
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents($path), true);
    return is_array($decoded) ? $decoded : [];
}

function fx_updater_save_state(string $root, array $state): bool
{
    fx_updater_ensure_state_dir($root);
    $path = fx_updater_state_path($root);
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(6));
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false || @file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0640);
    return @rename($tmp, $path);
}

function fx_updater_is_configured(string $root): bool
{
    $state = fx_updater_load_state($root);
    return !empty($state['password_hash']) && is_string($state['password_hash']);
}

/**
 * Read $APIKEY from config.php WITHOUT executing it. The installer writes
 * the token as a plain quoted string assignment, so a strict parse of that
 * assignment is reliable and avoids running project code during auth.
 */
function fx_updater_config_value(string $root, string $variable): ?string
{
    $config = $root . DIRECTORY_SEPARATOR . 'config.php';
    if (!is_file($config)) {
        return null;
    }
    $contents = (string) @file_get_contents($config);
    $pattern = '/\$' . preg_quote($variable, '/') . '\s*=\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*;/';
    if (!preg_match($pattern, $contents, $matches)) {
        return null;
    }
    $literal = $matches[1];
    if ($literal[0] === "'") {
        return str_replace(['\\\\', "\\'"], ['\\', "'"], substr($literal, 1, -1));
    }
    return stripcslashes(substr($literal, 1, -1));
}

function fx_updater_bot_token(string $root): ?string
{
    $token = fx_updater_config_value($root, 'APIKEY');
    if ($token === null) {
        return null;
    }
    $token = trim($token);
    if ($token === '' || strpos($token, '{') !== false) {
        return null; // installer placeholder: project is not installed yet
    }
    return $token;
}

function fx_updater_current_version(string $root): string
{
    $file = $root . DIRECTORY_SEPARATOR . 'version';
    if (is_file($file)) {
        $version = trim((string) @file_get_contents($file));
        if (preg_match('/^[0-9]+(?:\.[0-9]+){1,3}(?:[-+][0-9A-Za-z.-]+)?$/', $version)) {
            return $version;
        }
    }
    return '0.0.0';
}

function fx_updater_normalize_version(string $version): string
{
    return ltrim(trim($version), 'vV');
}

/* ------------------------- auth rate limiting ------------------------- */

function fx_updater_client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli');
}

function fx_updater_lockout_remaining(string $root, string $ip): int
{
    $state = fx_updater_load_state($root);
    $until = (int) ($state['failures'][$ip]['until'] ?? 0);
    return max(0, $until - time());
}

function fx_updater_register_failure(string $root, string $ip): void
{
    $state = fx_updater_load_state($root);
    $entry = $state['failures'][$ip] ?? ['count' => 0, 'until' => 0];
    $entry['count'] = (int) $entry['count'] + 1;
    if ($entry['count'] >= FX_UPDATER_MAX_FAILURES) {
        $entry['until'] = time() + FX_UPDATER_LOCKOUT_SECONDS;
        $entry['count'] = 0;
    }
    $state['failures'][$ip] = $entry;
    fx_updater_save_state($root, $state);
}

function fx_updater_clear_failures(string $root, string $ip): void
{
    $state = fx_updater_load_state($root);
    if (isset($state['failures'][$ip])) {
        unset($state['failures'][$ip]);
        fx_updater_save_state($root, $state);
    }
}

/* --------------------------- GitHub release --------------------------- */

function fx_updater_http_get(string $url, int $timeout = 30): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'اکستنشن curl روی هاست فعال نیست.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => [
            'Accept: application/vnd.github+json',
            'User-Agent: Faoxima-Updater',
        ],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    unset($ch);
    if ($body === false) {
        return ['ok' => false, 'error' => 'ارتباط با گیت‌هاب برقرار نشد: ' . $error];
    }
    return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => (string) $body];
}

function fx_updater_latest_release(): array
{
    $response = fx_updater_http_get('https://api.github.com/repos/' . FX_UPDATER_REPO . '/releases/latest');
    if (!$response['ok']) {
        return ['ok' => false, 'error' => $response['error'] ?? ('گیت‌هاب پاسخ ناموفق داد (HTTP ' . ($response['status'] ?? '?') . ').')];
    }
    $release = json_decode($response['body'], true);
    if (!is_array($release) || empty($release['tag_name'])) {
        return ['ok' => false, 'error' => 'پاسخ گیت‌هاب قابل خواندن نبود.'];
    }
    $downloadUrl = '';
    foreach ((array) ($release['assets'] ?? []) as $asset) {
        $name = (string) ($asset['name'] ?? '');
        if (preg_match('/\.zip$/i', $name) && !empty($asset['browser_download_url'])) {
            $downloadUrl = (string) $asset['browser_download_url'];
            break;
        }
    }
    if ($downloadUrl === '') {
        $downloadUrl = (string) ($release['zipball_url'] ?? '');
    }
    return [
        'ok' => true,
        'version' => fx_updater_normalize_version((string) $release['tag_name']),
        'name' => (string) ($release['name'] ?? $release['tag_name']),
        'html_url' => (string) ($release['html_url'] ?? ''),
        'published_at' => (string) ($release['published_at'] ?? ''),
        'download_url' => $downloadUrl,
    ];
}

function fx_updater_download(string $url, string $destination): array
{
    if (!preg_match('#^https://#i', $url)) {
        return ['ok' => false, 'error' => 'آدرس دانلود باید HTTPS باشد.'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'اکستنشن curl روی هاست فعال نیست.'];
    }
    $handle = @fopen($destination, 'wb');
    if ($handle === false) {
        return ['ok' => false, 'error' => 'امکان نوشتن فایل موقت روی هاست نیست.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE => $handle,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 600,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['User-Agent: Faoxima-Updater'],
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => static function ($ch, $downloadTotal, $downloaded) {
            return $downloaded > FX_UPDATER_MAX_ZIP_BYTES ? 1 : 0;
        },
    ]);
    $ok = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    unset($ch);
    fclose($handle);
    if ($ok === false || $status < 200 || $status >= 300) {
        @unlink($destination);
        return ['ok' => false, 'error' => 'دانلود نسخه جدید ناموفق بود' . ($error !== '' ? ': ' . $error : ' (HTTP ' . $status . ')') . '.'];
    }
    if (@filesize($destination) > FX_UPDATER_MAX_ZIP_BYTES) {
        @unlink($destination);
        return ['ok' => false, 'error' => 'حجم فایل دانلودشده بیش از حد مجاز است.'];
    }
    return ['ok' => true];
}

/* --------------------------- package checks --------------------------- */

/**
 * Validate an update zip and return its file manifest with the wrapper
 * folder (GitHub zipballs nest everything under one directory) stripped.
 * Rejects traversal, absolute paths, drive letters and symlink entries.
 */
function fx_updater_validate_package(string $zipPath): array
{
    if (!class_exists('ZipArchive')) {
        return ['ok' => false, 'error' => 'اکستنشن zip روی هاست فعال نیست.'];
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return ['ok' => false, 'error' => 'فایل زیپ باز نشد یا خراب است.'];
    }
    if ($zip->numFiles > FX_UPDATER_MAX_ENTRIES) {
        $zip->close();
        return ['ok' => false, 'error' => 'تعداد فایل‌های بسته بیش از حد مجاز است.'];
    }

    $entries = [];
    $totalSize = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if ($stat === false) {
            continue;
        }
        $name = str_replace('\\', '/', (string) $stat['name']);
        if ($name === '' || substr($name, -1) === '/') {
            continue; // directory entry
        }
        if ($name[0] === '/' || preg_match('#^[A-Za-z]:/#', $name)) {
            $zip->close();
            return ['ok' => false, 'error' => 'بسته شامل مسیر مطلق است و رد شد: ' . $name];
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '..' || $segment === '') {
                $zip->close();
                return ['ok' => false, 'error' => 'بسته شامل مسیر ناامن است و رد شد: ' . $name];
            }
        }
        $opsys = 0;
        $attributes = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
            $mode = ($attributes >> 16) & 0xFFFF;
            if (($mode & 0xF000) === 0xA000) {
                $zip->close();
                return ['ok' => false, 'error' => 'بسته شامل لینک نمادین (symlink) است و رد شد: ' . $name];
            }
        }
        $totalSize += (int) $stat['size'];
        if ($totalSize > FX_UPDATER_MAX_UNPACKED_BYTES) {
            $zip->close();
            return ['ok' => false, 'error' => 'حجم بازشدهٔ بسته بیش از حد مجاز است.'];
        }
        $entries[] = ['index' => $i, 'name' => $name, 'size' => (int) $stat['size']];
    }

    // Strip a single wrapper folder when the markers live inside it.
    $prefix = '';
    $names = array_column($entries, 'name');
    if (!in_array('version', $names, true)) {
        $tops = [];
        foreach ($names as $name) {
            $tops[explode('/', $name)[0]] = true;
        }
        if (count($tops) === 1) {
            $candidate = array_key_first($tops) . '/';
            if (in_array($candidate . 'version', $names, true)) {
                $prefix = $candidate;
            }
        }
    }

    $manifest = [];
    foreach ($entries as $entry) {
        if ($prefix !== '' && strpos($entry['name'], $prefix) !== 0) {
            continue;
        }
        $relative = $prefix === '' ? $entry['name'] : substr($entry['name'], strlen($prefix));
        if ($relative !== '') {
            $manifest[$relative] = $entry['index'];
        }
    }

    foreach (['version', 'config.php', 'index.php', 'table.php'] as $marker) {
        if (!isset($manifest[$marker])) {
            $zip->close();
            return ['ok' => false, 'error' => 'بسته شبیه فاکسیما نیست؛ فایل ' . $marker . ' در آن پیدا نشد.'];
        }
    }
    $configTemplate = (string) $zip->getFromIndex($manifest['config.php']);
    if (strpos($configTemplate, '$APIKEY') === false) {
        $zip->close();
        return ['ok' => false, 'error' => 'بسته شبیه فاکسیما نیست؛ نشانهٔ config.php پیدا نشد.'];
    }
    $version = fx_updater_normalize_version(trim((string) $zip->getFromIndex($manifest['version'])));
    $zip->close();
    if (!preg_match('/^[0-9]+(?:\.[0-9]+){1,3}/', $version)) {
        return ['ok' => false, 'error' => 'نسخهٔ داخل بسته معتبر نیست.'];
    }

    return ['ok' => true, 'version' => $version, 'prefix' => $prefix, 'manifest' => $manifest];
}

function fx_updater_is_preserved(string $relative): bool
{
    if (in_array($relative, fx_updater_preserved_paths(), true)) {
        return true;
    }
    $top = explode('/', $relative)[0];
    return in_array($top, fx_updater_preserved_dirs(), true);
}

/* ------------------------------ backup -------------------------------- */

function fx_updater_create_backup(string $root, string $label): array
{
    fx_updater_ensure_state_dir($root);
    $name = 'backup-' . date('Ymd-His') . '-' . preg_replace('/[^A-Za-z0-9._-]/', '-', $label) . '.zip';
    $path = fx_updater_state_dir($root) . '/backups/' . $name;
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['ok' => false, 'error' => 'ساخت فایل بکاپ ممکن نشد.'];
    }
    $skipPrefixes = ['.git/', 'storage/updater/backups/', 'storage/updater/tmp/'];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $file) {
        $full = $file->getPathname();
        $relative = str_replace('\\', '/', substr($full, strlen($root) + 1));
        foreach ($skipPrefixes as $skip) {
            if ($relative === rtrim($skip, '/') || strpos($relative . '/', $skip) === 0) {
                continue 2;
            }
        }
        if ($file->isDir()) {
            $zip->addEmptyDir($relative);
        } elseif ($file->isFile() && !$file->isLink()) {
            $zip->addFile($full, $relative);
        }
    }
    if (!$zip->close()) {
        @unlink($path);
        return ['ok' => false, 'error' => 'ذخیرهٔ بکاپ کامل نشد؛ فضای هاست را بررسی کنید.'];
    }
    @chmod($path, 0640);
    return ['ok' => true, 'name' => $name, 'path' => $path, 'size' => (int) @filesize($path)];
}

function fx_updater_list_backups(string $root): array
{
    $dir = fx_updater_state_dir($root) . '/backups';
    $backups = [];
    foreach ((array) @glob($dir . '/*.zip') as $path) {
        $backups[] = ['name' => basename($path), 'path' => $path, 'size' => (int) @filesize($path), 'time' => (int) @filemtime($path)];
    }
    usort($backups, static fn($a, $b) => $b['time'] <=> $a['time']);
    return $backups;
}

/* --------------------------- apply / rollback -------------------------- */

function fx_updater_remove_tree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (!is_dir($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

/** Copy one staged file over the project with a same-directory rename. */
function fx_updater_install_file(string $source, string $destination): bool
{
    $dir = dirname($destination);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return false;
    }
    $tmp = $dir . '/.fx-updater-' . bin2hex(random_bytes(6)) . '.tmp';
    if (!@copy($source, $tmp)) {
        @unlink($tmp);
        return false;
    }
    if (is_file($destination)) {
        @chmod($tmp, fileperms($destination) & 0777);
    }
    if (!@rename($tmp, $destination)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Extract the validated package to staging, then install every file except
 * preserved paths. The version file goes last so a half-applied update
 * never reports the new version. Returns added-file list for rollback.
 */
function fx_updater_apply_package(string $root, string $zipPath, array $package): array
{
    $stage = fx_updater_state_dir($root) . '/tmp/stage-' . bin2hex(random_bytes(6));
    if (!@mkdir($stage, 0775, true)) {
        return ['ok' => false, 'error' => 'ساخت پوشهٔ موقت ممکن نشد.'];
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        fx_updater_remove_tree($stage);
        return ['ok' => false, 'error' => 'فایل زیپ دوباره باز نشد.'];
    }
    foreach ($package['manifest'] as $relative => $index) {
        if (fx_updater_is_preserved($relative)) {
            continue;
        }
        $target = $stage . '/' . $relative;
        if (!is_dir(dirname($target))) {
            @mkdir(dirname($target), 0775, true);
        }
        $stream = $zip->getStream($zip->getNameIndex($index));
        if ($stream === false) {
            $zip->close();
            fx_updater_remove_tree($stage);
            return ['ok' => false, 'error' => 'خواندن فایل ' . $relative . ' از بسته ناموفق بود.'];
        }
        $out = @fopen($target, 'wb');
        if ($out === false) {
            fclose($stream);
            $zip->close();
            fx_updater_remove_tree($stage);
            return ['ok' => false, 'error' => 'نوشتن فایل موقت ' . $relative . ' ممکن نشد.'];
        }
        stream_copy_to_stream($stream, $out);
        fclose($stream);
        fclose($out);
    }
    $zip->close();

    $added = [];
    $overwritten = 0;
    $ordered = array_keys($package['manifest']);
    usort($ordered, static fn($a, $b) => ($a === 'version') <=> ($b === 'version'));
    foreach ($ordered as $relative) {
        if (fx_updater_is_preserved($relative)) {
            continue;
        }
        $destination = $root . '/' . $relative;
        $existed = file_exists($destination);
        if (!fx_updater_install_file($stage . '/' . $relative, $destination)) {
            fx_updater_remove_tree($stage);
            return ['ok' => false, 'error' => 'جایگزینی فایل ' . $relative . ' ناموفق بود.', 'added' => $added];
        }
        if ($existed) {
            $overwritten++;
        } else {
            $added[] = $relative;
        }
    }
    fx_updater_remove_tree($stage);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    return ['ok' => true, 'added' => $added, 'overwritten' => $overwritten];
}

/**
 * Restore a backup zip over the project. Files the failed update added are
 * removed first; updater state/backups and the update/ folder itself are
 * never touched, so a rollback cannot lock the admin out.
 */
function fx_updater_restore_backup(string $root, string $backupPath, array $addedFiles = []): array
{
    $zip = new ZipArchive();
    if ($zip->open($backupPath) !== true) {
        return ['ok' => false, 'error' => 'فایل بکاپ باز نشد.'];
    }
    foreach ($addedFiles as $relative) {
        if (is_string($relative) && !fx_updater_is_preserved($relative)
            && strpos($relative, '..') === false && $relative[0] !== '/') {
            @unlink($root . '/' . $relative);
        }
    }
    $stage = fx_updater_state_dir($root) . '/tmp/restore-' . bin2hex(random_bytes(6));
    @mkdir($stage, 0775, true);
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
        if ($name === '' || substr($name, -1) === '/') {
            continue;
        }
        if ($name[0] === '/' || in_array('..', explode('/', $name), true)) {
            continue;
        }
        $top = explode('/', $name)[0];
        if ($top === 'update' || strpos($name, 'storage/updater/') === 0) {
            continue;
        }
        $target = $stage . '/' . $name;
        if (!is_dir(dirname($target))) {
            @mkdir(dirname($target), 0775, true);
        }
        $stream = $zip->getStream($zip->getNameIndex($i));
        if ($stream === false) {
            continue;
        }
        $out = @fopen($target, 'wb');
        if ($out !== false) {
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fx_updater_install_file($target, $root . '/' . $name);
        }
        fclose($stream);
    }
    $zip->close();
    fx_updater_remove_tree($stage);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    return ['ok' => true];
}

/**
 * Run the project's own DB migration (table.php) the same way the
 * installer does: in-process include with output swallowed. table.php
 * reads credentials from the preserved config.php itself.
 */
function fx_updater_run_migrations(string $root): array
{
    $table = $root . DIRECTORY_SEPARATOR . 'table.php';
    if (!is_file($table)) {
        return ['ok' => false, 'error' => 'فایل table.php پیدا نشد.'];
    }
    if (!defined('RX_INSTALLER_RUNNING')) {
        define('RX_INSTALLER_RUNNING', true);
    }
    if (!defined('REFACTORED_LEGACY_ROOT')) {
        define('REFACTORED_LEGACY_ROOT', $root);
    }
    $cwd = getcwd();
    $level = ob_get_level();
    ob_start();
    try {
        chdir($root);
        include $table;
        $result = ['ok' => true];
    } catch (Throwable $error) {
        $result = ['ok' => false, 'error' => $error->getMessage()];
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        if ($cwd !== false) {
            @chdir($cwd);
        }
    }
    return $result;
}

/**
 * Full update transaction: lock → validate → backup → apply → migrate,
 * with automatic rollback from the fresh backup on any failure.
 */
function fx_updater_perform_update(string $root, string $zipPath, string $source, bool $runMigrations = true): array
{
    fx_updater_ensure_state_dir($root);
    $lockHandle = @fopen(fx_updater_state_dir($root) . '/update.lock', 'c');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
        if ($lockHandle !== false) {
            fclose($lockHandle);
        }
        return ['ok' => false, 'error' => 'یک آپدیت دیگر هم‌اکنون در حال اجراست؛ چند لحظه صبر کنید.'];
    }

    try {
        $package = fx_updater_validate_package($zipPath);
        if (!$package['ok']) {
            return $package;
        }
        $fromVersion = fx_updater_current_version($root);
        $backup = fx_updater_create_backup($root, 'v' . $fromVersion);
        if (!$backup['ok']) {
            return $backup;
        }

        $applied = fx_updater_apply_package($root, $zipPath, $package);
        if (!$applied['ok']) {
            fx_updater_restore_backup($root, $backup['path'], $applied['added'] ?? []);
            return ['ok' => false, 'error' => $applied['error'] . ' نسخهٔ قبلی از بکاپ برگردانده شد.', 'backup' => $backup['name']];
        }

        if ($runMigrations) {
            $migration = fx_updater_run_migrations($root);
            if (!$migration['ok']) {
                fx_updater_restore_backup($root, $backup['path'], $applied['added']);
                return [
                    'ok' => false,
                    'error' => 'مایگریشن دیتابیس ناموفق بود (' . $migration['error'] . ') و فایل‌ها از بکاپ برگردانده شدند. توجه: تغییرات احتمالی دیتابیس با رول‌بک فایل برنمی‌گردد.',
                    'backup' => $backup['name'],
                ];
            }
        }

        $state = fx_updater_load_state($root);
        $state['last_backup'] = $backup['name'];
        $state['history'][] = [
            'time' => date('c'),
            'from' => $fromVersion,
            'to' => $package['version'],
            'source' => $source,
            'backup' => $backup['name'],
            'added' => $applied['added'],
            'overwritten' => $applied['overwritten'],
        ];
        $state['history'] = array_slice($state['history'], -20);
        fx_updater_save_state($root, $state);

        return [
            'ok' => true,
            'from' => $fromVersion,
            'to' => $package['version'],
            'backup' => $backup['name'],
            'added' => count($applied['added']),
            'overwritten' => $applied['overwritten'],
        ];
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}

function fx_updater_perform_rollback(string $root): array
{
    fx_updater_ensure_state_dir($root);
    $lockHandle = @fopen(fx_updater_state_dir($root) . '/update.lock', 'c');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
        if ($lockHandle !== false) {
            fclose($lockHandle);
        }
        return ['ok' => false, 'error' => 'یک عملیات دیگر هم‌اکنون در حال اجراست؛ چند لحظه صبر کنید.'];
    }
    try {
        $state = fx_updater_load_state($root);
        $history = $state['history'] ?? [];
        $last = end($history);
        if (!is_array($last) || empty($last['backup'])) {
            return ['ok' => false, 'error' => 'بکاپی برای برگشت ثبت نشده است.'];
        }
        $backupPath = fx_updater_state_dir($root) . '/backups/' . basename((string) $last['backup']);
        if (!is_file($backupPath)) {
            return ['ok' => false, 'error' => 'فایل بکاپ روی هاست پیدا نشد.'];
        }
        $result = fx_updater_restore_backup($root, $backupPath, (array) ($last['added'] ?? []));
        if (!$result['ok']) {
            return $result;
        }
        array_pop($state['history']);
        $state['last_backup'] = $state['history'] ? end($state['history'])['backup'] : null;
        fx_updater_save_state($root, $state);
        return ['ok' => true, 'version' => fx_updater_current_version($root), 'backup' => basename($backupPath)];
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
