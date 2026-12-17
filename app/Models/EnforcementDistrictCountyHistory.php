<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnforcementDistrictCountyHistory extends Model
{
    protected $table = 'enforcement_district_county_history';

    protected $fillable = [
        'district_id',
        'region_id',
        'previous_county_id',
        'county_id',
        'recommendation_id',
        'submitted_by',
        'decided_by',
        'status',
        'reason',
        'submitted_at',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(EnforcementDistrict::class, 'district_id');
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(EnforcementTaxRegion::class, 'region_id');
    }

    public function county(): BelongsTo
    {
        return $this->belongsTo(EnforcementCounty::class, 'county_id');
    }

    public function previousCounty(): BelongsTo
    {
        return $this->belongsTo(EnforcementCounty::class, 'previous_county_id');
    }

    public function recommendation(): BelongsTo
    {
        return $this->belongsTo(EnforcementOrgRecommendation::class, 'recommendation_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
