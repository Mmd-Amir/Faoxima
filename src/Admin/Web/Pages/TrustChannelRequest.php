<?php

namespace Faoxima\Admin\Web\Pages;

use PDO;

/**
 * Handler stage. Inherited by value: $new, $pdo.
 * Inherited or exported by reference: $FIELDS, $_csrf, $cur, $f, $row, $savedNum, $settingRow, $showSaved, $stmt.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class TrustChannelRequest
{
    public const FOOTER_STATUS_COL = 'PublicLog_Footer_Status';
    public const FOOTER_TEXT_COL = 'PublicLog_Footer_Text';

    public static function handle(
        &$FIELDS,
        &$_csrf,
        &$cur,
        &$fieldErrors,
        &$footerError,
        &$f,
        $new,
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

        $FIELDS = [
            ['type' => 'toggle', 'col' => 'PublicLog_Status',        'label' => 'فعال‌سازی گزارش عمومی خرید', 'on' => '1', 'off' => '0'],
            ['type' => 'toggle', 'col' => 'PublicLog_NewSub',        'label' => 'خرید اشتراک جدید',            'on' => '1', 'off' => '0'],
            ['type' => 'toggle', 'col' => 'PublicLog_Renewal',       'label' => 'تمدید سرویس',                 'on' => '1', 'off' => '0'],
            ['type' => 'toggle', 'col' => 'PublicLog_VolumeTopup',   'label' => 'افزایش حجم',                  'on' => '1', 'off' => '0'],
            ['type' => 'toggle', 'col' => 'PublicLog_TimeExtra',     'label' => 'افزایش زمان',                 'on' => '1', 'off' => '0'],
            ['type' => 'toggle', 'col' => 'PublicLog_WalletDeposit', 'label' => 'شارژ کیف پول',                'on' => '1', 'off' => '0'],
            ['type' => 'text',   'col' => 'PublicLog_Channel',       'label' => 'مقصد گزارش‌های اعتماد',       'placeholder' => '@my_reports یا -1001234567890'],
        ];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $incoming = $_POST['_csrf'] ?? '';
            if (!hash_equals($_SESSION['csrf_token'], $incoming)) {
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
            error_log('[panel/trust_channel] load failed: ' . $e->getMessage());
        }

        $footerError = '';
        $fieldErrors = [];
        $savedCount = 0;
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_save'])) {
            $footerEnabled = isset($_POST['f_' . self::FOOTER_STATUS_COL]);
            $footerSource = (string)($_POST['f_' . self::FOOTER_TEXT_COL] ?? '');
            $footerHtml = '';
            if ($footerEnabled || trim($footerSource) !== '') {
                $footerCheck = \Faoxima\Telegram\Support\PublicLogFooter::validate($footerSource);
                if ($footerCheck['ok']) {
                    $footerHtml = $footerCheck['html'];
                } else {
                    $footerError = $footerCheck['error'];
                }
            }

            $normalizedText = [];
            foreach ($FIELDS as $field) {
                if ($field['type'] !== 'text') {
                    continue;
                }
                $destination = TrustChannelRequestHelpers::faoxima_trust_destination_normalize((string)($_POST['f_' . $field['col']] ?? ''));
                if ($destination['ok']) {
                    $normalizedText[$field['col']] = $destination['value'];
                } else {
                    $fieldErrors[$field['col']] = $destination['error'];
                }
            }

            if ($footerError !== '' || $fieldErrors) {
                foreach ($FIELDS as $field) {
                    $col = $field['col'];
                    $settingRow[$col] = $field['type'] === 'toggle'
                        ? (isset($_POST['f_' . $col]) ? $field['on'] : $field['off'])
                        : mb_substr((string)($_POST['f_' . $col] ?? ''), 0, 500);
                }
                $settingRow[self::FOOTER_STATUS_COL] = $footerEnabled ? '1' : '0';
                $settingRow[self::FOOTER_TEXT_COL] = $footerSource;
                $showSaved = false;
                $savedNum = 0;
                return true;
            }

            foreach ($FIELDS as $f) {
                $col = $f['col'];
                $cur = $settingRow[$col] ?? null;
                if ($f['type'] === 'toggle') {
                    $new = isset($_POST['f_' . $col]) ? $f['on'] : $f['off'];
                } else {
                    $new = $normalizedText[$col];
                }
                if (self::saveColumn($pdo, $col, $cur, (string)$new)) {
                    $savedCount++;
                }
            }

            $footerValues = [
                self::FOOTER_STATUS_COL => $footerEnabled ? '1' : '0',
                self::FOOTER_TEXT_COL   => $footerHtml,
            ];
            foreach ($footerValues as $col => $value) {
                if (self::saveColumn($pdo, $col, $settingRow[$col] ?? null, $value)) {
                    $savedCount++;
                }
            }

            if ($savedCount > 0) {
                if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'faoxima_bust_bot_selectcache')) {
                    \Faoxima\Core\Database\SelectCache::faoxima_bust_bot_selectcache('setting');
                }
                if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
                    \Faoxima\Core\Database\SelectCache::clearSelectCache('setting');
                }
            }
            header('Location: trust_channel.php?saved=' . $savedCount);
            exit;
        }

        $showSaved = isset($_GET['saved']);
        $savedNum  = isset($_GET['saved']) ? (int)$_GET['saved'] : 0;



        return true;
    }

    private static function saveColumn(PDO $pdo, string $col, $cur, string $new): bool
    {
        if ((string)$cur === $new) {
            return false;
        }
        try {
            $sanCol = preg_replace('/[^A-Za-z0-9_]/', '', $col);
            $upd = $pdo->prepare("UPDATE setting SET `{$sanCol}` = :v");
            $upd->bindValue(':v', $new, PDO::PARAM_STR);
            $upd->execute();
            return true;
        } catch (\Throwable $e) {
            error_log('[panel/trust_channel] ' . $col . ' failed: ' . $e->getMessage());
            return false;
        }
    }
}
