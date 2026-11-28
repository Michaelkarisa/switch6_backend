<?php

namespace App\Services\Admin;

use App\Models\Advertisement;
use App\Models\AdvertiserProfile;
use App\Models\LeagueBid;
use App\Models\MatchBid;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\NotificationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manual vetting of advertisers by finance admins.
 *
 *  Every new advertiser starts 'pending' and can't run ads until an admin checks their details are real
 *  (a company claiming to sell drinks must not be running betting ads). pending -> approved | rejected.
 *  A later violation -> 'suspended': their ads are stopped, the account is suspended and no refund is paid.
 */
class AdvertiserVettingService
{
    public const FILTERS = ['pending_vetting', 'approved', 'rejected', 'suspended', 'pending_license', 'pending_league', 'league_sponsors'];

    public function __construct(private AuditLogService $audit, private NotificationService $notifications) {}

    /** Searchable, filterable, paginated: built for thousands of advertisers, oldest waiting first. */
    public function paginate(Request $request): LengthAwarePaginator
    {
        $q        = trim((string) $request->query('q', ''));
        $perPage  = max(5, min(100, (int) $request->query('per_page', 20)));
        $filter   = (string) $request->query('filter', '');

        $query = AdvertiserProfile::query()->with('user:id,name,email,phone,status,created_at')
            ->when($request->query('category'), fn ($w, $c) => $w->where('category', $c))
            ->when($q !== '', function ($w) use ($q) {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
                $w->where(fn ($x) => $x
                    ->where('business_name', 'like', $like)
                    ->orWhere('license_number', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like)));
            });

        match ($filter) {
            'pending_vetting' => $query->where('vetting_status', 'pending'),
            'approved'        => $query->where('vetting_status', 'approved'),
            'rejected'        => $query->where('vetting_status', 'rejected'),
            'suspended'       => $query->where('vetting_status', 'suspended'),
            'pending_license' => $query->whereIn('category', AdvertiserProfile::LICENSED_CATEGORIES)->where('vetting_status', 'approved')->whereNull('license_verified_at'),
            'pending_league'  => $query->whereNotNull('league_sponsor_requested_at')->whereNull('league_sponsor_approved_at')->where('vetting_status', 'approved'),
            'league_sponsors' => $query->whereNotNull('league_sponsor_approved_at'),
            default           => null,
        };

        // Queues are first-come-first-served; everything else newest first.
        $filter === 'pending_vetting' ? $query->oldest() : $query->latest();

