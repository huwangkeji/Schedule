<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Schema;
use App\Support\XlsxReader;
use App\Support\XlsxWriter;
use Throwable;

/**
 * 内容库批量导入：系统给模板（Excel / Markdown / JSON / CSV），填好内容直接导进来。
 *
 * 一条内容 = 标题 + 正文 + 封面图（可选）+ 标签（可选）+ 所属账号（留空 = 通用）。
 * 重复判断：同一账号下「标题 + 正文」完全一样就跳过，不覆盖已有内容。
 * 单条出错不影响其它条：导入完把新增、跳过、失败的条数都告诉用户。
 */
final class ContentImportService
{
    public const FORMATS = ['xlsx', 'md', 'json', 'csv'];

    /** 一次最多导入多少条。 */
    public const MAX_ROWS = 1000;

    /** 上传文件最大字节数（base64 之前的原始大小）。 */
    public const MAX_BYTES = 8388608;

    /** 表头别名：Excel / CSV 第一行认这些名字。 */
    private const HEADERS = [
        'title' => ['标题', '题目', 'title'],
        'body' => ['正文', '内容', '正文或链接', 'body'],
        'cover_url' => ['封面图', '封面', '封面图地址', '图片', 'cover', 'coverurl'],
        'tags' => ['标签', 'tags', 'tag'],
        'account' => ['账号', '所属账号', '账号名', 'account'],
    ];

    public function __construct()
    {
        Schema::ensureContent();
    }

    // ------------------------------------------------------------ 模板

    /** @return array{filename:string, content_type:string, bytes:string} */
    public function template(string $format): array
    {
        $format = $this->normalizeFormat($format, null);

        if ($format === 'xlsx') {
            $writer = new XlsxWriter();
            $writer->addSheet('内容库', [
                ['标题', '正文', '封面图', '标签', '账号'],
                ['示例：春耕备耕三件事', '这里写正文或链接，可以换行。', '', '三农, 春耕', ''],
                ['示例：一条通用内容', '账号留空就是通用内容，所有账号都能选。', '', '', ''],
            ], [30, 62, 40, 24, 20]);
            $writer->addSheet('填写说明', [
                ['说明'],
                ['1. 第一行是表头，不要改名字：标题、正文、封面图、标签、账号。'],
                ['2. 一行一条内容，从第二行开始填；空行会被跳过。'],
                ['3. 标题最多 200 字，正文最多 2000 字，封面图只收 https:// 开头的链接。'],
                ['4. 标签用逗号隔开，最多 255 字。'],
                ['5. 账号填「账号管理」里已有的账号名；留空就是通用内容。'],
                ['6. 标题和正文都相同的（同账号）会跳过，不会重复导入。'],
                ['7. 填好保存，回到内容库点「导入」选这个文件。'],
            ], [96]);
            return [
                'filename' => '排期本-内容库导入模板.xlsx',
                'content_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'bytes' => $writer->toBytes(),
            ];
        }

        if ($format === 'md') {
            $text = <<<'MD'
# 排期本 · 内容库导入模板

每条内容以「## 」开头的一行作为标题；紧接着可以写「标签：」「账号：」「封面：」三行（都可省略），再往下就是正文。
标题和正文都相同的（同账号）会跳过，不会重复导入。

## 示例：春耕备耕三件事
标签：三农, 春耕
账号：
封面：

这里写正文或链接，可以换行，也可以写很多段。

## 示例：一条通用内容
标签：

账号留空就是通用内容，所有账号都能选。
MD;
            return [
                'filename' => '排期本-内容库导入模板.md',
                'content_type' => 'text/markdown; charset=utf-8',
                'bytes' => $text,
            ];
        }

        if ($format === 'csv') {
            $rows = [
                ['标题', '正文', '封面图', '标签', '账号'],
                ['示例：春耕备耕三件事', '这里写正文或链接。', '', '三农, 春耕', ''],
            ];
            $fh = fopen('php://temp', 'r+');
            foreach ($rows as $row) {
                fputcsv($fh, $row);
            }
            rewind($fh);
            $csv = (string) stream_get_contents($fh);
            fclose($fh);
            return [
                'filename' => '排期本-内容库导入模板.csv',
                'content_type' => 'text/csv; charset=utf-8',
                // 带 BOM：Excel 直接打开中文不乱码
                'bytes' => "\xEF\xBB\xBF" . $csv,
            ];
        }

        $sample = [
            [
                'title' => '示例：春耕备耕三件事',
                'body' => "这里写正文或链接，可以换行。",
                'cover_url' => '',
                'tags' => '三农, 春耕',
                'account' => '',
            ],
            [
                'title' => '示例：一条通用内容',
                'body' => '账号留空就是通用内容，所有账号都能选。',
                'cover_url' => '',
                'tags' => '',
                'account' => '',
            ],
        ];
        $json = (string) json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        return [
            'filename' => '排期本-内容库导入模板.json',
            'content_type' => 'application/json; charset=utf-8',
            'bytes' => $json,
        ];
    }

