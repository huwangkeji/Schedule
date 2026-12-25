<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 直出响应：控制器返回它时，index.php 直接把 headers + body 发出去并结束请求。
 *
 * 用在不适合包成 JSON 的地方：Excel/CSV 报表下载、iCal 日历订阅。
 * 这样不必为下载专门开一个绕过统一错误处理的出口。
 */
final class RawResponse
{
    private string $body;
    private string $contentType;
    private ?string $filename;
    private int $status;
    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers 额外的响应头
     */
    public function __construct(string $body, string $contentType, ?string $filename = null, int $status = 200, array $headers = [])
    {
        $this->body = $body;
        $this->contentType = $contentType;
        $this->filename = $filename;
        $this->status = $status;
        $this->headers = $headers;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            header('Content-Type: ' . $this->contentType);
            header('Content-Length: ' . strlen($this->body));
            if ($this->filename !== null && $this->filename !== '') {
                // 中文文件名按 RFC 5987 编码，老客户端同时给一个 ASCII 兜底名
                $ascii = preg_replace('/[^\x20-\x7E]/', '_', $this->filename) ?: 'download';
                header(
                    'Content-Disposition: attachment; filename="' . str_replace('"', '', $ascii) . '"; '
                    . "filename*=UTF-8''" . rawurlencode($this->filename)
                );
            }
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo $this->body;
        exit;
    }
}
