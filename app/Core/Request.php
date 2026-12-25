<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    public string $method;
    public string $path;
    public array $query;
    public array $body;
    public array $headers;

    private function __construct(string $method, string $path, array $query, array $body, array $headers)
    {
        $this->method = $method;
        $this->path = $path;
        $this->query = $query;
        $this->body = $body;
        $this->headers = $headers;
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }

        $body = [];
        $raw = file_get_contents('php://input');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $body = $decoded;
            } elseif (str_contains($headers['content-type'] ?? '', 'application/x-www-form-urlencoded')) {
                parse_str($raw, $body);
            }
        }
        if ($body === [] && $_POST !== []) {
            $body = $_POST;
        }

        return new self($method, $path, $_GET, $body, $headers);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function input(string $key, $default = null)
    {
        return array_key_exists($key, $this->body) ? $this->body[$key] : $default;
    }

    public function queryParam(string $key, $default = null)
    {
        return array_key_exists($key, $this->query) ? $this->query[$key] : $default;
    }

    public function requireString(string $key, int $maxLength = 255): string
    {
        $val = $this->input($key);
        if (!is_string($val) && !is_numeric($val)) {
            throw ApiException::unprocessable("缺少参数 {$key}");
        }
        $val = trim((string) $val);
        if ($val === '') {
            throw ApiException::unprocessable("参数 {$key} 不能为空");
        }
        if (mb_strlen($val) > $maxLength) {
            throw ApiException::unprocessable("参数 {$key} 超过 {$maxLength} 个字符");
        }
        return $val;
    }

    public function optionalString(string $key, int $maxLength = 255): ?string
    {
        $val = $this->input($key);
        if ($val === null || $val === '') {
            return null;
        }
        if (!is_string($val) && !is_numeric($val)) {
            throw ApiException::unprocessable("参数 {$key} 类型不正确");
        }
        $val = trim((string) $val);
        if (mb_strlen($val) > $maxLength) {
            throw ApiException::unprocessable("参数 {$key} 超过 {$maxLength} 个字符");
        }
        return $val === '' ? null : $val;
    }

    public function requireInt(string $key): int
    {
        $val = $this->input($key);
        if (is_int($val)) {
            return $val;
        }
        if (is_string($val) && preg_match('/^-?\d+$/', $val)) {
            return (int) $val;
        }
        throw ApiException::unprocessable("参数 {$key} 必须是整数");
    }

    public function requireBool(string $key): bool
    {
        $val = $this->input($key);
        if (is_bool($val)) {
            return $val;
        }
        if ($val === 1 || $val === 0 || $val === '1' || $val === '0') {
            return (bool) (int) $val;
        }
        throw ApiException::unprocessable("参数 {$key} 必须是布尔值");
    }

    public function requireDate(string $key): string
    {
        $val = $this->input($key, $this->queryParam($key));
        if (!is_string($val) || !Clock::isValidDate($val)) {
            throw ApiException::unprocessable("参数 {$key} 必须是 YYYY-MM-DD 格式的日期");
        }
        return $val;
    }

    public function requireArray(string $key): array
    {
        $val = $this->input($key);
        if (!is_array($val)) {
            throw ApiException::unprocessable("参数 {$key} 必须是数组");
        }
        return $val;
    }

    public function requireRequestId(): string
    {
        $val = $this->input('request_id');
        if (!is_string($val) || $val === '') {
            throw ApiException::unprocessable('缺少请求标识 request_id');
        }
        if (strlen($val) > 96 || !preg_match('/^[A-Za-z0-9_.:-]{8,96}$/', $val)) {
            throw ApiException::unprocessable('请求标识格式不正确（8-96 位字母数字与 -_.:）');
        }
        return $val;
    }
}
