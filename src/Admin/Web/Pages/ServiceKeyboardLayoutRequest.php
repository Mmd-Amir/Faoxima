<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Web\Support\ButtonLayoutStore;
use Faoxima\Admin\Web\Support\Csrf;
use PDO;

final class ServiceKeyboardLayoutRequest
{
    public const ACTIONS = ['layout_csrf', 'layout_save', 'layout_reset'];

    public static function handle(PDO $pdo, string $action): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        Csrf::fx_admin_require_access($pdo);

        if ($action === 'layout_csrf') {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
                self::respond(405, ['ok' => false, 'error' => 'method_not_allowed']);
            }
            self::respond(200, ['ok' => true, 'token' => Csrf::fx_csrf_token()]);
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::respond(405, ['ok' => false, 'error' => 'method_not_allowed']);
        }
        Csrf::fx_csrf_guard();

        $payload = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($payload)) {
            self::respond(400, ['ok' => false, 'error' => 'invalid_payload']);
        }

        if ($action === 'layout_reset') {
            if (($payload['confirm'] ?? null) !== 'all') {
                self::respond(400, ['ok' => false, 'error' => 'invalid_payload']);
            }
            $result = ButtonLayoutStore::reset($pdo);
        } else {
            $keyboard = $payload['keyboard'] ?? null;
            if (!is_string($keyboard)) {
                self::respond(422, ['ok' => false, 'error' => 'unknown_keyboard']);
            }
            $result = ButtonLayoutStore::save($pdo, $keyboard, $payload['rows'] ?? null, $payload['epoch'] ?? null, $payload['version'] ?? null);
        }
        self::respond((int) $result['status'], $result['body']);
    }

    private static function respond(int $status, array $body): void
    {
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
