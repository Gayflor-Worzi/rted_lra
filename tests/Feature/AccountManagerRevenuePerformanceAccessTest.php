<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\RevenueTarget;
use App\Models\Role;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountManagerRevenuePerformanceAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function user(string $roleName, string $sectionCode): User
    {
        return User::create([
            'staff_id' => 'REV'.strtoupper(substr(md5($roleName.$sectionCode.uniqid()), 0, 8)),
            'full_name' => $roleName.' Revenue Test',
            'email' => strtolower(str_replace(' ', '.', $roleName)).'.'.strtolower($sectionCode).'.'.uniqid().'@test.lra',
            'password' => bcrypt('password'),
            'role_id' => Role::where('name', $roleName)->value('id'),
            'section_id' => Section::where('code', $sectionCode)->value('id'),
            'is_active' => true,
        ]);
    }

    private function target(User $approver, Section $section, string $name, float $amount): RevenueTarget
    {
        return RevenueTarget::create([
            'level' => RevenueTarget::LEVEL_SECTION,
            'section_id' => $section->id,
            'name' => $name,
            'amount' => $amount,
            'currency' => 'USD',
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'status' => RevenueTarget::STATUS_APPROVED,
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'created_by' => $approver->id,
        ]);
    }

    private function bill(User $staff, string $document, float $due, float $outstanding): PropertyBill
    {
        return PropertyBill::create([
            'document_number' => $document,
            'property_id' => 'PROPERTY-'.$document,
            'taxpayer_name' => 'Revenue Test Taxpayer',
            'property_address' => 'Revenue Test Avenue',
            'total_tax_due' => $due,
            'outstanding_balance' => $outstanding,
            'tax_period' => (string) now()->year,
            'account_staff_id' => $staff->id,
            'date_logged' => now()->toDateString(),
        ]);
    }

    public function test_account_manager_reads_division_revenue_and_all_approved_section_targets(): void
    {
        $accountManager = $this->user('Account Manager', 'ACCT');
        $approver = $this->user('Assistant Commissioner', 'MGT');
        $accountStaff = $this->user('Account & Records Officer', 'ACCT');
        $valuationStaff = $this->user('Valuation Officer', 'VAL');
        $accounts = Section::where('code', 'ACCT')->firstOrFail();
        $valuation = Section::where('code', 'VAL')->firstOrFail();

        $accountTarget = $this->target($approver, $accounts, 'Accounts target', 1000);
        $valuationTarget = $this->target($approver, $valuation, 'Valuation target', 5000);
        $divisionTarget = RevenueTarget::create([
            'level' => RevenueTarget::LEVEL_DIVISION,
            'section_id' => null,
            'name' => 'Division target',
            'amount' => 12000,
            'currency' => 'USD',
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'status' => RevenueTarget::STATUS_APPROVED,
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'created_by' => $accountManager->id,
        ]);
        $accountBill = $this->bill($accountStaff, 'AM-REVENUE-ACCT', 700, 300);
        $valuationBill = $this->bill($valuationStaff, 'AM-REVENUE-VAL', 9000, 1000);
        Payment::create([
            'bill_id' => $accountBill->id,
            'document_number' => $accountBill->document_number,
            'amount' => 400,
            'payment_period' => (string) now()->year,
            'receipt_number' => 'AM-REVENUE-RECEIPT-1',
            'verified_by' => $accountManager->id,
            'verified_at' => now(),
        ]);
        Payment::create([
            'bill_id' => $valuationBill->id,
            'document_number' => $valuationBill->document_number,
            'amount' => 8000,
            'payment_period' => (string) now()->year,
            'receipt_number' => 'AM-REVENUE-RECEIPT-2',
            'verified_by' => $valuationStaff->id,
            'verified_at' => now(),
        ]);
        Payment::create([
            'bill_id' => $accountBill->id,
            'document_number' => $accountBill->document_number,
            'amount' => 125,
            'payment_period' => (string) now()->subMonth()->year,
            'receipt_number' => 'AM-REVENUE-OUTSIDE-PERIOD',
            'verified_by' => $accountManager->id,
            'verified_at' => now()->subMonth(),
        ]);
        PaymentVerification::create([
            'bill_id' => $accountBill->id,
            'claimed_by' => $accountStaff->id,
            'property_id' => $accountBill->property_id,
            'document_number' => $accountBill->document_number,
            'receipt_number' => 'AM-REVENUE-PENDING',
            'receipt_bill_number' => $accountBill->document_number,
            'amount_claimed' => 250,
            'payment_period' => (string) now()->year,
            'receipt_date' => now()->toDateString(),
            'match_status' => 'Pending',
            'verification_status' => PaymentVerification::STATUS_PENDING,
        ]);

        $this->assertTrue($accountManager->canPermission('performance.view'));
        $this->assertTrue($accountManager->canPermission('performance.revenue_target.manage'));
        $this->assertFalse($accountManager->canPermission('performance.revenue_target.approve'));
        $this->assertFalse($accountManager->canPermission('enforcement.org.manage'));
        $this->assertFalse($accountManager->canPermission('rbac.assign_permissions'));

        Sanctum::actingAs($accountManager);
        $period = today()->toDateString();
        $response = $this->getJson('/api/v1/performance/revenue?start_date='.$period.'&end_date='.$period)
            ->assertOk()
            ->assertJsonPath('data.scope', 'division')
            ->assertJsonPath('data.period.start_date', $period)
            ->assertJsonPath('data.period.end_date', $period)
            ->assertJsonPath('data.totals.approved_target', 12000)
            ->assertJsonPath('data.totals.verified_collections', 8400)
            ->assertJsonPath('data.division.achievement_percent', 70)
            ->assertJsonPath('data.totals.pending_claims', 250);

        $this->assertEqualsCanonicalizing(
            [$accounts->id, $valuation->id, Section::where('code', 'ENF')->value('id')],
            collect($response->json('data.sections'))->pluck('section_id')->all(),
        );
        $this->assertEquals(8400.0, $response->json('data.division.verified_collections'));

        $visibleTargets = $this->getJson('/api/v1/revenue-targets')
            ->assertOk()
            ->json('data.data');
        $this->assertEqualsCanonicalizing(
            [$accountTarget->id, $valuationTarget->id, $divisionTarget->id],
            collect($visibleTargets)->pluck('id')->all(),
        );

        $this->getJson('/api/v1/performance/revenue/drill?scope=section:'.$valuation->id)->assertOk();
        $this->getJson('/api/v1/performance/revenue/drill?scope=division')->assertOk();
    }

    public function test_all_other_roles_are_denied_revenue_performance_reads_even_when_they_have_performance_view(): void
    {
        $excludedRoles = Role::query()
            ->where('name', '!=', 'Account Manager')
            ->where('name', '!=', Role::SYSTEM_ADMIN)
            ->get();
        $roleWithPerformanceView = false;

        foreach ($excludedRoles as $role) {
            $user = User::create([
                'staff_id' => 'REV'.strtoupper(substr(md5($role->name.uniqid()), 0, 8)),
                'full_name' => $role->name.' Revenue Denial Test',
                'email' => 'revenue-denied-'.strtolower(str_replace(' ', '-', $role->name)).'-'.uniqid().'@test.lra',
                'password' => bcrypt('password'),
                'role_id' => $role->id,
                'section_id' => $role->section_id,
                'is_active' => true,
            ]);
            $roleWithPerformanceView = $roleWithPerformanceView || $user->canPermission('performance.view');
            Sanctum::actingAs($user);

            $this->getJson('/api/v1/performance/revenue')->assertForbidden();
            $this->getJson('/api/v1/performance/revenue/drill?scope=division')->assertForbidden();
            $this->getJson('/api/v1/revenue-targets')->assertForbidden();
        }

        $this->assertTrue($roleWithPerformanceView, 'The denial coverage must include roles already granted performance.view.');
    }

    public function test_system_administrator_can_read_division_revenue_and_all_targets(): void
    {
        $administrator = $this->user(Role::SYSTEM_ADMIN, 'SYS');
        $approver = $this->user('Assistant Commissioner', 'MGT');
        $accounts = Section::where('code', 'ACCT')->firstOrFail();
        $target = $this->target($approver, $accounts, 'Accounts target', 1000);
        Sanctum::actingAs($administrator);

        $this->getJson('/api/v1/performance/revenue')
            ->assertOk()
            ->assertJsonPath('data.scope', 'division');
        $this->getJson('/api/v1/performance/revenue/drill?scope=division')->assertOk();
        $this->getJson('/api/v1/revenue-targets')
            ->assertOk()
            ->assertJsonFragment(['id' => $target->id]);
    }
}
