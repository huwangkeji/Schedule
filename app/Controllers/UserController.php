<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Services\AuditService;
use App\Services\UserService;

/**
 * 用户管理与操作日志（仅管理员）。
 */
final class UserController
{
    private UserService $users;
    private AuditService $audit;

    public function __construct()
    {
        $this->users = new UserService();
        $this->audit = new AuditService();
    }

    /** GET /api/users */
    public function list(): array
    {
        return ['users' => $this->users->listAll()];
    }

    /** POST /api/users */
    public function create(Request $request): array
    {
        return ['user' => $this->users->create($request->body)];
    }

    /** PATCH /api/users/{id} */
    public function update(Request $request, array $args): array
    {
        return ['user' => $this->users->update((int) ($args['id'] ?? 0), $request->body)];
    }

    /** GET /api/audit-logs */
    public function logs(Request $request): array
    {
        return $this->audit->list($request->query);
    }
}
