<?php

namespace App\Services;

use App\Models\MatchModel;
use App\Models\User;
use App\Notifications\GenericUserNotification;
use App\Notifications\MatchCreatedNotification;
use App\Models\Payment;
use App\Notifications\LoggedNotification;
use App\Notifications\MatchStatusUpdatedNotification;
use App\Notifications\PaymentNotification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    public function __construct(private AuditLogService $audit) {}

    public function listForUser(User $user, int $limit = 20): Collection
    {
        return $user->notifications()
            ->latest()
            ->limit($limit)
            ->get();
    }

    public function unreadForUser(User $user, int $limit = 20): Collection
    {
        return $user->unreadNotifications()
            ->latest()
            ->limit($limit)
            ->get();
    }

    public function unreadCount(User $user): int
    {
        return $user->unreadNotifications()->count();
    }

    public function markAsRead(User $user, string $notificationId): ?DatabaseNotification
    {
        $notification = $user->notifications()->whereKey($notificationId)->first();

        if (! $notification) {
            return null;
        }

        $notification->markAsRead();

        $this->audit->log('notification_read', 'notifications', 'Notification marked as read', [
            'notification_id' => $notificationId,
        ], null, null, $user->id);

        return $notification;
    }

    public function markAllAsRead(User $user): int
    {
        $count = $user->unreadNotifications()->count();
        $user->unreadNotifications()->update(['read_at' => now()]);

        $this->audit->log('notifications_read_all', 'notifications', 'All notifications marked as read', [
            'count' => $count,
        ], null, null, $user->id);

        return $count;
    }

    public function delete(User $user, string $notificationId): bool
    {
        $notification = $user->notifications()->whereKey($notificationId)->first();

        if (! $notification) {
            return false;
        }

        $notification->delete();

        $this->audit->log('notification_deleted', 'notifications', 'Notification deleted', [
            'notification_id' => $notificationId,
        ], null, null, $user->id);

        return true;
    }

    // ── Sending ───────────────────────────────────────────────────────────
    //
    // Every notification is written to the local `notifications` table FIRST, synchronously. Only
    // after that do we try any external channel (mail, ...), each inside its own try/catch, so a mail
    // outage can never lose the record. The bell reads the local table, so nothing depends on an
    // external service being up.

    /** @param iterable<User> $users */
    public function send(iterable $users, LoggedNotification $notification): int
    {
        $saved = 0;

        foreach ($users as $user) {
            try {
                $user->notifyNow($notification, ['database']);   // the local record
                $saved++;
            } catch (\Throwable $e) {
                Log::error('Could not save notification locally', ['user_id' => $user->id, 'type' => $notification::class, 'error' => $e->getMessage()]);
                continue;
            }

            foreach ($notification->externalChannels($user) as $channel) {
                try {
                    $user->notifyNow($notification, [$channel]);
                } catch (\Throwable $e) {
                    Log::warning('External notification channel failed (local copy is saved)', [
                        'user_id' => $user->id, 'channel' => $channel, 'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $saved;
    }

    public function notifyUser(User $user, array $payload): void
    {
        $this->send([$user], new GenericUserNotification($payload));
    }

    /** @param iterable<User> $users */
    public function notifyUsers(iterable $users, array $payload): void
    {
        $count = $this->send($users, new GenericUserNotification($payload));

        $this->audit->log('notification_sent', 'notifications', 'Generic notification sent', [
            'payload' => $payload, 'recipient_count' => $count,
        ]);
    }

    /** Everyone with a given role (e.g. all finance admins). */
    public function notifyRole(string $role, array $payload): void
    {
        $this->send(User::role($role)->get(), new GenericUserNotification($payload));
    }

    /**
     * Admin broadcast: to chosen users, or everyone matching a role/status. Saved locally for each user.
     *
     * @return int number of recipients (0 when nobody matched)
     */
    public function broadcast(array $filters, string $title, string $body): int
    {
        $query = User::query();

        if (! empty($filters['user_ids'])) {
            $query->whereIn('id', $filters['user_ids']);
        } else {
            $query->when($filters['role'] ?? null, fn ($q, $r) => $q->where('role', $r));
            $query->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s));
        }

        $users = $query->get();
        if ($users->isNotEmpty()) {
            $this->notifyUsers($users, ['type' => 'admin.broadcast', 'kind' => 'info', 'title' => $title, 'message' => $body]);
        }

        return $users->count();
    }

    public function notifyMatchCreated(MatchModel $match): void
    {
        $users = $this->matchRecipients($match);

        if ($users->isEmpty()) {
            return;
        }

        $count = $this->send($users, new MatchCreatedNotification($match));

        $this->audit->log('match_created_notification_sent', 'notifications', 'Match created notification sent', [
            'match_id' => $match->id, 'recipient_count' => $count,
        ], $match);
    }

    public function notifyMatchStatusUpdated(MatchModel $match, ?string $oldStatus, string $newStatus): void
    {
        $users = $this->matchRecipients($match);

        if ($users->isEmpty()) {
            return;
        }

        $count = $this->send($users, new MatchStatusUpdatedNotification($match, $oldStatus, $newStatus));

        $this->audit->log('match_status_notification_sent', 'notifications', 'Match status notification sent', [
            'match_id' => $match->id, 'old_status' => $oldStatus, 'new_status' => $newStatus, 'recipient_count' => $count,
        ], $match);
    }

    public function notifyPayment(Payment $payment, ?string $oldStatus, string $newStatus, ?string $detail = null): void
    {
        if ($user = User::find($payment->user_id)) {
            $this->send([$user], new PaymentNotification($payment, $oldStatus, $newStatus, $detail));
        }
    }

    /** The people a match concerns: its owner (the broadcaster who created it). */
    private function matchRecipients(MatchModel $match): Collection
    {
        return $match->author_id ? User::where('id', $match->author_id)->get() : collect();
    }
}
