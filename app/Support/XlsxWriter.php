<?php
declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * 极简 xlsx 写出器：只需要「多张表、每格要么文字要么数字、表头加粗」。
 *
 * 不依赖任何第三方库（ZIP 也是自己拼的，见 ZipWriter），字符串全部用 inlineStr
 * 写进单元格（不走 sharedStrings），Excel / WPS 打开中文不会乱码。
 */
final class XlsxWriter
{
    /** @var array<int, array{name:string, rows:array<int, array<int, mixed>>, widths:array<int, float>}> */
    private array $sheets = [];

    /** 自己拼 ZIP，不需要 zip 扩展：任何 PHP 都能导出 Excel。 */
    public static function isSupported(): bool
    {
        return true;
    }

    /**
     * @param array<int, array<int, mixed>> $rows 每行一个数组，元素是 string|int|float|null|bool
     * @param array<int, float> $widths 每列宽度（字符数），可省略
     */
    public function addSheet(string $name, array $rows, array $widths = []): void
    {
        $this->sheets[] = [
            'name' => $this->sanitizeName($name, count($this->sheets)),
            'rows' => array_values($rows),
            'widths' => $widths,
        ];
    }

    public function sheetCount(): int
    {
        return count($this->sheets);
    }

    /** 表名不能超过 31 个字符，不能含 []:*?/\，也不能和别的表重名。 */
    private function sanitizeName(string $name, int $index): string
    {
        $name = preg_replace('/[\[\]\:\*\?\/\\\\]/u', ' ', $name) ?? '';
        $name = trim($name);
        if ($name === '') {
            $name = 'Sheet' . ($index + 1);
        }
        if (mb_strlen($name) > 31) {
            $name = mb_substr($name, 0, 31);
        }
        $used = array_column($this->sheets, 'name');
        if (in_array($name, $used, true)) {
            $suffix = ' (' . ($index + 1) . ')';
            $name = mb_substr($name, 0, 31 - mb_strlen($suffix)) . $suffix;
        }
        return $name;
    }

    /** 生成 xlsx 的字节内容。 */
    public function toBytes(): string
    {
        if (!self::isSupported()) {
            throw new RuntimeException('服务器没有 ZipArchive 扩展，无法生成 Excel');
        }
        if ($this->sheets === []) {
            $this->addSheet('Sheet1', []);
        }

        // [Content_Types].xml 必须是包里的第一个条目：有的阅读器按顺序找它
        $sheetFiles = [];
        $overrides = '';
        $sheetTags = '';
        $rels = '';
        $index = 0;
        foreach ($this->sheets as $sheet) {
            $index++;
            $overrides .= '<Override PartName="/xl/worksheets/sheet' . $index . '.xml"'
                . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetTags .= '<sheet name="' . $this->esc($sheet['name']) . '" sheetId="' . $index . '" r:id="rId' . $index . '"/>';
            $rels .= '<Relationship Id="rId' . $index . '"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                . ' Target="worksheets/sheet' . $index . '.xml"/>';
            $sheetFiles['xl/worksheets/sheet' . $index . '.xml'] = $this->sheetXml($sheet);
        }
        $styleRelId = 'rId' . ($index + 1);
        $rels .= '<Relationship Id="' . $styleRelId . '"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"'
            . ' Target="styles.xml"/>';

        $files['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml"'
            . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml"'
            . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $overrides
            . '</Types>';

        $files['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"'
            . ' Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $files['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheetTags . '</sheets>'
            . '</workbook>';

        $files['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';

        $files['xl/styles.xml'] = $this->stylesXml();
        foreach ($sheetFiles as $path => $content) {
            $files[$path] = $content;
        }

        $zip = new ZipWriter();
        foreach ($files as $path => $content) {
            $zip->add($path, $content);
        }
        $bytes = $zip->toBytes();
        if ($bytes === '') {
            throw new RuntimeException('Excel 生成失败');
        }
        return $bytes;
    }

    private function sheetXml(array $sheet): string
    {
        $cols = '';
        if ($sheet['widths'] !== []) {
            $cols .= '<cols>';
            $i = 0;
            foreach ($sheet['widths'] as $width) {
                $i++;
                $w = max(4.0, min(80.0, (float) $width));
                $cols .= '<col min="' . $i . '" max="' . $i . '" width="' . $w . '" customWidth="1"/>';
            }
            $cols .= '</cols>';
        }

        $rows = '';
        $rowNo = 0;
        foreach ($sheet['rows'] as $row) {
            $rowNo++;
            if (!is_array($row)) {
                $row = [$row];
            }
            $cells = '';
            $colNo = 0;
            foreach ($row as $value) {
                $colNo++;
                $ref = self::columnName($colNo) . $rowNo;
                $style = $rowNo === 1 ? ' s="1"' : '';
                if ($value === null || $value === '') {
                    $cells .= '<c r="' . $ref . '"' . $style . '/>';
                    continue;
                }
                if (is_bool($value)) {
                    $cells .= '<c r="' . $ref . '"' . $style . '><v>' . ($value ? 1 : 0) . '</v></c>';
                    continue;
                }
                if (is_int($value) || is_float($value)) {
                    $cells .= '<c r="' . $ref . '"' . $style . '><v>' . $value . '</v></c>';
                    continue;
                }
                $text = $this->cleanText((string) $value);
                $cells .= '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">'
                    . $this->esc($text) . '</t></is></c>';
            }
            $rows .= '<row r="' . $rowNo . '">' . $cells . '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $cols
            . '<sheetData>' . $rows . '</sheetData>'
            . '</worksheet>';
    }

    private function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="等线"/></font>'
            . '<font><b/><sz val="11"/><name val="等线"/></font>'
            . '</fonts>'
            . '<fills count="2">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    /** Excel 不接受的控制字符去掉，其余原样保留。 */
    private function cleanText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';
    }

    private function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** 1 -> A，26 -> Z，27 -> AA。 */
    public static function columnName(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)) . $name;
            $index = intdiv($index, 26);
        }
        return $name === '' ? 'A' : $name;
    }
}
