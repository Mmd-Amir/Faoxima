<?php

namespace Faoxima\Admin\Web\Pages;

use PDO;

/**
 * Handler stage. Inherited by value: $pdo.
 * Inherited or exported by reference: $SECTIONS, $_csrf, $formErrors, $key, $meta, $name, $page, $pageCount, $row, $savedNum, $settingRow, $showSaved, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class BannerRequest
{
    public static function handle(
        &$SECTIONS,
        &$_csrf,
        &$formErrors,
        &$key,
        &$meta,
        &$name,
        &$page,
        &$pageCount,
        $pdo,
        &$row,
        &$savedNum,
        &$settingRow,
        &$showSaved,
        &$stmt
    ) {
        if (empty($_SESSION['user']) || !is_string($_SESSION['user']) || $_SESSION['user'] === '') {
            header('Location: login.php');
            exit;
        }

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        $_csrf = $_SESSION['csrf_token'];

        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        $pageCount = \Faoxima\Telegram\Media\BannerSections::pageCount();
        $page = \Faoxima\Telegram\Media\BannerSections::normalizePage($isPost ? ($_POST['_page'] ?? 1) : ($_GET['page'] ?? 1));
        $SECTIONS = \Faoxima\Telegram\Media\BannerSections::pageSections($page);

        if ($isPost) {
            $incoming = $_POST['_csrf'] ?? '';
            if (!is_string($incoming) || !hash_equals($_SESSION['csrf_token'], $incoming)) {
                http_response_code(403);
                exit('درخواست نامعتبر — توکن CSRF اشتباه است');
            }
        }

        $settingRow = [];
        try {
            $stmt = $pdo->query("SELECT * FROM setting LIMIT 1");
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            if (is_array($row)) $settingRow = $row;
        } catch (\Throwable $e) {
            error_log('[panel/banner] load failed: ' . $e->getMessage());
        }

        $formErrors = [];
        $tableReady = false;
        try {
            $tableReady = \Faoxima\Telegram\Media\BannerSections::ensureTable($pdo);
        } catch (\Throwable $e) {
            error_log('[panel/banner] banner_section table failed: ' . $e->getMessage());
        }
        $savedCount = 0;
        if ($isPost && !empty($_POST['_save'])) {
            foreach ($SECTIONS as $key => $meta) {
                $statusCol = \Faoxima\Telegram\Media\BannerSections::statusColumn($key);
                $fileCol = \Faoxima\Telegram\Media\BannerSections::fileColumn($key);

                $tableBacked = \Faoxima\Telegram\Media\BannerSections::isTableStored($key);
                if ($tableBacked ? !$tableReady : (!array_key_exists($statusCol, $settingRow) || !array_key_exists($fileCol, $settingRow))) {
                    $formErrors[] = "{$meta['label']}: ساختار پایگاه داده به‌روز نیست و تغییرات ذخیره نشد.";
                    continue;
                }

                $newStatus = isset($_POST['f_' . $statusCol]) ? '1' : '0';
                $rawFileId = $_POST['f_' . $fileCol] ?? '';
                $newFileId = is_string($rawFileId) ? trim($rawFileId) : '';

                $uploadKey = 'upload_' . $key;
                $uploadFailed = false;
                $uploadError = isset($_FILES[$uploadKey]) && is_array($_FILES[$uploadKey]) ? ($_FILES[$uploadKey]['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
                if ($uploadError !== UPLOAD_ERR_NO_FILE) {
                    $tmp = $uploadError === UPLOAD_ERR_OK ? (string)($_FILES[$uploadKey]['tmp_name'] ?? '') : '';
                    if ($tmp !== '' && is_uploaded_file($tmp)) {
                        $mime = function_exists('mime_content_type') ? (string)(mime_content_type($tmp) ?: '') : (string)($_FILES[$uploadKey]['type'] ?? '');
                        $name = (string)($_FILES[$uploadKey]['name'] ?? 'banner.jpg');
                        $mint = \Faoxima\Admin\Web\Pages\BannerRequestHelpers::faoxima_banner_mint_file_id($tmp, $mime, $name);
                        if (!empty($mint['ok'])) {
                            $newFileId = $mint['file_id'];
                        } else {
                            $uploadFailed = true;
                            $formErrors[] = "{$meta['label']}: {$mint['error']}";
                        }
                    } else {
                        $uploadFailed = true;
                        $formErrors[] = "{$meta['label']}: آپلود تصویر ناموفق بود.";
                    }
                }
                if ($uploadFailed) {
                    continue;
                }

                if (mb_strlen($newFileId) > 255) {
                    $newFileId = mb_substr($newFileId, 0, 255);
                }

                $current = \Faoxima\Telegram\Media\BannerSections::current($key, $settingRow);
                $curStatus = $current['status'];
                $curFileId = $current['file_id'];

                if ($tableBacked) {
                    if ($curStatus !== $newStatus || $curFileId !== $newFileId) {
                        try {
                            \Faoxima\Telegram\Media\BannerSections::saveTableRow($pdo, $key, $newStatus, $newFileId);
                            $savedCount += ($curStatus !== $newStatus ? 1 : 0) + ($curFileId !== $newFileId ? 1 : 0);
                        } catch (\Throwable $e) {
                            error_log('[panel/banner] ' . $key . ' failed: ' . $e->getMessage());
                            $formErrors[] = "{$meta['label']}: ذخیره تغییرات ناموفق بود.";
                        }
                    }
                    continue;
                }

                if ($curStatus !== $newStatus) {
                    $statusSql = "UPDATE setting SET `{$statusCol}` = :v";
                    if ($key === 'start' && $newStatus === '1' && array_key_exists('start_media_status', $settingRow)) {
                        $statusSql .= ", `start_media_status` = '0'";
                    }
                    try {
                        $upd = $pdo->prepare($statusSql);
                        $upd->bindValue(':v', $newStatus, PDO::PARAM_STR);
                        $upd->execute();
                        if (($key === 'buy' || $key === 'cart') && $newStatus === '1') {
                            try {
                                $mediaOff = $pdo->prepare("UPDATE section_media SET media_status = '0' WHERE section_id = ?");
                                $mediaOff->execute([$key]);
                            } catch (\Throwable $mediaError) {
                                error_log('[panel/banner] ' . $key . ' media exclusion failed: ' . $mediaError->getMessage());
                            }
                        }
                        $savedCount++;
                    } catch (\Throwable $e) {
                        error_log('[panel/banner] ' . $statusCol . ' failed: ' . $e->getMessage());
                    }
                }
                if ($curFileId !== $newFileId) {
                    try {
                        $upd = $pdo->prepare("UPDATE setting SET `{$fileCol}` = :v");
                        $upd->bindValue(':v', $newFileId, PDO::PARAM_STR);
                        $upd->execute();
                        $savedCount++;
                    } catch (\Throwable $e) {
                        error_log('[panel/banner] ' . $fileCol . ' failed: ' . $e->getMessage());
                    }
                }
            }

            if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'faoxima_bust_bot_selectcache')) {
                \Faoxima\Core\Database\SelectCache::faoxima_bust_bot_selectcache('setting');
            }
            if (empty($formErrors)) {
                header('Location: banner.php?page=' . $page . '&saved=' . $savedCount);
                exit;
            }
            $stmt = $pdo->query("SELECT * FROM setting LIMIT 1");
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            if (is_array($row)) $settingRow = $row;
        }

        $showSaved = isset($_GET['saved']);
        $savedNum  = isset($_GET['saved']) ? (int)$_GET['saved'] : 0;

        return true;
    }
}
