<?php
declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * 极简 ZIP 读取器（读中央目录，不依赖 zip 扩展）。
 *
 * 为什么不用 ZipArchive：小皮面板默认的 PHP 常常没开 zip 扩展，导入功能不能因为缺扩展就废掉。
 * 只支持「只存」和「deflate」两种方式（Excel / WPS 导出的 xlsx 就是这两种），
 * 也不支持 Zip64（导入模板和内容库文件都远没到 4GB）。
 */
final class ZipReader
{
    /** 单个条目解压后最多这么多字节：防止压缩炸弹把内存吃光。 */
    private const MAX_ENTRY_BYTES = 33554432;

    private string $bytes;

    /** @var array<string, array{method:int, csize:int, usize:int, offset:int}> */
    private array $entries = [];

    public function __construct(string $bytes)
    {
        $this->bytes = $bytes;
        $this->readCentralDirectory();
    }

    public function names(): array
    {
        return array_keys($this->entries);
    }

    public function has(string $name): bool
    {
        return isset($this->entries[str_replace('\\', '/', $name)]);
    }

    public function read(string $name): string
    {
        $key = str_replace('\\', '/', $name);
        if (!isset($this->entries[$key])) {
            throw new RuntimeException('ZIP 里没有这个条目：' . $key);
        }
        $entry = $this->entries[$key];
        if ($entry['usize'] > self::MAX_ENTRY_BYTES) {
            throw new RuntimeException('ZIP 条目太大：' . $key);
        }

        // 本地文件头：签名 4 + 固定 26 字节，之后是文件名与扩展头
        $offset = $entry['offset'];
        $header = substr($this->bytes, $offset, 30);
        if (strlen($header) < 30 || unpack('V', substr($header, 0, 4))[1] !== 0x04034b50) {
            throw new RuntimeException('ZIP 本地文件头损坏：' . $key);
        }
        $nameLen = unpack('v', substr($header, 26, 2))[1];
        $extraLen = unpack('v', substr($header, 28, 2))[1];
        $start = $offset + 30 + $nameLen + $extraLen;
        $data = substr($this->bytes, $start, $entry['csize']);
        if (strlen($data) < $entry['csize']) {
            throw new RuntimeException('ZIP 条目数据不完整：' . $key);
        }

        if ($entry['method'] === 0) {
            return $data;
        }
        if ($entry['method'] !== 8) {
            throw new RuntimeException('不支持的压缩方式（' . $entry['method'] . '）：' . $key);
        }
        $raw = @gzinflate($data);
        if ($raw === false) {
            throw new RuntimeException('ZIP 条目解压失败：' . $key);
        }
        return $raw;
    }

    private function readCentralDirectory(): void
    {
        $len = strlen($this->bytes);
        if ($len < 22) {
            throw new RuntimeException('这不是一个 ZIP 文件');
        }

        // 结尾记录（EOCD）最多往前找 65557 字节：22 字节固定头 + 最长 65535 字节注释。
        // 从后往前逐个位置比对签名：压缩数据里也可能碰巧出现同样的四个字节，不能只取最后一次出现。
        $sig = pack('V', 0x06054b50);
        $eocd = false;
        $from = $len - 22;
        $stop = max(0, $len - 65557);
        for ($pos = $from; $pos >= $stop; $pos--) {
            if (substr($this->bytes, $pos, 4) === $sig) {
                $eocd = $pos;
                break;
            }
        }
        if ($eocd === false) {
            throw new RuntimeException('ZIP 结尾记录找不到，文件可能不完整');
        }

        $total = unpack('v', substr($this->bytes, $eocd + 10, 2))[1];
        $cdSize = unpack('V', substr($this->bytes, $eocd + 12, 4))[1];
        $cdOffset = unpack('V', substr($this->bytes, $eocd + 16, 4))[1];
        if ($cdOffset === 0xFFFFFFFF || $cdSize === 0xFFFFFFFF) {
            throw new RuntimeException('暂不支持 Zip64 格式的压缩包');
        }

        $pos = $cdOffset;
        for ($i = 0; $i < $total; $i++) {
            if ($pos + 46 > $len) {
                break;
            }
            $record = substr($this->bytes, $pos, 46);
            if (unpack('V', substr($record, 0, 4))[1] !== 0x02014b50) {
                break;
            }
            $method = unpack('v', substr($record, 10, 2))[1];
            $csize = unpack('V', substr($record, 20, 4))[1];
            $usize = unpack('V', substr($record, 24, 4))[1];
            $nameLen = unpack('v', substr($record, 28, 2))[1];
            $extraLen = unpack('v', substr($record, 30, 2))[1];
            $commentLen = unpack('v', substr($record, 32, 2))[1];
            $offset = unpack('V', substr($record, 42, 4))[1];
            $name = substr($this->bytes, $pos + 46, $nameLen);

            if ($csize === 0xFFFFFFFF || $usize === 0xFFFFFFFF || $offset === 0xFFFFFFFF) {
                throw new RuntimeException('暂不支持 Zip64 格式的压缩包');
            }
            if ($name !== '' && $name[strlen($name) - 1] !== '/') {
                $this->entries[str_replace('\\', '/', $name)] = [
                    'method' => $method,
                    'csize' => $csize,
                    'usize' => $usize,
                    'offset' => $offset,
                ];
            }
            $pos += 46 + $nameLen + $extraLen + $commentLen;
        }

        if ($this->entries === []) {
            throw new RuntimeException('ZIP 里没有任何文件');
        }
    }
}
