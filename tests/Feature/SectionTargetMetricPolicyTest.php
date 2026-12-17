<?php

namespace Tests\Feature;

use App\Models\BillAmendment;
use App\Models\DataQualityFlag;
use App\Models\EnforcementVisit;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\Role;
use App\Models\Section;
use App\Models\StaffTarget;
use App\Models\Task;
use App\Models\User;
use App\Models\Valuation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The section metric policy must stay aligned with the calculations that can
 * actually measure a section target: what the dialog offers, what the API
 * accepts and what SectionPerformanceService can attribute must be one set.
 */
class SectionTargetMetricPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function user(string $roleName, string $sectionCode): User
    {
        $section = Section::where('code', $sectionCode)->firstOrFail();
        $role = Role::where('name', $roleName)->firstOrFail();

        return User::create([
            'staff_id' => 'SEC'.strtoupper(substr(md5($roleName.$sectionCode.uniqid('', true)), 0, 8)),
            'full_name' => $roleName.' Section Test',
            'email' => strtolower(str_replace([' ', '&'], ['.', 'and'], $roleName)).'.'.strtolower($sectionCode).'.'.uniqid().'@test.lra',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'section_id' => $section->id,
            'is_active' => true,
        ]);
    }

    /** @return array{0: string, 1: string} start/end dates for the target window */
    private function todayWindow(): array
    {
        return [today()->toDateString(), today()->toDateString()];
    }

    private function createSectionTarget(User $actor, Section $section, string $metric, array $window, string $unit = 'count'): int
    {
        Sanctum::actingAs($actor);

        return $this->postJson('/api/v1/performance/section-targets', [
            'section_id' => $section->id,
            'metric' => $metric,
            'target_value' => 10,
            'measurement_unit' => $unit,
            'start_date' => $window[0],
            'end_date' => $window[1],
        ])->assertCreated()->json('data.id');
    }

    public function test_section_metric_policy_contains_only_calculable_metrics(): void
    {
        $supported = StaffTarget::sectionMetricValues();

        $this->assertCount(24, StaffTarget::METRICS);
        $this->assertCount(24, array_unique(StaffTarget::METRICS));
        $this->assertCount(16, $supported);
        $this->assertCount(6, StaffTarget::sectionMetricsFor('ACCT'));
        $this->assertCount(7, StaffTarget::sectionMetricsFor('ENF'));
        $this->assertCount(3, StaffTarget::sectionMetricsFor('VAL'));

        // Every section metric is a real shared metric with a calculation.
        $this->assertEqualsCanonicalizing(
            $supported,
            array_values(array_intersect(StaffTarget::METRICS, $supported))
        );
        foreach ($supported as $metric) {
            $this->assertContains($metric, StaffTarget::COMPUTED_METRICS, "{$metric} has no achievement calculation.");
        }

        // The three operational sections partition the calculable metrics.
        $perSection = array_merge(
            StaffTarget::sectionMetricsFor('ACCT'),
            StaffTarget::sectionMetricsFor('ENF'),
            StaffTarget::sectionMetricsFor('VAL'),
        );
        $this->assertEqualsCanonicalizing(StaffTarget::COMPUTED_METRICS, $perSection);
        $this->assertSame([], StaffTarget::sectionMetricsFor('MGT'));
        $this->assertSame([], StaffTarget::sectionMetricsFor('SYS'));

        // Metrics without a verified section calculation stay out of section targets.
        $unsupported = array_values(array_diff(StaffTarget::METRICS, $supported));
        $this->assertEqualsCanonicalizing([
            'valuation_corrections',
            'reports_completed',
            'tasks_reviewed',
            'monitoring_activities',
            'data_quality_checks',
            'performance_reports',
            'walkin_assignments',
            'custom',
        ], $unsupported);
    }

    public function test_sections_endpoint_declares_the_supported_metrics_per_section(): void
    {
        $admin = $this->user('System Administrator', 'SYS');
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/performance/sections')->assertOk();

        foreach ($response->json('data.sections') as $section) {
            $this->assertSame(
                StaffTarget::sectionMetricsFor($section['code']),
                $section['supported_metrics'],
                "Section {$section['code']} advertises the wrong metric set."
            );
        }
    }

    public function test_every_supported_section_metric_is_accepted_approved_and_measured(): void
    {
        $admin = $this->user('System Administrator', 'SYS');
        $acctStaff = $this->user('Account & Records Officer', 'ACCT');
        $enfStaff = $this->user('Enforcement Officer', 'ENF');
        $valStaff = $this->user('Valuation Officer', 'VAL');

        $acct = Section::where('code', 'ACCT')->firstOrFail();
        $enf = Section::where('code', 'ENF')->firstOrFail();
        $val = Section::where('code', 'VAL')->firstOrFail();

        $window = $this->todayWindow();

        // ACCT activity: one bill (logged + processed), one confirmed
        // verification, one amendment, one resolved data-quality flag and one
        // verified payment of 250.
        $bill = PropertyBill::create([
            'document_number' => 'SEC-POLICY-BILL-1',
            'property_id' => 'SEC-POLICY-PROP-1',
            'taxpayer_name' => 'Section Policy Test',
            'property_address' => 'Section Policy Address',
            'total_tax_due' => 250,
            'outstanding_balance' => 0,
            'tax_period' => '2026',
            'account_staff_id' => $acctStaff->id,
            'date_logged' => today()->toDateString(),
        ]);
        PaymentVerification::create([
            'bill_id' => $bill->id,
            'receipt_number' => 'SEC-POLICY-RECEIPT-1',
            'receipt_bill_number' => $bill->document_number,
            'amount_claimed' => 250,
            'verified_by' => $acctStaff->id,
            'verified_at' => now(),
            'verification_status' => PaymentVerification::STATUS_CONFIRMED,
        ]);
        BillAmendment::create([
            'bill_id' => $bill->id,
            'document_number' => $bill->document_number,
            'property_id' => $bill->property_id,
            'original_document_number' => $bill->document_number,
            'previous_penalty_charge' => 0,
            'new_penalty_charge' => 0,
            'previous_interest_charge' => 0,
            'new_interest_charge' => 0,
            'previous_total_tax_due' => 250,
            'new_total_tax_due' => 250,
            'amended_by' => $acctStaff->id,
            'amended_at' => now(),
        ]);
        DataQualityFlag::create([
            'bill_id' => $bill->id,
            'issue' => 'Section policy data quality check',
            'severity' => 'Low',
            'status' => 'Resolved',
            'resolved_by' => $acctStaff->id,
            'resolved_at' => now(),
        ]);
        Payment::create([
            'bill_id' => $bill->id,
            'document_number' => $bill->document_number,
            'amount' => 250,
            'verified_by' => $acctStaff->id,
            'verified_at' => now(),
        ]);

        // ENF activity: one delivered visit, plus the task states behind the
        // payment follow-up / warning / case / completion indicators.
        EnforcementVisit::create([
            'officer_id' => $enfStaff->id,
            'visit_date' => today()->toDateString(),
            'visit_status' => 'Completed',
            'delivery_status' => EnforcementVisit::DELIVERY_DELIVERED,
        ]);
        Task::create([
            'task_reference' => 'SEC-POLICY-TASK-FOLLOWUP',
            'task_type' => Task::TYPE_PAYMENT_FOLLOWUP,
            'assigned_to' => $enfStaff->id,
            'status' => 'Assigned',
        ]);
        // Warning notices are counted by task status alone, so they are kept on
        // a non follow-up type to keep the two indicators independent.
        Task::create([
            'task_reference' => 'SEC-POLICY-TASK-30-DAY',
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'assigned_to' => $enfStaff->id,
            'status' => '30-Day Warning',
        ]);
        Task::create([
            'task_reference' => 'SEC-POLICY-TASK-72-HOUR',
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'assigned_to' => $enfStaff->id,
            'status' => '72-Hour Warning',
        ]);
        Task::create([
            'task_reference' => 'SEC-POLICY-TASK-CASE',
            'task_type' => Task::TYPE_ENFORCEMENT_VISIT,
            'section' => 'Enforcement',
            'assigned_to' => $enfStaff->id,
            'status' => 'Assigned',
        ]);
        Task::create([
            'task_reference' => 'SEC-POLICY-TASK-COMPLETED',
            'task_type' => Task::TYPE_OTHER,
            'assigned_to' => $enfStaff->id,
            'status' => 'Closed',
            'completed_at' => now(),
        ]);

        // VAL activity: one approved reassessment satisfies all three
        // valuation indicators (created, reassessment type, approved status).
        Valuation::create([
            'valuation_reference' => 'SEC-POLICY-VAL-1',
            'valuation_type' => 'reassessment',
            'valuation_officer_id' => $valStaff->id,
            'status' => Valuation::STATUS_APPROVED,
        ]);

        $expected = [
            'ACCT' => [
                'bills_logged' => 1.0,
                'bills_processed' => 1.0,
                'payment_verifications' => 1.0,
                'records_amended' => 1.0,
                'data_quality_completed' => 1.0,
                'collections_amount' => 250.0,
            ],
            'ENF' => [
                'bills_delivered' => 1.0,
                'visits' => 1.0,
                'payment_followups' => 1.0,
                'reminder_notices' => 1.0,
                'hour_72_demands' => 1.0,
                'enforcement_cases' => 5.0,
                'completed_tasks' => 1.0,
            ],
            'VAL' => [
                'valuations' => 1.0,
                'reassessments' => 1.0,
                'approved_valuations' => 1.0,
            ],
        ];

        $sections = ['ACCT' => $acct, 'ENF' => $enf, 'VAL' => $val];

        Sanctum::actingAs($admin);
        foreach ($expected as $code => $metrics) {
            foreach (array_keys($metrics) as $metric) {
                $unit = $metric === 'collections_amount' ? 'USD' : 'count';
                $id = $this->createSectionTarget($admin, $sections[$code], $metric, $window, $unit);
                $this->postJson("/api/v1/performance/section-targets/{$id}/approve")->assertOk();
            }
        }

        foreach ($expected as $code => $metrics) {
            $summary = $this->getJson(sprintf(
                '/api/v1/performance/sections?section_id=%d&start_date=%s&end_date=%s',
                $sections[$code]->id,
                $window[0],
                $window[1],
            ))->assertOk();

            $rows = collect($summary->json('data.targets'))->keyBy('metric');
            foreach ($metrics as $metric => $achieved) {
                $this->assertSame($achieved, (float) $rows[$metric]['achieved_value'], "{$code} {$metric} achievement mismatch.");
                $this->assertSame('available', $rows[$metric]['calculation_status'], "{$code} {$metric} is not calculable.");
            }
        }
    }

    public function test_unsupported_and_cross_section_metrics_are_rejected(): void
    {
        $admin = $this->user('System Administrator', 'SYS');
        $acct = Section::where('code', 'ACCT')->firstOrFail();
        $enf = Section::where('code', 'ENF')->firstOrFail();
        $val = Section::where('code', 'VAL')->firstOrFail();
        $window = $this->todayWindow();

        Sanctum::actingAs($admin);

        // None of the eight metrics without a verified section calculation may
        // be assigned to any operational section.
        $unsupported = array_diff(StaffTarget::METRICS, StaffTarget::sectionMetricValues());
        foreach ([$acct, $enf, $val] as $section) {
            foreach ($unsupported as $metric) {
                $this->postJson('/api/v1/performance/section-targets', [
                    'section_id' => $section->id,
                    'metric' => $metric,
                    'target_value' => 1,
                    'measurement_unit' => 'count',
                    'start_date' => $window[0],
                    'end_date' => $window[1],
                ])->assertStatus(422)
                    ->assertJsonFragment(['message' => 'This metric is not supported for the selected section.']);
            }
        }

        // A calculable metric still belongs to the section that produces it.
        $this->postJson('/api/v1/performance/section-targets', [
            'section_id' => $enf->id,
            'metric' => 'bills_logged',
            'target_value' => 1,
            'measurement_unit' => 'bills',
            'start_date' => $window[0],
            'end_date' => $window[1],
        ])->assertStatus(422)
            ->assertJsonFragment(['message' => 'This metric is not supported for the selected section.']);

        $this->assertDatabaseCount('staff_targets', 0);
    }

    public function test_section_draft_updates_keep_supported_metrics_and_reject_unsupported_ones(): void
    {
        $admin = $this->user('System Administrator', 'SYS');
        $acct = Section::where('code', 'ACCT')->firstOrFail();
        $window = $this->todayWindow();

        $id = $this->createSectionTarget($admin, $acct, 'bills_logged', $window, 'bills');

        Sanctum::actingAs($admin);
        $this->putJson("/api/v1/performance/section-targets/{$id}", [
            'metric' => 'collections_amount',
            'target_value' => 500,
            'measurement_unit' => 'USD',
        ])->assertOk();
        $this->assertDatabaseHas('staff_targets', [
            'id' => $id,
            'metric' => 'collections_amount',
            'target_value' => 500,
        ]);

        $this->putJson("/api/v1/performance/section-targets/{$id}", [
            'metric' => 'reports_completed',
        ])->assertStatus(422)
            ->assertJsonFragment(['message' => 'This metric is not supported for the selected section.']);

        $this->assertDatabaseHas('staff_targets', [
            'id' => $id,
            'metric' => 'collections_amount',
        ]);
    }

    public function test_staff_target_metrics_are_unchanged_by_the_section_policy(): void
    {
        $manager = $this->user('Account Manager', 'ACCT');
        $staff = $this->user('Account & Records Officer', 'ACCT');

        Sanctum::actingAs($manager);
        $this->postJson('/api/v1/targets', [
            'user_id' => $staff->id,
            'metric' => 'reports_completed',
            'target_value' => 4,
            'frequency' => 'Monthly',
            'start_date' => today()->startOfMonth()->toDateString(),
            'end_date' => today()->endOfMonth()->toDateString(),
        ])->assertCreated();

        $this->postJson('/api/v1/targets', [
            'user_id' => $staff->id,
            'metric' => 'not_a_metric',
            'target_value' => 4,
            'frequency' => 'Monthly',
            'start_date' => today()->startOfMonth()->toDateString(),
            'end_date' => today()->endOfMonth()->toDateString(),
        ])->assertStatus(422);

        $this->assertDatabaseHas('staff_targets', [
            'user_id' => $staff->id,
            'metric' => 'reports_completed',
            'target_scope' => 'staff',
        ]);
    }
}
