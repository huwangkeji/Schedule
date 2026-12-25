<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * 业务异常：带 HTTP 状态码与机器可读的错误代码。
 * 401 会话失效；409 版本或请求标识冲突；422 参数错误。
 */
final class ApiException extends RuntimeException
{
    public int $status;
    public string $errorCode;
    public array $details;

    public function __construct(int $status, string $errorCode, string $message, array $details = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->details = $details;
    }

    public static function unauthorized(string $message = '登录已失效，请重新登录'): self
    {
        return new self(401, 'unauthorized', $message);
    }

    public static function notFound(string $message = '没有找到对应的数据'): self
    {
        return new self(404, 'not_found', $message);
    }

    public static function conflict(string $message, array $details = []): self
    {
        return new self(409, 'conflict', $message, $details);
    }

    public static function unprocessable(string $message, array $details = []): self
    {
        return new self(422, 'invalid_params', $message, $details);
    }

    public static function forbidden(string $message = '没有权限执行该操作'): self
    {
        return new self(403, 'forbidden', $message);
    }
}
