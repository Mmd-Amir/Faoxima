<?php

namespace Faoxima\Telegram\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\ByteMatrix;
use BaconQrCode\Encoder\Encoder;

final class InfoCardRenderer
{
    public static function infocard_palette(): array
    {
        return [
            'yellow' => ['accent' => [232, 191, 102], 'soft' => [110, 86, 32]],
            'green'  => ['accent' => [82, 199, 146],  'soft' => [30, 86, 60]],
            'red'    => ['accent' => [232, 102, 102], 'soft' => [110, 32, 32]],
            'blue'   => ['accent' => [102, 168, 232], 'soft' => [32, 70, 110]],
            'purple' => ['accent' => [178, 130, 232], 'soft' => [70, 38, 110]],
            'orange' => ['accent' => [232, 145, 78],  'soft' => [110, 60, 24]],
        ];
    }

    public static function getInfoCardStatus(): bool
    {
        if (!\Faoxima\Core\Database\Db::runtimeReady()) {
            return false;
        }
        try {
            $row = \Faoxima\Core\Database\Db::select("shopSetting", "*", "Namevalue", "infocard_status", "select");
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_array($row)) {
            return false;
        }
        return ((string) ($row['value'] ?? '0')) === '1';
    }

    public static function isQrDisabled(): bool
    {
        if (!\Faoxima\Core\Database\Db::runtimeReady()) {
            return false;
        }
        try {
            $row = \Faoxima\Core\Database\Db::select("shopSetting", "*", "Namevalue", "qr_disabled", "select");
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_array($row)) {
            return false;
        }
        return ((string) ($row['value'] ?? '0')) === '1';
    }

    public static function getInfoCardColor(): string
    {
        if (!\Faoxima\Core\Database\Db::runtimeReady()) {
            return 'yellow';
        }
        try {
            $row = \Faoxima\Core\Database\Db::select("shopSetting", "*", "Namevalue", "infocard_color", "select");
        } catch (\Throwable $e) {
            return 'yellow';
        }
        if (!is_array($row)) {
            return 'yellow';
        }
        $val = strtolower(trim((string) ($row['value'] ?? '')));
        $palette = self::infocard_palette();
        return isset($palette[$val]) ? $val : 'yellow';
    }

