<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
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
}
