<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\ApiException;

/**
 * 批量操作里的 id 列表。
 * 前端多选后把 id 数组发过来，这里统一把关：只收正整数、自动去重、限制一次最多多少条。
 */
final class IdList
{
    /** 一次批量操作最多多少条。 */
    public const MAX = 200;

    /**
     * @param mixed $raw 前端传来的 ids
     * @return array<int> 去重后的正整数 id
     */
    public static function clean($raw, string $label = 'ids'): array
    {
        if (!is_array($raw)) {
            throw ApiException::unprocessable($label . ' 必须是数组');
        }

        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value)) {
                $id = $value;
            } elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
                $id = (int) $value;
            } else {
                throw ApiException::unprocessable($label . ' 只能填正整数');
            }
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        $ids = array_values($ids);
        if (count($ids) > self::MAX) {
            throw ApiException::unprocessable('一次最多操作 ' . self::MAX . ' 条');
        }
        return $ids;
    }
}