        return $query->paginate($perPage)->through(fn (AdvertiserProfile $p) => $p->makeVisible('license_path'));
    }

    /** Counts for the tabs, so an admin sees how big each queue is without opening it. */
    public function counts(): array
    {
        $by = AdvertiserProfile::query()->selectRaw('vetting_status, count(*) as n')->groupBy('vetting_status')->pluck('n', 'vetting_status');

        return [
            'pending_vetting' => (int) ($by['pending'] ?? 0),
            'approved'        => (int) ($by['approved'] ?? 0),
            'rejected'        => (int) ($by['rejected'] ?? 0),
            'suspended'       => (int) ($by['suspended'] ?? 0),
            'pending_league'  => AdvertiserProfile::whereNotNull('league_sponsor_requested_at')->whereNull('league_sponsor_approved_at')->where('vetting_status', 'approved')->count(),
            'total'           => (int) $by->sum(),
        ];
    }

    /** Everything an admin needs to decide on one advertiser: profile, licence, account and track record. */
    public function detail(User $advertiser): array
    {
        $profile = $this->profileOf($advertiser)->load('user:id,name,email,phone,status,created_at')->makeVisible('license_path');

        $vetter = $profile->vetted_by ? User::find($profile->vetted_by, ['id', 'name']) : null;
        $licenseChecker = $profile->license_verified_by ? User::find($profile->license_verified_by, ['id', 'name']) : null;

        return [
            'profile'       => $profile,
            'vetted_by'     => $vetter?->name,
            'license_verified_by' => $licenseChecker?->name,
            'policy_accepted_at'  => $profile->policy_accepted_at,
            'stats' => [
                'ads_total'      => Advertisement::where('user_id', $advertiser->id)->count(),
                'ads_active'     => Advertisement::where('user_id', $advertiser->id)->where('status', 'active')->count(),
                'match_bids'     => MatchBid::where('user_id', $advertiser->id)->count(),
                'league_bids'    => LeagueBid::where('user_id', $advertiser->id)->count(),
            ],
            'recent_ads' => Advertisement::where('user_id', $advertiser->id)->latest()->limit(5)->get(['id', 'title', 'status', 'created_at']),
        ];
    }

    public function approve(User $advertiser, User $admin): AdvertiserProfile
    {
        $profile = $this->profileOf($advertiser);
        $profile->update([
            'vetting_status' => 'approved', 'vetted_at' => now(), 'vetted_by' => $admin->id,
            'vetting_notes' => null, 'violation_reason' => null, 'violation_at' => null,
        ]);

        $this->audit->log('advertiser_approved', 'advertisers', "Advertiser approved: {$profile->business_name}", [], $profile, userId: $admin->id);
        $this->notifications->notifyUser($advertiser, [
            'type' => 'advertiser.approved', 'kind' => 'success', 'title' => 'You’re approved',
            'message' => 'Your details were verified. You can now create ads.', 'email' => true,
        ]);

        return $profile->fresh();
    }

    public function reject(User $advertiser, User $admin, string $reason): AdvertiserProfile
    {
        $profile = $this->profileOf($advertiser);
        $profile->update(['vetting_status' => 'rejected', 'vetted_at' => now(), 'vetted_by' => $admin->id, 'vetting_notes' => $reason]);

        $this->audit->log('advertiser_rejected', 'advertisers', "Advertiser rejected: {$profile->business_name}", ['reason' => $reason], $profile, userId: $admin->id);
        $this->notifications->notifyUser($advertiser, [
            'type' => 'advertiser.rejected', 'kind' => 'alert', 'title' => 'We couldn’t verify your details',
            'message' => $reason, 'email' => true,
        ]);

        return $profile->fresh();
    }

    /**
     * A policy violation (e.g. betting ads from a "beverages" company). All of the advertiser's ads stop,
     * the account is suspended and no refund is paid (BidRefundService honours the suspended status).
     *
     * @return array{profile: AdvertiserProfile, ads_stopped: int}
     */
    public function reportViolation(User $advertiser, User $admin, string $reason): array
    {
        $profile = $this->profileOf($advertiser);

        $stopped = DB::transaction(function () use ($advertiser, $profile, $reason, $admin) {
            $profile->update([
                'vetting_status' => 'suspended', 'violation_reason' => $reason, 'violation_at' => now(),
                'league_sponsor_approved_at' => null,
            ]);

            $stopped = Advertisement::where('user_id', $advertiser->id)
                ->whereNotIn('status', ['stopped', 'expired'])
                ->update(['status' => 'stopped', 'stopped_reason' => $reason, 'stopped_at' => now()]);

            $advertiser->update(['status' => 'suspended']);
            $advertiser->tokens()->delete();

            $this->audit->log('advertiser_violation', 'advertisers', "Advertiser suspended for a violation: {$profile->business_name}",
                ['reason' => $reason, 'ads_stopped' => $stopped], $profile, userId: $admin->id);

            return $stopped;
        });

        $this->notifications->notifyUser($advertiser, [
            'type' => 'advertiser.suspended', 'kind' => 'alert', 'title' => 'Account suspended',
            'message' => "Your ads were stopped and your account suspended for a policy violation: {$reason}. No refund is due.", 'email' => true,
        ]);

        return ['profile' => $profile->fresh(), 'ads_stopped' => $stopped];
    }

    public function verifyLicense(User $advertiser, User $admin): AdvertiserProfile
    {
        $profile = $this->profileOf($advertiser);
        $profile->update(['license_verified_at' => now(), 'license_verified_by' => $admin->id]);

        $this->audit->log('license_verified', 'advertisers', "Licence verified for {$profile->business_name}", [], $profile, userId: $admin->id);
        $this->notifications->notifyUser($advertiser, ['type' => 'advertiser.license', 'kind' => 'success', 'title' => 'Licence verified', 'message' => 'Your licence has been verified.']);

        return $profile->fresh();
    }

    /** Advertisers apply for league sponsorship; an admin approves, and only vetted advertisers can be approved. */
    public function approveLeagueSponsor(User $advertiser, User $admin): AdvertiserProfile
    {
        $profile = $this->profileOf($advertiser);

        if (! $profile->canAdvertise()) {
            throw ValidationException::withMessages(['advertiser' => ['Vet the advertiser (and verify their licence) before approving league sponsorship.']]);
        }
        if (! $profile->league_sponsor_requested_at) {
            throw ValidationException::withMessages(['advertiser' => ['This advertiser has not applied for league sponsorship.']]);
        }

        $profile->update(['league_sponsor_approved_at' => now(), 'league_sponsor_approved_by' => $admin->id]);

        $this->audit->log('league_sponsor_approved', 'advertisers', "League sponsor approved: {$profile->business_name}", [], $profile, userId: $admin->id);
        $this->notifications->notifyUser($advertiser, ['type' => 'advertiser.league', 'kind' => 'success', 'title' => 'League sponsor approved', 'message' => 'You can now bid for league sponsorship slots.']);

        return $profile->fresh();
    }

    public function revokeLeagueSponsor(User $advertiser, User $admin): AdvertiserProfile
    {
        $profile = $this->profileOf($advertiser);
        $profile->update(['league_sponsor_approved_at' => null, 'league_sponsor_approved_by' => null, 'league_sponsor_requested_at' => null]);

        $this->audit->log('league_sponsor_revoked', 'advertisers', "League sponsor revoked: {$profile->business_name}", [], $profile, userId: $admin->id);

        return $profile->fresh();
    }

    private function profileOf(User $user): AdvertiserProfile
    {
        return AdvertiserProfile::where('user_id', $user->id)->firstOrFail();
    }
}
