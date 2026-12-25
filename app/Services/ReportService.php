<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\RawResponse;
use App\Support\Punctuality;
use App\Support\XlsxWriter;

/**
 * 报表导出：周报 / 月报 / 自定义区间。
 *
 * 口径和页面一致（完成率、准时率都跟记忆管理页同一套算法）。
 * 只导出业务数据：账号名、平台、时间、完成情况、漏发明细、AI 周报正文；
 * 账号密码、模型密钥、API Key、Webhook 地址、iCal 令牌一律不进报表。
 */
final class ReportService
{
    private const MAX_RANGE_DAYS = 366;

    private const MAX_MISSED_ROWS = 5000;

    /** @return array{from:string, to:string, days:int} */
    public function normalizeRange(?string $from, ?string $to): array
    {
        $today = Clock::today();
        $to = $to === null || trim($to) === '' ? $today : trim($to);
        $from = $from === null || trim($from) === '' ? Clock::addDays($to, -6) : trim($from);

        if (!Clock::isValidDate($from) || !Clock::isValidDate($to)) {
            throw ApiException::unprocessable('日期格式不对，应该是 2026-12-24 这种写法');
        }
        if ($from > $to) {
            throw ApiException::unprocessable('开始日期不能晚于结束日期');
        }
        $days = (int) (new \DateTimeImmutable($from, Clock::tz()))
            ->diff(new \DateTimeImmutable($to, Clock::tz()))->days + 1;
        if ($days > self::MAX_RANGE_DAYS) {
            throw ApiException::unprocessable('一次最多导出 ' . self::MAX_RANGE_DAYS . ' 天，请缩小时间范围');
        }
        return ['from' => $from, 'to' => $to, 'days' => $days];
    }

    /**
     * 账号范围：不传就是全部没归档的账号；传了必须是已存在的账号。
     *
     * @param array<int, mixed> $ids
     * @return array<int, array>
     */
    public function resolveAccounts(array $ids): array
    {
        $wanted = [];
        foreach ($ids as $raw) {
            if (!is_numeric($raw)) {
                continue;
            }
            $id = (int) $raw;
            if ($id > 0) {
                $wanted[$id] = true;
            }
        }
        if ($wanted === []) {
            return Repo::accounts(false);
        }

        $out = [];
        foreach (array_keys($wanted) as $id) {
            $out[] = Repo::requireAccount($id);
        }
        return $out;
    }

