<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RevenuePerformanceReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_revenue_periods_count_only_posted_verified_payments_and_keep_snapshots_separate(): void
    {
        $accountManager = User::where('email', 'account.manager@test.lra')->firstOrFail();
        $officer = User::where('email', 'enf.officer@test.lra')->firstOrFail();
        $section = Section::where('code', 'ACCT')->firstOrFail();

        $octoberBill = $this->bill(
            '2026/RECON-OCT',
            'RECON-PROP-OCT',
            73,
            '2026-10-17',
            $accountManager,
        );
        $decemberBill = $this->bill(
            '2026/RECON-DEC',
            'RECON-PROP-DEC',
            100,
            '2026-12-10',
            $accountManager,
        );
        $unpostedBill = $this->bill(
            '2026/RECON-UNPOSTED',
            'RECON-PROP-UNPOSTED',
            40,
            '2026-10-17',
            $accountManager,
        );

        Payment::create([
            'bill_id' => $octoberBill->id,
            'document_number' => $octoberBill->document_number,
            'amount' => 30,
            'payment_period' => '2026',
            'receipt_number' => '121334',
            'verified_by' => $accountManager->id,
            'verified_at' => '2026-10-17 11:24:08',
        ]);
        $octoberBill->recalculateOutstanding();

        PaymentVerification::create([
            'bill_id' => $octoberBill->id,
            'claimed_by' => $officer->id,
            'property_id' => $octoberBill->property_id,
            'document_number' => $octoberBill->document_number,
            'receipt_number' => '121334',
            'receipt_bill_number' => $octoberBill->document_number,
            'amount_claimed' => 30,
            'payment_period' => '2026',
            'receipt_date' => '2026-10-17',
            'match_status' => PaymentVerification::MATCH_MATCH,
            'verified_amount' => 30,
            'verified_by' => $accountManager->id,
            'verified_at' => '2026-10-17 11:24:08',
            'verification_status' => PaymentVerification::STATUS_CONFIRMED,
        ]);

        PaymentVerification::create([
            'bill_id' => $decemberBill->id,
            'claimed_by' => $officer->id,
            'property_id' => $decemberBill->property_id,
            'document_number' => $decemberBill->document_number,
            'receipt_number' => 'PENDING-RECON',
            'receipt_bill_number' => $decemberBill->document_number,
            'amount_claimed' => 20,
            'payment_period' => '2026',
            'receipt_date' => '2026-12-10',
            'match_status' => PaymentVerification::MATCH_PENDING,
            'verification_status' => PaymentVerification::STATUS_PENDING,
        ]);

        PaymentVerification::create([
            'bill_id' => $unpostedBill->id,
            'claimed_by' => $officer->id,
            'property_id' => $unpostedBill->property_id,
            'document_number' => $unpostedBill->document_number,
            'receipt_number' => 'CONFIRMED-WITHOUT-LEDGER',
            'receipt_bill_number' => $unpostedBill->document_number,
            'amount_claimed' => 15,
            'payment_period' => '2026',
            'receipt_date' => '2026-10-17',
            'match_status' => PaymentVerification::MATCH_MATCH,
            'verified_amount' => 15,
            'verified_by' => $accountManager->id,
            'verified_at' => '2026-10-17 11:24:08',
            'verification_status' => PaymentVerification::STATUS_CONFIRMED,
        ]);

        Sanctum::actingAs($accountManager);

        $october = $this->getJson('/api/v1/performance/revenue?start_date=2026-10-01&end_date=2026-10-31')
            ->assertOk()
            ->json('data');
        $december = $this->getJson('/api/v1/performance/revenue?start_date=2026-12-01&end_date=2026-12-31')
            ->assertOk()
            ->json('data');
        $octoberSection = collect($october['sections'])->firstWhere('section_id', $section->id);

        $this->assertSame(30.0, (float) $october['division']['verified_collections']);
        $this->assertSame(113.0, (float) $october['division']['assessed_obligations']);
        $this->assertSame(2, $october['division']['bill_count']);
        $this->assertSame(2, $october['division']['property_count']);
        $this->assertSame(20.0, (float) $october['division']['pending_claims']);
        $this->assertSame(0, $october['division']['target_count']);
        $this->assertNull($october['division']['achievement_percent']);

        $this->assertSame(30.0, (float) $octoberSection['verified_collections']);
        $this->assertSame($section->name, $octoberSection['label']);
        $this->assertSame(0.0, (float) $december['division']['verified_collections']);
        $this->assertSame(100.0, (float) $december['division']['assessed_obligations']);
        $this->assertSame(1, $december['division']['bill_count']);
        $this->assertSame(1, $december['division']['property_count']);
        $this->assertSame(20.0, (float) $december['division']['pending_claims']);
        $this->assertSame(183.0, (float) $december['division']['current_outstanding']);
        $this->assertTrue($december['division']['current_outstanding_is_snapshot']);
        $this->assertSame(0, $december['division']['target_count']);
        $this->assertNull($december['division']['achievement_percent']);
        $this->assertSame('no_target', $december['division']['status']);

        $this->assertSame(1, Payment::where('bill_id', $octoberBill->id)->count());
        $this->assertSame(0, Payment::where('bill_id', $unpostedBill->id)->count());
    }

    private function bill(
        string $document,
        string $property,
        float $total,
        string $loggedDate,
        User $accountStaff,
    ): PropertyBill {
        return PropertyBill::create([
            'document_number' => $document,
            'property_id' => $property,
            'taxpayer_name' => "Reconciliation {$property}",
            'property_address' => 'Revenue reconciliation test',
            'total_tax_due' => $total,
            'tax_amount' => $total,
            'outstanding_balance' => $total,
            'account_staff_id' => $accountStaff->id,
            'date_logged' => $loggedDate,
        ]);
    }
}
