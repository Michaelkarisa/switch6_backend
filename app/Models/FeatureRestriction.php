<?php

namespace App\Models;

/** Never soft-deleted: a restriction is lifted (recorded), a verification is a permanent record. */
class FeatureRestriction extends BaseAppendOnlyModel
{
    protected $table = 'feature_restrictions';

    protected $fillable = ['feature', 'scope', 'user_id', 'criteria', 'reason', 'is_active', 'created_by', 'lifted_by', 'lifted_at', 'lift_note'];

    protected $casts = [
        'criteria'  => 'array',
        'is_active' => 'boolean',
        'lifted_at' => 'datetime',
    ];

    public function user()      { return $this->belongsTo(User::class, 'user_id'); }
    public function creator()   { return $this->belongsTo(User::class, 'created_by'); }
    public function lifter()    { return $this->belongsTo(User::class, 'lifted_by'); }
}
