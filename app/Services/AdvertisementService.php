<?php

namespace App\Services;

use App\Models\Advertisement;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AdvertisementService
{
    public function __construct(
        private AdTargetingService $targeting,
        private AuditLogService    $audit,
        private PaymentService     $payment,
        private AdPricingService   $pricing
    ) {}

    /**
     * List advertisements for the authenticated user.
     * Admins see all; advertisers/broadcasters see only their own.
     */
    public function listForUser(User $user)
    {
        $query = Advertisement::withCount([
                'events',
                'events as impressions_count'   => fn ($q) => $q->where('event_type', 'injected'),
                'events as matches_served_count' => fn ($q) => $q->where('event_type', 'injected')
                    ->select(\Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT match_id)')),
            ])
            ->with('payment:id,status')
            ->latest();

        // Admins see everything — filter by creator for other roles
        if (! $user->hasRole('admin') && ! $user->hasRole('superadmin')) {
            $query->where('user_id', $user->id);
        }

        return $query->get();
    }

    /**
     * Create an advertisement from uploaded file or URL.
     */
    public function create(array $data, ?User $user = null): Advertisement
    {
        $duration = (int) ($data['duration'] ?? 15);

        // Bought by slot + match count (new flow) — otherwise the legacy flat price.
        $periods    = ! empty($data['periods']) ? $this->pricing->normalisePeriods((array) $data['periods']) : [];
        $matchCount = $periods ? max(1, (int) ($data['match_count'] ?? 1)) : null;
        $price      = $periods
            ? $this->pricing->generalSlotsPrice($data['file_type'], $duration, $periods, $matchCount)
            : $this->pricing->generalCampaignPrice($data['file_type'], $duration);

        $pay = [
            'amount'   => $price,
            'currency' => $data['currency'] ?? 'KES',
            'details'  => $data['details'] ?? [],
            'method'   => $data['method'] ?? 'mpesa',
            'type'     => 'advertisement',
        ];
        $payment_id = $this->payment->pay($user, $pay);
        $payload = [
            'payment_id'    => $payment_id,
            'title'         => $data['title'],
            'file_type'     => $data['file_type'],
            'duration'      => $duration,
            'period'        => $periods ? null : ($data['period'] ?? null),
            'periods'       => $periods ?: null,
            'match_count'   => $matchCount,
            'end_date'      => $data['end_date']    ?? null,
            'status'        => 'pending', // active once payment confirmed
            'target_tags'   => isset($data['target_tags']) ? (array) $data['target_tags'] : null,
            'user_id'       => $user?->id,
            'campaign_type' => 'general',
            'price'         => $price,
            'broadcaster_id' => (! empty($data['self_advertise']) && $user?->hasRole('broadcaster'))
                ? $user->id
                : null,
        ];

        // Handle file upload
        if (isset($data['file']) && $data['file'] instanceof \Illuminate\Http\UploadedFile) {
            $path = $data['file']->store('ads', 'public');
            $payload['file_path'] = $path;
        } else {
            $payload['file_path'] = $data['file_path'] ?? '';
        }
        $ad = Advertisement::create($payload);

        $this->audit->log('created', 'advertisements', 'Advertisement created', [
            'ad_id' => $ad->id,
            'title' => $ad->title,
        ], $ad, userId: $user?->id);

        return $ad;
    }

    /**
     * Pay for an advertisement that isn't paid yet and send the M-Pesa prompt.
     *  • it already has a payment (failed, or never answered) → that payment is retried
     *  • it has none (the first attempt never got created)    → a payment is created and linked
     */
    public function startPayment(Advertisement $ad, User $user, string $phone): Payment
    {
        $stop = fn (string $message, int $code = 422) =>
            abort(response()->json(['success' => false, 'message' => $message, 'data' => null], $code));

        if ($ad->user_id !== $user->id) {
            $stop('You do not own this advertisement', 403);
        }
        if (! in_array($ad->status, ['pending', 'payment_failed'], true)) {
            $stop('This advertisement does not need a payment.');
        }

        if ($ad->payment_id && $ad->payment) {
            return $this->payment->retry($ad->payment, $user, $phone);
        }

        if ($ad->campaign_type === 'bid') {
            $stop('This bid campaign has no payment to retry. Please contact support.');
        }
        if ((int) $ad->price <= 0) {
            $stop('This advertisement has no amount to pay.');
        }

        $paymentId = DB::transaction(function () use ($ad, $user, $phone) {
            $paymentId = $this->payment->pay($user, [
                'amount'   => (int) $ad->price,
                'currency' => 'KES',
                'details'  => ['phone' => $phone],
                'method'   => 'mpesa',
                'type'     => 'advertisement',
            ]);

            if (! $paymentId) {
                throw ValidationException::withMessages([
                    'payment' => ['Could not send the M-Pesa prompt. Please try again.'],
                ]);
            }

            $ad->update(['payment_id' => $paymentId, 'status' => 'pending']);

            return $paymentId;
        });

        $this->audit->log('payment_started', 'advertisements', 'M-Pesa prompt sent',
            ['ad_id' => $ad->id, 'payment_id' => $paymentId], $ad, userId: $user->id);

        return Payment::findOrFail($paymentId);
    }

    /**
     * Owner (or admin) pause / resume. Only active <-> paused: an unpaid ad can't be
     * activated this way, and an expired one can't be revived.
     */
    public function setOwnerStatus(Advertisement $ad, string $status, User $user): Advertisement
    {
        $isAdmin = $user->hasRole('admin') || $user->hasRole('superadmin');

        if (! $isAdmin && $ad->user_id !== $user->id) {
            abort(response()->json(['success' => false, 'message' => 'You do not own this advertisement', 'data' => null], 403));
        }

        $allowed = ($ad->status === 'active' && $status === 'paused')
                || ($ad->status === 'paused' && $status === 'active');

        if (! $allowed) {
            abort(response()->json(['success' => false, 'message' => 'An advertisement can only be paused while active, or resumed while paused.', 'data' => null], 422));
        }

        if ($status === 'active') {
            if ($ad->payment && $ad->payment->status !== 'completed') {
                abort(response()->json(['success' => false, 'message' => 'Complete the payment before resuming this advertisement.', 'data' => null], 422));
            }
            if ($ad->end_date && $ad->end_date->isPast()) {
                abort(response()->json(['success' => false, 'message' => 'This advertisement has expired.', 'data' => null], 422));
            }
        }

        $ad->update(['status' => $status]);

        $this->audit->log($status === 'paused' ? 'paused' : 'resumed', 'advertisements',
            'Advertisement ' . ($status === 'paused' ? 'paused' : 'resumed') . ' by owner',
            ['ad_id' => $ad->id], $ad, userId: $user->id);

        return $ad->fresh();
    }

    public function delete(Advertisement $ad, ?User $user = null): void
    {
        // Delete stored file if it exists locally
        if ($ad->file_path && Storage::disk('public')->exists($ad->file_path)) {
            Storage::disk('public')->delete($ad->file_path);
        }

        $id = $ad->id;
        $ad->delete();

        $this->audit->log('deleted', 'advertisements', 'Advertisement deleted', [
            'ad_id' => $id,
        ], userId: $user?->id);
    }

    public function selectForMatch(?string $matchId, ?string $period): ?Advertisement
    {
        return $this->targeting->pickBestAd($matchId, $period);
    }
}
