<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\TagService;

/**
 * 账号标签（分组）。
 */
final class TagController
{
    private TagService $tags;

    public function __construct()
    {
        $this->tags = new TagService();
    }

    /** GET /api/tags */
    public function list(): array
    {
        return ['tags' => $this->tags->listAll()];
    }

    /** POST /api/tags */
    public function create(Request $request): array
    {
        return ['tag' => $this->tags->create($request->body)];
    }

    /** PATCH /api/tags/{id} */
    public function update(Request $request, array $args): array
    {
        return ['tag' => $this->tags->update((int) ($args['id'] ?? 0), $request->body)];
    }

    /** DELETE /api/tags/{id} */
    public function remove(Request $request, array $args): array
    {
        return $this->tags->delete((int) ($args['id'] ?? 0));
    }

    /** POST /api/tags/merge */
    public function merge(Request $request): array
    {
        $source = (int) $request->input('source_id', 0);
        $target = (int) $request->input('target_id', 0);
        if ($source <= 0 || $target <= 0) {
            throw ApiException::unprocessable('请选择要合并的两个标签');
        }
        return $this->tags->merge($source, $target);
    }

    /** PATCH /api/accounts/{id}/tags */
    public function setAccountTags(Request $request, array $args): array
    {
        $accountId = (int) ($args['id'] ?? 0);
        if ($accountId <= 0) {
            throw ApiException::unprocessable('账号编号不正确');
        }
        $tagIds = $request->input('tag_ids', []);
        if (!is_array($tagIds)) {
            throw ApiException::unprocessable('tag_ids 必须是数组');
        }
        return $this->tags->setAccountTags($accountId, $tagIds);
    }
}
