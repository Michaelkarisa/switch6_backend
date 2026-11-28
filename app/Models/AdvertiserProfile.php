<?php

namespace App\Models;

use Illuminate\Support\Facades\Storage;

/** What an advertiser told us they will advertise, plus licensing and league-sponsor vetting state. */
class AdvertiserProfile extends BaseUuidModel
{
    protected $table = 'advertiser_profiles';

    /** Categories an advertiser can declare. Ads must stay within the declared category. */
    public const CATEGORIES = [
        'betting'    => 'Betting & gaming',
        'alcohol'    => 'Alcohol & tobacco',
        'telecom'    => 'Telecom & internet',
        'finance'    => 'Banking, SACCO & insurance',
        'retail'     => 'Retail & e-commerce',
        'fmcg'       => 'Food & beverages',
        'education'  => 'Education & training',
        'health'     => 'Health & wellness',
        'automotive' => 'Automotive',
        'other'      => 'Other',
    ];

    /** Categories that need a licence copy on file before any ad can run. */
    public const LICENSED_CATEGORIES = ['betting'];

    protected $fillable = [
        'user_id', 'business_name', 'category', 'advertising_summary', 'website',
        'license_number', 'license_path', 'license_verified_at', 'license_verified_by',
        'policy_accepted_at', 'league_sponsor_requested_at', 'league_sponsor_approved_at',
        'league_sponsor_approved_by',
        'vetting_status', 'vetted_at', 'vetted_by', 'vetting_notes', 'violation_reason', 'violation_at',
    ];

    protected $casts = [
        'license_verified_at'         => 'datetime',
        'policy_accepted_at'          => 'datetime',
        'league_sponsor_requested_at' => 'datetime',
        'league_sponsor_approved_at'  => 'datetime',
        'vetted_at'                   => 'datetime',
        'violation_at'                => 'datetime',
    ];

    protected $appends = ['category_label', 'license_url', 'requires_license', 'is_league_sponsor'];

    protected $hidden = ['license_path'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getCategoryLabelAttribute(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst((string) $this->category);
    }

    public function getRequiresLicenseAttribute(): bool
    {
        return in_array($this->category, self::LICENSED_CATEGORIES, true);
    }

    public function getIsLeagueSponsorAttribute(): bool
    {
        return $this->isApproved() && $this->league_sponsor_approved_at !== null;
    }

    public function getLicenseUrlAttribute(): ?string
    {
        return $this->license_path ? Storage::disk('public')->url($this->license_path) : null;
    }

    public function isApproved(): bool
    {
        return $this->vetting_status === 'approved';
    }

    /**
     * An advertiser may run ads only once an admin has vetted them as real (vetting_status = approved),
     * and, for licensed categories such as betting, has verified the licence too.
     */
    public function canAdvertise(): bool
    {
        return $this->isApproved() && (! $this->requires_license || $this->license_verified_at !== null);
    }

    /** Why this advertiser can't advertise right now, in words the advertiser can read. */
    public function blockedReason(): ?string
    {
        return match (true) {
            $this->vetting_status === 'suspended' => 'Your advertiser account was suspended for a policy violation.',
            $this->vetting_status === 'rejected'  => 'Your advertiser details could not be verified' . ($this->vetting_notes ? ": {$this->vetting_notes}" : '.'),
            $this->vetting_status !== 'approved'  => 'Your account is being reviewed. You can start advertising once an admin verifies your details.',
            $this->requires_license && $this->license_verified_at === null => 'Your licence is still being verified.',
            default => null,
        };
    }
}
