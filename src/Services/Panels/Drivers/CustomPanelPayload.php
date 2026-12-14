<?php

namespace Faoxima\Services\Panels\Drivers;

use InvalidArgumentException;
use stdClass;

final class CustomPanelPayload
{
    public static function validField(string $path): bool
    {
        return strlen($path) <= 160 && preg_match('/^[A-Za-z_][A-Za-z0-9_-]*(?:\.[A-Za-z_][A-Za-z0-9_-]*){0,7}$/D', $path) === 1;
    }

    public static function overlaps(string $path, array $fields): bool
    {
        foreach ($fields as $field) {
            if ($field !== '' && ($field === $path || str_starts_with($field, $path . '.') || str_starts_with($path, $field . '.'))) {
                return true;
            }
        }
        return false;
    }

    public static function constants(string $raw, array $fields = []): ?string
    {
        if (trim($raw) === '') {
            return null;
        }
        $json = strlen($raw) <= 8192 ? json_decode($raw, false, 12) : null;
        if (!$json instanceof stdClass) {
            throw new InvalidArgumentException('مقادیر ثابت باید یک شیء JSON معتبر باشند.');
        }
        self::checkConstants($json, $fields);
        return json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function checkConstants(stdClass $json, array $fields, string $prefix = ''): void
    {
        foreach (get_object_vars($json) as $key => $value) {
            $path = $prefix . $key;
            foreach ($fields as $mapped) {
                if ($mapped === $path || str_starts_with($path, $mapped . '.')
                    || (!$value instanceof stdClass && str_starts_with($mapped, $path . '.'))) {
                    throw new InvalidArgumentException('یک فیلد در هر دو بخش مقادیر ثابت و نگاشت فرم تعریف شده است.');
                }
            }
            if ($value instanceof stdClass) {
                self::checkConstants($value, $fields, $path . '.');
            }
        }
    }

    public static function compose(array $fields, ?string $constants = null): array
    {
        // Decode as objects: empty objects and arrays have different meanings in many panel APIs.
        $root = $constants === null ? new stdClass() : json_decode($constants, false, 12, JSON_THROW_ON_ERROR);
        foreach ($fields as $field => $value) {
            $parts = explode('.', $field);
            $leaf = array_pop($parts);
            $cursor = $root;
            foreach ($parts as $part) {
                $cursor->{$part} ??= new stdClass();
                if (!$cursor->{$part} instanceof stdClass) {
                    throw new InvalidArgumentException('ساختار فیلدهای درخواست با مقادیر ثابت سازگار نیست.');
                }
                $cursor = $cursor->{$part};
            }
            $cursor->{$leaf} = $value;
        }
        return get_object_vars($root);
    }

    public static function value(mixed $data, string $field, mixed $missing = null): mixed
    {
        foreach (explode('.', $field) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return $missing;
            }
            $data = $data[$key];
        }
        return $data;
    }
}
