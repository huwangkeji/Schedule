<?php
declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * 极简 ZIP 写出器（只存不压）。
 *
 * 为什么不用 ZipArchive：很多服务器（尤其小皮面板默认的 PHP）没开 zip 扩展，
 * 一缺就只剩 CSV。这里自己拼 ZIP 结构，xlsx 在任何 PHP 上都能生成。
 * 只存不压对 Excel / WPS 完全合法，报表也就几百 KB，不值得为压缩多一层依赖。
 */
final class ZipWriter
{
    /** @var array<int, array{name:string, data:string, crc:int, size:int, offset:int, time:int, date:int}> */
    private array $entries = [];

    private int $offset = 0;

    public function add(string $name, string $data): void
    {
        $name = str_replace('\\', '/', $name);
        if ($name === '' || str_starts_with($name, '/')) {
            throw new RuntimeException('ZIP 条目名不合法：' . $name);
        }
        [$time, $date] = self::dosTimestamp();
        $this->entries[] = [
            'name' => $name,
            'data' => $data,
            'crc' => crc32($data),
            'size' => strlen($data),
            'offset' => $this->offset,
            'time' => $time,
            'date' => $date,
        ];
        // 本地头 30 字节 + 文件名 + 数据
        $this->offset += 30 + strlen($name) + strlen($data);
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function toBytes(): string
    {
        $local = '';
        $central = '';
        foreach ($this->entries as $entry) {
            $name = $entry['name'];
            $header = pack('V', 0x04034b50)   // 本地文件头签名
                . pack('v', 20)               // 解压所需版本
                . pack('v', 0)                // 标志位
                . pack('v', 0)                // 压缩方式：0 = 只存
                . pack('v', $entry['time'])
                . pack('v', $entry['date'])
                . pack('V', $entry['crc'])
                . pack('V', $entry['size'])   // 压缩后大小（只存时等于原大小）
                . pack('V', $entry['size'])   // 原大小
                . pack('v', strlen($name))
                . pack('v', 0)                // 扩展头长度
                . $name;
            $local .= $header . $entry['data'];

            $central .= pack('V', 0x02014b50) // 中央目录签名
                . pack('v', 20)               // 生成方版本
                . pack('v', 20)               // 解压所需版本
                . pack('v', 0)
                . pack('v', 0)
                . pack('v', $entry['time'])
                . pack('v', $entry['date'])
                . pack('V', $entry['crc'])
                . pack('V', $entry['size'])
                . pack('V', $entry['size'])
                . pack('v', strlen($name))
                . pack('v', 0)                // 扩展头
                . pack('v', 0)                // 注释
                . pack('v', 0)                // 起始磁盘号
                . pack('v', 0)                // 内部属性
                . pack('V', 0)                // 外部属性
                . pack('V', $entry['offset']) // 本地头偏移
                . $name;
        }

        $count = count($this->entries);
        $eocd = pack('V', 0x06054b50)
            . pack('v', 0)          // 当前磁盘号
            . pack('v', 0)          // 中央目录起始磁盘号
            . pack('v', $count)     // 本磁盘条目数
            . pack('v', $count)     // 总条目数
            . pack('V', strlen($central))
            . pack('V', strlen($local))
            . pack('v', 0);         // 注释长度

        return $local . $central . $eocd;
    }

    /** @return array{0:int, 1:int} DOS 时间与日期 */
    private static function dosTimestamp(): array
    {
        $now = getdate();
        $year = max(1980, (int) $now['year']);
        $time = (((int) $now['hours']) << 11) | (((int) $now['minutes']) << 5) | intdiv((int) $now['seconds'], 2);
        $date = (($year - 1980) << 9) | (((int) $now['mon']) << 5) | ((int) $now['mday']);
        return [$time & 0xFFFF, $date & 0xFFFF];
    }
}
