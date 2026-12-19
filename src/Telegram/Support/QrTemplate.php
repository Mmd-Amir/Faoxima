<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Support;

use Endroid\QrCode\Writer\Result\ResultInterface;
use GdImage;
use Throwable;

final class QrTemplate
{
    public const LABEL_STYLE_VERSION = 2;

    public static function matches(string $path): bool
    {
        $template = realpath(dirname(__DIR__, 3) . '/images.jpeg');
        if ($template === false || realpath($path) !== $template) {
            return false;
        }

        $size = @getimagesize($path);
        return $size !== false && $size[0] === 1254 && $size[1] === 1254;
    }

    public static function botLabels(): array
    {
        static $resolved = [];
        $token = (string) ($GLOBALS['APIKEY'] ?? '');
        $fallback = [
            'name' => '',
            'username' => ltrim(trim((string) ($GLOBALS['usernamebot'] ?? '')), '@'),
        ];
        if ($token === '') {
            return $fallback;
        }
        if (isset($resolved[$token])) {
            return $resolved[$token];
        }

        $cacheFile = sys_get_temp_dir() . '/faoxima-qr-bot-' . hash('sha256', __DIR__ . '|' . $token) . '.json';
        $cached = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($cached) && ($cached['expires'] ?? 0) > time() && is_array($cached['bot'] ?? null)) {
            return $resolved[$token] = $cached['bot'] + $fallback;
        }

        $bot = [];
        try {
            if (!function_exists('telegram')) {
                require_once dirname(__DIR__, 3) . '/botapi.php';
            }
            $response = \telegram('getMe', ['_rx_curl_timeout' => 3, '_rx_no_network_retry' => true], $token);
            if (is_array($response['result'] ?? null)) {
                $bot = [
                    'name' => trim((string) ($response['result']['first_name'] ?? '')),
                    'username' => ltrim(trim((string) ($response['result']['username'] ?? '')), '@'),
                ];
            }
        } catch (Throwable) {
            // A Telegram outage must not prevent QR delivery.
        }

        $labels = ($bot ?: (is_array($cached['bot'] ?? null) ? $cached['bot'] : [])) + $fallback;
        @file_put_contents($cacheFile, json_encode(['expires' => time() + ($bot ? 300 : 30), 'bot' => $labels]), LOCK_EX);
        return $resolved[$token] = $labels;
    }

    public static function paint(GdImage $image, ResultInterface $qrCode): void
    {
        // The template already contains the white frame and a sample QR.
        $left = 289;
        $top = 287;
        $size = 676;
        imagefilledrectangle($image, $left, $top, $left + $size - 1, $top + $size - 1, 0xffffff);

        $matrix = $qrCode->getMatrix();
        $blocks = $matrix->getBlockCount();
        $module = intdiv($size, $blocks + 8);
        $offset = intdiv($size - $blocks * $module, 2);
        for ($row = 0; $row < $blocks; $row++) {
            for ($col = 0; $col < $blocks; $col++) {
                if ($matrix->getBlockValue($row, $col) === 1) {
                    $x = $left + $offset + $col * $module;
                    $y = $top + $offset + $row * $module;
                    imagefilledrectangle($image, $x, $y, $x + $module - 1, $y + $module - 1, 0x000000);
                }
            }
        }

        $font = InfoCardRenderer::infocard_resolve_font('bold');
        if ($font === null || !function_exists('imagettfbbox') || !function_exists('imagettftext')) {
            return;
        }

        $bot = self::botLabels();
        self::drawLabel($image, $font, QrLabelText::visualOrder($bot['name']), 418, 62, 418, 53, 38);
        if ($bot['username'] !== '') {
            // Center the username in the usable area to the right of the star.
            $usernameFont = InfoCardRenderer::infocard_resolve_font('medium') ?? $font;
            self::drawLabel($image, $usernameFont, '@' . $bot['username'], 485, 1092, 377, 51, 32);
        }
    }

    private static function drawLabel(
        GdImage $image,
        string $font,
        string $text,
        int $left,
        int $top,
        int $width,
        int $height,
        int $maxSize
    ): void {
        if ($text === '') {
            return;
        }

        for ($size = $maxSize; $size > 0; $size--) {
            $box = imagettfbbox($size, 0, $font, $text);
            if ($box === false) {
                return;
            }
            $minX = min($box[0], $box[2], $box[4], $box[6]);
            $maxX = max($box[0], $box[2], $box[4], $box[6]);
            $minY = min($box[1], $box[3], $box[5], $box[7]);
            $maxY = max($box[1], $box[3], $box[5], $box[7]);
            if ($maxX - $minX <= $width && $maxY - $minY <= $height) {
                $x = $left + (int) round(($width - $minX - $maxX) / 2);
                $y = $top + (int) round(($height - $minY - $maxY) / 2);
                imagettftext($image, $size, 0, $x, $y + 2, 0x231239, $font, $text);
                imagettftext($image, $size, 0, $x, $y, 0xf6edff, $font, $text);
                return;
            }
        }
    }
}
