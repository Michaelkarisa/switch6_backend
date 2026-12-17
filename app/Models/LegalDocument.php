<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class LegalDocument extends Model
{
    use HasUuids;

    public $timestamps = false;
    protected $fillable = ['type', 'version', 'title', 'effective_date', 'sections', 'summary'];
    protected $casts = ['sections' => 'array', 'summary' => 'array', 'effective_date' => 'date:Y-m-d'];

    /** The version in force today. */
    public static function current(string $type): ?self
    {
        return static::where('type', $type)->whereDate('effective_date', '<=', now())
            ->orderByDesc('effective_date')->orderByDesc('version')->first();
    }
}