    // ------------------------------------------------------------ 导入

    /**
     * @return array<string, mixed>
     */
    public function import(string $format, string $bytes, ?string $filename = null): array
    {
        $format = $this->normalizeFormat($format, $filename);
        if ($bytes === '') {
            throw ApiException::unprocessable('文件是空的');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw ApiException::unprocessable('文件太大：一次最多 8 MB');
        }

        $items = $this->parse($format, $bytes);
        if ($items === []) {
            throw ApiException::unprocessable('文件里没有可以导入的内容');
        }
        if (count($items) > self::MAX_ROWS) {
            throw ApiException::unprocessable('一次最多导入 ' . self::MAX_ROWS . ' 条，这个文件里有 ' . count($items) . ' 条');
        }

        $accountIds = [];
        foreach (Repo::accounts(true) as $account) {
            $accountIds[trim((string) $account['name'])] = (int) $account['id'];
        }

        $pdo = Db::pdo();
        $dupGeneral = $pdo->prepare('SELECT id FROM content_library WHERE account_id IS NULL AND title = ? AND body = ? LIMIT 1');
        $dupAccount = $pdo->prepare('SELECT id FROM content_library WHERE account_id = ? AND title = ? AND body = ? LIMIT 1');
        $insert = $pdo->prepare(
            'INSERT INTO content_library (account_id, title, body, cover_url, tags, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $now = Clock::utcNow();

        foreach ($items as $item) {
            $rowNo = (int) $item['row'];
            $title = trim((string) $item['title']);
            $body = trim((string) $item['body']);
            $cover = trim((string) $item['cover_url']);
            $tags = trim((string) $item['tags']);
            $accountText = trim((string) $item['account']);

            if ($title === '' && $body === '') {
                continue; // 空行
            }
            if (mb_strlen($title) > ContentService::MAX_TITLE) {
                $errors[] = ['row' => $rowNo, 'title' => $title, 'message' => '标题超过 ' . ContentService::MAX_TITLE . ' 个字'];
                continue;
            }
            if (mb_strlen($body) > ContentService::MAX_BODY) {
                $errors[] = ['row' => $rowNo, 'title' => $title, 'message' => '正文超过 ' . ContentService::MAX_BODY . ' 个字'];
                continue;
            }
            if ($tags !== '' && mb_strlen($tags) > ContentService::MAX_TAGS) {
                $errors[] = ['row' => $rowNo, 'title' => $title, 'message' => '标签超过 ' . ContentService::MAX_TAGS . ' 个字'];
                continue;
            }
            if ($cover !== '') {
                $parts = parse_url($cover);
                if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || (string) ($parts['host'] ?? '') === '') {
                    $errors[] = ['row' => $rowNo, 'title' => $title, 'message' => '封面图只收 https:// 开头的链接'];
                    continue;
                }
                if (mb_strlen($cover) > ContentService::MAX_URL) {
                    $errors[] = ['row' => $rowNo, 'title' => $title, 'message' => '封面图地址超过 ' . ContentService::MAX_URL . ' 个字符'];
                    continue;
                }
            }

            $accountId = null;
            if ($accountText !== '') {
                if (isset($accountIds[$accountText])) {
                    $accountId = $accountIds[$accountText];
                } elseif (preg_match('/^\d+$/', $accountText) && Repo::accountById((int) $accountText) !== null) {
                    $accountId = (int) $accountText;
                } else {
                    $errors[] = ['row' => $rowNo, 'title' => $title, 'message' => '找不到账号「' . $accountText . '」，账号名要和账号管理里一致'];
                    continue;
                }
            }

            try {
                if ($accountId === null) {
                    $dupGeneral->execute([$title, $body]);
                    $dup = $dupGeneral->fetch();
                } else {
                    $dupAccount->execute([$accountId, $title, $body]);
                    $dup = $dupAccount->fetch();
                }
                if ($dup !== false) {
                    $skipped++;
                    continue;
                }

                $insert->execute([
                    $accountId,
                    $title,
                    $body,
                    $cover === '' ? null : $cover,
                    $tags === '' ? null : $tags,
                    $now,
                    $now,
                ]);
                $imported++;
            } catch (Throwable $e) {
                $errors[] = ['row' => $rowNo, 'title' => $title, 'message' => '写入失败：' . $e->getMessage()];
            }
        }

        $message = '新增 ' . $imported . ' 条';
        if ($skipped > 0) {
            $message .= '，跳过重复 ' . $skipped . ' 条';
        }
        if ($errors !== []) {
            $message .= '，失败 ' . count($errors) . ' 条';
        }

        AuditService::log(
            'contents.import',
            'content_library',
            '',
            '批量导入内容库（' . $format . '）：' . $message,
            null,
            ['format' => $format, 'imported' => $imported, 'skipped' => $skipped, 'failed' => count($errors)]
        );

        return [
            'format' => $format,
            'total' => count($items),
            'imported' => $imported,
            'skipped' => $skipped,
            'failed' => count($errors),
            'errors' => array_slice($errors, 0, 50),
            'errors_truncated' => count($errors) > 50,
            'message' => $message,
        ];
    }

