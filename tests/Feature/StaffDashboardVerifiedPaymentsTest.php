<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\StaffTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffDashboardVerifiedPaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_amount_verified_uses_the_staffs_posted_payments_by_verified_date(): void
    {
        $staff = User::where('email', 'account.officer@test.lra')->firstOrFail();
        $otherStaff = User::where('email', 'account.manager@test.lra')->firstOrFail();
        $this->target($staff, '2026-10-01', '2026-10-31');

        $partialBill = $this->bill('DASH-PARTIAL', $staff);
        $this->claim($partialBill, $staff, 'CLAIM-PARTIAL', 50, PaymentVerification::STATUS_CONFIRMED, '2026-09-20');
        Payment::create([
            'bill_id' => $partialBill->id,
            'document_number' => $partialBill->document_number,
            'amount' => 30,
            'receipt_number' => 'CLAIM-PARTIAL',
            'verified_by' => $staff->id,
            'verified_at' => '2026-10-17 11:24:08',
        ]);
        Payment::create([
            'bill_id' => $partialBill->id,
            'document_number' => $partialBill->document_number,
            'amount' => 7,
            'receipt_number' => 'CLAIM-PARTIAL-SECOND',
            'verified_by' => $staff->id,
            'verified_at' => '2026-11-01 09:00:00',
        ]);

        $pendingBill = $this->bill('DASH-PENDING', $staff);
        $this->claim($pendingBill, $staff, 'CLAIM-PENDING', 25, PaymentVerification::STATUS_PENDING, '2026-10-17');

        $rejectedBill = $this->bill('DASH-REJECTED', $staff);
        $this->claim($rejectedBill, $staff, 'CLAIM-REJECTED', 40, PaymentVerification::STATUS_REJECTED, '2026-10-17');

        $unpostedBill = $this->bill('DASH-UNPOSTED', $staff);
        $this->claim($unpostedBill, $staff, 'CLAIM-UNPOSTED', 15, PaymentVerification::STATUS_CONFIRMED, '2026-10-17');

        $outsideWindowBill = $this->bill('DASH-OUTSIDE-WINDOW', $staff);
        $this->claim($outsideWindowBill, $staff, 'CLAIM-OUTSIDE-WINDOW', 11, PaymentVerification::STATUS_CONFIRMED, '2026-10-15');
        Payment::create([
            'bill_id' => $outsideWindowBill->id,
            'document_number' => $outsideWindowBill->document_number,
            'amount' => 11,
            'receipt_number' => 'CLAIM-OUTSIDE-WINDOW',
            'verified_by' => $staff->id,
            'verified_at' => '2026-09-30 23:59:59',
        ]);

        $otherStaffBill = $this->bill('DASH-OTHER-STAFF', $otherStaff);
        Payment::create([
            'bill_id' => $otherStaffBill->id,
            'document_number' => $otherStaffBill->document_number,
            'amount' => 99,
            'receipt_number' => 'OTHER-STAFF-PAYMENT',
            'verified_by' => $otherStaff->id,
            'verified_at' => '2026-10-17 11:24:08',
        ]);

        Sanctum::actingAs($staff);
        $response = $this->getJson('/api/v1/dashboard/my?fresh=1')->assertOk();

        $response->assertJsonPath('data.performance.indicators.payments_verified.value', 1);
        $response->assertJsonPath('data.performance.indicators.payments_verified.label', 'Payments Verified');
        $response->assertJsonPath('data.performance.indicators.collections_amount.value', 30);
        $response->assertJsonPath('data.performance.indicators.collections_amount.label', 'Amount Verified');
        $response->assertJsonPath('data.bills_area.amount_paid', 48);
        $response->assertJsonPath('data.bills_area.amount_verified', 48);
        $response->assertJsonPath('data.bills_area.total_bills', 5);
        $this->assertSame(['-' => 5], $response->json('data.bills_area.by_classification'));
        $response->assertJsonStructure([
            'data' => [
                'bills_area' => [
                    'total_bills',
                    'total_tax_due',
                    'outstanding',
                    'amount_paid',
                    'amount_verified',
                    'properties',
                    'areas',
                    'by_classification',
                ],
            ],
        ]);
    }

    public function test_amount_verified_is_zero_when_no_posted_payments_match_the_target_window(): void
    {
        $staff = User::where('email', 'account.officer@test.lra')->firstOrFail();
        $this->target($staff, '2026-10-01', '2026-10-31');

        Sanctum::actingAs($staff);
        $response = $this->getJson('/api/v1/dashboard/my?fresh=1')->assertOk();

        $response->assertJsonPath('data.performance.indicators.payments_verified.value', 0);
        $response->assertJsonPath('data.performance.indicators.collections_amount.value', 0);
        $response->assertJsonPath('data.bills_area.amount_verified', 0);
    }

    public function test_dashboard_does_not_expose_payment_indicators_without_existing_payment_permissions(): void
    {
        $staff = User::where('email', 'val.officer@test.lra')->firstOrFail();
        Sanctum::actingAs($staff);

        $response = $this->getJson('/api/v1/dashboard/my?fresh=1')->assertOk();

        $this->assertArrayNotHasKey('payments_verified', $response->json('data.performance.indicators'));
        $this->assertArrayNotHasKey('collections_amount', $response->json('data.performance.indicators'));
    }

    private function target(User $user, string $start, string $end): StaffTarget
    {
        return StaffTarget::create([
            'user_id' => $user->id,
            'section' => 'Account & Records',
            'metric' => 'collections_amount',
            'target_value' => 100,
            'measurement_unit' => 'USD',
            'frequency' => 'Monthly',
            'start_date' => $start,
            'end_date' => $end,
            'period' => '2026',
            'status' => 'Approved',
            'approved_at' => now(),
        ]);
    }

    private function bill(string $document, User $accountStaff): PropertyBill
    {
        return PropertyBill::create([
            'document_number' => $document,
            'property_id' => $document,
            'taxpayer_name' => 'Dashboard payment test',
            'property_address' => 'Dashboard test address',
            'total_tax_due' => 100,
            'outstanding_balance' => 100,
            'tax_amount' => 100,
            'date_logged' => '2026-10-01',
            'account_staff_id' => $accountStaff->id,
        ]);
    }

    private function claim(
        PropertyBill $bill,
        User $claimant,
        string $receipt,
        float $amount,
        string $status,
        string $createdAt,
    ): PaymentVerification {
        return PaymentVerification::create([
            'bill_id' => $bill->id,
            'claimed_by' => $claimant->id,
            'property_id' => $bill->property_id,
            'document_number' => $bill->document_number,
            'receipt_number' => $receipt,
            'receipt_bill_number' => $bill->document_number,
            'amount_claimed' => $amount,
            'payment_period' => '2026',
            'receipt_date' => '2026-10-17',
            'match_status' => $status === PaymentVerification::STATUS_CONFIRMED
                ? PaymentVerification::MATCH_MATCH
                : PaymentVerification::MATCH_PENDING,
            'verified_amount' => $status === PaymentVerification::STATUS_CONFIRMED ? min($amount, 30) : null,
            'verified_by' => $status === PaymentVerification::STATUS_CONFIRMED ? $claimant->id : null,
            'verified_at' => $status === PaymentVerification::STATUS_CONFIRMED ? '2026-10-17 11:24:08' : null,
            'verification_status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
