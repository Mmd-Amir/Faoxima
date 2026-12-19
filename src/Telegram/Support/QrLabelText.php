<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Support;

final class QrLabelText
{
    private const LATIN_ALPHABET_STARTS = [
        0x1D400, 0x1D434, 0x1D468, 0x1D49C, 0x1D4D0, 0x1D504, 0x1D538,
        0x1D56C, 0x1D5A0, 0x1D5D4, 0x1D608, 0x1D63C, 0x1D670,
    ];

    private const LATIN_VARIANTS = [
        // Unicode put these script, fraktur and double-struck letters outside the main ranges.
        'ℬ' => 'B', 'ℭ' => 'C', 'ℂ' => 'C', 'ℰ' => 'E', 'ℱ' => 'F', 'ℋ' => 'H',
        'ℌ' => 'H', 'ℍ' => 'H', 'ℐ' => 'I', 'ℑ' => 'I', 'ℒ' => 'L', 'ℳ' => 'M',
        'ℕ' => 'N', 'ℙ' => 'P', 'ℚ' => 'Q', 'ℛ' => 'R', 'ℜ' => 'R', 'ℝ' => 'R',
        'ℤ' => 'Z', 'ℨ' => 'Z', 'ℯ' => 'e', 'ℊ' => 'g', 'ℎ' => 'h', 'ℓ' => 'l', 'ℴ' => 'o',
        // Small capitals frequently used in display names.
        'ᴀ' => 'A', 'ʙ' => 'B', 'ᴄ' => 'C', 'ᴅ' => 'D', 'ᴇ' => 'E', 'ꜰ' => 'F',
        'ɢ' => 'G', 'ʜ' => 'H', 'ɪ' => 'I', 'ᴊ' => 'J', 'ᴋ' => 'K', 'ʟ' => 'L',
        'ᴍ' => 'M', 'ɴ' => 'N', 'ᴏ' => 'O', 'ᴘ' => 'P', 'ꞯ' => 'Q', 'ʀ' => 'R',
        'ꜱ' => 'S', 'ᴛ' => 'T', 'ᴜ' => 'U', 'ᴠ' => 'V', 'ᴡ' => 'W', 'ʏ' => 'Y', 'ᴢ' => 'Z',
    ];

    // GD uses FreeType without contextual joining. Forms are isolated, final, initial and medial.
    private const FORMS = [
        'ء' => 'ﺀ', 'آ' => 'ﺁﺂ', 'أ' => 'ﺃﺄ', 'ؤ' => 'ﺅﺆ', 'إ' => 'ﺇﺈ', 'ئ' => 'ﺉﺊﺋﺌ',
        'ا' => 'ﺍﺎ', 'ب' => 'ﺏﺐﺑﺒ', 'ة' => 'ﺓﺔ', 'ت' => 'ﺕﺖﺗﺘ', 'ث' => 'ﺙﺚﺛﺜ',
        'ج' => 'ﺝﺞﺟﺠ', 'ح' => 'ﺡﺢﺣﺤ', 'خ' => 'ﺥﺦﺧﺨ', 'د' => 'ﺩﺪ', 'ذ' => 'ﺫﺬ',
        'ر' => 'ﺭﺮ', 'ز' => 'ﺯﺰ', 'س' => 'ﺱﺲﺳﺴ', 'ش' => 'ﺵﺶﺷﺸ', 'ص' => 'ﺹﺺﺻﺼ',
        'ض' => 'ﺽﺾﺿﻀ', 'ط' => 'ﻁﻂﻃﻄ', 'ظ' => 'ﻅﻆﻇﻈ', 'ع' => 'ﻉﻊﻋﻌ', 'غ' => 'ﻍﻎﻏﻐ',
        'ف' => 'ﻑﻒﻓﻔ', 'ق' => 'ﻕﻖﻗﻘ', 'ك' => 'ﻙﻚﻛﻜ', 'ل' => 'ﻝﻞﻟﻠ', 'م' => 'ﻡﻢﻣﻤ',
        'ن' => 'ﻥﻦﻧﻨ', 'ه' => 'ﻩﻪﻫﻬ', 'و' => 'ﻭﻮ', 'ى' => 'ﻯﻰﯨﯩ', 'ي' => 'ﻱﻲﻳﻴ',
        'پ' => 'ﭖﭗﭘﭙ', 'چ' => 'ﭺﭻﭼﭽ', 'ژ' => 'ﮊﮋ', 'ک' => 'ﮎﮏﮐﮑ', 'گ' => 'ﮒﮓﮔﮕ',
        'ۀ' => 'ۀﮥ', 'ی' => 'ﯼﯽﯾﯿ', 'ـ' => 'ــــ',
    ];

