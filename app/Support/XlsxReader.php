<?php
declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use RuntimeException;

/**
 * 极简 xlsx 读取器：只读第一张表，把单元格都还原成字符串。
 *
 * 配合 ZipReader 用，不依赖 zip 扩展，也不依赖任何第三方库。
 * 支持：共享字符串表（sharedStrings）、行内字符串（inlineStr）、数字与文本单元格、空格补齐。
 */
final class XlsxReader
{
    /** 一次最多读多少行：导入本身有上限，这里只是防止把一个巨大的表整个读进内存。 */
    private const MAX_ROWS = 5000;

    /** 一次最多读多少列。 */
    private const MAX_COLUMNS = 64;

    /**
     * @return array<int, array<int, string>> 每行一个数组，元素是单元格文本（空单元格是空串）
     */
    public static function rows(string $bytes): array
    {
        $zip = new ZipReader($bytes);
        $sheetPath = self::firstSheetPath($zip);
        $shared = self::sharedStrings($zip);

        $dom = self::loadXml($zip->read($sheetPath));
        $rows = [];
        $maxCols = 0;

        foreach (self::nodes($dom, 'row') as $rowNode) {
            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
            if (!$rowNode instanceof DOMElement) {
                continue;
            }
            $cells = [];
            $next = 0;
            foreach (self::nodes($rowNode, 'c') as $cell) {
                if (!$cell instanceof DOMElement) {
                    continue;
                }
                $index = self::columnIndex($cell->getAttribute('r'));
                if ($index === null) {
                    $index = $next;
                }
                $next = $index + 1;
                if ($index >= self::MAX_COLUMNS) {
                    continue;
                }
                $cells[$index] = self::cellText($cell, $shared);
            }
            $maxCols = max($maxCols, $next);
            $rows[] = $cells;
        }

        // 补齐：有些行只写到有内容的列，缺的补空串，前端和导入逻辑都按位置取值
        $out = [];
        foreach ($rows as $cells) {
            $line = [];
            for ($i = 0; $i < $maxCols; $i++) {
                $line[] = $cells[$i] ?? '';
            }
            $out[] = $line;
        }
        return $out;
    }

    /** 第一张表在包里的路径（按工作簿里登记的顺序，不是按文件名）。 */
    private static function firstSheetPath(ZipReader $zip): string
    {
        if ($zip->has('xl/workbook.xml') && $zip->has('xl/_rels/workbook.xml.rels')) {
            $workbook = self::loadXml($zip->read('xl/workbook.xml'));
            $sheets = self::nodes($workbook, 'sheet');
            if ($sheets->length > 0) {
                $first = $sheets->item(0);
                if ($first instanceof DOMElement) {
                    $relId = $first->getAttribute('r:id');
                    if ($relId === '') {
                        $relId = $first->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                    }
                    if ($relId !== '') {
                        $rels = self::loadXml($zip->read('xl/_rels/workbook.xml.rels'));
                        foreach (self::nodes($rels, 'Relationship') as $rel) {
                            if (!$rel instanceof DOMElement) {
                                continue;
                            }
                            if ($rel->getAttribute('Id') !== $relId) {
                                continue;
                            }
                            $target = $rel->getAttribute('Target');
                            if ($target === '') {
                                continue;
                            }
                            $target = ltrim($target, '/');
                            if (!str_starts_with($target, 'xl/')) {
                                $target = 'xl/' . $target;
                            }
                            $target = preg_replace('#/+#', '/', $target) ?? $target;
                            if ($zip->has($target)) {
                                return $target;
                            }
                        }
                    }
                }
            }
        }

        $candidates = [];
        foreach ($zip->names() as $name) {
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name) === 1) {
                $candidates[] = $name;
            }
        }
        if ($candidates === []) {
            throw new RuntimeException('这个 Excel 里没有找到工作表');
        }
        sort($candidates);
        return $candidates[0];
    }

    /** @return array<int, string> */
    private static function sharedStrings(ZipReader $zip): array
    {
        if (!$zip->has('xl/sharedStrings.xml')) {
            return [];
        }
        $dom = self::loadXml($zip->read('xl/sharedStrings.xml'));
        $out = [];
        foreach (self::nodes($dom, 'si') as $si) {
            if (!$si instanceof DOMElement) {
                continue;
            }
            $text = '';
            foreach (self::nodes($si, 't') as $t) {
                $text .= $t->textContent;
            }
            $out[] = $text;
        }
        return $out;
    }

    private static function cellText(DOMElement $cell, array $shared): string
    {
        $type = $cell->getAttribute('t');
        if ($type === 'inlineStr') {
            $text = '';
            foreach (self::nodes($cell, 't') as $t) {
                $text .= $t->textContent;
            }
            return $text;
        }

        $value = '';
        foreach (self::nodes($cell, 'v') as $v) {
            $value = $v->textContent;
            break;
        }
        if ($type === 's') {
            $index = (int) $value;
            return $shared[$index] ?? '';
        }
        if ($type === 'b') {
            return $value === '1' ? 'TRUE' : 'FALSE';
        }
        return $value;
    }

    /** 单元格引用（A1、BC12）→ 从 0 开始的列序号；认不出来返回 null。 */
    private static function columnIndex(string $ref): ?int
    {
        if ($ref === '' || preg_match('/^([A-Za-z]+)/', $ref, $m) !== 1) {
            return null;
        }
        $letters = strtoupper($m[1]);
        $index = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }
        return $index - 1;
    }

    private static function loadXml(string $xml): DOMDocument
    {
        if (trim($xml) === '') {
            throw new RuntimeException('Excel 里的工作表是空的');
        }
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new RuntimeException('Excel 里的 XML 解析失败');
        }
        return $dom;
    }

    /** 按本地名取节点：不理会命名空间前缀，Excel / WPS 写出来都能认。 */
    private static function nodes(DOMDocument|DOMElement $parent, string $localName): DOMNodeList
    {
        return $parent->getElementsByTagNameNS('*', $localName);
    }
}
