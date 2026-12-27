<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\NoteService;

final class NoteController
{
    private NoteService $notes;

    public function __construct()
    {
        $this->notes = new NoteService();
    }

    public function list(): array
    {
        return ['notes' => $this->notes->listAll()];
    }

    public function create(Request $request): array
    {
        return $this->notes->create($request->body);
    }

    public function update(Request $request, array $args): array
    {
        return $this->notes->update((int) $args['id'], $request->body);
    }

    public function delete(Request $request, array $args): array
    {
        return $this->notes->delete((int) $args['id']);
    }

    /**
     * POST /api/notes/batch {ids:[], action}
     * 便签多选后的批量操作：pin 置顶 / unpin 取消置顶 / delete 删除。
     */
    public function batch(Request $request): array
    {
        $action = (string) ($request->body['action'] ?? '');
        $ids = $request->body['ids'] ?? null;
        if (!is_array($ids)) {
            throw ApiException::unprocessable('ids 必须是数组');
        }

        switch ($action) {
            case 'pin':
                $n = $this->notes->batchPin($ids, true);
                return [
                    'action' => $action,
                    'affected' => $n,
                    'message' => $n > 0 ? '已置顶 ' . $n . ' 条' : '选中的便签都已经置顶',
                ];
            case 'unpin':
                $n = $this->notes->batchPin($ids, false);
                return [
                    'action' => $action,
                    'affected' => $n,
                    'message' => $n > 0 ? '已取消置顶 ' . $n . ' 条' : '选中的便签都没有置顶',
                ];
            case 'delete':
                $n = $this->notes->batchDelete($ids);
                return ['action' => $action, 'affected' => $n, 'message' => '已删除 ' . $n . ' 条便签'];
            default:
                throw ApiException::unprocessable('不支持的批量操作：' . ($action === '' ? '（没填）' : $action));
        }
    }
}
