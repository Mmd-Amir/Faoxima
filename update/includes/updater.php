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
const FX_UPDATER_LOCKOUT_SECONDS = 900;          // first lockout: 15 minutes, doubles after that
const FX_UPDATER_MAX_COMPRESSION_RATIO = 100;    // zip-bomb guard
const FX_UPDATER_GITHUB_HOSTS = ['api.github.com', 'github.com', 'codeload.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com'];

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
            @mkdir($path, 0750, true);
        }
        @chmod($path, 0750);
        // Defence in depth if storage/.htaccess was removed by the host owner.
        if (!is_file($path . '/.htaccess')) {
            @file_put_contents($path . '/.htaccess', "Require all denied\nOptions -Indexes\n");
        }
        if (!is_file($path . '/index.html')) {
            @file_put_contents($path . '/index.html', '');
        }
        @chmod($path . '/.htaccess', 0640);
        @chmod($path . '/index.html', 0640);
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

/** Strongest password hashing the host offers. */
function fx_updater_password_hash(string $password): string
{
    if (defined('PASSWORD_ARGON2ID')) {
        $hash = @password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2]);
        if (is_string($hash) && $hash !== '') {
            return $hash;
        }
    }
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

function fx_updater_password_needs_rehash(string $hash): bool
{
    if (defined('PASSWORD_ARGON2ID') && strpos($hash, '$argon2id$') !== 0) {
        return true;
    }
    return password_needs_rehash($hash, PASSWORD_DEFAULT);
}

/** Append a redacted security/event log line inside the protected state dir. */
function fx_updater_log(string $root, string $event, string $detail = ''): void
{
    try {
        fx_updater_ensure_state_dir($root);
        $detail = preg_replace('/[A-Za-z0-9_\-]{20,}/', '[redacted]', $detail);
        $line = date('c') . ' [' . fx_updater_client_ip() . '] ' . $event
            . ($detail !== '' ? ' ' . mb_substr((string) $detail, 0, 300) : '') . PHP_EOL;
        @file_put_contents(fx_updater_state_dir($root) . '/updater.log', $line, FILE_APPEND | LOCK_EX);
        @chmod(fx_updater_state_dir($root) . '/updater.log', 0640);
    } catch (Throwable $ignored) {
    }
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
    $until = max(
        (int) ($state['failures'][$ip]['until'] ?? 0),
        (int) ($state['failures']['__global__']['until'] ?? 0)
    );
    return max(0, $until - time());
}

function fx_updater_register_failure(string $root, string $ip): void
{
    $state = fx_updater_load_state($root);
    // Per-IP counter plus a global counter, so rotating IPs cannot brute-force.
    foreach ([$ip, '__global__'] as $key) {
        $entry = $state['failures'][$key] ?? ['count' => 0, 'until' => 0, 'lockouts' => 0, 'last' => 0];
        if (time() - (int) ($entry['last'] ?? 0) > 86400) {
            $entry = ['count' => 0, 'until' => 0, 'lockouts' => 0, 'last' => 0];
        }
        $limit = $key === '__global__' ? FX_UPDATER_MAX_FAILURES * 4 : FX_UPDATER_MAX_FAILURES;
        $entry['count'] = (int) $entry['count'] + 1;
        $entry['last'] = time();
        if ($entry['count'] >= $limit) {
            $entry['lockouts'] = (int) ($entry['lockouts'] ?? 0) + 1;
            // Progressive lockout: 15 min, 30 min, 1 h, ... capped at 4 h.
            $entry['until'] = time() + min(FX_UPDATER_LOCKOUT_SECONDS * (2 ** min($entry['lockouts'] - 1, 4)), 14400);
            $entry['count'] = 0;
        }
        $state['failures'][$key] = $entry;
    }
    // Prune stale entries so the state file cannot grow unbounded.
    foreach ((array) ($state['failures'] ?? []) as $key => $entry) {
        if (time() - (int) ($entry['last'] ?? 0) > 86400 && (int) ($entry['until'] ?? 0) < time()) {
            unset($state['failures'][$key]);
        }
    }
    fx_updater_save_state($root, $state);
    fx_updater_log($root, 'auth_failure');
    // Small progressive delay slows online guessing further.
    usleep(500000);
}

