<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EnforcementCounty extends Model
{
    protected $fillable = ['region_id', 'name', 'is_active', 'created_by'];

    protected $casts = ['is_active' => 'boolean'];

    public function region(): BelongsTo
    {
        return $this->belongsTo(EnforcementTaxRegion::class, 'region_id');
    }

    public function districts(): HasMany
    {
        return $this->hasMany(EnforcementDistrict::class, 'county_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
