<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\Role;
use App\Models\Section;
use App\Models\Task;
use App\Models\User;
use App\Services\BillScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RevenueAttributionAndFinancialVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function user(string $roleName, string $sectionCode, string $key): User
    {
        return User::create([
            'staff_id' => 'RAV'.strtoupper(substr(md5($roleName.$sectionCode.$key), 0, 8)),
            'full_name' => $roleName.' '.$key,
            'email' => strtolower(str_replace([' ', '&'], ['.', 'and'], $roleName)).'.'.$key.'.'.uniqid().'@test.lra',
            'password' => bcrypt('password'),
            'role_id' => Role::where('name', $roleName)->value('id'),
            'section_id' => Section::where('code', $sectionCode)->value('id'),
            'is_active' => true,
        ]);
    }

    private function bill(array $attrs): PropertyBill
    {
        return PropertyBill::create(array_merge([
            'property_id' => 'P-'.uniqid(),
            'taxpayer_name' => 'Taxpayer',
            'property_address' => 'Address',
            'tax_amount' => 0,
            'payment_status' => 'Unpaid',
            'case_status' => 'Logged',
        ], $attrs));
    }

    public function test_department_wide_financial_visibility_and_workflow_attribution(): void
    {
        $acctManager = $this->user('Account Manager', 'ACCT', 'mgr');
        $acctOfficer = $this->user('Account & Records Officer', 'ACCT', 'off');
        $enfOfficer = $this->user('Enforcement Officer', 'ENF', 'enf');
        $sysAdmin = $this->user(Role::SYSTEM_ADMIN, 'SYS', 'sys');

        $acctSection = Section::where('code', 'ACCT')->firstOrFail();
        $enfSection = Section::where('code', 'ENF')->firstOrFail();

        // ACCT-owned/scoped bill (control) - should appear in ACCT operational scope.
        $acctBill = $this->bill([
            'document_number' => 'DOC-ACCT-CTRL',
            'total_tax_due' => 100.00,
            'outstanding_balance' => 70.00,
            'account_staff_id' => $acctOfficer->id,
            'date_logged' => '2026-12-01',
        ]);
        Payment::create([
            'bill_id' => $acctBill->id,
            'document_number' => $acctBill->document_number,
            'amount' => 30.00,
            'payment_period' => '2026',
            'receipt_number' => 'RCPT-CTRL-30',
            'verified_by' => $acctOfficer->id,
            'verified_at' => '2026-12-11 10:00:00',
        ]);
        $acctBill->recalculateOutstanding();

        // Bill 7 scenario: SYS admin current owner, assigned to ENF officer, ENF submitted claim,
        // SYS admin verified. Historical origination/verifier are not reliably ACCT.
        $bill7 = $this->bill([
            'document_number' => '1305157',
            'property_id' => '42564',
            'total_tax_due' => 800.64,
            'outstanding_balance' => 800.64,
            'account_staff_id' => $sysAdmin->id,
            'assigned_enforcement_officer_id' => $enfOfficer->id,
            'date_logged' => '2026-12-10',
        ]);
        $confirmedClaim = PaymentVerification::create([
            'bill_id' => $bill7->id,
            'claimed_by' => $enfOfficer->id,
            'property_id' => $bill7->property_id,
            'document_number' => $bill7->document_number,
            'receipt_number' => '1305157/350',
            'receipt_bill_number' => $bill7->document_number,
            'amount_claimed' => 460.00,
            'payment_period' => '2025',
            'receipt_date' => '2026-12-10',
            'match_status' => PaymentVerification::MATCH_MATCH,
            'verified_amount' => 350.00,
            'verified_by' => $sysAdmin->id,
            'verified_at' => '2026-12-11 15:22:30',
            'verification_status' => PaymentVerification::STATUS_CONFIRMED,
        ]);
        $confirmedClaim->forceFill(['created_at' => '2026-12-10 09:00:00'])->save();
        // Pending claim submitted by ENF (submission activity is distinguishable from verified collections).
        $pendingClaim = PaymentVerification::create([
            'bill_id' => $bill7->id,
            'claimed_by' => $enfOfficer->id,
            'property_id' => $bill7->property_id,
            'document_number' => $bill7->document_number,
            'receipt_number' => 'PENDING-ENF-1',
            'receipt_bill_number' => $bill7->document_number,
            'amount_claimed' => 50.00,
            'payment_period' => '2025',
            'receipt_date' => '2026-12-12',
            'match_status' => PaymentVerification::MATCH_PENDING,
            'verification_status' => PaymentVerification::STATUS_PENDING,
        ]);
        $pendingClaim->forceFill(['created_at' => '2026-12-12 09:00:00'])->save();
        Payment::create([
            'bill_id' => $bill7->id,
            'document_number' => $bill7->document_number,
            'amount' => 350.00,
            'payment_period' => '2025',
            'receipt_number' => '1305157/350',
            'verified_by' => $sysAdmin->id,
            'verified_at' => '2026-12-11 15:22:30',
        ]);
        $bill7->recalculateOutstanding();

        // Operational ACCT task should remain visible in ACCT scope; ENF task should not.
        Task::create([
            'task_type' => Task::TYPE_ACCOUNT_PROCESSING,
            'section' => 'Account & Records',
            'reference_type' => 'property_bill',
            'reference_id' => $acctBill->id,
            'assigned_to' => $acctOfficer->id,
            'status' => 'Assigned',
            'due_date' => '2026-12-20',
        ]);
        Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => $bill7->id,
            'assigned_to' => $enfOfficer->id,
            'status' => 'Assigned',
            'due_date' => '2026-12-20',
        ]);

        // 1) ACCT Manager financial KPIs include verified payments/balances from bills assigned to Enforcement.
        Sanctum::actingAs($acctManager);
        $dashboard = $this->getJson('/api/v1/dashboard/manager/account')->assertOk()->json('data');
        $financial = collect($dashboard['financial'])->keyBy('label');
        $this->assertSame(900.64, (float) $financial['Total Tax Due']['value']); // 100 + 800.64
        $this->assertSame(380.0, (float) $financial['Verified Payments']['value']); // 30 + 350
        $this->assertSame(520.64, (float) $financial['Outstanding Balance']['value']); // 70 + 450.64
        $this->assertSame(50.0, (float) $financial['Unverified Payments']['value']); // pending claim only

        // 2) Same manager’s operational bill/task lists remain ACCT-scoped.
        $visibleBillIds = BillScopeService::visibleBillIds($acctManager);
        $this->assertContains($acctBill->id, $visibleBillIds);
        $this->assertNotContains($bill7->id, $visibleBillIds);
        $workloadRows = collect($dashboard['workload']['rows']);
        $this->assertTrue($workloadRows->contains(fn ($r) => (int) $r['officer_id'] === $acctOfficer->id));
        $this->assertFalse($workloadRows->contains(fn ($r) => (int) $r['officer_id'] === $enfOfficer->id));
        // Operational KPI/task counts remain ACCT-scoped (not inflated by ENF tasks).
        $assignedTasks = collect($dashboard['kpis'])->firstWhere('key', 'assigned_tasks');
        $this->assertNotNull($assignedTasks);
        $this->assertSame(1, (int) $assignedTasks['value']);

        // 3/4/5/6/7/8) Revenue attribution.
        $revenue = $this->getJson('/api/v1/performance/revenue?start_date=2026-12-01&end_date=2026-12-31')
            ->assertOk()
            ->json('data');

        $division = $revenue['division'];
        $acct = collect($revenue['sections'])->firstWhere('section_id', $acctSection->id);
        $enf = collect($revenue['sections'])->firstWhere('section_id', $enfSection->id);
        $unattributed = $revenue['unattributed'];

        // 3) Department-wide verified collections include the $350 and are counted once.
        $this->assertSame(380.0, (float) $division['verified_collections']);
        // 4) No double-count: total is exactly 30 + 350, not inflated.
        $this->assertSame(380.0, (float) $revenue['totals']['verified_collections']);

        // 5) Enforcement-submitted claims distinguishable from verified collections.
        $this->assertSame(0.0, (float) $enf['verified_collections']);
        $this->assertSame(2, (int) $enf['claims_submitted']); // confirmed claim + pending claim (both submitted by ENF)
        $this->assertSame(510.0, (float) $enf['claims_submitted_amount']); // 460 + 50
        $this->assertSame(50.0, (float) $enf['pending_claims']); // only pending

        // 6) Verification/approval attributed by actual verifier section (ACCT officer verified ACCT control payment).
        $this->assertSame(30.0, (float) $acct['verified_collections']);
        $this->assertSame(1, (int) $acct['bills_originated']);
        $this->assertSame(100.0, (float) $acct['bills_originated_amount']);

        // 7) SYS admin current ownership does not auto-establish ACCT/ENF origination attribution.
        $this->assertSame(0, (int) $enf['bills_originated']);
        $this->assertSame(0.0, (float) $enf['bills_originated_amount']);

        // 8) Unreliable historical attribution remains explicit unattributed.
        $this->assertSame(350.0, (float) $unattributed['verified_collections']); // SYS verifier not operational
        $this->assertSame(1, (int) $unattributed['bills_originated']); // SYS-owned bill 7
        $this->assertSame(800.64, (float) $unattributed['bills_originated_amount']);
        $this->assertSame(0, (int) $unattributed['claims_submitted']);

        // Sanity: canonical records remain intact.
        $this->assertSame(1, Payment::where('bill_id', $bill7->id)->count());
        $this->assertSame(2, PaymentVerification::where('bill_id', $bill7->id)->count());
    }
}