    // ------------------------------------------------------------ 解析

    /** @return array<int, array<string, mixed>> */
    private function parse(string $format, string $bytes): array
    {
        if ($format === 'json') {
            return $this->parseJson($bytes);
        }
        if ($format === 'md') {
            return $this->parseMarkdown($bytes);
        }
        return $this->parseTable($format === 'csv' ? $this->csvRows($bytes) : $this->xlsxRows($bytes));
    }

    /** @return array<int, array<int, string>> */
    private function xlsxRows(string $bytes): array
    {
        try {
            return XlsxReader::rows($bytes);
        } catch (Throwable $e) {
            throw ApiException::unprocessable('这个 Excel 读不出来：' . $e->getMessage() . '（请用 .xlsx 格式保存）');
        }
    }

    /** @return array<int, array<int, string>> */
    private function csvRows(string $bytes): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $bytes) ?? $bytes;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $text);
        $delimiter = ',';
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $counts = [
                ',' => substr_count($line, ','),
                ';' => substr_count($line, ';'),
                "\t" => substr_count($line, "\t"),
            ];
            arsort($counts);
            $delimiter = (string) array_key_first($counts);
            break;
        }

        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, $delimiter);
            $rows[] = array_map(static fn ($v): string => $v === null ? '' : (string) $v, $cells);
        }
        return $rows;
    }

    /**
     * 表格类（Excel / CSV）：第一行是表头。
     *
     * @param array<int, array<int, string>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function parseTable(array $rows): array
    {
        if ($rows === []) {
            throw ApiException::unprocessable('文件里没有内容');
        }
        $header = array_map([$this, 'normalizeHeader'], $rows[0]);
        $map = [];
        foreach (self::HEADERS as $field => $aliases) {
            foreach ($header as $index => $name) {
                if ($name !== '' && in_array($name, $aliases, true)) {
                    $map[$field] = $index;
                    break;
                }
            }
        }
        if (!isset($map['title']) && !isset($map['body'])) {
            throw ApiException::unprocessable('第一行要是表头：标题、正文、封面图、标签、账号');
        }

        $items = [];
        foreach (array_slice($rows, 1) as $offset => $row) {
            $items[] = [
                'row' => $offset + 2,
                'title' => isset($map['title']) ? ($row[$map['title']] ?? '') : '',
                'body' => isset($map['body']) ? ($row[$map['body']] ?? '') : '',
                'cover_url' => isset($map['cover_url']) ? ($row[$map['cover_url']] ?? '') : '',
                'tags' => isset($map['tags']) ? ($row[$map['tags']] ?? '') : '',
                'account' => isset($map['account']) ? ($row[$map['account']] ?? '') : '',
            ];
        }
        return $items;
    }

    /** @return array<int, array<string, mixed>> */
    private function parseJson(string $bytes): array
    {
        $json = json_decode($bytes, true);
        if (!is_array($json)) {
            throw ApiException::unprocessable('这不是合法的 JSON 文件');
        }
        $list = isset($json['contents']) && is_array($json['contents']) ? $json['contents'] : $json;

        $items = [];
        $index = 0;
        foreach ($list as $entry) {
            $index++;
            if (!is_array($entry)) {
                continue;
            }
            $items[] = [
                'row' => $index,
                'title' => $this->pick($entry, ['title', '标题', '题目']),
                'body' => $this->pick($entry, ['body', '正文', '内容', '正文或链接']),
                'cover_url' => $this->pick($entry, ['cover_url', 'cover', '封面图', '封面']),
                'tags' => $this->pick($entry, ['tags', '标签']),
                'account' => $this->pick($entry, ['account', '账号', '所属账号', '账号名']),
            ];
        }
        return $items;
    }

    /** @return array<int, array<string, mixed>> */
    private function parseMarkdown(string $bytes): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $bytes);
        $lines = explode("\n", $text);

        $items = [];
        $current = null;
        $blockNo = 0;

        $flush = static function () use (&$current, &$items, &$blockNo): void {
            if ($current === null) {
                return;
            }
            $blockNo++;
            $items[] = [
                'row' => $blockNo,
                'title' => $current['title'],
                'body' => trim(implode("\n", $current['body'])),
                'cover_url' => $current['cover'],
                'tags' => $current['tags'],
                'account' => $current['account'],
            ];
            $current = null;
        };

        foreach ($lines as $line) {
            if (preg_match('/^##\s+(.+)$/u', $line, $m) === 1) {
                $flush();
                $current = ['title' => trim($m[1]), 'body' => [], 'cover' => '', 'tags' => '', 'account' => ''];
                continue;
            }
            if ($current === null) {
                continue; // 「# 」开头的是模板说明，不算内容
            }
            if ($current['body'] === []
                && preg_match('/^\s*(标签|tags|封面图|封面|cover|账号|所属账号|account)\s*[:：]\s*(.*)$/iu', $line, $m) === 1) {
                $key = strtolower($m[1]);
                $value = trim($m[2]);
                if ($key === '标签' || $key === 'tags') {
                    $current['tags'] = $value;
                } elseif ($key === '封面图' || $key === '封面' || $key === 'cover') {
                    $current['cover'] = $value;
                } else {
                    $current['account'] = $value;
                }
                continue;
            }
            $current['body'][] = $line;
        }
        $flush();

        if ($items === []) {
            throw ApiException::unprocessable('没有找到「## 标题」这样的分条：每条内容要以「## 」开头的一行作为标题');
        }
        return $items;
    }

    // ------------------------------------------------------------ 小工具

    private function pick(array $entry, array $keys): string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $entry) && $entry[$key] !== null && !is_array($entry[$key])) {
                return (string) $entry[$key];
            }
        }
        return '';
    }

    private function normalizeHeader(string $name): string
    {
        $name = trim($name);
        $name = str_replace([' ', "\t", '　', '_', '-'], '', $name);
        return mb_strtolower($name);
    }

    private function normalizeFormat(string $format, ?string $filename): string
    {
        $format = strtolower(trim($format));
        $format = ltrim($format, '.');
        if ($format === 'markdown') {
            $format = 'md';
        }
        if ($format === 'excel') {
            $format = 'xlsx';
        }
        if (!in_array($format, self::FORMATS, true) && $filename !== null) {
            $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
            if (in_array($ext, self::FORMATS, true)) {
                $format = $ext;
            }
        }
        if (!in_array($format, self::FORMATS, true)) {
            throw ApiException::unprocessable('只支持 Excel（.xlsx）、Markdown（.md）、JSON（.json）和 CSV（.csv）四种格式');
        }
        return $format;
    }
}