    /**
     * 组装报表数据。返回的每个 sheet 都是「第一行表头 + 若干数据行」的二维数组。
     *
     * @param array<int, array> $accounts
     */
    public function build(string $from, string $to, array $accounts): array
    {
        $today = Clock::today();
        $nowMinute = Clock::nowMinute();

        $accountRows = [];
        $missedRows = [];
        $sum = [
            'total' => 0,
            'done' => 0,
            'missed' => 0,
            'on_time' => 0,
            'counted' => 0,
            'delay_sum' => 0,
        ];

        foreach ($accounts as $account) {
            $id = (int) $account['id'];
            $stats = $this->accountStats($id, $from, $to, $today, $nowMinute);

            foreach ($stats['missed_rows'] as $row) {
                if (count($missedRows) < self::MAX_MISSED_ROWS) {
                    $missedRows[] = [$row['date'], (string) $account['name'], (string) $account['platform_name'], $row['time'], $row['status']];
                }
            }

            $sum['total'] += $stats['total'];
            $sum['done'] += $stats['done'];
            $sum['missed'] += $stats['missed'];
            $sum['on_time'] += $stats['on_time'];
            $sum['counted'] += $stats['counted'];
            $sum['delay_sum'] += $stats['delay_sum'];

            $accountRows[] = [
                (string) $account['name'],
                (string) $account['platform_name'],
                (string) $account['status'] === 'paused' ? '已暂停' : '启用中',
                $stats['total'],
                $stats['done'],
                $stats['missed'],
                $this->percent($stats['done'], $stats['total']),
                $this->percent($stats['on_time'], $stats['counted']),
                $stats['counted'] > 0 ? (int) round($stats['delay_sum'] / $stats['counted']) : '',
                $stats['streak'],
            ];
        }

        $dayCount = (int) (new \DateTimeImmutable($from, Clock::tz()))
            ->diff(new \DateTimeImmutable($to, Clock::tz()))->days + 1;

        $overview = [
            ['排期本报表', ''],
            ['统计区间', $from . ' ~ ' . $to . '（' . $dayCount . ' 天）'],
            ['导出时间', (string) Clock::toBeijing(Clock::utcNow())],
            ['账号范围', count($accounts) === 0 ? '没有账号' : (count($accounts) . ' 个账号')],
            ['计划条数', $sum['total']],
            ['已发条数', $sum['done']],
            ['完成率', $this->percent($sum['done'], $sum['total'])],
            ['准时率', $this->percent($sum['on_time'], $sum['counted'])],
            ['平均迟到', $sum['counted'] > 0 ? ((int) round($sum['delay_sum'] / $sum['counted']) . ' 分钟') : '—'],
            ['漏发条数', $sum['missed']],
        ];
        foreach ($this->goalLines($from, $to) as $line) {
            $overview[] = $line;
        }

        $aiRows = $this->aiRows($from, $to);

        return [
            'meta' => [
                'from' => $from,
                'to' => $to,
                'account_count' => count($accounts),
                'total' => $sum['total'],
                'done' => $sum['done'],
                'missed' => $sum['missed'],
                'rate' => $this->percent($sum['done'], $sum['total']),
                'on_time_rate' => $this->percent($sum['on_time'], $sum['counted']),
                'missed_truncated' => count($missedRows) >= self::MAX_MISSED_ROWS,
                'generated_at' => Clock::toBeijing(Clock::utcNow()),
            ],
            'sheets' => [
                ['name' => '概览', 'rows' => $overview, 'widths' => [18, 46]],
                [
                    'name' => '账号明细',
                    'rows' => array_merge(
                        [['账号', '平台', '状态', '计划', '已发', '漏发', '完成率', '准时率', '平均迟到(分钟)', '连续漏发(天)']],
                        $accountRows
                    ),
                    'widths' => [22, 14, 10, 8, 8, 8, 10, 10, 14, 14],
                ],
                [
                    'name' => '漏发明细',
                    'rows' => array_merge(
                        [['日期', '账号', '平台', '计划时间', '状态']],
                        $missedRows
                    ),
                    'widths' => [14, 22, 14, 12, 14],
                ],
                [
                    'name' => 'AI 周报',
                    'rows' => array_merge([['周起始', '生成时间', '正文']], $aiRows),
                    'widths' => [14, 20, 90],
                ],
            ],
        ];
    }

