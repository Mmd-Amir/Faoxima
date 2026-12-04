<?php

declare(strict_types=1);

namespace Faoxima\Core\Http;

final readonly class Socks5Endpoint
{
    public const MAX_HOST_LENGTH = 253;
    public const MAX_CREDENTIAL_BYTES = 255;

    public function __construct(
        public string $host,
        public int $port,
        public string $username = '',
        public string $password = ''
    ) {
    }

    public static function parse(array $input): array
    {
        $errors = [];
        $host = self::parseHost(is_string($input['host'] ?? null) ? $input['host'] : '', $errors);
        $port = self::parsePort(is_scalar($input['port'] ?? null) ? (string) $input['port'] : '', $errors);
        $username = trim(is_string($input['username'] ?? null) ? $input['username'] : '');
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';

        if (strlen($username) > self::MAX_CREDENTIAL_BYTES) {
            $errors['username'] = 'نام کاربری حداکثر ۲۵۵ بایت می‌تواند باشد.';
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $username)) {
            $errors['username'] = 'نام کاربری نویسهٔ کنترلی نامعتبر دارد.';
        }

        if (strlen($password) > self::MAX_CREDENTIAL_BYTES) {
            $errors['password'] = 'رمز عبور حداکثر ۲۵۵ بایت می‌تواند باشد.';
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $password)) {
            $errors['password'] = 'رمز عبور نویسهٔ کنترلی نامعتبر دارد.';
        } elseif ($password !== '' && $username === '' && !isset($errors['username'])) {
            $errors['password'] = 'برای استفاده از رمز عبور، نام کاربری را هم وارد کنید.';
        }

        if ($errors) {
            return ['endpoint' => null, 'errors' => $errors];
        }

        return ['endpoint' => new self($host, $port, $username, $username === '' ? '' : $password), 'errors' => []];
    }

    public function isIpv6(): bool
    {
        return filter_var($this->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    public function proxyHost(): string
    {
        return $this->isIpv6() ? '[' . $this->host . ']' : $this->host;
    }

    public function display(): string
    {
        return $this->proxyHost() . ':' . $this->port;
    }

    public function curlOptions(): array
    {
        $options = [
            CURLOPT_PROXY => $this->proxyHost(),
            CURLOPT_PROXYPORT => $this->port,
            CURLOPT_PROXYTYPE => CURLPROXY_SOCKS5_HOSTNAME,
        ];
        if ($this->username !== '') {
            $options[CURLOPT_PROXYUSERNAME] = $this->username;
            $options[CURLOPT_PROXYPASSWORD] = $this->password;
        }
        if ($this->isIpv6()) {
            $options[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_WHATEVER;
        }
        return $options;
    }

    private static function parseHost(string $raw, array &$errors): string
    {
        $host = trim($raw);
        if ($host === '') {
            $errors['host'] = 'نام میزبان یا IP پراکسی را وارد کنید.';
            return '';
        }
        if (strlen($host) > self::MAX_HOST_LENGTH + 2) {
            $errors['host'] = 'نام میزبان بیش از حد طولانی است.';
            return '';
        }
        if (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*://~', $host)) {
            $errors['host'] = 'فقط نام میزبان یا IP را بدون پیشوندی مثل socks5:// وارد کنید.';
            return '';
        }
        if (preg_match('~[\s/@?#\\\\]~u', $host)) {
            $errors['host'] = 'نام میزبان نباید فاصله، مسیر یا نام کاربری داشته باشد.';
            return '';
        }
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $inner = substr($host, 1, -1);
            if (filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                return strtolower($inner);
            }
            $errors['host'] = 'نشانی IPv6 معتبر نیست.';
            return '';
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return strtolower($host);
        }
        if (str_contains($host, ':')) {
            $errors['host'] = 'پورت را در فیلد جداگانهٔ «پورت» وارد کنید.';
            return '';
        }
        if (preg_match('/^[0-9.]+$/', $host)) {
            $errors['host'] = 'نشانی IPv4 معتبر نیست.';
            return '';
        }
        if (strlen($host) <= self::MAX_HOST_LENGTH
            && preg_match('/^[A-Za-z0-9.-]+$/', $host)
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false) {
            return strtolower(rtrim($host, '.'));
        }
        $errors['host'] = 'نام میزبان معتبر نیست؛ فقط حروف انگلیسی، ارقام، نقطه و خط تیره مجاز است.';
        return '';
    }

    private static function parsePort(string $raw, array &$errors): int
    {
        $value = strtr(trim($raw), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        if ($value === '') {
            $errors['port'] = 'پورت پراکسی را وارد کنید.';
            return 0;
        }
        if (!preg_match('/^[0-9]{1,5}$/', $value) || (int) $value < 1 || (int) $value > 65535) {
            $errors['port'] = 'پورت باید عددی بین ۱ تا ۶۵۵۳۵ باشد.';
            return 0;
        }
        return (int) $value;
    }
}
