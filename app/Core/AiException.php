<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * 调用大模型失败时抛出：网络不通、鉴权失败、返回格式不对都走这里。
 * 上层会把它记进 Token 消耗表（标记失败），再决定给前端什么提示。
 */
final class AiException extends RuntimeException
{
    public int $httpStatus;
    public array $details;

    public function __construct(string $message, int $httpStatus = 0, array $details = [])
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->details = $details;
    }
}
