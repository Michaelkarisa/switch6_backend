<?php

namespace App\Models;

use Illuminate\Support\Facades\Storage;

class Advertisement extends BaseUuidModel
{
    protected $table = 'advertisements';

    protected $fillable = [
        'user_id',
        'file_type',
        'file_path',
        'title',
        'duration',
        'period',
        'periods',
        'status',
        'end_date',
        'target_tags',
        'payment_id',
        'campaign_type',
        'broadcaster_id',
        'price',
        'match_count',
        'ad_format',
        'width',
        'height',
        'content_category',
        'banner_type',
        'banner_details',
        'stopped_reason',
        'stopped_at',
    ];

    /** Public URL of the creative, so the UI can show a thumbnail. */
    protected $appends = ['file_url'];

    public function getFileUrlAttribute(): ?string
    {
        return $this->file_path ? Storage::disk('public')->url($this->file_path) : null;
    }

    protected $casts = [
        'target_tags' => 'array',
        'periods' => 'array',
        'banner_details' => 'array',
        'width' => 'integer',
        'height' => 'integer',
        'end_date' => 'date',
    ];

    public function events()
    {
        return $this->hasMany(AdEvent::class);
    }

    public function user(){
        return $this->belongsTo(User::class,'user_id');
    }
    
   public function payment()
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
    public function bids()
    {
        return $this->hasMany(MatchBid::class);
    }

    public function broadcaster()
    {
        return $this->belongsTo(User::class, 'broadcaster_id');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeForUser($query, string $userId)
    {
        return $query->where('user_id', $userId);
    }
}