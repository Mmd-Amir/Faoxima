<?php

namespace Faoxima\Payments\Gateways\Blufox;

final class TransactionParser
{
    public const CREDIT_LABELS = ['بستانکار', 'واریز'];
    public const DEBIT_LABELS = ['بدهکار', 'برداشت'];
    public const CARD_KEYWORDS = ['کارت', 'card'];
    private const SUPPORTED_BANK_TRANSFER_LABELS = ['انتقال از سپرده', 'دریافت از سپرده', 'دریافت پل'];

    public static function digits(string $value): string
    {
        return strtr($value, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    public static function rialAmount(?string $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        $s = str_replace([',', '٬', ' '], '', self::digits($raw));
        if ($s !== '' && $s[0] === '-') {
            $s = substr($s, 1);
        }
        if (!preg_match('/^(\d{1,15})(?:\.(\d{1,9}))?$/', $s, $m)) {
            return null;
        }
        if (isset($m[2]) && trim($m[2], '0') !== '') {
            return null;
        }
        $value = (int) $m[1];
        return $value > 0 ? $value : null;
    }

    public static function money($value): ?int
    {
        if ($value === null || is_array($value)) {
            return null;
        }
        $s = str_replace([',', '٬', ' '], '', self::digits((string) $value));
        if (!preg_match('/^-?\d{1,18}(?:\.\d+)?$/', $s)) {
            return null;
        }
        return (int) floor((float) $s);
    }

    public static function direction(string $row): string
    {
        $label = (string) (Proto::text($row, [6, 15]) ?? '');
        foreach (self::CREDIT_LABELS as $needle) {
            if ($label !== '' && mb_strpos($label, $needle) !== false) {
                return 'credit';
            }
        }
        foreach (self::DEBIT_LABELS as $needle) {
            if ($label !== '' && mb_strpos($label, $needle) !== false) {
                return 'debit';
            }
        }
        $code = Proto::int($row, [6, 1]);
        if ($code === 1) {
            return 'debit';
        }
        if ($code === 2) {
            return 'credit';
        }
        return 'unknown';
    }

    public static function bankTimeMs(string $row): ?int
    {
        $seconds = Proto::int($row, [5, 1, 1, 1]) ?? Proto::int($row, [5, 2, 1, 1]);
        if ($seconds === null || $seconds < 1500000000 || $seconds > 4102444800) {
            return null;
        }
        $nanos = Proto::int($row, [5, 1, 1, 2]) ?? 0;
        return $seconds * 1000 + max(0, min(999, intdiv(max(0, $nanos), 1000000)));
    }

    public static function isCardTransfer(array $tx): bool
    {
        $haystack = mb_strtolower($tx['type_label'] . ' ' . $tx['description'], 'UTF-8');
        foreach (self::CARD_KEYWORDS as $needle) {
            if (mb_strpos($haystack, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    public static function isSupportedBankTransfer(array $tx): bool
    {
        foreach (['type_label', 'description'] as $field) {
            $text = strtr((string) ($tx[$field] ?? ''), ['ي' => 'ی', 'ك' => 'ک', '‌' => ' ']);
            $label = trim((string) preg_replace('/\s+/u', ' ', $text));
            if (in_array($label, self::SUPPORTED_BANK_TRANSFER_LABELS, true)) {
                return true;
            }
        }
        return false;
    }

    public static function transactionId(string $row): ?string
    {
        $entry = Proto::path($row, [1]);
        if ($entry === null) {
            return null;
        }
        if ($entry['w'] === 0) {
            return (string) $entry['v'];
        }
        $value = (string) $entry['v'];
        if ($value === '') {
            return null;
        }
        $id = Proto::isText($value) ? trim($value) : base64_encode($value);
        return $id === '' || strlen($id) > 512 ? null : $id;
    }

    public static function normalize(string $row): ?array
    {
        $id = self::transactionId($row);
        if ($id === null) {
            return null;
        }
        $amountRaw = Proto::text($row, [4, 1, 1, 1]);
        $currency = strtoupper((string) (Proto::text($row, [4, 1, 2, 1]) ?? 'IRR'));
        $typeLabel = (string) (Proto::text($row, [3, 2]) ?? '');
        $description = (string) (Proto::text($row, [15]) ?? Proto::text($row, [14]) ?? '');
        $iban = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) (Proto::text($row, [2, 1, 1]) ?? '')));
        $tx = [
            'id' => $id,
            'amount_raw' => $amountRaw,
            'currency' => $currency,
            'amount_rial' => $currency === 'IRR' ? self::rialAmount($amountRaw) : null,
            'direction' => self::direction($row),
            'type_label' => mb_substr($typeLabel, 0, 120, 'UTF-8'),
            'description' => mb_substr($description, 0, 600, 'UTF-8'),
            'iban' => $iban,
            'bank_ms' => self::bankTimeMs($row),
            'balance_after' => self::rialAmount(Proto::text($row, [4, 2, 1, 1])),
        ];
        $tx['card_transfer'] = self::isCardTransfer($tx);
        return $tx;
    }
}
