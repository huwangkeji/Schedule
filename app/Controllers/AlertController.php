<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\AlertService;

/**
 * 主动告警。
 */
final class AlertController
{
    private AlertService $alerts;

    public function __construct()
    {
        $this->alerts = new AlertService();
    }

    /** GET /api/alerts?unread=1&limit=50 */
    public function list(Request $request): array
    {
        if (!$this->alerts->ready()) {
            return [
                'ready' => false,
                'message' => '还没有执行告警升级 SQL（011_alerts），主动告警暂时不工作',
                'alerts' => [],
                'unread_count' => 0,
                'rules' => null,
            ];
        }

        // 页面开着也能顺手扫一遍：10 分钟内只扫一次，不和计划任务抢
        $this->alerts->scanIfDue();

        $unread = $request->queryParam('unread');
        $limit = $request->queryParam('limit');
        $out = $this->alerts->list([
            'unread' => $unread === '1' || $unread === 'true',
            'limit' => $limit,
        ]);
        $out['ready'] = true;
        return $out;
    }

    /** POST /api/alerts/scan —— 立即检查一遍 */
    public function scan(): array
    {
        return $this->alerts->scan();
    }

    /** POST /api/alerts/ack —— 标记已读 */
    public function ack(Request $request): array
    {
        $ids = $request->input('ids', []);
        if (!is_array($ids)) {
            throw ApiException::unprocessable('ids 必须是数组');
        }
        $all = (bool) $request->input('all', false);
        return $this->alerts->ack($ids, $all);
    }
}