    public static function visualOrder(string $text): string
    {
        $text = self::normalizeDisplayName($text);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $text = preg_replace('/(?![\x{200C}\x{200D}])\p{Cf}/u', '', $text) ?? '';
        $arabicLetter = '(?=\p{Arabic})\p{L}';
        $word = "(?:(?:{$arabicLetter})\p{M}*|[\x{200C}\x{200D}])+";
        $runs = preg_split("/({$word}(?: {$word})*)/u", $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        preg_match('/\p{L}/u', $text, $firstLetter);
        $visual = [];
        foreach ($runs as $index => $run) {
            if ($index % 2 === 1) {
                $visual[] = self::shapeArabic($run);
            } else {
                // Keep boundary spaces between runs when their order is reversed.
                preg_match('/^( *)(.*?)( *)$/uD', $run, $parts);
                array_push($visual, $parts[1], $parts[2], $parts[3]);
            }
        }
        if (preg_match('/^\p{Arabic}/u', $firstLetter[0] ?? '') === 1) {
            $visual = array_reverse($visual);
        }

        return implode('', $visual);
    }

    private static function normalizeDisplayName(string $text): string
    {
        // The bundled font covers regular Latin, but Telegram profiles can contain styled Unicode letters.
        $text = strtr($text, self::LATIN_VARIANTS);
        $pattern = '/(?=[\p{L}\p{Nd}])[\x{1D400}-\x{1D6A3}\x{1D7CE}-\x{1D7FF}\x{FF10}-\x{FF5A}]'
            . '|[\x{24B6}-\x{24E9}\x{1F130}-\x{1F149}\x{1F150}-\x{1F169}\x{1F170}-\x{1F189}]/u';

        return preg_replace_callback($pattern, static function (array $match): string {
            $point = mb_ord($match[0], 'UTF-8');
            foreach (self::LATIN_ALPHABET_STARTS as $start) {
                if ($point >= $start && $point < $start + 52) {
                    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
                    return $alphabet[$point - $start];
                }
            }
            if ($point >= 0x1D7CE && $point <= 0x1D7FF) {
                return (string) (($point - 0x1D7CE) % 10);
            }
            if ($point >= 0xFF10 && $point <= 0xFF5A) {
                return chr($point - 0xFEE0);
            }
            foreach ([0x24B6 => 'A', 0x24D0 => 'a', 0x1F130 => 'A', 0x1F150 => 'A', 0x1F170 => 'A'] as $start => $base) {
                if ($point >= $start && $point < $start + 26) {
                    return chr(ord($base) + $point - $start);
                }
            }
            return $match[0];
        }, $text) ?? $text;
    }

    private static function shapeArabic(string $run): string
    {
        preg_match_all('/\P{M}\p{M}*/u', $run, $clusters);
        $clusters = $clusters[0];
        $letters = array_map(static fn(string $cluster): string => preg_replace('/\p{M}+/u', '', $cluster), $clusters);
        $visual = [];

        foreach ($clusters as $index => $cluster) {
            $letter = $letters[$index];
            $forms = self::FORMS[$letter] ?? '';
            if ($forms === '') {
                $visual[] = preg_replace('/[\x{200C}\x{200D}]/u', '', $cluster);
                continue;
            }

            $previous = self::FORMS[$letters[$index - 1] ?? ''] ?? '';
            $next = self::FORMS[$letters[$index + 1] ?? ''] ?? '';
            $joinsPrevious = strlen($forms) >= 6 && strlen($previous) === 12;
            $joinsNext = strlen($forms) === 12 && strlen($next) >= 6;
            $formIndex = ($joinsPrevious ? 1 : 0) + ($joinsNext ? 2 : 0);
            $visual[] = substr($forms, $formIndex * 3, 3) . substr($cluster, strlen($letter));
        }

        return implode('', array_reverse($visual));
    }
}