    /** 单个账号在区间内的统计（口径同记忆管理页）。 */
    private function accountStats(int $accountId, string $from, string $to, string $today, int $nowMinute): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT dp.plan_date, dp.day_type, s.minute_of_day, s.checked_at
             FROM slots s
             JOIN day_plans dp ON dp.id = s.plan_id
             WHERE dp.account_id = ? AND dp.plan_date >= ? AND dp.plan_date <= ?'
        );
        $stmt->execute([$accountId, $from, $to]);

        $total = 0;
        $done = 0;
        $missed = 0;
        $onTime = 0;
        $counted = 0;
        $delaySum = 0;
        $missedRows = [];
        $missedByDate = [];
        $plannedByDate = [];

        foreach ($stmt->fetchAll() as $row) {
            $date = (string) $row['plan_date'];
            if ((string) $row['day_type'] === 'rest') {
                continue; // 休息日不进分母
            }
            $minute = (int) $row['minute_of_day'];
            $total++;
            $plannedByDate[$date] = ($plannedByDate[$date] ?? 0) + 1;

            if ($row['checked_at'] !== null) {
                $done++;
                $measured = Punctuality::measure($date, $minute, (string) $row['checked_at']);
                if ($measured !== null && in_array($measured['level'], Punctuality::COUNTED, true)) {
                    $counted++;
                    $delaySum += max(0, (int) $measured['delay']);
                    if ($measured['level'] === Punctuality::ON_TIME) {
                        $onTime++;
                    }
                }
                continue;
            }

            // 没勾的：只有「已经到点」的才算漏发
            $due = $date < $today || ($date === $today && $minute <= $nowMinute);
            if (!$due) {
                continue;
            }
            $missed++;
            $missedByDate[$date] = ($missedByDate[$date] ?? 0) + 1;
            $missedRows[] = [
                'date' => $date,
                'time' => Clock::minuteToTime($minute),
                'status' => $date === $today ? '到点未勾' : '漏发',
            ];
        }

        // 连续漏发天数：从区间最后一天往回数，没排期的日子跳过
        $streak = 0;
        $cursor = $to;
        while ($cursor >= $from) {
            if (($plannedByDate[$cursor] ?? 0) <= 0) {
                $cursor = Clock::addDays($cursor, -1);
                continue;
            }
            if (($missedByDate[$cursor] ?? 0) > 0) {
                $streak++;
                $cursor = Clock::addDays($cursor, -1);
                continue;
            }
            break;
        }

        return [
            'total' => $total,
            'done' => $done,
            'missed' => $missed,
            'on_time' => $onTime,
            'counted' => $counted,
            'delay_sum' => $delaySum,
            'streak' => $streak,
            'missed_rows' => $missedRows,
        ];
    }

    /** 区间内涉及的目标（周目标 / 月目标），写成概览里的几行字。 */
    private function goalLines(string $from, string $to): array
    {
        $goals = new GoalService();
        $lines = [];
        foreach (['week', 'month'] as $scope) {
            $starts = $scope === 'week'
                ? $this->weekStarts($from, $to)
                : $this->monthStarts($from, $to);
            foreach ($starts as $start) {
                foreach ($goals->listForPeriod($scope, $start) as $goal) {
                    $p = $goal['progress'];
                    $lines[] = [
                        ($goal['scope_label'] === '本周' ? '周目标' : '月目标') . '（' . $goal['period_start'] . ' 起，' . $goal['account_name'] . '）',
                        sprintf(
                            '目标 %d 条，已发 %d 条（%s），还差 %d 条',
                            $goal['target_count'],
                            $p['done'],
                            $p['rate'] === null ? '—' : $p['rate'] . '%',
                            $p['remaining']
                        ),
                    ];
                }
            }
        }
        return $lines;
    }

    /** @return array<int, string> */
    private function weekStarts(string $from, string $to): array
    {
        $starts = [];
        $cursor = Clock::mondayOf($from);
        $guard = 0;
        while ($cursor <= $to && $guard < 60) {
            $starts[] = $cursor;
            $cursor = Clock::addDays($cursor, 7);
            $guard++;
        }
        return $starts;
    }

    /** @return array<int, string> */
    private function monthStarts(string $from, string $to): array
    {
        $starts = [];
        $cursor = substr($from, 0, 8) . '01';
        $guard = 0;
        while ($cursor <= $to && $guard < 24) {
            $starts[] = $cursor;
            $cursor = (new \DateTimeImmutable($cursor, Clock::tz()))->modify('first day of next month')->format('Y-m-d');
            $guard++;
        }
        return $starts;
    }

    /** AI 周报正文：只取已经生成好的，不在导出时现调大模型。 */
    private function aiRows(string $from, string $to): array
    {
        $lower = Clock::mondayOf($from);
        try {
            $stmt = Db::pdo()->prepare(
                "SELECT scope_key, raw_text, payload_json, generated_at
                 FROM ai_documents
                 WHERE kind = 'weekly' AND status = 'ok' AND scope_key >= ? AND scope_key <= ?
                 ORDER BY scope_key ASC"
            );
            $stmt->execute([$lower, $to]);
            $docs = $stmt->fetchAll();
        } catch (\PDOException $e) {
            $docs = [];
        }

        if ($docs === []) {
            return [[$from, '', '这个区间还没有生成过 AI 周报（可以在「记忆管理」页生成）']];
        }

        $rows = [];
        foreach ($docs as $doc) {
            $text = trim((string) ($doc['raw_text'] ?? ''));
            if ($text === '') {
                $text = $this->composeAiText(Repo::decodeJson($doc['payload_json'] ?? null));
            }
            if ($text === '') {
                $text = '（这条周报没有正文）';
            }
            $rows[] = [
                (string) $doc['scope_key'],
                (string) (Clock::toBeijing($doc['generated_at'] ?? null) ?? ''),
                mb_substr($text, 0, 30000),
            ];
        }
        return $rows;
    }

    /** raw_text 不在时，用结构化字段拼一份能看的正文。 */
    private function composeAiText(?array $payload): string
    {
        if ($payload === null) {
            return '';
        }
        $lines = [];
        $headline = trim((string) ($payload['headline'] ?? ''));
        if ($headline !== '') {
            $lines[] = $headline;
        }
        $summary = trim((string) ($payload['summary'] ?? ''));
        if ($summary !== '') {
            $lines[] = $summary;
        }
        foreach ((array) ($payload['accounts'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['account_name'] ?? ''));
            $text = trim((string) ($item['text'] ?? ''));
            if ($text !== '') {
                $lines[] = '· ' . ($name === '' ? '' : $name . '：') . $text;
            }
        }
        foreach ((array) ($payload['laggards'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['account_name'] ?? ''));
            $issue = trim((string) ($item['issue'] ?? ''));
            if ($issue !== '') {
                $lines[] = '· 待改进' . ($name === '' ? '' : '（' . $name . '）') . '：' . $issue;
            }
        }
        foreach ((array) ($payload['next_week'] ?? []) as $item) {
            $text = trim((string) $item);
            if ($text !== '') {
                $lines[] = '· 下周：' . $text;
            }
        }
        return implode("\n", $lines);
    }

    private function percent(int $part, int $total): string
    {
        if ($total <= 0) {
            return '—';
        }
        $rate = Repo::rate($part, $total);
        return ($rate === null ? '—' : $rate . '%');
    }

    /** 导出成文件：默认 Excel（xlsx），format=csv 时给带 BOM 的 CSV。 */
    public function export(string $from, string $to, array $accounts, string $format = 'auto'): RawResponse
    {
        $data = $this->build($from, $to, $accounts);
        $base = '排期本-报表-' . $from . '_' . $to;

        if ($format !== 'csv') {
            $writer = new XlsxWriter();
            foreach ($data['sheets'] as $sheet) {
                $writer->addSheet((string) $sheet['name'], $sheet['rows'], $sheet['widths']);
            }
            return new RawResponse(
                $writer->toBytes(),
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                $base . '.xlsx'
            );
        }

        return new RawResponse(
            $this->toCsv($data['sheets']),
            'text/csv; charset=utf-8',
            $base . '.csv'
        );
    }

    /**
     * @param array<int, array{name:string, rows:array<int, array<int, mixed>>}> $sheets
     */
    public function toCsv(array $sheets): string
    {
        $out = "\xEF\xBB\xBF"; // UTF-8 BOM：Excel / WPS 打开不乱码
        $first = true;
        foreach ($sheets as $sheet) {
            if (!$first) {
                $out .= "\r\n";
            }
            $first = false;
            $out .= '[' . $sheet['name'] . "]\r\n";
            foreach ($sheet['rows'] as $row) {
                $cells = [];
                foreach ((array) $row as $value) {
                    $cells[] = $this->csvCell($value);
                }
                $out .= implode(',', $cells) . "\r\n";
            }
        }
        return $out;
    }

    private function csvCell($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        $text = (string) $value;
        if (preg_match('/[",\r\n]/', $text) === 1) {
            return '"' . str_replace('"', '""', $text) . '"';
        }
        return $text;
    }
}
