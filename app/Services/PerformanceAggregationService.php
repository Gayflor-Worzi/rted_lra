<?php

namespace App\Services;

use Illuminate\Support\Collection;

/**
 * Unit-aware aggregation for staff performance.
 *
 * Different targets can be measured in different units (properties, visits,
 * dollars, …). Adding those numbers together produces a meaningless ratio, so a
 * combined percentage is only produced when every contributing target shares a
 * single unit. Mixed units are returned as a per-unit breakdown with no single
 * headline percentage.
 *
 * Targets whose metric has no authoritative source (`supported === false`) are
 * counted but never added into the totals, so "unsupported" can never look like
 * a zero achievement.
 */
class PerformanceAggregationService
{
    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public function overall(iterable $rows): array
    {
        $all = collect($rows);
        $supported = $all
            ->filter(fn (array $row) => ($row['supported'] ?? true) !== false)
            ->values();

        $byUnit = $supported
            ->groupBy(fn (array $row) => $this->unitOf($row))
            ->map(function (Collection $group, string $unit): array {
                $target = round((float) $group->sum('target_value'), 2);
                $achieved = round((float) $group->sum('achieved_value'), 2);

                return [
                    'unit' => $unit,
                    'targets_count' => $group->count(),
                    'target_value' => $target,
                    'achieved_value' => $achieved,
                    'completion_rate' => $target > 0
                        ? round(max(0, min(($achieved / $target) * 100, 100)), 1)
                        : null,
                ];
            })
            ->values()
            ->all();

        $unitCount = count($byUnit);
        $mixed = $unitCount > 1;
        $supportedCount = $supported->count();
        $totalCount = $all->count();

        // No targets at all keeps the historical zero/empty shape.
        if ($totalCount === 0) {
            return [
                'has_targets' => false,
                'targets_count' => 0,
                'supported_targets_count' => 0,
                'unsupported_targets_count' => 0,
                'target_value' => 0.0,
                'achieved_value' => 0.0,
                'completion_rate' => null,
                'unit' => null,
                'mixed_units' => false,
                'by_unit' => [],
            ];
        }

        // Everything visible is unsupported: report the count, never a zero result.
        if ($supportedCount === 0) {
            return [
                'has_targets' => true,
                'targets_count' => $totalCount,
                'supported_targets_count' => 0,
                'unsupported_targets_count' => $totalCount,
                'target_value' => null,
                'achieved_value' => null,
                'completion_rate' => null,
                'unit' => null,
                'mixed_units' => false,
                'by_unit' => [],
            ];
        }

        $target = round((float) $supported->sum('target_value'), 2);
        $achieved = round((float) $supported->sum('achieved_value'), 2);

        return [
            'has_targets' => true,
            'targets_count' => $totalCount,
            'supported_targets_count' => $supportedCount,
            'unsupported_targets_count' => $totalCount - $supportedCount,
            'target_value' => $mixed ? null : $target,
            'achieved_value' => $mixed ? null : $achieved,
            'completion_rate' => $mixed
                ? null
                : ($target > 0 ? round(max(0, min(($achieved / $target) * 100, 100)), 1) : null),
            'unit' => $mixed ? null : $byUnit[0]['unit'],
            'mixed_units' => $mixed,
            'by_unit' => $byUnit,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function unitOf(array $row): string
    {
        $unit = trim((string) ($row['measurement_unit'] ?? ''));

        return $unit !== '' ? $unit : (string) ($row['metric'] ?? 'unspecified');
    }
}
