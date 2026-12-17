<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Shared Performance-area period filter.
 *
 * Called once per request so cards, charts, tables and exports all describe the
 * same window. The returned window is inclusive (`start` at 00:00:00 and `end`
 * at 23:59:59) so callers can use whereBetween consistently.
 */
class PerformanceFilterService
{
    public const KEYS = [
        'today',
        'last_7_days',
        'last_30_days',
        'this_week',
        'this_month',
        'quarter',
        'previous_quarter',
        'yearly',
        'previous_year',
        'custom',
    ];

    /**
     * @return array<string, mixed>
     */
    public function resolve(Request $request): array
    {
        $validated = $request->validate([
            'filter' => ['sometimes', 'nullable', 'string'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'month' => ['sometimes', 'nullable', 'regex:/^\d{2}-\d{4}$/'],
            'quarter' => ['sometimes', 'nullable', 'regex:/^Q[1-4]$/i'],
            'year' => ['sometimes', 'nullable', 'integer', 'between:1900,2200'],
        ]);

        $key = (string) ($validated['filter'] ?? 'this_month');
        [$start, $end, $label] = $this->window($key, $validated);

        if ($start->gt($end)) {
            throw ValidationException::withMessages([
                'end_date' => 'The end date must be on or after the start date.',
            ]);
        }

        return [
            'key' => $key,
            'label' => $label,
            'start' => $start->copy()->startOfDay(),
            'end' => $end->copy()->endOfDay(),
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'timezone' => config('app.timezone', 'Africa/Monrovia'),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function window(string $key, array $input): array
    {
        $now = Carbon::now();

        return match ($key) {
            'today' => [$now->copy(), $now->copy(), $now->format('M j, Y')],
            'last_7_days' => [$now->copy()->subDays(6), $now->copy(), 'Last 7 days'],
            'last_30_days' => [$now->copy()->subDays(29), $now->copy(), 'Last 30 days'],
            'this_week' => [
                $now->copy()->startOfWeek(),
                $now->copy()->endOfWeek(),
                'Week of '.$now->copy()->startOfWeek()->format('M j, Y'),
            ],
            'quarter' => $this->quarterWindow($input, $now),
            'previous_quarter' => $this->previousQuarterWindow($now),
            'yearly' => $this->yearWindow($input, $now, false),
            'previous_year' => $this->yearWindow($input, $now, true),
            'custom' => $this->customWindow($input, $now),
            default => [
                $now->copy()->startOfMonth(),
                $now->copy()->endOfMonth(),
                $now->copy()->format('F Y'),
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function quarterWindow(array $input, Carbon $now): array
    {
        $quarter = (int) substr((string) ($input['quarter'] ?? 'Q'.$now->quarter), 1);
        $year = (int) ($input['year'] ?? $now->year);
        $start = Carbon::create($year, (($quarter - 1) * 3) + 1, 1)->startOfDay();

        return [$start->copy(), $start->copy()->addMonths(3)->subDay()->endOfDay(), 'Q'.$quarter.' '.$year];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function previousQuarterWindow(Carbon $now): array
    {
        $start = $now->copy()->subQuarter()->startOfQuarter();

        return [
            $start->copy(),
            $start->copy()->addQuarter()->subDay()->endOfDay(),
            'Q'.$start->quarter.' '.$start->year,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function yearWindow(array $input, Carbon $now, bool $previous): array
    {
        $year = (int) ($input['year'] ?? ($previous ? $now->year - 1 : $now->year));
        $start = Carbon::create($year, 1, 1)->startOfDay();

        return [$start->copy(), $start->copy()->endOfYear()->endOfDay(), (string) $year];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function customWindow(array $input, Carbon $now): array
    {
        $start = ! empty($input['start_date'])
            ? Carbon::parse($input['start_date'])->startOfDay()
            : $now->copy()->startOfMonth();
        $end = ! empty($input['end_date'])
            ? Carbon::parse($input['end_date'])->endOfDay()
            : $now->copy()->endOfMonth();

        return [$start, $end, $start->format('M j, Y').' – '.$end->format('M j, Y')];
    }
}
