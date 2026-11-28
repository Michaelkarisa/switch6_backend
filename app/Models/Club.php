<?php

namespace App\Models;

class Club extends BaseUuidModel
{
    protected $table = 'clubs';

    protected $fillable = [
        'name',
        'display_name',
        'city',
        'founded_year',
        'stadium',
        'jersey_color',
        'gk_jersey_color',
        'logo_url',
        'author_id',
        'slug',
        'edit_policy',
    ];

    public const EDIT_POLICIES = ['owner', 'selected', 'any'];

    protected $casts = [
        'founded_year' => 'integer',
        'jersey_color' => 'integer',
        'gk_jersey_color' => 'integer',
    ];
    protected $hidden = [
        'author_id',
    ];

    protected $appends = ['is_owner', 'can_edit'];

    public function getIsOwnerAttribute(): bool
    {
        $user = auth('sanctum')->user();

        return $user !== null && $this->author_id === $user->id;
    }

    public function getCanEditAttribute(): bool
    {
        $user = auth('sanctum')->user();

        return $user !== null && $this->canBeEditedBy($user);
    }

    public function players()
    {
        return $this->hasMany(Player::class);
    }

    public function homeMatches()
    {
        return $this->hasMany(MatchModel::class, 'home_club_id');
    }

    public function awayMatches()
    {
        return $this->hasMany(MatchModel::class, 'away_club_id');
    }

    public function lineups()
    {
        return $this->hasMany(Lineup::class);
    }

    public function scorers()
    {
        return $this->hasMany(Scorer::class);
    }

    /** Broadcasters the owner allowed to edit this club when edit_policy = 'selected'. */
    public function editors()
    {
        return $this->belongsToMany(User::class, 'club_editors', 'club_id', 'user_id')->withTimestamps();
    }

    /**
     * Who may modify this club (and its players)?
     *   owner    : only the author
     *   selected : the author plus the broadcasters they picked
     *   any      : any broadcaster
     * Admins (content / super) can always edit.
     */
    public function canBeEditedBy(User $user): bool
    {
        if ($user->hasAdminScope('content')) {
            return true;
        }
        if ($this->author_id === null || $this->author_id === $user->id) {
            return true;
        }

        return match ($this->edit_policy ?? 'owner') {
            'any'      => $user->hasRole('broadcaster'),
            'selected' => $this->editors()->where('users.id', $user->id)->exists(),
            default    => false,
        };
    }

    public function managers(){

    return $this->hasMany(ClubManager::class);
    }
}
