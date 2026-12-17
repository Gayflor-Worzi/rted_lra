<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An approved organizational revenue target for a division or a section.
 *
 * Organizational targets are never derived by summing staff targets; they are
 * recorded and approved on their own. Revenue Performance compares verified
 * collections against the approved target for the selected period.
 */
class RevenueTarget extends Model
{
    public const LEVEL_DIVISION = 'division';

    public const LEVEL_SECTION = 'section';

    public const LEVELS = [self::LEVEL_DIVISION, self::LEVEL_SECTION];

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_ARCHIVED = 'Archived';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_APPROVED, self::STATUS_ARCHIVED];

    protected $fillable = [
        'level',
        'section_id',
        'scope_key',
        'name',
        'description',
        'amount',
        'currency',
        'period_start',
        'period_end',
        'period_label',
        'reference',
        'status',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'period_start' => 'date',
            'period_end' => 'date',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (RevenueTarget $target): void {
            if ($target->level === self::LEVEL_SECTION && $target->section_id === null) {
                throw new \InvalidArgumentException('A section revenue target requires a section.');
            }
            if ($target->level === self::LEVEL_DIVISION) {
                // A division target owns the whole division; never attach it to one section.
                $target->section_id = null;
            }

            $target->scope_key = self::scopeKeyFor($target->level, $target->section_id);
        });

        static::updating(function (RevenueTarget $target): void {
            if ($target->isDirty(['level', 'section_id'])) {
                $target->scope_key = self::scopeKeyFor($target->level, $target->section_id);
            }
        });
    }

    public static function scopeKeyFor(string $level, ?int $sectionId): string
    {
        return $level === self::LEVEL_SECTION
            ? self::LEVEL_SECTION.':'.(int) $sectionId
            : self::LEVEL_DIVISION.':0';
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return array{Carbon, Carbon} inclusive calendar dates */
    public function effectiveWindow(): array
    {
        return [
            $this->period_start->copy()->startOfDay(),
            $this->period_end->copy()->endOfDay(),
        ];
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function approve(?User $by = null): void
    {
        $this->status = self::STATUS_APPROVED;
        $this->approved_by = $by?->id;
        $this->approved_at = now();
        $this->save();
    }

    /**
     * Approved targets that apply to the requested window for one scope.
     */
    public function scopeApprovedForWindow(Builder $query, string $level, ?int $sectionId, \DateTimeInterface $start, \DateTimeInterface $end): Builder
    {
        return $query
            ->where('status', self::STATUS_APPROVED)
            ->where('level', $level)
            ->when(
                $level === self::LEVEL_SECTION,
                fn (Builder $q) => $q->where('section_id', (int) $sectionId),
                fn (Builder $q) => $q->whereNull('section_id')
            )
            ->whereDate('period_start', '<=', $end->format('Y-m-d'))
            ->whereDate('period_end', '>=', $start->format('Y-m-d'));
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $scope = $user->scopeLevel();

        if (in_array($scope, [User::SCOPE_SYSTEM, User::SCOPE_DIVISION], true)) {
            return $query;
        }

        if ($scope === User::SCOPE_SECTION) {
            return $query->where(function (Builder $q) use ($user): void {
                $q->where('level', self::LEVEL_SECTION)
                    ->where('section_id', $user->section_id);
            });
        }

        // Team / own scope has no defined organizational revenue attribution.
        return $query->whereRaw('1 = 0');
    }
}
