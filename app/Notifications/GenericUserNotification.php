<?php

namespace App\Notifications;

/** A plain title + message (+ optional kind / match_id) for anything without a dedicated class. */
class GenericUserNotification extends LoggedNotification
{
    public function __construct(private array $data) {}

    public function payload(): array
    {
        return [
            'type'     => $this->data['type'] ?? 'user.notification',
            'kind'     => $this->data['kind'] ?? $this->data['type'] ?? 'info',
            'title'    => $this->data['title'] ?? 'Notification',
            'message'  => $this->data['message'] ?? '',
            'match_id' => $this->data['match_id'] ?? null,
        ] + array_diff_key($this->data, array_flip(['type', 'kind', 'title', 'message', 'match_id']));
    }

    public function externalChannels(object $notifiable): array
    {
        return ($this->data['email'] ?? false) ? ['mail'] : [];
    }
}
