<?php

namespace App\Services;

use App\Models\AdvertiserProfile;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** An advertiser's own profile and their application to sponsor leagues. */
class AdvertiserProfileService
{
    public function __construct(private NotificationService $notifications) {}

    public function profileFor(User $user): ?AdvertiserProfile
    {
        return $user->advertiserProfile;
    }

    /** Advertisers must apply before they can bid on leagues; a finance admin then approves. */
    public function applyForLeagueSponsor(User $user): AdvertiserProfile
    {
        $profile = $user->advertiserProfile;

        if (! $profile) {
            throw ValidationException::withMessages(['profile' => ['Complete your advertiser profile first.']]);
        }
        if (! $profile->canAdvertise()) {
            throw ValidationException::withMessages(['profile' => [$profile->blockedReason() ?? 'You can’t apply yet.']]);
        }
        if ($profile->is_league_sponsor) {
            return $profile;
        }
        if ($profile->league_sponsor_requested_at) {
            return $profile;
        }

        $profile->update(['league_sponsor_requested_at' => now()]);
        $this->notifications->notifyRole('admin_finance', [
            'type' => 'advertiser.league_application', 'kind' => 'info', 'title' => 'League sponsor application',
            'message' => "{$profile->business_name} applied to sponsor leagues.",
        ]);

        return $profile->fresh();
    }
}