    public static function infocard_resolve_font(string $weight = 'regular'): ?string
    {
        $weightMap = [
            'regular' => 'Vazirmatn-Regular.ttf',
            'medium'  => 'Vazirmatn-Medium.ttf',
            'bold'    => 'Vazirmatn-Bold.ttf',
            'persian' => 'Vazirmatn-Medium.ttf',
        ];
        $filename = $weightMap[$weight] ?? $weightMap['regular'];
        $bundled = INFOCARD_FONT_DIR . DIRECTORY_SEPARATOR . $filename;
        if (is_file($bundled) && is_readable($bundled)) {
            return $bundled;
        }


        foreach (['Vazirmatn-Regular.ttf', 'Vazirmatn-Medium.ttf', 'Vazirmatn-Bold.ttf'] as $alt) {
            $altPath = INFOCARD_FONT_DIR . DIRECTORY_SEPARATOR . $alt;
            if (is_file($altPath) && is_readable($altPath)) {
                return $altPath;
            }
        }


        $systemSets = [
            'bold' => [
                '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
            ],
            'medium' => [
                '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            ],
            'regular' => [
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
            ],
        ];
        $systemSets['persian'] = $systemSets['medium'];
        foreach ($systemSets[$weight] ?? $systemSets['regular'] as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function infocard_truncate(string $value, int $maxChars): string
    {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($value, 'UTF-8') <= $maxChars) {
                return $value;
            }
            return mb_substr($value, 0, max(1, $maxChars - 1), 'UTF-8') . '…';
        }
        if (strlen($value) <= $maxChars) {
            return $value;
        }
        return substr($value, 0, max(1, $maxChars - 1)) . '...';
    }

    public static function createServiceInfoCard(array $params, string $color = 'yellow', ?string $outputPath = null)
    {
        if (!extension_loaded('gd') || !function_exists('imagettftext')) {
            return false;
        }

        $fontRegular = self::infocard_resolve_font('regular');
        if ($fontRegular === null) {
            return false;
        }
        $fontBold = self::infocard_resolve_font('bold') ?? $fontRegular;
        $fontFa = self::infocard_resolve_font('persian') ?? $fontRegular;

        $palette = self::infocard_palette();
        $theme = $palette[strtolower(trim($color))] ?? $palette['yellow'];
        $qr = self::serviceQrMatrix($params['qr_payload'] ?? null);
        $bot = ltrim(trim((string) ($params['bot_username'] ?? '')), '@');
        $height = ($qr === null ? 554 : 696) + ($bot === '' ? 0 : 38);
        $img = imagecreatetruecolor(1200, $height);
        self::paintServiceCardBackground($img, $height, $theme);

        $accent = imagecolorallocate($img, ...$theme['accent']);
        $text = imagecolorallocate($img, 246, 244, 246);
        $muted = imagecolorallocate($img, 184, 180, 191);
        $divider = imagecolorallocatealpha($img, 255, 244, 251, 110);
        $panel = imagecolorallocatealpha($img, 10, 10, 15, 53);
        $track = imagecolorallocatealpha($img, 234, 222, 237, 108);

        $active = !empty($params['active']);
        $statusText = $active ? 'ﻝﺎﻌﻓ' : 'ﻝﺎﻌﻓﺮﯿﻏ';
        $statusRgb = $active ? [121, 230, 176] : [255, 149, 153];
        $statusColor = imagecolorallocate($img, ...$statusRgb);
        $statusFill = imagecolorallocatealpha($img, ...[...$statusRgb, 109]);
        $statusBorder = imagecolorallocatealpha($img, ...[...$statusRgb, 82]);
        $statusRight = $active ? 158 : 205;
        self::fillServiceCardRect($img, 52, 62, $statusRight, 111, 24, $statusFill);
        self::infocard_rounded_rect_outline($img, 52, 62, $statusRight, 111, 24, $statusBorder);
        imagefilledellipse($img, $statusRight - 22, 87, 11, 11, $statusColor);
        self::drawCardText($img, $statusRight - 40, 94, 19, $fontFa, $statusColor, $statusText);

        $iconBackground = imagecolorallocatealpha($img, ...[...$theme['accent'], 103]);
        $iconBorder = imagecolorallocatealpha($img, ...[...$theme['accent'], 63]);
        self::fillServiceCardRect($img, 1090, 56, 1148, 114, 17, $iconBackground);
        self::infocard_rounded_rect_outline($img, 1090, 56, 1148, 114, 17, $iconBorder);
        imagesetthickness($img, 3);
        imageline($img, 1104, 85, 1112, 85, $accent);
        imageline($img, 1112, 85, 1117, 73, $accent);
        imageline($img, 1117, 73, 1123, 96, $accent);
        imageline($img, 1123, 96, 1128, 85, $accent);
        imageline($img, 1128, 85, 1134, 85, $accent);
        imagesetthickness($img, 1);
        self::drawCardText($img, 1072, 93, 23, $fontFa, $accent, 'ﺲﯾﻭﺮﺳ ﺕﺎﺼﺨﺸﻣ');

        $fullName = (string) ($params['config_name'] ?? '');
        $name = self::infocard_truncate($fullName, 30);
        for ($limit = 29; $limit > 1 && (self::imagettfbboxsafe(44, 0, $fontBold, $name)[2] ?? 0) > 1090; $limit--) {
            $name = self::infocard_truncate($fullName, $limit);
        }
        self::drawCardText($img, 1148, 179, 44, $fontBold, $text, $name);
        imageline($img, 52, 205, 1148, 205, $divider);

        $used = max(0, (float) ($params['used_bytes'] ?? 0));
        $total = (float) ($params['total_bytes'] ?? 0);
        $usageLeft = $qr === null ? 545 : 479;
        $usageBottom = $qr === null ? 475 : 433;
        self::fillServiceCardRect($img, $usageLeft, 228, 1148, $usageBottom, 24, $panel);
        self::infocard_rounded_rect_outline($img, $usageLeft, 228, 1148, $usageBottom, 24, $divider);
        self::drawCardText($img, 1118, 279, 22, $fontFa, $muted, 'ﯽﻓﺮﺼﻣ ﻢﺠﺣ');
        if ($total > 0) {
            $usage = self::infocard_format_bytes($used) . ' / ' . self::infocard_format_bytes($total);
            $percent = min(100, $used / $total * 100);
            self::drawCardText($img, 1118, 344, 35, $fontBold, $text, $usage);
            $trackStart = $usageLeft + 30;
            self::imagettftextsafe($img, 20, 0, $trackStart, 278, $accent, $fontBold, number_format($percent, 1) . '%');
            self::fillServiceCardRect($img, $trackStart, 385, 1118, 397, 6, $track);
            $fill = (int) round((1118 - $trackStart) * $percent / 100);
            if ($fill >= 12) {
                self::fillServiceCardRect($img, 1118 - $fill, 385, 1118, 397, 6, $accent);
            } elseif ($fill > 0) {
                imagefilledellipse($img, 1112, 391, 12, 12, $accent);
            }
        } else {
            self::drawCardText($img, 1118, 344, 35, $fontBold, $text, self::infocard_format_bytes($used));
            self::drawCardText($img, 1118, 395, 21, $fontFa, $accent, 'ﺩﻭﺪﺤﻣﺎﻧ');
        }

        $timeLeft = $qr === null ? 52 : 479;
        $timeRight = $qr === null ? 521 : 1148;
        $timeTop = $qr === null ? 228 : 453;
        $timeBottom = $qr === null ? 475 : 631;
        self::fillServiceCardRect($img, $timeLeft, $timeTop, $timeRight, $timeBottom, 24, $panel);
        self::infocard_rounded_rect_outline($img, $timeLeft, $timeTop, $timeRight, $timeBottom, 24, $divider);
        self::drawCardText($img, $timeRight - 30, $timeTop + 51, 22, $fontFa, $muted, 'ﻩﺪﻧﺎﻣ ﯽﻗﺎﺑ ﻥﺎﻣﺯ');

        $days = (int) ($params['days_left'] ?? 0);
        if (!empty($params['unlimited_time']) || $days <= 0) {
            $time = !empty($params['unlimited_time']) ? 'ﺩﻭﺪﺤﻣﺎﻧ' : 'ﻩﺪﺷ ﯽﻀﻘﻨﻣ';
            self::drawCardText($img, $timeRight - 30, $timeTop + 116, 32, $fontFa, $text, $time);
        } else {
            $daysX = self::drawCardText($img, $timeRight - 30, $timeTop + 116, 37, $fontBold, $text, (string) $days);
            self::drawCardText($img, $daysX - 12, $timeTop + 116, 24, $fontFa, $muted, 'ﺯﻭﺭ');
        }

        $clockX = $timeLeft + 62;
        $clockY = $timeTop + 89;
        self::fillServiceCardRect($img, $clockX - 30, $clockY - 30, $clockX + 30, $clockY + 30, 17, $iconBackground);
        imageellipse($img, $clockX, $clockY, 25, 25, $accent);
        imageline($img, $clockX, $clockY, $clockX, $clockY - 8, $accent);
        imageline($img, $clockX, $clockY, $clockX + 6, $clockY + 3, $accent);

        if ($qr !== null) {
            self::fillServiceCardRect($img, 52, 228, 455, 631, 24, $panel);
            self::infocard_rounded_rect_outline($img, 52, 228, 455, 631, 24, $divider);
            self::paintServiceQr($img, $qr, 73, 239, 360);
            self::infocard_text_centered($img, 254, 619, 15, $fontRegular, $muted, 'Qr Code');
        }

        if ($bot !== '') {
            self::drawServiceCardBot($img, $height - 54, '@' . $bot, $fontRegular, $accent, $iconBackground, $iconBorder);
        }

        $temporary = $outputPath === null;
        if ($outputPath === null) {
            $outputPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'infocard_' . bin2hex(random_bytes(12)) . '.png';
        }
        if (imagepng($img, $outputPath, 6)) {
            return $outputPath;
        }
        if ($temporary && is_file($outputPath)) {
            unlink($outputPath);
        }
        return false;
    }

    private static function drawServiceCardBot(\GdImage $img, int $y, string $handle, string $font, int $accent, int $fill, int $border): void
    {
        $box = self::imagettfbboxsafe(18, 0, $font, $handle);
        $textWidth = $box === false ? 0 : $box[2] - $box[0];
        $left = 600 - intdiv($textWidth + 80, 2);
        $right = $left + $textWidth + 80;
        self::fillServiceCardRect($img, $left, $y - 23, $right, $y + 23, 22, $fill);
        self::infocard_rounded_rect_outline($img, $left, $y - 23, $right, $y + 23, 22, $border);
        self::imagettftextsafe($img, 18, 0, $left + 58 - ($box[0] ?? 0), $y + 8, $accent, $font, $handle);

        $x = $left + 34;
        imagesetthickness($img, 2);
        self::infocard_rounded_rect_outline($img, $x - 13, $y - 7, $x + 13, $y + 12, 5, $accent);
        imageline($img, $x, $y - 8, $x, $y - 14, $accent);
        imagefilledellipse($img, $x, $y - 15, 5, 5, $accent);
        imagefilledellipse($img, $x - 5, $y + 2, 4, 4, $accent);
        imagefilledellipse($img, $x + 5, $y + 2, 4, 4, $accent);
        imageline($img, $x - 17, $y, $x - 17, $y + 5, $accent);
        imageline($img, $x + 17, $y, $x + 17, $y + 5, $accent);
        imagesetthickness($img, 1);
    }

    private static function fillServiceCardRect(\GdImage $img, int $left, int $top, int $right, int $bottom, int $radius, int $color): void
    {
        imagefilledrectangle($img, $left, $top + $radius, $right, $bottom - $radius, $color);
        for ($row = 0; $row < $radius; $row++) {
            $distance = $radius - $row;
            $inset = (int) round($radius - sqrt($radius * $radius - $distance * $distance));
            imageline($img, $left + $inset, $top + $row, $right - $inset, $top + $row, $color);
            imageline($img, $left + $inset, $bottom - $row, $right - $inset, $bottom - $row, $color);
        }
    }

    private static function paintServiceCardBackground(\GdImage $img, int $height, array $theme): void
    {
        imagefill($img, 0, 0, 0x0c0c10);
        $right = 1181;
        $bottom = $height - 18;
        $radius = 32;
        for ($y = 18; $y <= $bottom; $y++) {
            $cornerY = max(0, 18 + $radius - $y, $y - ($bottom - $radius));
            $inset = (int) ceil($radius - sqrt($radius * $radius - $cornerY * $cornerY));
            for ($x = 18 + $inset; $x <= $right - $inset; $x++) {
                $dx = ($right - $x) / 735;
                $dy = ($y - 18) / 525;
                $distance = $dx * $dx + $dy * $dy;
                $glow = exp(-2.6 * $distance);
                // Concentric lines follow the same origin as the corner glow.
                $contour = sqrt($distance) * 15;
                $ripple = $x > 710 && $y < 460 && $contour - floor($contour) < 0.023 ? 6 * $glow : 0;
                $r = (int) (24 + $theme['soft'][0] * 0.34 * $glow + $theme['accent'][0] * 0.07 * $glow + $ripple);
                $g = (int) (23 + $theme['soft'][1] * 0.34 * $glow + $theme['accent'][1] * 0.07 * $glow + $ripple);
                $b = (int) (29 + $theme['soft'][2] * 0.34 * $glow + $theme['accent'][2] * 0.07 * $glow + $ripple);
                imagesetpixel($img, $x, $y, ($r << 16) | ($g << 8) | $b);
            }
        }

        $border = imagecolorallocatealpha($img, 255, 247, 252, 109);
        self::infocard_rounded_rect_outline($img, 18, 18, $right, $bottom, $radius, $border);
        $edge = imagecolorallocatealpha($img, ...[...$theme['accent'], 61]);
        imageline($img, 992, 18, $right - $radius, 18, $edge);
        imagearc($img, $right - $radius, 18 + $radius, 2 * $radius, 2 * $radius, 270, 360, $edge);
        imageline($img, $right, 18 + $radius, $right, 151, $edge);
    }

    private static function drawCardText(\GdImage $img, int $right, int $baseline, int $size, string $font, int $color, string $text): int
    {
        $box = self::imagettfbboxsafe($size, 0, $font, $text);
        $x = $right - ($box[2] ?? 0);
        self::imagettftextsafe($img, $size, 0, $x, $baseline, $color, $font, $text);
        return $x;
    }

    private static function serviceQrMatrix($payload): ?ByteMatrix
    {
        $payload = is_string($payload) ? trim($payload) : '';
        if ($payload === '' || strlen($payload) > QR_MAX_BYTES || self::isQrDisabled()) {
            return null;
        }

        try {
            return Encoder::encode($payload, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function paintServiceQr(\GdImage $img, ByteMatrix $qr, int $x, int $y, int $size): void
    {
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        self::fillServiceCardRect($img, $x, $y, $x + $size - 1, $y + $size - 1, 12, $white);
        $width = $qr->getWidth();
        // Integer module sizes keep the edges sharp and preserve a four-module quiet zone.
        $module = intdiv($size, $width + 8);
        $offset = intdiv($size - $width * $module, 2);
        for ($row = 0; $row < $width; $row++) {
            for ($col = 0; $col < $width; $col++) {
                if ($qr->get($col, $row) === 1) {
                    $left = $x + $offset + $col * $module;
                    $top = $y + $offset + $row * $module;
                    imagefilledrectangle($img, $left, $top, $left + $module - 1, $top + $module - 1, $black);
                }
            }
        }
    }

    public static function imagettftextsafe($img, $size, $angle, $x, $y, $color, $font, string $text)
    {
        if (!is_string($font) || $font === '' || !is_file($font)) {
            return imagestring($img, 4, (int) $x, (int) $y - 14, $text, $color);
        }
        $bbox = @imagettftext($img, $size, $angle, (int) $x, (int) $y, $color, $font, $text);
        if ($bbox === false) {
            return 0;
        }
        return $bbox[2] - $bbox[0];
    }

    public static function imagettfbboxsafe($size, $angle, $font, string $text)
    {
        if (!is_string($font) || $font === '' || !is_file($font)) {
            $w = strlen($text) * imagefontwidth(4);
            return [0, 0, $w, 0, $w, 14, 0, 14];
        }
        $bbox = @imagettfbbox($size, $angle, $font, $text);
        return $bbox === false ? false : $bbox;
    }

    public static function infocard_text_centered($img, $cx, $cy, $size, $font, $color, string $text): void
    {
        $bbox = self::imagettfbboxsafe($size, 0, $font, $text);
        if ($bbox === false) {
            return;
        }
        $w = $bbox[2] - $bbox[0];
        self::imagettftextsafe($img, $size, 0, (int) ($cx - $w / 2), (int) $cy, $color, $font, $text);
    }

    public static function infocard_filled_rounded_rect($img, int $x1, int $y1, int $x2, int $y2, int $r, $color): void
    {

        imagefilledrectangle($img, $x1 + $r, $y1, $x2 - $r, $y2, $color);
        imagefilledrectangle($img, $x1, $y1 + $r, $x2, $y2 - $r, $color);

        imagefilledellipse($img, $x1 + $r, $y1 + $r, $r * 2, $r * 2, $color);
        imagefilledellipse($img, $x2 - $r, $y1 + $r, $r * 2, $r * 2, $color);
        imagefilledellipse($img, $x1 + $r, $y2 - $r, $r * 2, $r * 2, $color);
        imagefilledellipse($img, $x2 - $r, $y2 - $r, $r * 2, $r * 2, $color);
    }

    public static function infocard_rounded_rect_outline($img, int $x1, int $y1, int $x2, int $y2, int $r, $color): void
    {

        imageline($img, $x1 + $r, $y1, $x2 - $r, $y1, $color);
        imageline($img, $x1 + $r, $y2, $x2 - $r, $y2, $color);
        imageline($img, $x1, $y1 + $r, $x1, $y2 - $r, $color);
        imageline($img, $x2, $y1 + $r, $x2, $y2 - $r, $color);

        imagearc($img, $x1 + $r, $y1 + $r, $r * 2, $r * 2, 180, 270, $color);
        imagearc($img, $x2 - $r, $y1 + $r, $r * 2, $r * 2, 270, 360, $color);
        imagearc($img, $x1 + $r, $y2 - $r, $r * 2, $r * 2, 90, 180, $color);
        imagearc($img, $x2 - $r, $y2 - $r, $r * 2, $r * 2, 0, 90, $color);
    }

    public static function createCryptoQrCard(string $qrPngBinary, ?string $outputPath = null, string $currency = '', string $network = '')
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatetruecolor')) {
            return false;
        }
        if ($qrPngBinary === '') {
            return false;
        }

        $W = 1024;
        $H = 1024;

        $curUp = strtoupper(trim($currency));
        $netUp = strtoupper(trim($network));
        $isUsdt = (strpos($curUp, 'USDT') === 0);
        $isTron = ($curUp === 'TRX' || $netUp === 'TRON' || $netUp === 'TRC20' || $netUp === 'TRC-20');
        $isTon  = ($curUp === 'TON' || $netUp === 'TON');

        if ($isUsdt) {
            $bgStart = [232, 255, 245];
            $bgEnd   = [40,  155, 100];
            $minor   = [120, 180, 150, 110];
            $major   = [80,  140, 110, 95];
        } elseif ($isTron) {
            $bgStart = [255, 232, 232];
            $bgEnd   = [195, 30,  40];
            $minor   = [200, 90,  100, 110];
            $major   = [160, 50,  60,  95];
        } elseif ($isTon) {
            $bgStart = [232, 244, 255];
            $bgEnd   = [50,  140, 215];
            $minor   = [130, 170, 220, 110];
            $major   = [80,  130, 200, 95];
        } else {
            $bgStart = [245, 248, 255];
            $bgEnd   = [110, 155, 240];
            $minor   = [130, 150, 200, 115];
            $major   = [110, 130, 190, 100];
        }

        $img = imagecreatetruecolor($W, $H);
        imagesavealpha($img, true);
        imagealphablending($img, true);


        for ($y = 0; $y < $H; $y++) {
            $t = $y / max(1, $H - 1);
            $r = (int) round($bgStart[0] + ($bgEnd[0] - $bgStart[0]) * $t);
            $g = (int) round($bgStart[1] + ($bgEnd[1] - $bgStart[1]) * $t);
            $b = (int) round($bgStart[2] + ($bgEnd[2] - $bgStart[2]) * $t);
            $c = imagecolorallocate($img, $r, $g, $b);
            imageline($img, 0, $y, $W, $y, $c);
        }


        $gridMinor = imagecolorallocatealpha($img, $minor[0], $minor[1], $minor[2], $minor[3]);
        $cellMinor = 32;
        for ($x = 0; $x <= $W; $x += $cellMinor) {
            imageline($img, $x, 0, $x, $H, $gridMinor);
        }
        for ($y = 0; $y <= $H; $y += $cellMinor) {
            imageline($img, 0, $y, $W, $y, $gridMinor);
        }


        $gridMajor = imagecolorallocatealpha($img, $major[0], $major[1], $major[2], $major[3]);
        $cellMajor = 128;
        for ($x = 0; $x <= $W; $x += $cellMajor) {
            imageline($img, $x, 0, $x, $H, $gridMajor);
        }
        for ($y = 0; $y <= $H; $y += $cellMajor) {
            imageline($img, 0, $y, $W, $y, $gridMajor);
        }


        $frameSize = 720;
        $frameX1 = (int) (($W - $frameSize) / 2);
        $frameY1 = (int) (($H - $frameSize) / 2);
        $frameX2 = $frameX1 + $frameSize;
        $frameY2 = $frameY1 + $frameSize;


        $shadowColor = imagecolorallocatealpha($img, 50, 80, 160, 95);
        for ($i = 22; $i >= 1; $i--) {
            self::infocard_filled_rounded_rect(
                $img,
                $frameX1 - $i,
                $frameY1 - $i + 10,
                $frameX2 + $i,
                $frameY2 + $i + 10,
                44 + (int) ($i / 3),
                $shadowColor
            );
        }


        $borderOuter = imagecolorallocate($img, 130, 165, 240);
        for ($t = 0; $t < 14; $t++) {
            self::infocard_rounded_rect_outline(
                $img,
                $frameX1 - $t,
                $frameY1 - $t,
                $frameX2 + $t,
                $frameY2 + $t,
                44 + $t,
                $borderOuter
            );
        }


        $whiteColor = imagecolorallocate($img, 252, 252, 254);
        self::infocard_filled_rounded_rect($img, $frameX1, $frameY1, $frameX2, $frameY2, 40, $whiteColor);


        $borderInner = imagecolorallocate($img, 90, 130, 220);
        for ($t = 0; $t < 3; $t++) {
            self::infocard_rounded_rect_outline(
                $img,
                $frameX1 + $t,
                $frameY1 + $t,
                $frameX2 - $t,
                $frameY2 - $t,
                40 - $t,
                $borderInner
            );
        }


        $qrImg = @imagecreatefromstring($qrPngBinary);
        if ($qrImg) {
            $qrW = imagesx($qrImg);
            $qrH = imagesy($qrImg);
            $innerPad = 56;
            $maxW = $frameSize - $innerPad * 2;
            $scale = min(1.0, $maxW / max($qrW, $qrH));
            $dstW = (int) round($qrW * $scale);
            $dstH = (int) round($qrH * $scale);
            $dstX = (int) ($frameX1 + ($frameSize - $dstW) / 2);
            $dstY = (int) ($frameY1 + ($frameSize - $dstH) / 2);
            imagecopyresampled($img, $qrImg, $dstX, $dstY, 0, 0, $dstW, $dstH, $qrW, $qrH);
            $qrImg = null;
        }

        if ($outputPath === null) {
            ob_start();
            imagepng($img, null, 6);
            $binary = ob_get_clean();
            $img = null;
            return $binary;
        }
        $ok = imagepng($img, $outputPath, 6);
        $img = null;
        return $ok ? $outputPath : false;
    }

    public static function infocard_format_bytes($bytes): string
    {
        $bytes = (float) $bytes;
        if ($bytes <= 0) {
            return '0.00 GB';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }
        return number_format($bytes, 2) . ' ' . $units[$i];
    }
}
