<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{

    /**
     * Roles/permissions are created on the 'api' guard (Sanctum). Without this Spatie looks at the
     * default web guard and hasRole() / assignRole() / role() scopes silently miss every role.
     */
    protected string $guard_name = 'api';
    protected $table = 'users';

    use HasRoles;
    use HasApiTokens, HasUuids, Notifiable, SoftDeletes;

    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'name',
        'phone',
        'email',
        'password',
        'isverified',
        'verification_date',
        'role',
        'status',
        'rank',
        'game_type',
        'country',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'isverified'        => 'boolean',
        'verification_date' => 'datetime',
        'role'              => 'string',
    ];

    // ── Relationships ─────────────────────────────────────────────────────

    public function logins()
    {
        return $this->hasMany(Login::class);
    }

    public function matches()
    {
        return $this->hasMany(MatchModel::class, 'author_id');
    }

    public function matchViews()
    {
        return $this->hasMany(MatchViews::class);
    }

    public function subscriptions()
    {
        return $this->hasMany(UserPlanSubscription::class);
    }

    public function advertiserProfile()
    {
        return $this->hasOne(AdvertiserProfile::class);
    }

    public function settings()
    {
        return $this->hasOne(Setting::class);
    }

    public function payments()
   {
       return $this->hasMany(Payment::class,'user_id');
    }

    // ── Plan helpers ──────────────────────────────────────────────────────

    /**
     * The user's current active subscription (most recent).
     */
    public function activeSubscription()
    {
        return $this->hasOne(UserPlanSubscription::class)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->latestOfMany('starts_at');
    }

    /**
     * The plan the user actually gets. A PAID subscription always wins: someone who bought Standard
     * is on Standard even while still inside the free trial window. The free Pro trial only applies
     * to people with no active subscription.
     */
    public function matchPasses()
    {
        return $this->hasMany(MatchPass::class);
    }

    /** A pass the user paid for whose match hasn't finished: they are on that pass's plan until it does. */
    public function usablePass(?string $matchId = null): ?MatchPass
    {
        return $this->matchPasses()->usable()
            ->when($matchId, fn ($q) => $q->where('match_id', $matchId))
            ->with('plan')->get()->sortByDesc(fn (MatchPass $p) => $p->plan?->price)->first();
    }

    /** Streaming quality for one match: its own pass if it has one, otherwise whatever the user's plan gives. */
    public function qualityForMatch(string $matchId): ?int
    {
        return $this->usablePass($matchId)?->quality ?? $this->quality();
    }

    public function currentPlan(): ?Plan
    {
        if ($paid = $this->activeSubscription?->plan) {
            return $paid;
        }
        // No subscription: a paid match pass still gives that plan for the match it covers.
        if ($pass = $this->usablePass()) {
            return $pass->plan;
        }

        return $this->elligible() ? Plan::firstWhere('slug', 'pro') : null;
    }
    public function cameras():?int{
         $hasPlan = $this->hasActivePlan();
        if ($hasPlan) {
            $plan = $this->currentPlan();
           return $plan?->max_cameras;
        }
        return 0; 
    }

     public function quality():?int{
         // A paid subscription decides the quality; the free trial gets 720; everyone else 480.
        // (A match pass sets the quality of its own match only: see qualityForMatch().)
        if ($sub = $this->activeSubscription) {
            return $sub->quality ?? 720;
        }
        return $this->elligible() ? 720 : 480;
    }
    /**
     * Whether the user is still within the 60-day free Pro trial window
     * from account creation. Uses diffInDays rather than dayOfYear so it
     * doesn't break across year boundaries.
     */
    public function elligible(): bool
    {
        if (! $this->created_at) {
            return false;
        }

        return $this->created_at->diffInDays(Carbon::now()) <= 60;
    }

    public function hasActivePlan(): bool
    {
         $isElligble = $this->elligible();
        if($isElligble){
            return true;
        }
        return $this->activeSubscription()->exists() || $this->matchPasses()->usable()->exists();
    }

    public function planAllows(string $feature): bool
    {
        $hasPlan = $this->hasActivePlan();
        if (!$hasPlan) {
            return false;
        }
        $plan = $this->currentPlan();

        return (bool) ($plan?->{$feature} ?? false);
    }


    // ── Admin roles ───────────────────────────────────────────────────────
    // superadmin     : everything, plus managing other admins
    // admin_finance  : subscriptions, ads, payments, revenue
    // admin_content  : matches, clubs, leagues, players, referees
    public const ADMIN_ROLES = ['superadmin', 'admin_finance', 'admin_content'];

    public function isSuperAdmin(): bool
    {
        return $this->hasRole('superadmin');
    }

    public function isAnyAdmin(): bool
    {
        return $this->hasAnyRole(self::ADMIN_ROLES);
    }

    /** $scope: 'finance' | 'content'. Super admins pass every scope. */
    public function hasAdminScope(string $scope): bool
    {
        return $this->isSuperAdmin() || $this->hasRole('admin_' . $scope);
    }

    public function ads(){
        return $this->hasMany(Advertisement::class,"user_id");
    }
}
