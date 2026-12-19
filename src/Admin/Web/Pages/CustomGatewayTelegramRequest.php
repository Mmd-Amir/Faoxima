<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Payments\Gateways\CustomGateway\Store;
use Faoxima\Payments\Gateways\CustomGateway\TelegramPresentation;
use PDO;
use Throwable;

final class CustomGatewayTelegramRequest
{
    public const INTENT = 'save_telegram_presentation';
    private const FLASH = 'custom_gateway_telegram_notice';

    public static function handle(PDO $pdo, array $gateway, string $intent, string $page): array
    {
        $id = (int) $gateway['id'];
        $view = [
            'settings' => Store::telegramPresentation($gateway),
            'notice' => $_SESSION[self::FLASH][$id] ?? '',
            'errors' => [],
        ];
        unset($_SESSION[self::FLASH][$id]);
        if ($intent !== self::INTENT) {
            return $view;
        }

        $input = $_POST['telegram_presentation'] ?? null;
        if (!is_array($input)) {
            $view['errors'][] = 'تنظیمات پیام تلگرام ارسال نشده است.';
            return $view;
        }
        [$view['settings'], $view['errors']] = TelegramPresentation::validate($input);
        if ($view['errors'] !== []) {
            return $view;
        }
        try {
            Store::saveTelegramPresentation($pdo, $id, $view['settings']);
        } catch (Throwable $e) {
            error_log('[custom-gateway-telegram] save: ' . get_class($e));
            $view['errors'][] = 'ذخیرهٔ تنظیمات پیام تلگرام ممکن نشد. دوباره تلاش کنید.';
            return $view;
        }
        $_SESSION[self::FLASH][$id] = 'تنظیمات پرداخت تلگرام ذخیره شد.';
        header('Location: ' . $page . '?edit=' . $id . '#gatewayTelegram', true, 303);
        exit;
    }
}
