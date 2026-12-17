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
        private AdPricingService   $pricing,
        private AdFormatService    $formats
    ) {}

    /**
     * List advertisements for the authenticated user.
     * Admins see all; advertisers/broadcasters see only their own.
     */
    public function listForUser(User $user)
    {
        $query = Advertisement::with('payment:id,status')
            ->latest();
        $ads = $query->get();

        // How often each ad has played and in how many matches, from stream events (ads are part of the stream).
        $plays = app(AdPlayService::class)->plays($ads->pluck('id'))->groupBy('ad_id');
        $ads->each(function ($ad) use ($plays) {
            $mine = $plays[$ad->id] ?? collect();
            $ad->setAttribute('plays_count', $mine->count());
            $ad->setAttribute('matches_served_count', $mine->pluck('match_id')->filter()->unique()->count());
        });

        return $ads;
    }

    /**
     * Advertiser campaign bought by slot. (Broadcasters cannot run general campaigns: they promote
     * on their own matches through createSelfAd().)
     */
    public function create(array $data, User $user): Advertisement
    {
        if (! $user->hasRole('advertiser')) {
            throw ValidationException::withMessages([
                'campaign' => ['Only advertisers can buy general campaigns. Broadcasters can promote on their own matches with a self ad.'],
            ]);
        }

        $profile = $this->requireAdvertiserProfile($user);
        $this->assertWithinDeclaredCategory($profile, $data['content_category'] ?? null);

        $creative = $this->resolveCreative($data);

        // Banners are payment cards for broadcasters' own donations. Advertisers run video or side images.
        if ($creative['ad_format'] === 'banner') {
            throw ValidationException::withMessages([
                'ad_format' => ['Banner ads are for broadcasters’ donation cards. Advertisers can run video or image ads.'],
            ]);
        }

        $duration = (int) ($data['duration'] ?? 15);

        $periods    = ! empty($data['periods']) ? $this->pricing->normalisePeriods((array) $data['periods'], $creative['file_type']) : [];
        $matchCount = $periods ? max(1, (int) ($data['match_count'] ?? 1)) : null;
        $price      = $periods
            ? $this->pricing->generalSlotsPrice($creative['file_type'], $duration, $periods, $matchCount)
            : $this->pricing->generalCampaignPrice($creative['file_type'], $duration);

        $paymentId = $this->payment->pay($user, [
            'amount'   => $price,
            'currency' => $data['currency'] ?? 'KES',
            'details'  => $data['details'] ?? [],
            'method'   => $data['method'] ?? 'mpesa',
            'type'     => 'advertisement',
        ]);

        $ad = Advertisement::create($creative + [
            'payment_id'       => $paymentId ?: null,
            'title'            => $data['title'],
            'file_path'        => $this->storeFile($data),
            'duration'         => $duration,
            'period'           => $periods ? null : ($data['period'] ?? null),
            'periods'          => $periods ?: null,
            'match_count'      => $matchCount,
            'end_date'         => $data['end_date'] ?? null,
            'status'           => 'pending', // active once payment confirmed
            'target_tags'      => isset($data['target_tags']) ? (array) $data['target_tags'] : null,
            'user_id'          => $user->id,
            'campaign_type'    => 'general',
            'price'            => $price,
            'content_category' => $profile->category,
        ]);

        $this->audit->log('created', 'advertisements', 'Advertisement created', [
            'ad_id' => $ad->id, 'title' => $ad->title, 'format' => $ad->ad_format,
        ], $ad, userId: $user->id);

        return $ad;
    }

    /**
     * Broadcaster self ad. Plays only on the broadcaster's own matches, in the chosen periods.
     *
     *  • Standard plan: donation banners only (free, unlimited, not counted).
     *  • Pro plan: video / image / banner ads. The first `ads.self_free_per_month` each calendar month
     *    are free; every one after that costs `ads.self_extra_price` and starts as 'pending' until paid.
     *
     * @return array{advertisement: Advertisement, billed: bool, price: int, usage: array}
     */
    public function createSelfAd(array $data, User $user): array
    {
        if (! $user->hasRole('broadcaster')) {
            throw ValidationException::withMessages(['campaign' => ['Self ads are for broadcasters.']]);
        }

        $creative   = $this->resolveCreative($data);
        $isBanner   = $creative['ad_format'] === 'banner';
        $bannerType = $isBanner ? ($data['banner_type'] ?? null) : null;
        $isDonation = $isBanner && $bannerType === 'donation';

        // A banner from a broadcaster is always a donation card (free on every plan).
        if ($isBanner && $bannerType !== 'donation') {
            throw ValidationException::withMessages([
                'banner_type' => ['Banners are donation cards only. Use a video or image for a self ad.'],
            ]);
        }
        if ($isBanner) {
            $this->assertBannerDetails($bannerType, (array) ($data['banner_details'] ?? []));
        }

        // An admin can switch off broadcasters' own sponsor ads (to stop misuse): for all, for one, or by criteria.
        if (! $isDonation) {
            app(FeatureRestrictionService::class)->assertAllowed('self_ads', $user);
        }

        if (! $isDonation && ! $user->planAllows('ads_enabled')) {
            throw ValidationException::withMessages([
                'plan' => ['Self-sponsorship ads need the Pro plan. On Standard you can post donation banners only.'],
            ]);
        }

        $periods = $this->pricing->normalisePeriods((array) ($data['periods'] ?? []), $creative['file_type']);
        $usage   = $this->selfAdUsage($user);
        $billed  = ! $isDonation && $usage['used'] >= $usage['free_limit'];
        $price   = $billed ? $usage['extra_price'] : 0;

        $paymentId = null;
        if ($billed) {
            $phone = PaymentService::cleanPhone((string) ($data['phone'] ?? ($data['details']['phone'] ?? '')));
            $paymentId = $this->payment->pay($user, [
                'amount'   => $price,
                'currency' => 'KES',
                'details'  => ['phone' => $phone],
                'method'   => 'mpesa',
                'type'     => 'advertisement',
            ]) ?: null;

            if (! $paymentId) {
                throw ValidationException::withMessages(['payment' => ['Could not send the M-Pesa prompt. Please try again.']]);
            }
        }

        $ad = Advertisement::create($creative + [
            'user_id'        => $user->id,
            'broadcaster_id' => $user->id,   // targeting only plays it on this broadcaster's matches
            'campaign_type'  => 'self',
            'payment_id'     => $paymentId,
            'title'          => $data['title'],
            'file_path'      => $this->storeFile($data),
            'duration'       => (int) ($data['duration'] ?? ($creative['ad_format'] === 'video' ? 15 : 10)),
            'periods'        => $periods,
            'price'          => $price,
            'status'         => $billed ? 'pending' : 'active',
            'end_date'       => $data['end_date'] ?? null,
            'banner_type'    => $bannerType,
            'banner_details' => $isBanner ? ($data['banner_details'] ?? null) : null,
        ]);

        $this->audit->log('self_ad_created', 'advertisements', 'Self ad created', [
            'ad_id' => $ad->id, 'billed' => $billed, 'price' => $price, 'format' => $ad->ad_format,
        ], $ad, userId: $user->id);

        return ['advertisement' => $ad, 'billed' => $billed, 'price' => $price, 'usage' => $this->selfAdUsage($user)];
    }

    /**
     * Donation banner (till / paybill / send money): the card a club shows to collect donations.
     * Free on every plan, so even Standard broadcasters can post it, and it isn't counted against the monthly allowance.
     */
    public function createDonationBanner(array $data, User $user): Advertisement
    {
        return $this->createSelfAd([
            'title' => $data['title'], 'ad_format' => 'banner', 'file' => $data['file'], 'banner_type' => 'donation',
            'banner_details' => [
                'kind' => $data['kind'], 'number' => preg_replace('/\D+/', '', $data['number']),
                'account' => $data['account'] ?? null, 'account_name' => $data['account_name'], 'tagline' => $data['tagline'] ?? null,
            ],
            'periods' => ['before_match', 'halftime', 'fulltime'], 'duration' => 10,
        ], $user)['advertisement'];
    }

    /** This month's self-ad allowance for a broadcaster. Donation banners are not counted. */
    public function selfAdUsage(User $user): array
    {
        $start = now()->startOfMonth();
        $used = Advertisement::withTrashed()
            ->where('campaign_type', 'self')
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $start)
            ->where(fn ($q) => $q->whereNull('banner_type')->orWhere('banner_type', '!=', 'donation'))
            ->where('status', '!=', 'payment_failed')
            ->count();

        $free = (int) config('ads.self_free_per_month', 10);

        return [
            'used'            => $used,
            'free_limit'      => $free,
            'free_remaining'  => max(0, $free - $used),
            'extra_price'     => (int) config('ads.self_extra_price', 50),
            'ads_enabled'     => $user->planAllows('ads_enabled'),
            'resets_at'       => $start->copy()->addMonth()->toIso8601String(),
            'currency'        => 'KES',
        ];
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array{ad_format:string,file_type:string,width:?int,height:?int} */
    private function resolveCreative(array $data): array
    {
        $format = $data['ad_format'] ?? ($data['file_type'] ?? 'image');
        $file   = ($data['file'] ?? null) instanceof \Illuminate\Http\UploadedFile ? $data['file'] : null;

        return $this->formats->resolve(
            (string) $format,
            $file,
            isset($data['width'])  ? (int) $data['width']  : null,
            isset($data['height']) ? (int) $data['height'] : null,
        );
    }

    private function storeFile(array $data): string
    {
        if (($data['file'] ?? null) instanceof \Illuminate\Http\UploadedFile) {
            return $data['file']->store('ads', 'public');
        }

        return $data['file_path'] ?? '';
    }

    private function requireAdvertiserProfile(User $user): \App\Models\AdvertiserProfile
    {
        $profile = $user->advertiserProfile;

        if (! $profile) {
            throw ValidationException::withMessages([
                'profile' => ['Complete your advertiser profile (what you will advertise) before posting ads.'],
            ]);
        }
        if (! $profile->canAdvertise()) {
            throw ValidationException::withMessages(['vetting' => [$profile->blockedReason() ?? 'You can’t advertise yet.']]);
        }

        return $profile;
    }

    /** Ads outside the advertiser's declared topic are refused. */
    private function assertWithinDeclaredCategory(\App\Models\AdvertiserProfile $profile, ?string $category): void
    {
        if ($category !== null && $category !== $profile->category) {
            throw ValidationException::withMessages([
                'content_category' => ["You registered to advertise {$profile->category_label}. Ads outside that topic are not allowed and can lead to removal and suspension."],
            ]);
        }
    }

    private function assertBannerDetails(?string $type, array $details): void
    {
        if (! in_array($type, ['paybill', 'till', 'donation', 'custom'], true)) {
            throw ValidationException::withMessages(['banner_type' => ['Choose pay bill, till, donation or custom for a banner.']]);
        }

        $need = match ($type) {
            'paybill'  => ['paybill', 'account'],
            'till'     => ['till'],
            'donation' => ['number'],
            default    => [],
        };

        foreach ($need as $field) {
            if (empty($details[$field])) {
                throw ValidationException::withMessages(["banner_details.{$field}" => ["Enter the {$field} for this banner."]]);
            }
        }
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

        if (in_array($ad->campaign_type, ['bid', 'league'], true)) {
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
        $isAdmin = $user->isAnyAdmin();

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
