<?php

namespace Faoxima\Payments\Gateways\Blufox;

final class Proto
{
    public const MAX_DEPTH = 8;

    public static function varint(int $value): string
    {
        $out = '';
        do {
            $byte = $value & 0x7F;
            $value = ($value >> 7) & 0x01FFFFFFFFFFFFFF;
            if ($value !== 0) {
                $byte |= 0x80;
            }
            $out .= chr($byte);
        } while ($value !== 0);
        return $out;
    }

    public static function tag(int $field, int $wire): string
    {
        return self::varint(($field << 3) | $wire);
    }

    public static function num(int $field, int $value): string
    {
        return self::tag($field, 0) . self::varint($value);
    }

    public static function bytes(int $field, string $value): string
    {
        return self::tag($field, 2) . self::varint(strlen($value)) . $value;
    }

    public static function str(int $field, string $value): string
    {
        return self::bytes($field, $value);
    }

    public static function msg(int $field, array $parts): string
    {
        return self::bytes($field, implode('', $parts));
    }

    public static function raw(int $field, array $entry): string
    {
        if ((int) $entry['w'] === 0) {
            return self::num($field, (int) $entry['v']);
        }
        return self::bytes($field, (string) $entry['v']);
    }

    private static function readVarint(string $buf, int &$pos, int $len): ?int
    {
        $result = 0;
        $shift = 0;
        while (true) {
            if ($pos >= $len || $shift > 63) {
                return null;
            }
            $byte = ord($buf[$pos]);
            $pos++;
            $result |= ($byte & 0x7F) << $shift;
            if (($byte & 0x80) === 0) {
                return $result;
            }
            $shift += 7;
        }
    }

    public static function decode(string $buf): ?array
    {
        $out = [];
        $pos = 0;
        $len = strlen($buf);
        while ($pos < $len) {
            $key = self::readVarint($buf, $pos, $len);
            if ($key === null) {
                return null;
            }
            $field = $key >> 3;
            $wire = $key & 7;
            if ($field <= 0) {
                return null;
            }
            if ($wire === 0) {
                $value = self::readVarint($buf, $pos, $len);
                if ($value === null) {
                    return null;
                }
            } elseif ($wire === 2) {
                $size = self::readVarint($buf, $pos, $len);
                if ($size === null || $size < 0 || $pos + $size > $len) {
                    return null;
                }
                $value = substr($buf, $pos, $size);
                $pos += $size;
            } elseif ($wire === 1 || $wire === 5) {
                $size = $wire === 1 ? 8 : 4;
                if ($pos + $size > $len) {
                    return null;
                }
                $value = substr($buf, $pos, $size);
                $pos += $size;
            } else {
                return null;
            }
            $out[] = ['f' => $field, 'w' => $wire, 'v' => $value];
        }
        return $out;
    }

    public static function first(string $buf, int $field): ?array
    {
        foreach (self::decode($buf) ?? [] as $entry) {
            if ($entry['f'] === $field) {
                return $entry;
            }
        }
        return null;
    }

    public static function all(string $buf, int $field): array
    {
        $out = [];
        foreach (self::decode($buf) ?? [] as $entry) {
            if ($entry['f'] === $field) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    public static function path(string $buf, array $fields): ?array
    {
        $current = $buf;
        $last = count($fields) - 1;
        foreach (array_values($fields) as $i => $field) {
            $entry = self::first($current, (int) $field);
            if ($entry === null) {
                return null;
            }
            if ($i === $last) {
                return $entry;
            }
            if ($entry['w'] !== 2) {
                return null;
            }
            $current = (string) $entry['v'];
        }
        return null;
    }

    public static function isText(string $value): bool
    {
        if ($value === '' || !mb_check_encoding($value, 'UTF-8')) {
            return false;
        }
        return preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) !== 1;
    }

    public static function text(string $buf, array $fields): ?string
    {
        $entry = self::path($buf, $fields);
        if ($entry === null) {
            return null;
        }
        if ($entry['w'] === 0) {
            return (string) $entry['v'];
        }
        if ($entry['w'] === 2 && self::isText((string) $entry['v'])) {
            $value = trim((string) $entry['v']);
            return $value === '' ? null : $value;
        }
        return null;
    }

    public static function bin(string $buf, array $fields): ?string
    {
        $entry = self::path($buf, $fields);
        return $entry !== null && $entry['w'] === 2 ? (string) $entry['v'] : null;
    }

    public static function int(string $buf, array $fields): ?int
    {
        $entry = self::path($buf, $fields);
        if ($entry === null) {
            return null;
        }
        if ($entry['w'] === 0) {
            return (int) $entry['v'];
        }
        if ($entry['w'] === 2 && preg_match('/^\d{1,18}$/', trim((string) $entry['v']))) {
            return (int) trim((string) $entry['v']);
        }
        return null;
    }

    public static function findString(string $buf, callable $match, int $depth = 0): ?string
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        $entries = self::decode($buf);
        if ($entries === null) {
            return null;
        }
        foreach ($entries as $entry) {
            if ($entry['w'] !== 2) {
                continue;
            }
            $value = (string) $entry['v'];
            if (self::isText($value) && $match($value)) {
                return $value;
            }
            $nested = self::findString($value, $match, $depth + 1);
            if ($nested !== null) {
                return $nested;
            }
        }
        return null;
    }
}
