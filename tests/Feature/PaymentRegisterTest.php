<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentRegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function manager(): User
    {
        return User::where('email', 'account.manager@test.lra')->firstOrFail();
    }

    private function officer(): User
    {
        return User::where('email', 'enf.officer@test.lra')->firstOrFail();
    }

    private function otherOfficer(): User
    {
        return User::where('email', 'account.officer@test.lra')->firstOrFail();
    }

    private function bill(string $doc, string $property, string $tin, float $due, float $outstanding): PropertyBill
    {
        return PropertyBill::create([
            'document_number' => $doc,
            'property_id' => $property,
            'tin' => $tin,
            'taxpayer_name' => 'Register Taxpayer '.$property,
            'property_address' => 'Register Address '.$property,
            'tax_period' => '2025',
            'total_tax_due' => $due,
            'tax_amount' => $due,
            'outstanding_balance' => $outstanding,
            'payment_status' => $outstanding <= 0 ? 'Paid' : 'Unpaid',
            'case_status' => 'Logged',
            'account_staff_id' => $this->manager()->id,
            'date_logged' => '2026-12-01',
        ]);
    }

    private function claim(PropertyBill $bill, User $claimant, string $receipt, float $claimed, string $status, ?float $verified = null, ?User $verifier = null, string $verifiedAt = '2026-12-11 15:22:30'): PaymentVerification
    {
        $claim = PaymentVerification::create([
            'bill_id' => $bill->id,
            'claimed_by' => $claimant->id,
            'property_id' => $bill->property_id,
            'document_number' => $bill->document_number,
            'receipt_number' => $receipt,
            'receipt_bill_number' => $bill->document_number,
            'amount_claimed' => $claimed,
            'payment_period' => '2025',
            'receipt_date' => '2026-12-10',
            'match_status' => $status === PaymentVerification::STATUS_CONFIRMED ? PaymentVerification::MATCH_MATCH : PaymentVerification::MATCH_PENDING,
            'verified_amount' => $verified,
            'verified_by' => $verifier?->id,
            'verified_at' => $verified !== null ? $verifiedAt : null,
            'verification_status' => $status,
        ]);

        // Deterministic submission dates for the separate date-filter assertions.
        PaymentVerification::whereKey($claim->id)->update([
            'created_at' => '2026-12-10 09:00:00',
            'updated_at' => '2026-12-10 09:00:00',
        ]);

        return $claim;
    }

    public function test_payment_register_claims_amounts_filters_and_summary(): void
    {
        $manager = $this->manager();
        $officer = $this->officer();
        $other = $this->otherOfficer();

        $billA = $this->bill('DOC-PR-A', 'PROP-A', 'TIN-A', 800.64, 450.64);
        $billB = $this->bill('DOC-PR-B', 'PROP-B', 'TIN-B', 200.00, 200.00);

        // Confirmed claim 460 -> canonical 350 (the reported scenario).
        $confirmed = $this->claim($billA, $officer, 'RCPT-350', 460.00, PaymentVerification::STATUS_CONFIRMED, 350.00, $manager);
        Payment::create([
            'bill_id' => $billA->id,
            'payment_verification_id' => $confirmed->id,
            'document_number' => $billA->document_number,
            'amount' => 350.00,
            'payment_period' => '2025',
            'receipt_number' => 'RCPT-350',
            'verified_by' => $manager->id,
            'verified_at' => '2026-12-11 15:22:30',
        ]);
        // Second legitimate payment against same bill, submitted as a second claim.
        $secondPayment = $this->claim($billA, $officer, 'RCPT-100', 100.00, PaymentVerification::STATUS_CONFIRMED, 100.00, $manager, '2026-12-12 10:00:00');
        Payment::create([
            'bill_id' => $billA->id,
            'payment_verification_id' => $secondPayment->id,
            'document_number' => $billA->document_number,
            'amount' => 100.00,
            'payment_period' => '2025',
            'receipt_number' => 'RCPT-100',
            'verified_by' => $manager->id,
            'verified_at' => '2026-12-12 10:00:00',
        ]);
        $pending = $this->claim($billB, $officer, 'RCPT-PENDING', 75.00, PaymentVerification::STATUS_PENDING);
        $rejected = $this->claim($billB, $other, 'RCPT-REJECTED', 25.00, PaymentVerification::STATUS_REJECTED);

        Sanctum::actingAs($manager);
        $response = $this->getJson('/api/v1/performance/revenue/payment-register')->assertOk();
        $body = $response->json();

        $this->assertSame(4, $body['data']['rows']['total']);
        $this->assertSame(4, $body['data']['summary']['total_claims']);
        $this->assertSame(1, $body['data']['summary']['pending_claims']);
        $this->assertSame(2, $body['data']['summary']['confirmed_claims']);
        $this->assertSame(1, $body['data']['summary']['rejected_claims']);
        $this->assertSame(660.0, (float) $body['data']['summary']['total_amount_claimed']);
        $this->assertSame(450.0, (float) $body['data']['summary']['total_verified_payments']);
        $this->assertTrue(collect($body['data']['filters']['staff'])->contains(
            fn ($staff) => $staff['id'] === $officer->id && $staff['full_name'] === $officer->full_name,
        ));
        $this->assertContains(PaymentVerification::STATUS_PENDING, $body['data']['filters']['statuses']);

        $rows = collect($body['data']['rows']['data'])->keyBy('id');
        $this->assertSame('RCPT-350', $rows[$confirmed->id]['receipt_number']);
        $this->assertSame('TIN-A', $rows[$confirmed->id]['tin']);
        $this->assertSame('PROP-A', $rows[$confirmed->id]['property_id']);
        $this->assertSame('DOC-PR-A', $rows[$confirmed->id]['document_number']);
        $this->assertSame($officer->full_name, $rows[$confirmed->id]['submitted_by']);
        $this->assertSame($manager->full_name, $rows[$confirmed->id]['verified_by']);
        $this->assertSame(460.0, (float) $rows[$confirmed->id]['amount_claimed']);
        $this->assertSame(350.0, (float) $rows[$confirmed->id]['verified_payment_amount']);
        $this->assertSame(350.0, (float) $rows[$confirmed->id]['claim_verified_amount']);
        $this->assertSame('Linked', $rows[$confirmed->id]['reconciliation_status']);
        $this->assertNotNull($rows[$confirmed->id]['canonical_payment_id']);
        $this->assertSame('Confirmed', $rows[$confirmed->id]['verification_status']);

        $this->assertSame(75.0, (float) $rows[$pending->id]['amount_claimed']);
        $this->assertSame(0.0, (float) $rows[$pending->id]['verified_payment_amount']);
        $this->assertSame('Pending', $rows[$pending->id]['verification_status']);
        $this->assertSame(0.0, (float) $rows[$rejected->id]['verified_payment_amount']);
        $this->assertSame('Rejected', $rows[$rejected->id]['verification_status']);
        // Multiple claims against one bill stay distinguishable and not duplicated.
        $this->assertSame(100.0, (float) $rows[$secondPayment->id]['verified_payment_amount']);

        // Staff filter identifies the submitting officer, not the verifier.
        $filtered = $this->getJson('/api/v1/performance/revenue/payment-register?staff_id='.$officer->id)->assertOk()->json();
        $this->assertSame(3, $filtered['data']['rows']['total']);
        $this->assertSame(635.0, (float) $filtered['data']['summary']['total_amount_claimed']);
        $this->assertSame(450.0, (float) $filtered['data']['summary']['total_verified_payments']);

        // TIN + Property ID + status combined filters.
        $combined = $this->getJson('/api/v1/performance/revenue/payment-register?tin=TIN-A&property_id=PROP-A&verification_status=Confirmed&staff_id='.$officer->id)
            ->assertOk()->json();
        $this->assertSame(2, $combined['data']['rows']['total']);
        $this->assertSame(560.0, (float) $combined['data']['summary']['total_amount_claimed']);
        $this->assertSame(450.0, (float) $combined['data']['summary']['total_verified_payments']);

        // Separate submitted and verified date filters.
        $submittedWindow = $this->getJson('/api/v1/performance/revenue/payment-register?submitted_from=2026-12-10&submitted_to=2026-12-10')->assertOk()->json();
        $this->assertSame(4, $submittedWindow['data']['rows']['total']);
        $verifiedWindow = $this->getJson('/api/v1/performance/revenue/payment-register?verified_from=2026-12-11&verified_to=2026-12-11')->assertOk()->json();
        $this->assertSame(1, $verifiedWindow['data']['rows']['total']);

        // Empty state
        $empty = $this->getJson('/api/v1/performance/revenue/payment-register?tin=NO-SUCH-TIN')->assertOk()->json();
        $this->assertSame(0, $empty['data']['rows']['total']);
        $this->assertSame(0.0, (float) $empty['data']['summary']['total_verified_payments']);

        // Canonical ledger untouched and correct.
        $this->assertSame(2, Payment::where('bill_id', $billA->id)->count());
        $this->assertSame(450.0, round((float) Payment::where('bill_id', $billA->id)->sum('amount'), 2));
    }

    public function test_register_uses_canonical_amount_and_flags_unmatched_confirmed_claims(): void
    {
        $manager = $this->manager();
        $officer = $this->officer();

        $billA = $this->bill('DOC-PR-CANON', 'PROP-CANON', 'TIN-CANON', 500.00, 150.00);
        $billB = $this->bill('DOC-PR-LEGACY', 'PROP-LEGACY', 'TIN-LEGACY', 400.00, 400.00);

        $confirmed = $this->claim($billA, $officer, 'RCPT-CANON', 460.00, PaymentVerification::STATUS_CONFIRMED, 350.00, $manager);
        $payment = Payment::create([
            'bill_id' => $billA->id,
            'payment_verification_id' => $confirmed->id,
            'document_number' => $billA->document_number,
            'amount' => 350.00,
            'payment_period' => '2025',
            'receipt_number' => 'RCPT-CANON',
            'verified_by' => $manager->id,
            'verified_at' => '2026-12-11 15:22:30',
        ]);
        $unmatched = $this->claim($billB, $officer, 'RCPT-LEGACY', 200.00, PaymentVerification::STATUS_CONFIRMED, 200.00, $manager);

        Sanctum::actingAs($manager);

        $body = $this->getJson('/api/v1/performance/revenue/payment-register')->assertOk()->json();
        $rows = collect($body['data']['rows']['data'])->keyBy('id');

        $this->assertSame(350.0, (float) $body['data']['summary']['total_verified_payments']);
        $this->assertSame(350.0, (float) $rows[$confirmed->id]['verified_payment_amount']);
        $this->assertSame('Linked', $rows[$confirmed->id]['reconciliation_status']);
        $this->assertSame(0.0, (float) $rows[$unmatched->id]['verified_payment_amount']);
        $this->assertSame('Ledger link missing', $rows[$unmatched->id]['reconciliation_status']);
        $this->assertNull($rows[$unmatched->id]['canonical_payment_id']);

        // A later ledger correction is reflected without changing the claim snapshot.
        Payment::whereKey($payment->id)->update(['amount' => 300.00]);

        $corrected = $this->getJson('/api/v1/performance/revenue/payment-register')->assertOk()->json();
        $correctedRows = collect($corrected['data']['rows']['data'])->keyBy('id');

        $this->assertSame(300.0, (float) $corrected['data']['summary']['total_verified_payments']);
        $this->assertSame(300.0, (float) $correctedRows[$confirmed->id]['verified_payment_amount']);
        $this->assertSame(350.0, (float) $correctedRows[$confirmed->id]['claim_verified_amount']);
        $this->assertSame(460.0, (float) $correctedRows[$confirmed->id]['amount_claimed']);
    }

    public function test_unauthorized_users_cannot_read_payment_register(): void
    {
        Sanctum::actingAs($this->officer());
        $this->getJson('/api/v1/performance/revenue/payment-register')->assertForbidden();
    }
}
