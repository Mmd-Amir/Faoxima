<?php

namespace Faoxima\Payments\Receipts;

use PDO;
use Throwable;

final class CardDestination
{
    public const OK = 'ok';
    public const PARTIAL = 'partial';
    public const UNAVAILABLE = 'unavailable';
    public const UNKNOWN = 'unknown';

    public static function ensureSchema(PDO $pdo): bool
    {
        static $ready = false;
        if ($ready) {
            return true;
        }
        try {
            if (!self::columnExists($pdo)) {
                $pdo->exec('ALTER TABLE Payment_report ADD COLUMN card_destination TEXT NULL');
            }
            $ready = true;
        } catch (Throwable $e) {
            try {
                $ready = self::columnExists($pdo);
            } catch (Throwable $again) {
                $ready = false;
            }
            if (!$ready) {
                Settings::log('CARD_DESTINATION_SCHEMA_FAILED', $e->getMessage());
            }
        }
        return $ready;
    }

    private static function columnExists(PDO $pdo): bool
    {
        $stmt = $pdo->query("SHOW COLUMNS FROM Payment_report LIKE 'card_destination'");
        return $stmt !== false && $stmt->fetch() !== false;
    }

    public static function accessSql(): string
    {
        return "((cn.is_active = 1 AND (NOT EXISTS (SELECT 1 FROM card_whitelist cw WHERE cw.card_id = cn.id) OR EXISTS (SELECT 1 FROM card_whitelist cw WHERE cw.card_id = cn.id AND cw.user_id = ?))) OR (cn.is_active = 0 AND EXISTS (SELECT 1 FROM card_whitelist cw WHERE cw.card_id = cn.id AND cw.user_id = ?))) AND NOT EXISTS (SELECT 1 FROM user_card_block ucb WHERE ucb.card_id = cn.id AND ucb.user_id = ?)";
    }

    public static function encode(string $mode, array $cards): ?string
    {
        $list = [];
        foreach ($cards as $card) {
            $number = is_array($card) ? (string) ($card['cardnumber'] ?? '') : '';
            if ($number !== '') {
                $list[] = ['number' => $number, 'name' => (string) ($card['namecard'] ?? '')];
            }
        }
        if ($list === []) {
            return null;
        }
        $json = json_encode(['mode' => $mode === 'direct' ? 'direct' : 'random', 'cards' => $list], JSON_INVALID_UTF8_SUBSTITUTE);
        return is_string($json) ? $json : null;
    }

    public static function resolve(PDO $pdo, array $report): array
    {
        $saved = json_decode((string) ($report['card_destination'] ?? ''), true);
        $saved = is_array($saved) ? $saved : [];
        $mode = ($saved['mode'] ?? '') === 'direct' ? 'direct' : 'random';
        $recorded = [];
        foreach ((array) ($saved['cards'] ?? []) as $card) {
            $number = is_array($card) ? (string) ($card['number'] ?? '') : '';
            if ($number !== '') {
                $recorded[] = ['cardnumber' => $number, 'namecard' => (string) ($card['name'] ?? '')];
            }
        }
        if ($recorded === []) {
            return ['status' => self::UNKNOWN, 'mode' => $mode, 'cards' => []];
        }
        $available = [];
        try {
            $stmt = $pdo->prepare('SELECT 1 FROM card_number cn WHERE cn.cardnumber = ? AND ' . self::accessSql() . ' LIMIT 1');
            $userId = (string) ($report['id_user'] ?? '');
            foreach ($recorded as $card) {
                $stmt->execute([$card['cardnumber'], $userId, $userId, $userId]);
                if ($stmt->fetchColumn() !== false) {
                    $available[] = $card;
                }
                $stmt->closeCursor();
            }
        } catch (Throwable $e) {
            Settings::log('CARD_DESTINATION_LOOKUP_FAILED', $e->getMessage(), ['id_order' => (string) ($report['id_order'] ?? '')]);
            return ['status' => self::UNAVAILABLE, 'mode' => $mode, 'cards' => []];
        }
        if ($available === []) {
            return ['status' => self::UNAVAILABLE, 'mode' => $mode, 'cards' => []];
        }
        return ['status' => count($available) < count($recorded) ? self::PARTIAL : self::OK, 'mode' => $mode, 'cards' => $available];
    }

    public static function note(string $status, bool $receipt): string
    {
        if ($status === self::PARTIAL) {
            return \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_carddest_partial', '⚠️ یکی از کارت‌های این فاکتور دیگر در دسترس نیست. اگر قبلاً به آن واریز کرده‌اید، همین فاکتور را پیگیری کنید.');
        }
        $reason = $status === self::UNKNOWN
            ? \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_carddest_unknown', 'اطلاعات کارت مقصد این فاکتور ثبت نشده است.')
            : \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_carddest_unavailable', 'کارت مقصد این فاکتور دیگر در دسترس نیست.');
        $followup = $receipt
            ? \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_carddest_followup_receipt', 'اگر مبلغ را واریز کرده‌اید، رسید همین فاکتور را ارسال کنید. اگر واریز نکرده‌اید، فاکتور را لغو کنید و پرداخت جدید بسازید.')
            : \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_carddest_followup_auto', 'اگر مبلغ را واریز کرده‌اید، منتظر تأیید خودکار بمانید و فاکتور را لغو نکنید. اگر واریز نکرده‌اید، فاکتور را لغو کنید و پرداخت جدید بسازید.');
        return $reason . ' ' . $followup;
    }

    public static function payload(array $destination, bool $receipt): array
    {
        $cards = $destination['cards'];
        $first = $cards[0] ?? null;
        $second = $cards[1] ?? null;
        $list = [];
        foreach ($cards as $card) {
            $list[] = ['number' => $card['cardnumber'], 'last4' => substr($card['cardnumber'], -4), 'name' => $card['namecard']];
        }
        return [
            'card_number' => $first['cardnumber'] ?? '',
            'card_number_last4' => $first !== null ? substr($first['cardnumber'], -4) : '',
            'name_card' => $first['namecard'] ?? '',
            'card_number_2' => $second['cardnumber'] ?? null,
            'card_number_2_last4' => $second !== null ? substr($second['cardnumber'], -4) : null,
            'card_number_2_present' => $second !== null,
            'name_card_2' => $second['namecard'] ?? null,
            'cards' => $list,
            'display_mode' => $destination['mode'],
            'destination_unavailable' => $first === null,
            'destination_note' => $destination['status'] === self::OK ? null : self::note($destination['status'], $receipt),
        ];
    }
}
