<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\AuditService;
use App\Services\ReportService;

/**
 * 报表导出（周报 / 月报 / 自定义区间）。
 */
final class ReportController
{
    private ReportService $reports;

    public function __construct()
    {
        $this->reports = new ReportService();
    }

    /** GET /api/reports/preview?from=2026-12-17&to=2026-12-23&account_ids=1,2 */
    public function preview(Request $request): array
    {
        [$from, $to, $accounts] = $this->resolve($request);
        $data = $this->reports->build($from, $to, $accounts);
        return [
            'meta' => $data['meta'],
            'sheets' => array_map(
                static fn (array $sheet): array => ['name' => $sheet['name'], 'rows' => $sheet['rows']],
                $data['sheets']
            ),
        ];
    }

    /** GET /api/reports/export?from=&to=&account_ids=&format=auto|xlsx|csv */
    public function export(Request $request)
    {
        [$from, $to, $accounts] = $this->resolve($request);
        $format = strtolower(trim((string) $request->queryParam('format', 'auto')));
        if (!in_array($format, ['auto', 'xlsx', 'csv'], true)) {
            throw ApiException::unprocessable('导出格式只能是 xlsx 或 csv');
        }

        AuditService::log(
            'report.export',
            'report',
            $from . '_' . $to,
            sprintf('导出报表 %s ~ %s（%d 个账号）', $from, $to, count($accounts)),
            null,
            ['from' => $from, 'to' => $to, 'account_count' => count($accounts), 'format' => $format]
        );

        return $this->reports->export($from, $to, $accounts, $format);
    }

    /** @return array{0:string, 1:string, 2:array<int, array>} */
    private function resolve(Request $request): array
    {
        $from = $request->queryParam('from');
        $to = $request->queryParam('to');
        $range = $this->reports->normalizeRange(is_string($from) ? $from : null, is_string($to) ? $to : null);

        $raw = $request->queryParam('account_ids');
        $ids = [];
        if (is_array($raw)) {
            $ids = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $ids = explode(',', $raw);
        }
        if (count($ids) > 200) {
            throw ApiException::unprocessable('一次最多选 200 个账号');
        }

        return [$range['from'], $range['to'], $this->reports->resolveAccounts($ids)];
    }
}
