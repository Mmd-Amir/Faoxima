<?php

namespace Faoxima\Payments\Gateways\CustomGateway;

final class Mapper
{
    public static function find($data, string $path): array
    {
        if ($path === '' || !is_array($data)) {
            return [false, null];
        }
        $node = $data;
        foreach (explode('.', $path) as $part) {
            if (is_array($node) && array_key_exists($part, $node)) {
                $node = $node[$part];
                continue;
            }
            if (is_array($node) && ctype_digit($part) && array_key_exists((int) $part, $node)) {
                $node = $node[(int) $part];
                continue;
            }
            return [false, null];
        }
        return [true, $node];
    }

    public static function scalar($data, string $path): ?string
    {
        [$found, $value] = self::find($data, $path);
        if (!$found || $value === null || is_array($value)) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1.0E15) {
            return (string) (int) $value;
        }
        $value = trim((string) $value);
        return $value === '' || strlen($value) > 1000 ? null : $value;
    }

    public static function amount($value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_float($value) && is_finite($value) && floor($value) === $value && $value >= 0 && $value < 1.0E15) {
            return (int) $value;
        }
        if (is_string($value)) {
            $value = trim($value);
            if (preg_match('/^[0-9]{1,15}$/D', $value)) {
                return (int) $value;
            }
            if (preg_match('/^([0-9]{1,15})\.0+$/D', $value, $m)) {
                return (int) $m[1];
            }
        }
        return null;
    }

    public static function remoteAmount($data, string $path): array
    {
        [$found, $value] = self::find($data, $path);
        if (!$found) {
            return [false, null];
        }
        return [true, self::amount($value)];
    }

    public static function providerAmount(int $toman, string $unit): ?int
    {
        if ($toman <= 0) {
            return null;
        }
        if ($unit === 'toman') {
            return $toman;
        }
        if ($unit === 'rial') {
            return $toman * 10;
        }
        return null;
    }

    public static function status(array $map, ?string $remote): string
    {
        if ($remote === null) {
            return 'unknown';
        }
        foreach (['confirmed', 'pending', 'failed', 'cancelled', 'expired'] as $local) {
            if (in_array($remote, (array) ($map[$local] ?? []), true)) {
                return $local;
            }
        }
        return 'unknown';
    }

    public static function timestamp($value): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $ts = (int) $value;
            if ($ts > 100000000000) {
                $ts = intdiv($ts, 1000);
            }
            return $ts > 1000000000 ? $ts : 0;
        }
        if (is_string($value) && $value !== '') {
            $ts = strtotime($value);
            return $ts !== false && $ts > 1000000000 ? $ts : 0;
        }
        return 0;
    }

    public static function set(array &$target, string $path, $value): void
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $node = &$target;
        foreach ($parts as $part) {
            if (!isset($node[$part]) || !is_array($node[$part])) {
                $node[$part] = [];
            }
            $node = &$node[$part];
        }
        $node[$last] = $value;
    }

    public static function path(string $template, array $vars): ?string
    {
        $missing = false;
        $path = preg_replace_callback('/\{(payment_id|merchant_ref|transaction_id)\}/', static function (array $m) use ($vars, &$missing): string {
            $value = (string) ($vars[$m[1] === 'merchant_ref' ? 'order_ref' : $m[1]] ?? '');
            if ($value === '') {
                $missing = true;
                return '';
            }
            return rawurlencode($value);
        }, $template);
        return $missing || !is_string($path) ? null : $path;
    }

    public static function request(array $definition, string $operation, array $vars, array $secrets): ?array
    {
        $op = $definition['operations'][$operation] ?? null;
        if (!is_array($op) || empty($op['enabled'])) {
            return null;
        }
        $path = self::path((string) $op['path'], $vars);
        if ($path === null) {
            return null;
        }
        $credential = (string) ($secrets['credential'] ?? '');
        $auth = (array) ($definition['auth'] ?? []);
        $body = [];
        foreach ((array) ($op['body'] ?? []) as $row) {
            $value = (string) ($row['value'] ?? '');
            switch ((string) ($row['source'] ?? '')) {
                case 'var':
                    if (!array_key_exists($value, $vars) || $vars[$value] === '' || $vars[$value] === null) {
                        return null;
                    }
                    $resolved = $vars[$value];
                    break;
                case 'number':
                    $resolved = (int) $value;
                    break;
                case 'boolean':
                    $resolved = $value === 'true';
                    break;
                default:
                    $resolved = $value;
            }
            self::set($body, (string) $row['field'], $resolved);
        }
        $headers = [];
        $type = (string) ($auth['type'] ?? '');
        if ($operation !== 'check' || $type !== 'body') {
            if ($credential === '' || !Secrets::validCredential($credential)) {
                return null;
            }
            if ($type === 'bearer') {
                $headers[] = 'Authorization: Bearer ' . $credential;
            } elseif ($type === 'header') {
                $headers[] = (string) $auth['header_name'] . ': ' . $credential;
            } elseif ($type === 'dual_header') {
                $second = (string) ($secrets['second_credential'] ?? '');
                if (!Secrets::validCredential($second)) {
                    return null;
                }
                $headers[] = (string) $auth['header_name'] . ': ' . $credential;
                $headers[] = (string) $auth['second_header_name'] . ': ' . $second;
            } elseif ($type === 'body') {
                self::set($body, (string) $auth['body_field'], $credential);
            } else {
                return null;
            }
        }
        if ($operation === 'create' && (string) ($op['idempotency_header'] ?? '') !== '') {
            $headers[] = (string) $op['idempotency_header'] . ': fx-' . substr(hash('sha256', 'cgw|' . (string) ($vars['order_ref'] ?? '')), 0, 40);
        }
        $method = (string) $op['method'];
        $payload = null;
        if ($method === 'GET') {
            if ($body !== []) {
                $path .= (strpos($path, '?') === false ? '?' : '&') . http_build_query($body, '', '&', PHP_QUERY_RFC3986);
            }
        } elseif ((string) ($op['encoding'] ?? 'json') === 'form') {
            $payload = http_build_query(self::formValues($body), '', '&', PHP_QUERY_RFC3986);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        } else {
            $payload = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($payload)) {
                return null;
            }
            $headers[] = 'Content-Type: application/json';
        }
        return ['method' => $method, 'path' => $path, 'headers' => $headers, 'body' => $payload];
    }

    private static function formValues(array $body): array
    {
        array_walk_recursive($body, static function (&$value): void {
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
        });
        return $body;
    }
}