function fx_updater_clear_failures(string $root, string $ip): void
{
    $state = fx_updater_load_state($root);
    $changed = false;
    foreach ([$ip, '__global__'] as $key) {
        if (isset($state['failures'][$key])) {
            unset($state['failures'][$key]);
            $changed = true;
        }
    }
    if ($changed) {
        fx_updater_save_state($root, $state);
    }
}

/* --------------------------- GitHub release --------------------------- */

/** Only GitHub hosts over HTTPS may ever be fetched. */
function fx_updater_url_allowed(string $url): bool
{
    $parts = parse_url($url);
    return is_array($parts)
        && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && in_array(strtolower((string) ($parts['host'] ?? '')), FX_UPDATER_GITHUB_HOSTS, true)
        && empty($parts['user']) && empty($parts['pass']);
}

function fx_updater_http_get(string $url, int $timeout = 30): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'اکستنشن curl روی هاست فعال نیست.'];
    }
    // Redirects are followed manually so every hop is allowlist-checked.
    for ($hop = 0; $hop <= 5; $hop++) {
        if (!fx_updater_url_allowed($url)) {
            return ['ok' => false, 'error' => 'آدرس دانلود مجاز نیست.'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'User-Agent: Faoxima-Updater',
            ],
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        unset($ch);
        if ($body === false) {
            return ['ok' => false, 'error' => 'ارتباط با گیت‌هاب برقرار نشد.'];
        }
        if ($status >= 300 && $status < 400 && $location !== '') {
            $url = $location;
            continue;
        }
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => (string) $body];
    }
    return ['ok' => false, 'error' => 'تعداد تغییرمسیرهای گیت‌هاب بیش از حد بود.'];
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
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'اکستنشن curl روی هاست فعال نیست.'];
    }
    for ($hop = 0; $hop <= 5; $hop++) {
        if (!fx_updater_url_allowed($url)) {
            @unlink($destination);
            return ['ok' => false, 'error' => 'آدرس دانلود مجاز نیست.'];
        }
        $handle = @fopen($destination, 'wb');
        if ($handle === false) {
            return ['ok' => false, 'error' => 'امکان نوشتن فایل موقت روی هاست نیست.'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $handle,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['User-Agent: Faoxima-Updater'],
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static function ($ch, $downloadTotal, $downloaded) {
                return $downloaded > FX_UPDATER_MAX_ZIP_BYTES ? 1 : 0;
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        unset($ch);
        fclose($handle);
        if ($ok !== false && $status >= 300 && $status < 400 && $location !== '') {
            $url = $location;
            continue;
        }
        if ($ok === false || $status < 200 || $status >= 300) {
            @unlink($destination);
            return ['ok' => false, 'error' => 'دانلود نسخه جدید ناموفق بود (HTTP ' . $status . ').'];
        }
        if (@filesize($destination) > FX_UPDATER_MAX_ZIP_BYTES) {
            @unlink($destination);
            return ['ok' => false, 'error' => 'حجم فایل دانلودشده بیش از حد مجاز است.'];
        }
        return ['ok' => true];
    }
    @unlink($destination);
    return ['ok' => false, 'error' => 'تعداد تغییرمسیرهای گیت‌هاب بیش از حد بود.'];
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
        if (strlen($name) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            $zip->close();
            return ['ok' => false, 'error' => 'بسته شامل نام فایل ناامن است و رد شد.'];
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '..' || $segment === '.' || $segment === '') {
                $zip->close();
                return ['ok' => false, 'error' => 'بسته شامل مسیر ناامن است و رد شد: ' . $name];
            }
        }
        $opsys = 0;
        $attributes = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
            $mode = ($attributes >> 16) & 0xFFFF;
            $type = $mode & 0xF000;
            // Only regular files (and directories, already skipped) are allowed:
            // symlinks, hardlink-style entries, devices, fifos and sockets are rejected.
            if ($type !== 0 && $type !== 0x8000 && $type !== 0x4000) {
                $zip->close();
                return ['ok' => false, 'error' => 'بسته شامل فایل ویژه یا لینک است و رد شد: ' . $name];
            }
        }
        $compressed = max(1, (int) ($stat['comp_size'] ?? 1));
        if ((int) $stat['size'] > 10485760 && (int) $stat['size'] / $compressed > FX_UPDATER_MAX_COMPRESSION_RATIO) {
            $zip->close();
            return ['ok' => false, 'error' => 'بسته مشکوک به زیپ‌بمب است و رد شد.'];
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
            if (isset($manifest[$relative])) {
                $zip->close();
                return ['ok' => false, 'error' => 'بسته شامل فایل تکراری است و رد شد: ' . $relative];
            }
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
    $normalized = strtolower(str_replace('\\', '/', $relative));
    if (in_array($normalized, fx_updater_preserved_paths(), true)) {
        return true;
    }
    $top = explode('/', $normalized)[0];
    return in_array($top, fx_updater_preserved_dirs(), true);
}

/* ------------------------------ backup -------------------------------- */

function fx_updater_create_backup(string $root, string $label, ?string $baseName = null): array
{
    fx_updater_ensure_state_dir($root);
    $name = ($baseName !== null && $baseName !== ''
        ? preg_replace('/[^A-Za-z0-9._-]/', '-', $baseName)
        : 'backup-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '-' . preg_replace('/[^A-Za-z0-9._-]/', '-', $label)) . '.zip';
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
        $base = substr(basename($path), 0, -4);
        $dbName = null;
        $dbSize = 0;
        foreach (['.sql.gz', '.sql'] as $ext) {
            if (is_file($dir . '/' . $base . $ext)) {
                $dbName = $base . $ext;
                $dbSize = (int) @filesize($dir . '/' . $dbName);
                break;
            }
        }
        $backups[] = ['name' => basename($path), 'path' => $path, 'size' => (int) @filesize($path), 'time' => (int) @filemtime($path), 'db_name' => $dbName, 'db_size' => $dbSize];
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
function fx_updater_install_file(string $source, string $destination, ?string $root = null): bool
{
    $dir = dirname($destination);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        return false;
    }
    if ($root !== null) {
        // Never write through a symlink or outside the project root.
        $realRoot = realpath($root);
        $realDir = realpath($dir);
        if ($realRoot === false || $realDir === false
            || ($realDir !== $realRoot && strpos($realDir, $realRoot . DIRECTORY_SEPARATOR) !== 0)
            || is_link($destination)) {
            return false;
        }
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
        if (!fx_updater_install_file($stage . '/' . $relative, $destination, $root)) {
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
            fx_updater_install_file($target, $root . '/' . $name, $root);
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
 * Full update transaction: lock → validate → database backup (fail-closed)
 * → file backup → apply → migrate, with automatic file+database rollback
 * from the paired backup on any failure after files were touched.
 */
function fx_updater_perform_update(string $root, string $zipPath, string $source, bool $runMigrations = true, $pdo = null): array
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
        $baseName = 'backup-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '-v' . $fromVersion;

        // Database backup first and fail-closed: no dump, no update.
        $dbBackup = fx_updater_create_db_backup($root, $baseName, $pdo);
        if (!$dbBackup['ok']) {
            return $dbBackup;
        }
        $backup = fx_updater_create_backup($root, 'v' . $fromVersion, $baseName);
        if (!$backup['ok']) {
            @unlink($dbBackup['path']);
            return $backup;
        }
        fx_updater_log($root, 'update_started', $fromVersion . ' -> ' . $package['version'] . ' via ' . $source);

        $applied = fx_updater_apply_package($root, $zipPath, $package);
        if (!$applied['ok']) {
            fx_updater_restore_backup($root, $backup['path'], $applied['added'] ?? []);
            fx_updater_log($root, 'update_failed_files_restored');
            return ['ok' => false, 'error' => $applied['error'] . ' نسخهٔ قبلی از بکاپ برگردانده شد.', 'backup' => $backup['name'], 'db_backup' => $dbBackup['name']];
        }

        if ($runMigrations) {
            $migration = fx_updater_run_migrations($root);
            if (!$migration['ok']) {
                fx_updater_log($root, 'migration_failed', (string) ($migration['error'] ?? ''));
                fx_updater_restore_backup($root, $backup['path'], $applied['added']);
                $dbRestore = fx_updater_restore_db_backup($root, $dbBackup['name'], $pdo);
                return [
                    'ok' => false,
                    'error' => 'مایگریشن دیتابیس ناموفق بود و فایل‌ها از بکاپ برگردانده شدند.'
                        . ($dbRestore['ok']
                            ? ' دیتابیس هم از بکاپ خودکار برگردانده شد.'
                            : ' هشدار: بازگردانی دیتابیس کامل نشد؛ بکاپ دیتابیس در storage/updater/backups هست و باید دستی برگردانده شود.'),
                    'backup' => $backup['name'],
                    'db_backup' => $dbBackup['name'],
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
            'db_backup' => $dbBackup['name'],
            'db_sha256' => $dbBackup['sha256'],
            'added' => $applied['added'],
            'overwritten' => $applied['overwritten'],
        ];
        $state['history'] = array_slice($state['history'], -20);
        fx_updater_save_state($root, $state);
        fx_updater_log($root, 'update_completed', $fromVersion . ' -> ' . $package['version']);

        return [
            'ok' => true,
            'from' => $fromVersion,
            'to' => $package['version'],
            'backup' => $backup['name'],
            'db_backup' => $dbBackup['name'],
            'added' => count($applied['added']),
            'overwritten' => $applied['overwritten'],
        ];
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}

function fx_updater_perform_rollback(string $root, $pdo = null): array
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

        // Safety pair of the current state first (fail-closed), so the
        // rollback itself can be undone.
        $currentVersion = fx_updater_current_version($root);
        $safetyBase = 'backup-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '-pre-rollback-v' . $currentVersion;
        $safetyDb = fx_updater_create_db_backup($root, $safetyBase, $pdo);
        if (!$safetyDb['ok']) {
            return $safetyDb;
        }
        $safetyFiles = fx_updater_create_backup($root, 'pre-rollback-v' . $currentVersion, $safetyBase);
        if (!$safetyFiles['ok']) {
            @unlink($safetyDb['path']);
            return $safetyFiles;
        }

        $result = fx_updater_restore_backup($root, $backupPath, (array) ($last['added'] ?? []));
        if (!$result['ok']) {
            return $result;
        }
        $dbRestored = false;
        if (!empty($last['db_backup'])) {
            $dbRestore = fx_updater_restore_db_backup($root, (string) $last['db_backup'], $pdo);
            if (!$dbRestore['ok']) {
                fx_updater_log($root, 'rollback_db_restore_failed');
                return ['ok' => false, 'error' => 'فایل‌ها برگردانده شدند ولی بازگردانی دیتابیس کامل نشد؛ بکاپ دیتابیس و بکاپ ایمنی وضعیت قبل از برگشت در storage/updater/backups هستند.'];
            }
            $dbRestored = true;
        }

        array_pop($state['history']);
        $state['history'][] = [
            'time' => date('c'),
            'from' => $currentVersion,
            'to' => fx_updater_current_version($root),
            'source' => 'rollback',
            'backup' => $safetyFiles['name'],
            'db_backup' => $safetyDb['name'],
            'db_sha256' => $safetyDb['sha256'],
            'added' => [],
            'overwritten' => 0,
        ];
        $state['history'] = array_slice($state['history'], -20);
        $state['last_backup'] = $safetyFiles['name'];
        fx_updater_save_state($root, $state);
        fx_updater_log($root, 'rollback_completed', $currentVersion . ' -> ' . fx_updater_current_version($root));
        return [
            'ok' => true,
            'version' => fx_updater_current_version($root),
            'backup' => basename($backupPath),
            'db_restored' => $dbRestored,
            'safety_backup' => $safetyFiles['name'],
        ];
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}

/* ------------------------- database backup ---------------------------- */

/**
 * Database credentials parsed from config.php WITHOUT executing it, same
 * strict quoted-assignment parse as the bot token.
 */
function fx_updater_db_credentials(string $root): ?array
{
    $creds = [
        'name' => fx_updater_config_value($root, 'dbname'),
        'user' => fx_updater_config_value($root, 'usernamedb'),
        'pass' => fx_updater_config_value($root, 'passworddb'),
        'host' => fx_updater_config_value($root, 'dbhost'),
    ];
    foreach (['name', 'user', 'host'] as $key) {
        if ($creds[$key] === null || trim((string) $creds[$key]) === '' || strpos((string) $creds[$key], '{') !== false) {
            return null;
        }
    }
    if ($creds['pass'] === null) {
        $creds['pass'] = '';
    }
    if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', trim((string) $creds['name']))) {
        return null;
    }
    return $creds;
}

function fx_updater_db_connect(array $creds)
{
    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('pdo_mysql missing');
    }
    $host = trim((string) $creds['host']);
    if ($host !== '' && $host[0] === '/') {
        $dsn = 'mysql:unix_socket=' . $host . ';dbname=' . $creds['name'] . ';charset=utf8mb4';
    } else {
        $port = 3306;
        if (preg_match('/^(.+):([0-9]{1,5})$/', $host, $m)) {
            $host = $m[1];
            $port = (int) $m[2];
        }
        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $creds['name'] . ';charset=utf8mb4';
    }
    return new PDO($dsn, (string) $creds['user'], (string) $creds['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 15,
    ]);
}

function fx_updater_quote_ident(string $ident): string
{
    return '`' . str_replace('`', '``', $ident) . '`';
}

/** SQL literal for a dumped value; binary data becomes a hex literal. */
function fx_updater_sql_value($pdo, $value): string
{
    if ($value === null) {
        return 'NULL';
    }
    $value = (string) $value;
    if ($value !== '' && (strpos($value, "\0") !== false || !mb_check_encoding($value, 'UTF-8'))) {
        return '0x' . bin2hex($value);
    }
    if (is_object($pdo) && method_exists($pdo, 'quote')) {
        $quoted = $pdo->quote($value);
        if (is_string($quoted)) {
            return $quoted;
        }
    }
    return "'" . str_replace(
        ['\\', "'", '"', "\n", "\r", "\0", "\x1a"],
        ['\\\\', "\\'", '\\"', '\\n', '\\r', '\\0', '\\Z'],
        $value
    ) . "'";
}

/**
 * Pure-PHP MySQL dump (shared hosting often has no mysqldump/shell, and
 * credentials must never appear in a process list). Streams table by
 * table, gzip-compressed when zlib is available. Includes base tables,
 * views and triggers; stored routines/events are not dumped.
 * $pdo is duck-typed (query/exec/quote) so the logic is unit-testable.
 */
function fx_updater_db_dump($pdo, string $destination): array
{
    $gzip = function_exists('gzopen');
    $handle = $gzip ? @gzopen($destination, 'wb6') : @fopen($destination, 'wb');
    if ($handle === false) {
        return ['ok' => false, 'error' => 'نوشتن فایل بکاپ دیتابیس ممکن نشد.'];
    }
    $write = static function (string $chunk) use ($handle, $gzip): bool {
        $written = $gzip ? gzwrite($handle, $chunk) : fwrite($handle, $chunk);
        return $written !== false && $written >= strlen($chunk) - 1;
    };
    $close = static function () use ($handle, $gzip): void {
        $gzip ? gzclose($handle) : fclose($handle);
    };

    try {
        $write("-- Faoxima updater database backup\n");
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET time_zone='+00:00';\n\n");
        try {
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $snapshot = true;
        } catch (Throwable $ignored) {
            $snapshot = false;
        }

        $tables = [];
        $views = [];
        foreach ($pdo->query('SHOW FULL TABLES') as $row) {
            $values = array_values((array) $row);
            $name = (string) $values[0];
            if (($values[1] ?? '') === 'VIEW') {
                $views[] = $name;
            } else {
                $tables[] = $name;
            }
        }

        $rowCount = 0;
        foreach ($tables as $table) {
            $create = $pdo->query('SHOW CREATE TABLE ' . fx_updater_quote_ident($table))->fetch();
            $createSql = (string) (array_values((array) $create)[1] ?? '');
            if ($createSql === '') {
                throw new RuntimeException('create table missing');
            }
            $write('DROP TABLE IF EXISTS ' . fx_updater_quote_ident($table) . ";\n" . $createSql . ";\n\n");

            $columns = null;
            $batch = [];
            $batchBytes = 0;
            $flush = static function () use (&$batch, &$batchBytes, $write, $table, &$columns): void {
                if ($batch) {
                    $write('INSERT INTO ' . fx_updater_quote_ident($table)
                        . ' (' . implode(',', array_map('fx_updater_quote_ident', $columns)) . ") VALUES\n"
                        . implode(",\n", $batch) . ";\n");
                    $batch = [];
                    $batchBytes = 0;
                }
            };
            $stmt = $pdo->query('SELECT * FROM ' . fx_updater_quote_ident($table));
            while (($row = $stmt->fetch()) !== false) {
                if ($columns === null) {
                    $columns = array_keys((array) $row);
                }
                $values = [];
                foreach ($columns as $column) {
                    $values[] = fx_updater_sql_value($pdo, $row[$column] ?? null);
                }
                $tuple = '(' . implode(',', $values) . ')';
                $batch[] = $tuple;
                $batchBytes += strlen($tuple);
                $rowCount++;
                if (count($batch) >= 100 || $batchBytes >= 524288) {
                    $flush();
                }
            }
            $flush();
            $write("\n");
        }

        foreach ($views as $view) {
            $create = $pdo->query('SHOW CREATE VIEW ' . fx_updater_quote_ident($view))->fetch();
            $createSql = (string) (array_values((array) $create)[1] ?? '');
            if ($createSql !== '') {
                // DEFINER of the dumping user may not exist on restore.
                $createSql = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/i', '', $createSql);
                $write('DROP VIEW IF EXISTS ' . fx_updater_quote_ident($view) . ";\n" . $createSql . ";\n\n");
            }
        }

        try {
            foreach ($pdo->query('SHOW TRIGGERS') as $trigger) {
                $name = (string) ($trigger['Trigger'] ?? array_values((array) $trigger)[0] ?? '');
                if ($name === '') {
                    continue;
                }
                $create = $pdo->query('SHOW CREATE TRIGGER ' . fx_updater_quote_ident($name))->fetch();
                $createSql = (string) (array_values((array) $create)[2] ?? '');
                if ($createSql !== '') {
                    $createSql = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/i', '', $createSql);
                    $write('DROP TRIGGER IF EXISTS ' . fx_updater_quote_ident($name) . ";\nDELIMITER $$\n" . $createSql . "\n$$\nDELIMITER ;\n\n");
                }
            }
        } catch (Throwable $ignored) {
            // Triggers are best-effort; tables/views above are the critical part.
        }

        if ($snapshot) {
            try {
                $pdo->exec('COMMIT');
            } catch (Throwable $ignored) {
            }
        }
        $write("SET FOREIGN_KEY_CHECKS=1;\n");
        $close();
    } catch (Throwable $error) {
        $close();
        @unlink($destination);
        return ['ok' => false, 'error' => 'بکاپ دیتابیس کامل نشد.', 'detail' => $error->getMessage()];
    }

    if (!is_file($destination) || (int) @filesize($destination) < 50) {
        @unlink($destination);
        return ['ok' => false, 'error' => 'بکاپ دیتابیس خالی یا ناقص بود.'];
    }
    @chmod($destination, 0640);
    return [
        'ok' => true,
        'name' => basename($destination),
        'path' => $destination,
        'size' => (int) @filesize($destination),
        'tables' => count($tables),
        'rows' => $rowCount,
        'sha256' => (string) @hash_file('sha256', $destination),
    ];
}

/** Create the paired database dump next to a file backup base name. */
function fx_updater_create_db_backup(string $root, string $baseName, $pdo = null): array
{
    fx_updater_ensure_state_dir($root);
    if ($pdo === null) {
        $creds = fx_updater_db_credentials($root);
        if ($creds === null) {
            return ['ok' => false, 'error' => 'اطلاعات دیتابیس در config.php کامل نیست؛ آپدیت برای امنیت متوقف شد.'];
        }
        try {
            $pdo = fx_updater_db_connect($creds);
        } catch (Throwable $error) {
            fx_updater_log($root, 'db_backup_connect_failed', $error->getMessage());
            return ['ok' => false, 'error' => 'اتصال به دیتابیس برای بکاپ برقرار نشد؛ آپدیت برای امنیت متوقف شد.'];
        }
    }
    $ext = function_exists('gzopen') ? '.sql.gz' : '.sql';
    $destination = fx_updater_state_dir($root) . '/backups/'
        . preg_replace('/[^A-Za-z0-9._-]/', '-', $baseName) . $ext;
    $result = fx_updater_db_dump($pdo, $destination);
    if (!$result['ok']) {
        fx_updater_log($root, 'db_backup_failed', (string) ($result['detail'] ?? ''));
        return ['ok' => false, 'error' => $result['error'] . ' آپدیت برای امنیت متوقف شد و هیچ فایلی تغییر نکرد.'];
    }
    return $result;
}

/**
 * Restore a dump created by fx_updater_db_dump. Current tables/views are
 * dropped first so tables added by a failed migration do not survive a
 * rollback. Statements are replayed from the streamed file.
 */
function fx_updater_db_restore($pdo, string $dumpPath): array
{
    $gzip = substr($dumpPath, -3) === '.gz';
    $handle = $gzip ? @gzopen($dumpPath, 'rb') : @fopen($dumpPath, 'rb');
    if ($handle === false) {
        return ['ok' => false, 'error' => 'فایل بکاپ دیتابیس باز نشد.'];
    }
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $existing = [];
        foreach ($pdo->query('SHOW FULL TABLES') as $row) {
            $values = array_values((array) $row);
            $existing[] = [(string) $values[0], (string) ($values[1] ?? '')];
        }
        foreach ($existing as [$name, $type]) {
            if ($type === 'VIEW') {
                $pdo->exec('DROP VIEW IF EXISTS ' . fx_updater_quote_ident($name));
            }
        }
        foreach ($existing as [$name, $type]) {
            if ($type !== 'VIEW') {
                $pdo->exec('DROP TABLE IF EXISTS ' . fx_updater_quote_ident($name));
            }
        }

        $delimiter = ';';
        $statement = '';
        $executed = 0;
        while (($line = $gzip ? gzgets($handle) : fgets($handle)) !== false) {
            $trimmed = trim($line);
            if (preg_match('/^DELIMITER\s+(\S+)$/i', $trimmed, $m)) {
                $delimiter = $m[1];
                continue;
            }
            if ($statement === '' && ($trimmed === '' || strpos($trimmed, '--') === 0)) {
                continue;
            }
            $statement .= $line;
            if (substr(rtrim($statement), -strlen($delimiter)) === $delimiter) {
                $sql = trim(substr(rtrim($statement), 0, -strlen($delimiter)));
                $statement = '';
                if ($sql !== '') {
                    $pdo->exec($sql);
                    $executed++;
                }
            }
        }
        if (trim($statement) !== '') {
            $pdo->exec(trim($statement));
            $executed++;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    } catch (Throwable $error) {
        $gzip ? gzclose($handle) : fclose($handle);
        return ['ok' => false, 'error' => 'بازگردانی دیتابیس کامل نشد.', 'detail' => $error->getMessage()];
    }
    $gzip ? gzclose($handle) : fclose($handle);
    return ['ok' => true, 'statements' => $executed];
}

function fx_updater_restore_db_backup(string $root, string $dbBackupName, $pdo = null): array
{
    $path = fx_updater_state_dir($root) . '/backups/' . basename($dbBackupName);
    if (!is_file($path)) {
        return ['ok' => false, 'error' => 'فایل بکاپ دیتابیس روی هاست پیدا نشد.'];
    }
    if ($pdo === null) {
        $creds = fx_updater_db_credentials($root);
        if ($creds === null) {
            return ['ok' => false, 'error' => 'اطلاعات دیتابیس در config.php کامل نیست.'];
        }
        try {
            $pdo = fx_updater_db_connect($creds);
        } catch (Throwable $error) {
            fx_updater_log($root, 'db_restore_connect_failed', $error->getMessage());
            return ['ok' => false, 'error' => 'اتصال به دیتابیس برای بازگردانی برقرار نشد.'];
        }
    }
    $result = fx_updater_db_restore($pdo, $path);
    if (!$result['ok']) {
        fx_updater_log($root, 'db_restore_failed', (string) ($result['detail'] ?? ''));
    }
    return $result;
}
