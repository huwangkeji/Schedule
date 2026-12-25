<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 时间生成结果：分钟列表或错误说明。
 * 不能生成时保留原计划，由调用方把 errors 展示给用户。
 */
final class GenResult
{
    /** @var int[] 升序分钟列表 */
    public array $minutes = [];
    /** @var array<int, array{code:string, message:string, conflicts?:array, suggestion?:string}> */
    public array $errors = [];

    public function ok(): bool
    {
        return $this->errors === [];
    }

    public function fail(string $code, string $message, array $conflicts = [], ?string $suggestion = null): self
    {
        $err = ['code' => $code, 'message' => $message];
        if ($conflicts !== []) {
            $err['conflicts'] = $conflicts;
        }
        if ($suggestion !== null) {
            $err['suggestion'] = $suggestion;
        }
        $this->errors[] = $err;
        return $this;
    }

    public function times(): array
    {
        return array_map(static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60), $this->minutes);
    }
}
