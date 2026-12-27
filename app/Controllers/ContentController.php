<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Auth;
use App\Core\RawResponse;
use App\Core\Request;
use App\Services\ContentAnalysisService;
use App\Services\ContentImportService;
use App\Services\ContentService;

/**
 * 排期格内容槽 + 内容库。
 * 内容接口与勾选接口分开：改内容不碰排期版本号，不会和勾选的乐观锁互相打架。
 */
final class ContentController
{
    private ContentService $contents;

    public function __construct()
    {
        $this->contents = new ContentService();
    }

    /** PATCH /api/slots/{id}/content */
    public function slotContent(Request $request, array $args): array
    {
        return $this->contents->saveSlot((int) $args['id'], $request->body);
    }

    /** DELETE /api/slots/{id}/content */
    public function clearSlot(Request $request, array $args): array
    {
        return $this->contents->clearSlot((int) $args['id']);
    }

    /** POST /api/slots/{id}/content/reuse */
    public function reuseSlot(Request $request, array $args): array
    {
        return $this->contents->reuseSlot((int) $args['id']);
    }

    /** GET /api/contents */
    public function listLibrary(Request $request): array
    {
        return $this->contents->listLibrary($request->query);
    }

    /** POST /api/contents */
    public function createLibrary(Request $request): array
    {
        return ['content' => $this->contents->createLibrary($request->body)];
    }

    /** PATCH /api/contents/{id} */
    public function updateLibrary(Request $request, array $args): array
    {
        return ['content' => $this->contents->updateLibrary((int) $args['id'], $request->body)];
    }

    /** DELETE /api/contents/{id} */
    public function deleteLibrary(Request $request, array $args): array
    {
        return $this->contents->deleteLibrary((int) $args['id']);
    }

    /** POST /api/contents/{id}/published {published:true|false} —— 标记已发 / 取消已发 */
    public function setPublished(Request $request, array $args): array
    {
        $published = !empty($request->body['published']);
        return ['content' => $this->contents->setPublished((int) $args['id'], $published)];
    }

    /** POST /api/contents/{id}/analysis —— 排队等 AI 分析（后台一次一条） */
    public function requestAnalysis(Request $request, array $args): array
    {
        $analysis = new ContentAnalysisService();
        return [
            'analysis' => $analysis->request((int) $args['id']),
            'queue' => $analysis->queueState(),
        ];
    }

    /** GET /api/contents/{id}/analysis —— 查看分析结果 */
    public function showAnalysis(Request $request, array $args): array
    {
        return ['analysis' => (new ContentAnalysisService())->result((int) $args['id'])];
    }

    /** GET /api/contents/analysis/queue —— 排队几条、分析中几条 */
    public function analysisQueue(Request $request): array
    {
        return ['queue' => (new ContentAnalysisService())->queueState()];
    }

    /**
     * POST /api/contents/batch {ids:[], action}
     * 内容库多选后的批量操作：publish 标记已发 / unpublish 取消已发 / analyze 排队分析 / delete 删除。
     */
    public function batch(Request $request): array
    {
        $action = (string) ($request->body['action'] ?? '');
        $ids = $request->body['ids'] ?? null;
        if (!is_array($ids)) {
            throw ApiException::unprocessable('ids 必须是数组');
        }

        switch ($action) {
            case 'publish':
                $n = $this->contents->batchSetPublished($ids, true);
                return [
                    'action' => $action,
                    'affected' => $n,
                    'message' => $n > 0 ? '已把 ' . $n . ' 条标记为已发' : '选中的内容都已经是已发',
                ];
            case 'unpublish':
                $n = $this->contents->batchSetPublished($ids, false);
                return [
                    'action' => $action,
                    'affected' => $n,
                    'message' => $n > 0 ? '已取消 ' . $n . ' 条的已发标记' : '选中的内容都还没标记已发',
                ];
            case 'analyze':
                $res = (new ContentAnalysisService())->requestMany($ids);
                $message = $res['queued'] > 0
                    ? '已排进后台队列 ' . $res['queued'] . ' 条'
                        . ($res['skipped'] > 0 ? '，另有 ' . $res['skipped'] . ' 条已经在队列里' : '')
                    : ($res['skipped'] > 0 ? '选中的内容都已经在队列里了' : '没有可以排队的条目');
                return ['action' => $action, 'queued' => $res['queued'], 'skipped' => $res['skipped'],
                    'missing' => $res['missing'], 'queue' => $res['queue'], 'message' => $message];
            case 'delete':
                $n = $this->contents->batchDeleteLibrary($ids);
                return ['action' => $action, 'affected' => $n, 'message' => '已删除 ' . $n . ' 条'];
            default:
                throw ApiException::unprocessable('不支持的批量操作：' . ($action === '' ? '（没填）' : $action));
        }
    }

    /** POST /api/contents/analysis/pump {limit} —— 页面开着时顺手处理一条；关掉页面靠计划任务 */
    public function pumpAnalysis(Request $request): array
    {
        // 调模型可能要几十秒：先把会话锁放开，别把页面上的其它请求卡住
        Auth::releaseSession();
        $limit = isset($request->body['limit']) ? (int) $request->body['limit'] : 1;
        $analysis = new ContentAnalysisService();
        $res = $analysis->pump($limit);
        return [
            'pumped' => $res === null ? [] : $res['processed'],
            'queue' => $res === null ? $analysis->queueState() : $res['queue'],
        ];
    }

    /** GET /api/contents/import/template?format=xlsx|md|json|csv */
    public function importTemplate(Request $request): RawResponse
    {
        $format = (string) $request->queryParam('format', 'xlsx');
        $tpl = (new ContentImportService())->template($format);
        return new RawResponse($tpl['bytes'], $tpl['content_type'], $tpl['filename']);
    }

    /** POST /api/contents/import {format, filename, content_base64} */
    public function import(Request $request): array
    {
        $format = (string) ($request->body['format'] ?? '');
        $filename = isset($request->body['filename']) ? (string) $request->body['filename'] : null;
        $base64 = (string) ($request->body['content_base64'] ?? '');
        if ($base64 === '') {
            throw ApiException::unprocessable('没有收到文件内容');
        }
        if (strlen($base64) > (int) (ContentImportService::MAX_BYTES * 1.4)) {
            throw ApiException::unprocessable('文件太大：一次最多 8 MB');
        }
        $bytes = base64_decode($base64, true);
        if ($bytes === false) {
            throw ApiException::unprocessable('文件内容读不出来，请重新选择文件');
        }
        return (new ContentImportService())->import($format, $bytes, $filename);
    }
}
