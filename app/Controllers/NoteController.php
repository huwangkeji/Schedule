<?php
declare(strict_types=1);

namespace App\Controllers;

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
}
