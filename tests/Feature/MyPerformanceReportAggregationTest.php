<?php

namespace Tests\Feature;

use App\Models\EnforcementVisit;
use App\Models\StaffTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MyPerformanceReportAggregationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function officer(): User
    {
        return User::where('email', 'val.officer@test.lra')->firstOrFail();
    }

    /** @param array<string, mixed> $overrides */
    private function target(User $user, array $overrides = []): StaffTarget
    {
        return StaffTarget::create(array_merge([
            'user_id' => $user->id,
            'section' => 'Valuation Section',
            'metric' => 'valuations',
            'target_value' => 10,
            'measurement_unit' => 'Property',
            'frequency' => 'Monthly',
            'start_date' => today()->subDays(5)->toDateString(),
            'end_date' => today()->addDays(5)->toDateString(),
            'period' => (string) today()->year,
            'status' => 'Approved',
            'approved_at' => now(),
        ], $overrides));
    }

    private function visit(User $officer, string $date, bool $delivered = false): void
    {
        EnforcementVisit::create([
            'officer_id' => $officer->id,
            'visit_date' => $date,
            'visit_status' => 'Completed',
            'delivery_status' => $delivered ? EnforcementVisit::DELIVERY_DELIVERED : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function report(User $user): array
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/v1/reports/my/performance')
            ->assertOk()
            ->json('data');
    }

    public function test_matching_metric_and_unit_targets_aggregate_operational_achievements(): void
    {
        $officer = $this->officer();
        $firstStart = today()->subDays(30);
        $firstEnd = today()->subDays(20);
        $secondStart = today()->subDays(10);
        $secondEnd = today();

        $this->target($officer, [
            'metric' => 'visits',
            'target_value' => 10,
            'measurement_unit' => 'Visits',
            'start_date' => $firstStart->toDateString(),
            'end_date' => $firstEnd->toDateString(),
        ]);
        $this->target($officer, [
            'metric' => 'visits',
            'target_value' => 20,
            'measurement_unit' => 'Visits',
            'start_date' => $secondStart->toDateString(),
            'end_date' => $secondEnd->toDateString(),
        ]);
        $this->visit($officer, $firstStart->copy()->addDays(2)->toDateString());
        $this->visit($officer, $secondStart->copy()->addDays(2)->toDateString());

        $report = $this->report($officer);
        $group = $report['overall']['metric_groups'][0];

        $this->assertCount(1, $report['overall']['metric_groups']);
        $this->assertSame('visits', $group['metric']);
        $this->assertSame('Visits', $group['measurement_unit']);
        $this->assertSame(2, $group['targets_count']);
        $this->assertEquals(30.0, $group['target_value']);
        $this->assertEquals(2.0, $group['achieved_value']);
        $this->assertEquals(6.7, $group['completion_rate']);
        $this->assertSame('calculated', $group['calculation_status']);
        $this->assertEquals(30.0, $report['overall']['target_value']);
        $this->assertEquals(2.0, $report['overall']['achieved_value']);
        $this->assertSame(
            [$firstStart->toDateString(), $secondStart->toDateString()],
            collect($report['targets'])->pluck('start_date')->sort()->values()->all(),
        );
        $this->assertSame(
            [$firstEnd->toDateString(), $secondEnd->toDateString()],
            collect($report['targets'])->pluck('end_date')->sort()->values()->all(),
        );
    }

    public function test_different_metrics_with_the_same_unit_remain_separate(): void
    {
        $officer = $this->officer();
        $this->target($officer, ['metric' => 'visits', 'measurement_unit' => 'Visits']);
        $this->target($officer, ['metric' => 'bills_delivered', 'measurement_unit' => 'Visits']);
        $this->visit($officer, today()->toDateString(), delivered: true);

        $report = $this->report($officer);
        $groups = collect($report['overall']['metric_groups'])->keyBy('metric');

        $this->assertCount(2, $groups);
        $this->assertSame(1, $groups['visits']['targets_count']);
        $this->assertSame(1, $groups['bills_delivered']['targets_count']);
        $this->assertEquals(1.0, $groups['visits']['achieved_value']);
        $this->assertEquals(1.0, $groups['bills_delivered']['achieved_value']);
        $this->assertSame('grouped', $report['overall']['calculation_status']);
        $this->assertNull($report['overall']['target_value']);
        $this->assertNull($report['overall']['achieved_value']);
    }

    public function test_matching_metric_with_incompatible_units_remains_separate(): void
    {
        $officer = $this->officer();
        $this->target($officer, ['metric' => 'visits', 'measurement_unit' => 'Visits']);
        $this->target($officer, ['metric' => 'visits', 'measurement_unit' => 'Cases']);
        $this->visit($officer, today()->toDateString());

        $report = $this->report($officer);
        $groups = collect($report['overall']['metric_groups'])->keyBy('measurement_unit');

        $this->assertCount(2, $groups);
        $this->assertSame(1, $groups['Visits']['targets_count']);
        $this->assertSame(1, $groups['Cases']['targets_count']);
        $this->assertEquals(1.0, $groups['Visits']['achieved_value']);
        $this->assertEquals(1.0, $groups['Cases']['achieved_value']);
        $this->assertNull($report['overall']['completion_rate']);
    }

    public function test_unavailable_calculation_is_distinct_from_measured_zero(): void
    {
        $officer = $this->officer();
        $this->target($officer, ['metric' => 'valuation_corrections', 'measurement_unit' => 'Cases']);
        $this->target($officer, ['metric' => 'visits', 'measurement_unit' => 'Cases']);

        $report = $this->report($officer);
        $groups = collect($report['overall']['metric_groups'])->keyBy('metric');
        $targets = collect($report['targets'])->keyBy('metric');

        $this->assertSame('unsupported', $targets['valuation_corrections']['calculation_status']);
        $this->assertNull($targets['valuation_corrections']['achieved_value']);
        $this->assertNull($targets['valuation_corrections']['completion_rate']);
        $this->assertSame('unavailable', $groups['valuation_corrections']['verification_status']);
        $this->assertNull($groups['valuation_corrections']['achieved_value']);
        $this->assertSame('calculated', $targets['visits']['calculation_status']);
        $this->assertEquals(0.0, $targets['visits']['achieved_value']);
        $this->assertEquals(0.0, $groups['visits']['achieved_value']);
        $this->assertEquals(0.0, $groups['visits']['completion_rate']);
    }

    public function test_empty_results_keep_the_overall_response_shape(): void
    {
        $report = $this->report($this->officer());

        $this->assertSame([], $report['targets']);
        $this->assertSame([
            'target_value' => 0,
            'achieved_value' => 0,
            'completion_rate' => null,
            'targets_count' => 0,
            'calculation_status' => 'no_targets',
            'metric_groups' => [],
        ], $report['overall']);
    }

    public function test_report_only_includes_the_authenticated_staff_members_targets(): void
    {
        $officer = $this->officer();
        $otherOfficer = User::where('email', 'enf.officer@test.lra')->firstOrFail();
        $ownTarget = $this->target($officer, ['metric' => 'visits', 'measurement_unit' => 'Visits']);
        $this->target($otherOfficer, [
            'metric' => 'visits',
            'measurement_unit' => 'Visits',
            'section' => 'Enforcement',
        ]);

        $report = $this->report($officer);

        $this->assertSame([$ownTarget->id], collect($report['targets'])->pluck('id')->all());
        $this->assertSame(1, $report['overall']['targets_count']);
    }
}
