<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\Task;
use App\Models\User;
use App\Services\PaymentLedgerLinkService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentLedgerLinkTest extends TestCase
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

    private function bill(string $document, string $property, float $due = 1000.00): PropertyBill
    {
        return PropertyBill::create([
            'document_number' => $document,
            'property_id' => $property,
            'tin' => 'TIN-'.$property,
            'taxpayer_name' => 'Ledger Taxpayer '.$property,
            'property_address' => 'Ledger Address '.$property,
            'date_logged' => '2025-01-15',
            'total_tax_due' => $due,
            'tax_amount' => $due,
            'outstanding_balance' => $due,
            'payment_status' => 'Unpaid',
            'case_status' => 'Logged',
            'account_staff_id' => $this->manager()->id,
        ]);
    }

    private function claim(PropertyBill $bill, string $receipt, float $claimed, string $status = PaymentVerification::STATUS_PENDING, array $extra = []): PaymentVerification
    {
        $task = Task::where('reference_type', 'property_bill')
            ->where('reference_id', $bill->id)
            ->where('assigned_to', $this->officer()->id)
            ->first();

        if (! $task) {
            $task = Task::create([
                'task_type' => 'Enforcement',
                'section' => 'Enforcement',
                'reference_type' => 'property_bill',
                'reference_id' => $bill->id,
                'assigned_to' => $this->officer()->id,
                'assigned_by' => $this->officer()->id,
                'priority' => 'Medium',
                'status' => 'Payment Follow-up',
            ]);
        }

        return PaymentVerification::create(array_merge([
            'task_id' => $task->id,
            'bill_id' => $bill->id,
            'claimed_by' => $this->officer()->id,
            'property_id' => $bill->property_id,
            'document_number' => $bill->document_number,
            'receipt_number' => $receipt,
            'receipt_bill_number' => $bill->document_number,
            'amount_claimed' => $claimed,
            'payment_period' => '2025',
            'verification_status' => $status,
        ], $extra));
    }

    public function test_confirmation_links_exactly_one_canonical_payment_in_both_directions_and_is_idempotent(): void
    {
        $bill = $this->bill('DOC-LINK-1', 'P-LINK-1');
        $claim = $this->claim($bill, 'LINK-1', 460.00);

        Sanctum::actingAs($this->manager());
        $this->postJson("/api/v1/payments/verifications/{$claim->id}/confirm", ['verified_amount' => 350.00])
            ->assertOk()
            ->assertJsonPath('data.verification_status', PaymentVerification::STATUS_CONFIRMED);

        $payment = Payment::where('payment_verification_id', $claim->id)->firstOrFail();

        $this->assertSame(1, Payment::where('payment_verification_id', $claim->id)->count());
        $this->assertSame(350.0, (float) $payment->amount);
        $this->assertSame($payment->id, $claim->fresh()->payment->id);
        $this->assertSame($claim->id, $payment->verification->id);
        $this->assertSame(650.0, round((float) $bill->fresh()->outstanding_balance, 2));

        $this->postJson("/api/v1/payments/verifications/{$claim->id}/confirm", ['verified_amount' => 350.00])
            ->assertOk()
            ->assertJsonPath('message', 'Payment was already confirmed.');

        $this->assertSame(1, Payment::where('payment_verification_id', $claim->id)->count());
    }

    public function test_two_claims_on_one_bill_link_to_their_respective_payments(): void
    {
        $bill = $this->bill('DOC-LINK-2', 'P-LINK-2', 800.00);
        $first = $this->claim($bill, 'LINK-2-A', 460.00);
        $second = $this->claim($bill, 'LINK-2-B', 100.00);

        Sanctum::actingAs($this->manager());
        $this->postJson("/api/v1/payments/verifications/{$first->id}/confirm", ['verified_amount' => 350.00])->assertOk();
        $this->postJson("/api/v1/payments/verifications/{$second->id}/confirm", ['verified_amount' => 100.00])->assertOk();

        $this->assertSame(2, Payment::where('bill_id', $bill->id)->count());
        $this->assertSame(350.0, (float) Payment::where('payment_verification_id', $first->id)->firstOrFail()->amount);
        $this->assertSame(100.0, (float) Payment::where('payment_verification_id', $second->id)->firstOrFail()->amount);
        $this->assertSame(350.0, round((float) $bill->fresh()->outstanding_balance, 2));
    }

    public function test_unique_constraint_prevents_duplicate_verification_links(): void
    {
        $bill = $this->bill('DOC-LINK-3', 'P-LINK-3');
        $claim = $this->claim($bill, 'LINK-3', 250.00);

        Payment::create([
            'bill_id' => $bill->id,
            'payment_verification_id' => $claim->id,
            'amount' => 250.00,
            'receipt_number' => 'LINK-3',
        ]);

        $this->expectException(QueryException::class);

        Payment::create([
            'bill_id' => $bill->id,
            'payment_verification_id' => $claim->id,
            'amount' => 250.00,
            'receipt_number' => 'LINK-3-DUPLICATE',
        ]);
    }

    public function test_audited_backfill_links_only_unambiguous_historical_records(): void
    {
        $manager = $this->manager();
        $bill = $this->bill('DOC-BACKFILL', 'P-BACKFILL', 1000.00);

        $matchedClaim = $this->claim($bill, 'BACKFILL-OK', 460.00, PaymentVerification::STATUS_CONFIRMED, [
            'source_reference' => 'REF-OK',
            'verified_amount' => 350.00,
            'verified_by' => $manager->id,
            'verified_at' => '2026-12-01 10:00:00',
        ]);
        $matchedPayment = Payment::create([
            'bill_id' => $bill->id,
            'amount' => 350.00,
            'receipt_number' => 'BACKFILL-OK',
            'source_reference' => 'REF-OK',
            'verified_by' => $manager->id,
            'verified_at' => '2026-12-01 10:00:00',
        ]);

        $ambiguousClaim = $this->claim($bill, 'BACKFILL-AMB', 200.00, PaymentVerification::STATUS_CONFIRMED, [
            'source_reference' => 'REF-AMB',
            'verified_amount' => 200.00,
            'verified_by' => $manager->id,
            'verified_at' => '2026-12-02 10:00:00',
        ]);
        $ambiguousPayments = [
            Payment::create([
                'bill_id' => $bill->id,
                'amount' => 200.00,
                'receipt_number' => 'BACKFILL-AMB',
                'source_reference' => 'REF-AMB',
                'verified_by' => $manager->id,
                'verified_at' => '2026-12-02 10:00:00',
            ]),
            Payment::create([
                'bill_id' => $bill->id,
                'amount' => 200.00,
                'receipt_number' => 'BACKFILL-AMB',
                'source_reference' => 'REF-AMB',
                'verified_by' => $manager->id,
                'verified_at' => '2026-12-02 10:00:00',
            ]),
        ];
        $unmatchedClaim = $this->claim($bill, 'BACKFILL-NO-PAYMENT', 75.00, PaymentVerification::STATUS_CONFIRMED, [
            'verified_amount' => 75.00,
            'verified_by' => $manager->id,
            'verified_at' => '2026-12-03 10:00:00',
        ]);
        $orphanPayment = Payment::create([
            'bill_id' => $bill->id,
            'amount' => 50.00,
            'receipt_number' => 'BACKFILL-ORPHAN',
            'verified_by' => $manager->id,
            'verified_at' => '2026-12-04 10:00:00',
        ]);

        $service = app(PaymentLedgerLinkService::class);
        $audit = $service->audit();

        $this->assertSame(3, $audit['record_counts']['confirmed_claims']);
        $this->assertSame(4, $audit['record_counts']['canonical_payments']);
        $this->assertSame(1, $audit['record_counts']['successfully_matched']);
        $this->assertNull($matchedPayment->fresh()->payment_verification_id);
        $this->assertFalse($audit['persisted']);

        $report = $service->backfill();

        $this->assertSame(1, $report['record_counts']['successfully_matched']);
        $this->assertSame(1, $report['record_counts']['unmatched_claims']);
        $this->assertSame(3, $report['record_counts']['unmatched_payments']);
        $this->assertSame(1, $report['record_counts']['ambiguous_claims']);
        $this->assertSame([
            ['claim_id' => $matchedClaim->id, 'payment_id' => $matchedPayment->id],
        ], $report['matched']);
        $this->assertSame($matchedClaim->id, $matchedPayment->fresh()->payment_verification_id);
        $this->assertContains($unmatchedClaim->id, $report['unmatched_claim_ids']);
        $this->assertContains(
            ['claim_id' => $ambiguousClaim->id, 'payment_ids' => collect($ambiguousPayments)->pluck('id')->all()],
            $report['ambiguous_claims'],
        );
        foreach ($ambiguousPayments as $payment) {
            $this->assertNull($payment->fresh()->payment_verification_id);
        }
        $this->assertNull($orphanPayment->fresh()->payment_verification_id);
        $this->assertTrue($report['persisted']);
    }
}
