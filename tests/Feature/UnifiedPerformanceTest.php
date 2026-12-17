<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\RevenueTarget;
use App\Models\Role;
use App\Models\Section;
use App\Models\StaffOrganizationHistory;
use App\Models\StaffTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UnifiedPerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function user(string $roleName, string $sectionCode = 'SYS'): User
    {
        $section = Section::where('code', $sectionCode)->firstOrFail();
        $role = Role::where('name', $roleName)->firstOrFail();

        return User::create([
            'staff_id' => 'PERF'.strtoupper(substr(md5($roleName.$sectionCode.now()->timestamp), 0, 8)),
            'full_name' => $roleName.' Test',
            'email' => strtolower(str_replace(' ', '.', $roleName)).'.'.strtolower($sectionCode).'.'.uniqid().'@test.lra',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
            'section_id' => $section->id,
            'is_active' => true,
        ]);
    }

    private function window(): array
    {
        return [
            'key' => 'custom',
            'label' => 'Test period',
            'start' => now()->subMonth()->startOfDay(),
            'end' => now()->endOfDay(),
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->toDateString(),
            'timezone' => 'Africa/Monrovia',
        ];
    }

    public function test_revenue_summary_counts_only_verified_payment_ledger_records(): void
    {
        $commissioner = $this->user('Assistant Commissioner', 'MGT');
        $accountManager = $this->user('Account Manager', 'ACCT');
        $accountSection = Section::where('code', 'ACCT')->firstOrFail();

        RevenueTarget::create([
            'level' => RevenueTarget::LEVEL_SECTION,
            'section_id' => $accountSection->id,
            'name' => 'Accounts quarterly target',
            'amount' => 1000,
            'currency' => 'USD',
            'period_start' => now()->subMonth()->toDateString(),
            'period_end' => now()->toDateString(),
            'status' => RevenueTarget::STATUS_APPROVED,
            'approved_by' => $commissioner->id,
            'approved_at' => now(),
            'created_by' => $accountManager->id,
        ]);

        $bill = PropertyBill::create([
            'document_number' => 'PERF-BILL-1',
            'property_id' => 'PERF-PROP-1',
            'taxpayer_name' => 'Performance Test',
            'property_address' => 'Performance Test Address',
            'total_tax_due' => 500,
            'outstanding_balance' => 300,
            'tax_period' => '2026',
            'account_staff_id' => $accountManager->id,
            'date_logged' => now()->toDateString(),
        ]);

        Payment::create([
            'bill_id' => $bill->id,
            'amount' => 400,
            'document_number' => $bill->document_number,
            'verified_by' => $accountManager->id,
            'verified_at' => now(),
        ]);

        PaymentVerification::create([
            'bill_id' => $bill->id,
            'receipt_number' => 'PENDING-RECEIPT',
            'receipt_bill_number' => $bill->document_number,
            'amount_claimed' => 500,
            'verification_status' => PaymentVerification::STATUS_PENDING,
        ]);

        Sanctum::actingAs($accountManager);
        $response = $this->getJson('/api/v1/performance/revenue')->assertOk();
        $response->assertJsonPath('data.model', 'verified_collections_vs_approved_target');
        $response->assertJsonFragment(['level' => 'division', 'verified_collections' => 400]);
        $response->assertJsonFragment(['level' => 'section', 'label' => 'Account & Records', 'verified_collections' => 400]);
    }

    public function test_approved_revenue_target_conflict_is_rejected(): void
    {
        $commissioner = $this->user('Assistant Commissioner', 'MGT');
        $accountManager = $this->user('Account Manager', 'ACCT');
        $accountSection = Section::where('code', 'ACCT')->firstOrFail();

        Sanctum::actingAs($accountManager);
        $created = $this->postJson('/api/v1/revenue-targets', [
            'level' => 'section',
            'section_id' => $accountSection->id,
            'name' => 'Accounts target',
            'amount' => 1000,
            'currency' => 'USD',
            'period_start' => '2026-01-01',
            'period_end' => '2026-12-31',
        ])->assertCreated();

        $targetId = $created->json('data.id');

        Sanctum::actingAs($commissioner);
        $this->postJson("/api/v1/revenue-targets/{$targetId}/approve")->assertOk();

        Sanctum::actingAs($accountManager);
        $conflict = $this->postJson('/api/v1/revenue-targets', [
            'level' => 'section',
            'section_id' => $accountSection->id,
            'name' => 'Conflicting accounts target',
            'amount' => 1200,
            'currency' => 'USD',
            'period_start' => '2026-06-01',
            'period_end' => '2026-09-30',
        ])->assertCreated();

        $conflictId = $conflict->json('data.id');
        Sanctum::actingAs($commissioner);
        $this->postJson("/api/v1/revenue-targets/{$conflictId}/approve")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'An approved revenue target already conflicts with this organizational scope and period.']);
    }

    public function test_performance_session_api_is_no_longer_registered(): void
    {
        $this->getJson('/api/v1/performance/sessions')->assertNotFound();
        $this->getJson('/api/v1/performance/session-options')->assertNotFound();
        $this->postJson('/api/v1/performance/sessions')->assertMethodNotAllowed();
    }

    public function test_enforcement_manager_cannot_read_revenue_performance_targets(): void
    {
        $enforcementManager = $this->user('Enforcement Manager', 'ENF');
        $valuationSection = Section::where('code', 'VAL')->firstOrFail();
        RevenueTarget::create([
            'level' => RevenueTarget::LEVEL_SECTION,
            'section_id' => $valuationSection->id,
            'name' => 'Valuation target',
            'amount' => 500,
            'period_start' => '2026-01-01',
            'period_end' => '2026-12-31',
            'status' => RevenueTarget::STATUS_APPROVED,
        ]);

        Sanctum::actingAs($enforcementManager);
        $this->getJson('/api/v1/performance/revenue')->assertForbidden();
        $this->getJson('/api/v1/revenue-targets')->assertForbidden();
    }

    public function test_section_target_uses_approved_section_value_and_verified_section_activity(): void
    {
        $manager = $this->user('Account Manager', 'ACCT');
        $staff = $this->user('Account & Records Officer', 'ACCT');
        $section = Section::where('code', 'ACCT')->firstOrFail();
        $start = today()->subDay()->toDateString();
        $end = today()->toDateString();

        StaffTarget::create([
            'target_scope' => 'staff',
            'user_id' => $staff->id,
            'metric' => 'bills_logged',
            'target_value' => 100,
            'achieved_value' => 0,
            'measurement_unit' => 'bills',
            'start_date' => $start,
            'end_date' => $end,
            'period' => 'personal target',
            'status' => 'Approved',
        ]);

        PropertyBill::create([
            'document_number' => 'SECTION-TARGET-BILL',
            'property_id' => 'SECTION-TARGET-PROPERTY',
            'taxpayer_name' => 'Section Target Test',
            'property_address' => 'Section Target Address',
            'total_tax_due' => 250,
            'outstanding_balance' => 250,
            'tax_period' => '2026',
            'account_staff_id' => $staff->id,
            'date_logged' => today()->subDay()->toDateString(),
        ]);
        PropertyBill::create([
            'document_number' => 'SECTION-TARGET-BILL-AFTER-TRANSFER',
            'property_id' => 'SECTION-TARGET-PROPERTY-AFTER-TRANSFER',
            'taxpayer_name' => 'Section Target Test',
            'property_address' => 'Performance Test Address',
            'total_tax_due' => 100,
            'outstanding_balance' => 100,
            'tax_period' => '2026',
            'account_staff_id' => $staff->id,
            'date_logged' => today()->toDateString(),
        ]);
        $staffHistory = StaffOrganizationHistory::query()
            ->where('user_id', $staff->id)
            ->whereNull('effective_to')
            ->firstOrFail();
        $staffHistory->update(['effective_from' => today()->subDay()->toDateString()]);
        $staff->update(['section_id' => Section::where('code', 'VAL')->value('id')]);

        Sanctum::actingAs($manager);
        $created = $this->postJson('/api/v1/performance/section-targets', [
            'section_id' => $section->id,
            'metric' => 'bills_logged',
            'target_value' => 5,
            'measurement_unit' => 'bills',
            'start_date' => $start,
            'end_date' => $end,
        ])->assertCreated();
        $targetId = $created->json('data.id');

        $this->assertDatabaseHas('staff_targets', [
            'id' => $targetId,
            'target_scope' => 'section',
            'section_id' => $section->id,
            'user_id' => null,
            'target_value' => 5,
            'status' => 'Draft',
        ]);

        $this->postJson("/api/v1/performance/section-targets/{$targetId}/approve")->assertOk();
        $summary = $this->getJson('/api/v1/performance/sections?section_id='.$section->id.'&start_date='.$start.'&end_date='.$end)
            ->assertOk();
        $summary
            ->assertJsonPath('data.targets.0.target_value', 5)
            ->assertJsonPath('data.targets.0.achieved_value', 1)
            ->assertJsonPath('data.targets.0.achievement_percent', 20)
            ->assertJsonFragment(['user_id' => $staff->id, 'achieved_value' => 1]);

        $valuationSection = Section::where('code', 'VAL')->firstOrFail();
        $this->postJson('/api/v1/performance/section-targets', [
            'section_id' => $valuationSection->id,
            'metric' => 'valuations',
            'target_value' => 2,
            'measurement_unit' => 'valuations',
            'start_date' => $start,
            'end_date' => $end,
        ])->assertForbidden();

        $conflict = $this->postJson('/api/v1/performance/section-targets', [
            'section_id' => $section->id,
            'metric' => 'bills_logged',
            'target_value' => 9,
            'measurement_unit' => 'bills',
            'start_date' => $start,
            'end_date' => $end,
        ])->assertCreated();
        $this->postJson('/api/v1/performance/section-targets/'.$conflict->json('data.id').'/approve')
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'An approved section target already conflicts with this metric and period.']);
    }

    public function test_users_without_performance_view_cannot_read_section_targets(): void
    {
        $officer = $this->user('Account & Records Officer', 'ACCT');
        Sanctum::actingAs($officer);
        $this->getJson('/api/v1/performance/sections')->assertForbidden();
    }
}
