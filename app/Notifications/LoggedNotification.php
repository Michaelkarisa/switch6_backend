<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Base for every notification the app sends.
 *
 * The local `notifications` table is the source of truth: `via()` is ALWAYS just ['database'], and the
 * notification is written synchronously (never queued), so it exists even if mail, push or any other
 * external service is down. Anything external is listed in `externalChannels()` and is delivered by
 * NotificationService separately, inside try/catch, after the local row is saved.
 */
abstract class LoggedNotification extends Notification
{
    /** What goes in the notifications.data column and what the bell shows. */
    abstract public function payload(): array;

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** Optional extra channels (e.g. ['mail'] for password resets). Never the only record of anything. */
    public function externalChannels(object $notifiable): array
    {
        return [];
    }

    public function toDatabase(object $notifiable): array
    {
        return $this->payload();
    }

    public function toArray(object $notifiable): array
    {
        return $this->payload();
    }
}
