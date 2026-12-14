<?php

namespace Faoxima\Services\Panels\Drivers;

use PDO;
use Throwable;

final class CustomPanelDiagnostics
{
    private static function file(): string
    {
        return dirname(__DIR__, 4) . '/logs/custom_panel_api-' . gmdate('Y-m-d') . '.log';
    }

    public static function write(array $panel, string $trace, string $stage, int $http, string $reason, int $curlError = 0, array $requestShape = [], array $upstreamError = []): void
    {
        $code = (string)($panel['code_panel'] ?? '');
        $entry = [
            'at' => gmdate('Y-m-d\TH:i:s\Z'),
            'panel' => preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $code) ? $code : 'draft',
            'trace' => $trace,
            'stage' => $stage,
            'http' => $http,
            'reason' => $reason,
            'curl' => $curlError,
        ];
        if ($requestShape !== []) {
            $entry['request_shape'] = $requestShape;
        }
        if ($upstreamError !== []) {
            $entry['upstream_error'] = $upstreamError;
        }
        $file = self::file();
        if (!is_dir(dirname($file)) || @file_put_contents($file, json_encode($entry) . "\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('[custom-panel-api-debug] ' . json_encode($entry));
        }
    }

    public static function createShape(string $id, ?array $body): array
    {
        $fields = [];
        foreach (array_slice($body ?? [], 0, 24, true) as $key => $value) {
            if (is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,62}$/D', $key)) {
                $fields[$key] = is_object($value) ? 'object' : gettype($value);
            }
        }
        $shape = ['id_length' => strlen($id), 'id_has_hyphen' => str_contains($id, '-'), 'fields' => $fields];
        if (isset($body['proxies']) && is_object($body['proxies'])) {
            $shape['proxies_has_vless'] = isset($body['proxies']->vless) && is_object($body['proxies']->vless);
        }
        return $shape;
    }

    public static function summarizeUpstreamError(array $result): array
    {
        if ($result['status'] < 400) {
            return [];
        }
        $json = $result['json'] ?? null;
        if (!is_array($json)) {
            return ['kind' => trim($result['raw'] ?? '') === '' ? 'empty_response' : 'non_json_response'];
        }

        $detail = $json['detail'] ?? null;
        $error = $json['error'] ?? null;
        $messages = [$detail, $json['message'] ?? null, $error];
        if (is_array($error)) {
            $messages[] = $error['message'] ?? null;
            $messages[] = $error['code'] ?? null;
        }
        $fields = [];
        foreach (is_array($detail) ? array_slice($detail, 0, 10) : [] as $issue) {
            if (!is_array($issue)) {
                continue;
            }
            $messages[] = $issue['msg'] ?? null;
            $messages[] = $issue['type'] ?? null;
            $location = $issue['loc'] ?? [];
            $field = is_array($location) ? end($location) : null;
            if (in_array($field, ['username', 'status', 'expire', 'data_limit', 'proxies', 'inbounds', 'wg_hosts', 'device_limit', 'data_limit_reset_strategy'], true)) {
                $fields[$field] = true;
            }
        }

        // Providers can echo secrets in error text. Persist only known categories and field names.
        $patterns = [
            'duplicate_username' => '~(?:username|user name).{0,80}(?:already exists|already taken|duplicate)|(?:نام کاربری|یوزرنیم).{0,80}(?:تکراری|قبلاً|قبلا)|username_(?:taken|exists)|duplicate_username~iu',
            'invalid_username' => '~invalid[_ ]username|not a valid (?:panel )?username|username.{0,80}(?:invalid|not valid|must|only can|pattern|too long)|(?:نام کاربری|یوزرنیم).{0,80}(?:نامعتبر|غیرمجاز)~iu',
            'invalid_proxy' => '~(?:proxies|vless|protocol).{0,80}(?:required|missing|invalid|empty|حداقل|اجباری|نامعتبر)|at least one.{0,30}(?:proxy|protocol)|invalid_proxy~iu',
            'user_limit' => '~user[_ -]limit.{0,50}(?:exceeded|reached)|max[_ -]users|سقف.{0,50}کاربر~iu',
            'invalid_locations' => '~(?:wg_hosts|location|host).{0,80}(?:invalid|not allowed|not found)|لوکیشن.{0,80}(?:نامعتبر|غیرمجاز)~iu',
            'missing_field' => '~^missing$|field required|required field|فیلد.{0,40}اجباری~iu',
        ];
        foreach (array_filter($messages, 'is_string') as $message) {
            foreach ($patterns as $kind => $pattern) {
                if (preg_match($pattern, substr($message, 0, 1500)) === 1) {
                    return ['kind' => $kind, 'fields' => array_keys($fields)];
                }
            }
        }
        return [
            'kind' => $fields !== [] ? 'invalid_fields' : (array_key_exists('detail', $json) || array_filter($messages, 'is_string') !== [] ? 'unrecognized_detail' : 'no_detail'),
            'fields' => array_keys($fields),
        ];
    }

    public static function createBlocked(?PDO $pdo, array $panel, string $reason): void
    {
        if ($pdo === null || ($panel['username_panel'] ?? '') !== CustomPanelApi::MARKER) {
            return;
        }
        try {
            $profile = CustomPanelApi::profile($pdo, (string)($panel['code_panel'] ?? ''));
            if (!empty($profile['debug'])) {
                self::write($panel, bin2hex(random_bytes(6)), 'create', 0, $reason);
            }
        } catch (Throwable) {
            // Diagnostics must not change the result of a purchase.
        }
    }

    public static function recent(string $code): array
    {
        if ($code === '') {
            return [];
        }
        $file = @fopen(self::file(), 'rb');
        if ($file === false) {
            return [];
        }
        try {
            $size = fstat($file)['size'] ?? 0;
            if ($size > 196608) {
                fseek($file, -196608, SEEK_END);
                fgets($file);
            }
            $rows = [];
            while (($line = fgets($file)) !== false) {
                $row = json_decode($line, true);
                if (($row['panel'] ?? '') === $code) {
                    $rows[] = $row;
                }
            }
            return array_slice(array_reverse($rows), 0, 20);
        } finally {
            fclose($file);
        }
    }
}
