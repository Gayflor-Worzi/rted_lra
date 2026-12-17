<?php

namespace App\Services;

use App\Models\Section;
use App\Models\StaffOrganizationHistory;
use App\Models\StaffTarget;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class SectionPerformanceService
{
    private const EXCLUDED_SECTIONS = ['MGT', 'SYS'];

    /**
     * List approved section targets and their directly attributed operational
     * results for the same target window. Individual target values are never
     * used to produce the section target.
     *
     * @return array<string, mixed>
     */
    public function summary(
        User $actor,
        ?string $startDate = null,
        ?string $endDate = null,
        ?int $sectionId = null,
        ?string $metric = null,
        bool $includeDrafts = false
    ): array {
        $sectionIds = $this->visibleSectionIds($actor);
        if ($sectionId !== null) {
            abort_unless(in_array($sectionId, $sectionIds, true), 403, 'Section is outside your authorized scope.');
            $sectionIds = [$sectionId];
        }

        $query = StaffTarget::query()
            ->where('target_scope', 'section')
            ->when(
                $includeDrafts,
                fn ($q) => $q->whereIn('status', ['Approved', 'Draft']),
                fn ($q) => $q->where('status', 'Approved')
            )
            ->whereIn('section_id', $sectionIds)
            ->when($startDate, fn ($q) => $q->whereDate('start_date', $startDate))
            ->when($endDate, fn ($q) => $q->whereDate('end_date', $endDate))
            ->when($metric, fn ($q) => $q->where('metric', $metric))
            ->with('targetSection:id,name,code')
            ->orderBy('start_date')
            ->orderBy('metric')
            ->orderBy('section_id');

        $rows = $query->get();
        $targets = $rows->map(fn (StaffTarget $target) => $this->presentTarget($target));

        $divisionRollup = ($actor->isSystemAdministrator() || $actor->scopeLevel() === User::SCOPE_DIVISION
            ? $targets->where('status', 'Approved')
            : collect())
            ->groupBy(fn (array $row) => implode('|', [
                $row['metric'],
                $row['measurement_unit'] ?? '',
                $row['start_date'],
                $row['end_date'],
            ]))
            ->map(function (Collection $group): array {
                $target = round((float) $group->sum('target_value'), 2);
                $actuals = $group->pluck('achieved_value')->filter(fn ($value) => $value !== null);
                $actual = $actuals->count() === $group->count()
                    ? round((float) $actuals->sum(), 2)
                    : null;
                $attributionLimited = $group->contains(fn (array $row) => $row['attribution_limited']);

                return [
                    'metric' => $group->first()['metric'],
                    'measurement_unit' => $group->first()['measurement_unit'],
                    'start_date' => $group->first()['start_date'],
                    'end_date' => $group->first()['end_date'],
                    'target_value' => $target,
                    'achieved_value' => $actual,
                    'variance' => $actual === null ? null : round($actual - $target, 2),
                    'remaining_target' => $actual === null ? null : round(max(0, $target - $actual), 2),
                    'achievement_percent' => $actual === null || $target <= 0
                        ? null
                        : round(($actual / $target) * 100, 1),
                    'contributing_sections_count' => $group->count(),
                    'attribution_limited' => $attributionLimited,
                    'type' => 'combined_approved_section_targets',
                ];
            })
            ->values()
            ->all();

        return [
            'scope' => $actor->scopeLevel(),
            'sections' => Section::query()->whereIn('id', $sectionIds)->orderBy('name')
                ->get(['id', 'name', 'code'])
                ->map(fn (Section $section) => [
                    'id' => $section->id,
                    'name' => $section->name,
                    'code' => $section->code,
                    // The metrics this section target can actually be measured
                    // on; the shared catalogue is filtered by this list so the
                    // selector never offers a metric validation would reject.
                    'supported_metrics' => StaffTarget::sectionMetricsFor($section->code),
                ]),
            'filters' => [
                'section_id' => $sectionId,
                'metric' => $metric,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'targets' => $targets,
            'division_rollup' => $divisionRollup,
        ];
    }

    /**
     * Compute this section's verified operational activity by its historical
     * section assignments, not current staff placement or individual targets.
     *
     * @return array{value: float|null, staff: array<int, array<string, mixed>>, attribution_limited: bool}
     */
    public function actualFor(StaffTarget $target): array
    {
        [$windowStart, $windowEnd] = $target->effectiveWindow();
        $windowStart = $windowStart->copy()->startOfDay();
        $windowEnd = $windowEnd->copy()->startOfDay();

        $histories = StaffOrganizationHistory::query()
            ->with('user:id,full_name,staff_id')
            ->where('section_id', $target->section_id)
            ->whereDate('effective_from', '<=', $windowEnd->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')
                ->orWhereDate('effective_to', '>=', $windowStart->toDateString()))
            ->orderBy('effective_from')
            ->get()
            ->groupBy('user_id');

        if ($histories->isEmpty()) {
            return ['value' => null, 'staff' => [], 'attribution_limited' => true];
        }

        $staff = [];
        $total = 0.0;
        $attributionLimited = false;
        $windowDays = $windowStart->diffInDays($windowEnd) + 1;

        foreach ($histories as $userId => $assignments) {
            $segments = $this->segmentsFor($assignments, $windowStart, $windowEnd);
            if ($segments === []) {
                continue;
            }

            if ($this->coveredDays($segments) < $windowDays) {
                $attributionLimited = true;
            }
            $achieved = 0.0;
            foreach ($segments as [$start, $end]) {
                $staffTarget = clone $target;
                $staffTarget->target_scope = 'staff';
                $staffTarget->user_id = (int) $userId;
                $staffTarget->start_date = $start->toDateString();
                $staffTarget->end_date = $end->toDateString();
                $achieved += $staffTarget->computeAchievedValue();
            }

            $achieved = round($achieved, 2);
            $total += $achieved;
            $user = $assignments->first()?->user;
            $staff[] = [
                'user_id' => (int) $userId,
                'staff' => $user?->full_name,
                'staff_id' => $user?->staff_id,
                'achieved_value' => $achieved,
            ];
        }

        $staff = collect($staff)->sortBy('staff')->values()->all();

        return [
            'value' => round($total, 2),
            'staff' => $staff,
            'attribution_limited' => $attributionLimited,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentTarget(StaffTarget $target): array
    {
        $actual = $target->status === 'Approved' && $target->isComputedMetric()
            ? $this->actualFor($target)
            : ['value' => null, 'staff' => [], 'attribution_limited' => true];
        $targetValue = (float) $target->target_value;
        $achieved = $actual['value'];

        return [
            'id' => $target->id,
            'section_id' => $target->section_id,
            'section' => $target->targetSection?->name,
            'metric' => $target->metric,
            'measurement_unit' => $target->measurement_unit,
            'target_value' => $targetValue,
            'achieved_value' => $achieved,
            'achievement_percent' => $achieved === null || $targetValue <= 0
                ? null
                : round(($achieved / $targetValue) * 100, 1),
            'variance' => $achieved === null ? null : round($achieved - $targetValue, 2),
            'remaining_target' => $achieved === null ? null : round(max(0, $targetValue - $achieved), 2),
            'start_date' => $target->start_date?->toDateString(),
            'end_date' => $target->end_date?->toDateString(),
            'period' => $target->period,
            'status' => $target->status,
            'attribution_limited' => $actual['attribution_limited'],
            'staff_contributions' => $actual['staff'],
            'calculation_status' => $achieved === null ? 'unavailable' : ($actual['attribution_limited'] ? 'attribution_limited' : 'available'),
        ];
    }

    /**
     * @param  Collection<int, StaffOrganizationHistory>  $assignments
     * @return array<int, array{Carbon, Carbon}>
     */
    private function segmentsFor(Collection $assignments, Carbon $start, Carbon $end): array
    {
        $segments = [];

        foreach ($assignments as $assignment) {
            $segmentStart = max($start->toDateString(), $assignment->effective_from->toDateString());
            $segmentEnd = min($end->toDateString(), ($assignment->effective_to ?? $end)->toDateString());
            if ($segmentStart <= $segmentEnd) {
                $segments[] = [Carbon::parse($segmentStart), Carbon::parse($segmentEnd)];
            }
        }

        usort($segments, fn (array $left, array $right) => $left[0]->timestamp <=> $right[0]->timestamp);
        $merged = [];
        foreach ($segments as [$segmentStart, $segmentEnd]) {
            $last = array_key_last($merged);
            if ($last !== null && $segmentStart->lte($merged[$last][1]->copy()->addDay())) {
                if ($segmentEnd->gt($merged[$last][1])) {
                    $merged[$last][1] = $segmentEnd;
                }

                continue;
            }
            $merged[] = [$segmentStart, $segmentEnd];
        }

        return $merged;
    }

    /**
     * @param  array<int, array{Carbon, Carbon}>  $segments
     */
    private function coveredDays(array $segments): int
    {
        return array_sum(array_map(
            fn (array $segment) => $segment[0]->diffInDays($segment[1]) + 1,
            $segments
        ));
    }

    /**
     * @return array<int, int>
     */
    public function visibleSectionIds(User $actor): array
    {
        $scope = $actor->scopeLevel();

        if ($actor->isSystemAdministrator() || $scope === User::SCOPE_DIVISION) {
            return Section::query()
                ->where('is_active', true)
                ->whereNotIn('code', self::EXCLUDED_SECTIONS)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if ($scope === User::SCOPE_SECTION) {
            $sectionId = $actor->role?->section_id ?? $actor->section_id;

            return $sectionId ? [(int) $sectionId] : [];
        }

        return [];
    }
}
