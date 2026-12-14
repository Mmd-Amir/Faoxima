<?php

namespace Faoxima\Admin\Web\Pages;

use PDO;
use Throwable;

/**
 * Handler stage. Inherited by value: $pdo.
 * Inherited or exported by reference: $action, $btn, $csrfToken, $currentJson, $keyboard, $method, $payload, $primaryKeys, $query, $routeData, $row, $settingRow, $textbotMap.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class KeyboardRequest
{
    public static function handle(
        &$action,
        &$btn,
        &$csrfToken,
        &$currentJson,
        &$keyboard,
        &$method,
        &$payload,
        $pdo,
        &$primaryKeys,
        &$query,
        &$routeData,
        &$row,
        &$settingRow,
        &$textbotMap
    ) {
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest' && empty($_SESSION['user'])) {
            header('Content-Type: application/json; charset=utf-8', true, 401);
            echo json_encode(['ok' => false, 'error' => 'session_expired']);
            exit;
        }
        \Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo);


        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['ajax'] ?? '') === 'csrf') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['ok' => true, 'token' => \Faoxima\Admin\Web\Support\Csrf::fx_csrf_token()]);
            exit;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['ajax'] ?? '') === 'products') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(array_merge(['ok' => true], self::searchProducts($pdo, trim((string) ($_GET['q'] ?? '')), (int) ($_GET['offset'] ?? 0))), JSON_UNESCAPED_UNICODE);
            exit;
        }

        $DEFAULT_KEYBOARD_JSON ='{"keyboard":[[{"text":"text_sell"},{"text":"text_extend"}],[{"text":"text_usertest"},{"text":"text_wheel_luck"}],[{"text":"text_Purchased_services"},{"text":"accountwallet"}],[{"text":"text_affiliates"},{"text":"text_Tariff_list"}],[{"text":"text_support"},{"text":"text_help"}]]}';


        $action = filter_input(INPUT_GET, 'action');
        $method = $_SERVER['REQUEST_METHOD'];
        if ($method === 'POST' && ($_POST['action'] ?? '') === 'reset') {
            \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
            \Faoxima\Core\Database\Db::update("setting", "keyboardmain", $DEFAULT_KEYBOARD_JSON, null, null);
            header('Location: keyboard.php');
            exit;
        }
        if ($action === 'reaset' || $action === 'reset') {
            header('Location: keyboard.php');
            exit;
        }

        if ($method === 'POST') {
            \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
            $raw = file_get_contents('php://input');
            $keyboard = json_decode($raw, true);
            if (is_array($keyboard)) {
                $stored = \Faoxima\Core\Database\Db::select("setting", "keyboardmain", null, null, "select", ['cache' => false]);
                $result = \Faoxima\Telegram\Keyboard\CustomLinkButtons::normalizeLayout(
                    $keyboard,
                    \Faoxima\Telegram\Keyboard\CustomLinkButtons::savedLinks(is_array($stored) ? ($stored['keyboardmain'] ?? '') : ''),
                    \Faoxima\Telegram\Keyboard\CustomLinkButtons::builtinLabels()
                );
                if (isset($result['error'])) {
                    self::reject($result['error']);
                }
                if (!\Faoxima\Telegram\Keyboard\CustomMenuSettings::placementAllowed($pdo, (string) ($stored['keyboardmain'] ?? ''), $result['rows'])) {
                    self::reject('custom_menu_disabled');
                }
                $payload = ['keyboard' => $result['rows']];
                \Faoxima\Core\Database\Db::update("setting", "keyboardmain", json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), null, null);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => true]);
                exit;
            }
            header('Content-Type: application/json; charset=utf-8', true, 400);
            echo json_encode(['ok' => false, 'error' => 'invalid_payload']);
            exit;
        }


        $settingRow = \Faoxima\Core\Database\Db::select("setting", "keyboardmain", null, null, "select");
        $currentJson = $DEFAULT_KEYBOARD_JSON;
        if (is_array($settingRow) && !empty($settingRow['keyboardmain'])) {
            $decoded = json_decode($settingRow['keyboardmain'], true);
            if (is_array($decoded) && isset($decoded['keyboard'])) {
                $currentJson = $settingRow['keyboardmain'];
            }
        }
        $currentJson = self::safeJson(json_decode($currentJson, true));


        $textbotMap = [];
        try {
            $textbotRows = \Faoxima\Core\Database\Db::select("textbot", "*", null, null, "fetchAll");
            if (is_array($textbotRows)) {
                foreach ($textbotRows as $row) {
                    if (isset($row['id_text']) && isset($row['text']) && $row['text'] !== '') {
                        $textbotMap[(string)$row['id_text']] = (string)$row['text'];
                    }
                }
            }
        } catch (\Throwable $e) {

            error_log('[panel/keyboard] textbot load failed: ' . $e->getMessage());
        }


        $primaryKeys = [
            'text_sell', 'text_extend', 'text_usertest', 'text_wheel_luck',
            'text_Purchased_services', 'accountwallet',
            'text_affiliates', 'text_Tariff_list',
            'text_support', 'text_help',
            'text_miniapp_button',
            \Faoxima\Telegram\Keyboard\CustomMenuSettings::ENTRY_KEY,
        ];
        if (!isset($textbotMap['text_miniapp_button'])) {
            $textbotMap['text_miniapp_button'] = '🚀 Open Mini App';
        }
        if (!isset($textbotMap[\Faoxima\Telegram\Keyboard\CustomMenuSettings::ENTRY_KEY])) {
            $textbotMap[\Faoxima\Telegram\Keyboard\CustomMenuSettings::ENTRY_KEY] = \Faoxima\Telegram\Keyboard\CustomMenuSettings::ENTRY_DEFAULT;
        }

        $csrfToken = \Faoxima\Admin\Web\Support\Csrf::fx_csrf_token();
        $routeData = self::routeData($pdo);

        return true;
    }

    public static function safeJson($value): string
    {
        return (string) json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }

    private static function reject(string $code): void
    {
        header('Content-Type: application/json; charset=utf-8', true, 422);
        echo json_encode(['ok' => false, 'error' => $code, 'message' => \Faoxima\Telegram\Keyboard\CustomLinkButtons::message($code)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    private static function searchProducts(PDO $pdo, string $query, int $offset): array
    {
        $limit = 30;
        try {
            $sql = 'SELECT id, name_product FROM product';
            if ($query !== '') {
                $sql .= ' WHERE name_product LIKE :term OR id = :exact';
            }
            $sql .= ' ORDER BY (position = 0) ASC, position ASC, id ASC LIMIT :limit OFFSET :offset';
            $stmt = $pdo->prepare($sql);
            if ($query !== '') {
                $stmt->bindValue(':term', '%' . addcslashes($query, '\\%_') . '%', PDO::PARAM_STR);
                $stmt->bindValue(':exact', ctype_digit($query) ? (int) $query : 0, PDO::PARAM_INT);
            }
            $stmt->bindValue(':limit', $limit + 1, PDO::PARAM_INT);
            $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        } catch (Throwable $e) {
            error_log('[panel/keyboard] product search failed: ' . $e->getMessage());
            return ['items' => [], 'more' => false];
        }
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return ['items' => array_map(static fn ($r) => [(string) $r[0], (string) $r[1]], $rows), 'more' => $more];
    }

    private static function routeData(PDO $pdo): array
    {
        $setting = [];
        try {
            $loaded = \Faoxima\Core\Database\Db::select("setting", "*", null, null, "select", ['cache' => false]);
            $setting = is_array($loaded) ? $loaded : [];
        } catch (Throwable $e) {
            error_log('[panel/keyboard] setting load failed: ' . $e->getMessage());
        }

        $fetch = static function (string $sql) use ($pdo): array {
            try {
                $stmt = $pdo->query($sql);
                return $stmt ? $stmt->fetchAll(PDO::FETCH_NUM) : [];
            } catch (Throwable $e) {
                error_log('[panel/keyboard] route list failed: ' . $e->getMessage());
                return [];
            }
        };
        $pairs = static fn (array $rows): array => array_map(static fn ($r) => [(string) $r[0], (string) $r[1]], $rows);

        $topics = [];
        try {
            foreach (\Faoxima\Services\Tutorials\TutorialCatalog::published($pdo) as $topic) {
                $topics[] = [(string) $topic['id'], (string) $topic['name_os']];
            }
        } catch (Throwable $e) {
            error_log('[panel/keyboard] tutorial list failed: ' . $e->getMessage());
        }

        $reasons = [
            'button_disabled' => 'دکمه این بخش در منوی اصلی ربات غیرفعال است',
            'feature_disabled' => 'این قابلیت در تنظیمات ربات غیرفعال است',
            'not_applicable' => 'برای این کاربر قابل استفاده نیست',
        ];

        $items = \Faoxima\Telegram\Routing\DeepLinks::catalog();
        $miniAppTickets = \Faoxima\Telegram\Conversation\MiniAppRedirect::tickets($setting);
        if ($miniAppTickets) {
            $items = array_values(array_filter($items, static fn ($item) => $item['id'] !== 'ticket_department'));
            foreach ($items as $index => $item) {
                if ($item['id'] === 'new_ticket') {
                    $items[$index]['label'] = 'باز کردن پشتیبانی در مینی‌اپ';
                }
            }
        }
        $firstProducts = self::searchProducts($pdo, '', 0);
        $panelDurations = [];
        foreach ($fetch("SELECT DISTINCT m.id, CAST(p.Service_time AS UNSIGNED) AS days
                         FROM marzban_panel m JOIN product p ON (FIND_IN_SET(m.name_panel, p.Location) > 0 OR p.Location = '/all')
                         WHERE m.status = 'active' AND p.Service_time REGEXP '^(0|[1-9][0-9]{0,9})$'
                         ORDER BY m.id, days") as [$panelId, $days]) {
            $panelDurations[(string) $panelId][] = (string) $days;
        }

        return [
            'bot' => ltrim(trim((string) ($GLOBALS['usernamebot'] ?? '')), '@'),
            'areas' => \Faoxima\Telegram\Routing\DeepLinks::areas(),
            'items' => $items,
            'ticket_mode' => $miniAppTickets ? 'miniapp' : 'telegram',
            'unavailable' => array_filter(\Faoxima\Telegram\Routing\DeepLinkEntry::availability($setting), static fn ($reason) => $reason !== null),
            'reasons' => $reasons,
            'lists' => [
                'category' => $pairs($fetch("SELECT id, remark FROM category ORDER BY (position = 0) ASC, position ASC, id ASC")),
                'panel' => $pairs($fetch("SELECT id, name_panel FROM marzban_panel WHERE status = 'active' ORDER BY (position = 0) ASC, position ASC, id ASC")),
                'panel_durations' => $panelDurations,
                'product' => $firstProducts['items'],
                'product_more' => $firstProducts['more'],
                'help_topic' => $topics,
                'department' => $pairs($fetch("SELECT id, name_departman FROM departman ORDER BY id ASC")),
                'range' => [['24h', '۲۴ ساعت گذشته'], ['3d', '۳ روز گذشته'], ['7d', '۷ روز گذشته'], ['30d', '۳۰ روز گذشته']],
            ],
        ];
    }
}
