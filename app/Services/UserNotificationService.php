<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Reads the local notifications table for the bell. The web app polls this every 5 seconds, 10 at a time;
 * "Load more" asks for the next page.
 */
class UserNotificationService
{
    /** @return array{items: array, meta: array} */
    public function page(User $user, int $page, int $perPage, bool $unreadOnly = false): array
    {
        $perPage = max(1, min(50, $perPage));
        $query = $user->notifications()->latest();
        if ($unreadOnly) {
            $query->whereNull('read_at');
        }

        $p = $query->paginate($perPage, ['*'], 'page', max(1, $page));

        return [
            'items' => $p->getCollection()->map(fn (DatabaseNotification $n) => $this->shape($n))->values()->all(),
            'meta'  => [
                'current_page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage(),
                'has_more' => $p->hasMorePages(), 'unread_count' => $user->unreadNotifications()->count(),
            ],
        ];
    }

    private function shape(DatabaseNotification $n): array
    {
        $data = (array) $n->data;

        return [
            'id' => $n->id,
            'kind' => (string) ($data['kind'] ?? $data['type'] ?? $this->kindFromClass($n->type)),
            'title' => (string) ($data['title'] ?? $this->titleFromClass($n->type)),
            'message' => (string) ($data['message'] ?? $data['body'] ?? ''),
            'match_id' => $data['match_id'] ?? null,
            'data' => $data, 'read' => $n->read_at !== null, 'read_at' => $n->read_at, 'created_at' => $n->created_at,
        ];
    }

    private function kindFromClass(string $class): string
    {
        $name = strtolower(class_basename($class));

        return match (true) { str_contains($name, 'payment') => 'payment', str_contains($name, 'match') => 'match', default => 'info' };
    }

    private function titleFromClass(string $class): string
    {
        return trim(preg_replace('/(?<!^)[A-Z]/', ' $0', str_replace('Notification', '', class_basename($class))));
    }
}
