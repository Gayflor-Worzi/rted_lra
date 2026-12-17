<?php

namespace Tests\Feature;

use App\Models\EnforcementVisit;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\SyncTransaction;
use App\Models\Task;
use App\Models\TaskEngagement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\LocalDemoUsers;
use Tests\TestCase;

class EnforcementVisitOutcomeTest extends TestCase
{
    use LocalDemoUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function fieldTask(string $document): array
    {
        $officer = User::where('email', 'enf.officer@test.lra')->firstOrFail();
        $bill = PropertyBill::create([
            'document_number' => $document,
            'property_id' => 'P-'.$document,
            'taxpayer_name' => 'Visit outcome taxpayer',
            'tin' => 'TIN-'.$document,
            'property_address' => 'Visit outcome address',
            'delivery_status' => 'Logged',
            'case_status' => 'Assigned',
            'payment_status' => 'Unpaid',
            'date_logged' => now()->toDateString(),
            'tax_amount' => 100,
            'total_tax_due' => 100,
            'outstanding_balance' => 100,
            'assigned_enforcement_officer_id' => $officer->id,
        ]);
        $task = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => $bill->id,
            'assigned_to' => $officer->id,
            'status' => 'Assigned',
        ]);

        return [$officer, $bill, $task];
    }

    public function test_assigned_officer_can_load_the_scoped_bill_snapshot_from_task_details(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('VISIT-DRAWER-DETAILS');
        Sanctum::actingAs($officer);

        $this->getJson("/api/v1/tasks/{$task->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $task->id)
            ->assertJsonPath('data.reference_type', 'property_bill')
            ->assertJsonPath('data.reference_id', $bill->id)
            ->assertJsonPath('data.bill.id', $bill->id)
            ->assertJsonPath('data.bill.document_number', 'VISIT-DRAWER-DETAILS')
            ->assertJsonPath('data.bill.taxpayer_name', 'Visit outcome taxpayer')
            ->assertJsonPath('data.payments', [])
            ->assertJsonPath('data.verifications', []);
    }

    public function test_unsuccessful_visit_does_not_complete_or_deliver_the_bill_task(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('VISIT-UNDELIVERED');
        Sanctum::actingAs($officer);

        $this->postJson('/api/v1/enforcement-visits', [
            'task_id' => $task->id,
            'bill_id' => $bill->id,
            'status' => 'Premises Locked',
            'delivery_status' => EnforcementVisit::DELIVERY_UNDELIVERED,
            'delivery_failure_code' => EnforcementVisit::DELIVERY_UNDELIVERED,
            'failure_reason' => 'Premises were locked.',
        ])->assertCreated();

        $this->assertSame(EnforcementVisit::DELIVERY_UNDELIVERED, $bill->fresh()->delivery_status);
        $this->assertSame('Assigned', $bill->fresh()->case_status);
        $this->assertSame('Assigned', $task->fresh()->status);
        $this->assertDatabaseHas('enforcement_visits', [
            'task_id' => $task->id,
            'delivery_status' => EnforcementVisit::DELIVERY_UNDELIVERED,
        ]);

        $this->postJson("/api/v1/enforcement-assignments/{$task->id}/action", ['action' => 'completed'])
            ->assertStatus(422);
        $this->assertSame('Assigned', $task->fresh()->status);
    }

    public function test_delivered_visit_completes_the_task_and_bill(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('VISIT-DELIVERED');
        Sanctum::actingAs($officer);

        $this->postJson('/api/v1/enforcement-visits', [
            'task_id' => $task->id,
            'bill_id' => $bill->id,
            'status' => 'Visited - Delivered',
            'delivery_status' => EnforcementVisit::DELIVERY_DELIVERED,
            'recipient_name' => 'Visit outcome taxpayer',
        ])->assertCreated();

        $this->assertSame('Delivered', $task->fresh()->status);
        $this->assertSame('Delivered', $bill->fresh()->case_status);
        $this->assertSame('Delivered', $bill->fresh()->delivery_status);
        $this->assertNotNull($bill->fresh()->delivery_date);
    }

    public function test_non_property_bill_task_rejects_supplied_bill_before_visit_or_evidence_is_stored(): void
    {
        [$officer, $bill] = $this->fieldTask('VISIT-NON-BILL-MISMATCH');
        $task = Task::create([
            'task_type' => Task::TYPE_ENFORCEMENT_VISIT,
            'section' => 'Enforcement',
            'reference_type' => 'valuation',
            'reference_id' => 999,
            'assigned_to' => $officer->id,
            'status' => 'Assigned',
        ]);
        Storage::fake('local');
        Sanctum::actingAs($officer);

        $this->postJson('/api/v1/enforcement-visits', [
            'task_id' => $task->id,
            'bill_id' => $bill->id,
            'status' => 'Premises Locked',
            'visit_photo' => 'data:image/jpeg;base64,ZmFrZS1waG90bw==',
        ])->assertUnprocessable();

        $this->assertSame(0, EnforcementVisit::count());
        $this->assertDatabaseCount('evidence_photos', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('evidence'));
        $this->assertSame('Assigned', $task->fresh()->status);
    }

    public function test_property_bill_task_rejects_mismatched_bill_before_visit_or_evidence_is_stored(): void
    {
        [$officer, , $task] = $this->fieldTask('VISIT-BILL-MISMATCH-A');
        [, $otherBill] = $this->fieldTask('VISIT-BILL-MISMATCH-B');
        Storage::fake('local');
        Sanctum::actingAs($officer);

        $this->postJson('/api/v1/enforcement-visits', [
            'task_id' => $task->id,
            'bill_id' => $otherBill->id,
            'status' => 'Premises Locked',
            'visit_photo' => 'data:image/jpeg;base64,ZmFrZS1waG90bw==',
        ])->assertUnprocessable();

        $this->assertSame(0, EnforcementVisit::count());
        $this->assertDatabaseCount('evidence_photos', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('evidence'));
        $this->assertSame('Assigned', $task->fresh()->status);
        $this->assertSame('Assigned', $otherBill->tasks()->firstOrFail()->fresh()->status);
    }

    public function test_matching_property_bill_task_accepts_bill_and_non_bill_task_without_bill_remains_valid(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('VISIT-BILL-MATCHED');
        Storage::fake('local');
        Sanctum::actingAs($officer);

        $this->postJson('/api/v1/enforcement-visits', [
            'task_id' => $task->id,
            'bill_id' => $bill->id,
            'status' => 'Premises Locked',
            'visit_photo' => 'data:image/jpeg;base64,ZmFrZS1waG90bw==',
        ])->assertCreated()
            ->assertJsonPath('data.bill_id', $bill->id);

        $this->assertDatabaseHas('evidence_photos', [
            'task_id' => $task->id,
            'bill_id' => $bill->id,
        ]);
        $this->assertCount(1, Storage::disk('local')->allFiles('evidence'));

        $nonBillTask = Task::create([
            'task_type' => Task::TYPE_ENFORCEMENT_VISIT,
            'section' => 'Enforcement',
            'reference_type' => 'valuation',
            'reference_id' => 1001,
            'assigned_to' => $officer->id,
            'status' => 'Assigned',
        ]);

        $this->postJson('/api/v1/enforcement-visits', [
            'task_id' => $nonBillTask->id,
            'status' => 'Follow-up recorded',
        ])->assertCreated()
            ->assertJsonPath('data.bill_id', null);

        $this->assertDatabaseHas('enforcement_visits', [
            'task_id' => $nonBillTask->id,
            'bill_id' => null,
        ]);
    }

    public function test_legacy_returned_to_office_value_is_normalized_to_returned(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('VISIT-LEGACY-RETURN');
        Sanctum::actingAs($officer);

        $this->postJson('/api/v1/enforcement-visits', [
            'task_id' => $task->id,
            'bill_id' => $bill->id,
            'status' => 'Premises Locked',
            'delivery_status' => 'Returned to Office',
            'delivery_failure_code' => EnforcementVisit::DELIVERY_RETURNED,
            'failure_reason' => 'The taxpayer was unavailable.',
        ])->assertCreated();

        $this->assertSame(EnforcementVisit::DELIVERY_RETURNED, $bill->visits()->latest('id')->value('delivery_status'));
        $this->assertSame(EnforcementVisit::DELIVERY_RETURNED, $bill->fresh()->delivery_status);
    }

    public function test_offline_visit_with_payment_claim_replays_without_duplicate_claim_or_payment(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('VISIT-OFFLINE-CLAIM');
        Sanctum::actingAs($officer);
        Storage::fake('local');
        $payload = [
            'assignment_id' => $task->id,
            'property_bill_id' => $bill->id,
            'status' => 'Visited - Payment Follow-up',
            'gps_lat' => 6.3001,
            'gps_lng' => -10.8001,
            'claim_receipt_number' => 'REC-VISIT-OFFLINE-1',
            'claim_amount' => 50,
            'claim_receipt_photo' => 'data:image/jpeg;base64,ZmFrZS1yZWNlaXB0',
            'local_transaction_id' => 'MOB-VISIT-OFFLINE-CLAIM-1',
        ];

        $first = $this->postJson('/api/v1/enforcement-visits', $payload)
            ->assertCreated()
            ->assertJsonPath('data.bill_id', $bill->id);
        $replay = $this->postJson('/api/v1/enforcement-visits', $payload)
            ->assertOk()
            ->assertJsonPath('data.replayed', true);

        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $this->assertSame(1, EnforcementVisit::where('bill_id', $bill->id)->count());
        $this->assertSame(1, PaymentVerification::where('bill_id', $bill->id)->count());
        $this->assertSame('Pending', PaymentVerification::where('bill_id', $bill->id)->value('verification_status'));
        $this->assertSame(0, $bill->payments()->count());
        $this->assertSame(1, SyncTransaction::where('user_id', $officer->id)
            ->where('local_transaction_id', 'MOB-VISIT-OFFLINE-CLAIM-1')
            ->where('entity_type', 'visit')
            ->count());
    }

    public function test_on_the_spot_payment_claim_requires_receipt_evidence(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('VISIT-CLAIM-NO-PHOTO');
        Sanctum::actingAs($officer);

        $this->postJson('/api/v1/enforcement-visits', [
            'assignment_id' => $task->id,
            'property_bill_id' => $bill->id,
            'status' => 'Visited - Payment Follow-up',
            'claim_receipt_number' => 'REC-VISIT-NO-PHOTO',
            'claim_amount' => 50,
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'Receipt evidence is required for an on-the-spot payment claim.');

        $this->assertSame(0, EnforcementVisit::where('bill_id', $bill->id)->count());
        $this->assertSame(0, PaymentVerification::where('bill_id', $bill->id)->count());
    }

    public function test_unified_delivery_activity_links_visit_and_engagement_and_records_audit(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('UNIFIED-DELIVERED');
        Sanctum::actingAs($officer);

        $response = $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            'activity_category' => 'bill_delivery',
            'delivery_outcome' => 'Delivered',
            'recipient_name' => 'Unified activity taxpayer',
            'notes' => 'Bill received in person.',
            'local_transaction_id' => 'WEB-UNIFIED-DELIVERED-1',
        ])->assertCreated();

        $visitId = $response->json('data.visit_id');
        $engagementId = $response->json('data.engagement_id');
        $this->assertDatabaseHas('enforcement_visits', [
            'id' => $visitId,
            'bill_id' => $bill->id,
            'task_id' => $task->id,
            'engagement_id' => $engagementId,
            'delivery_status' => EnforcementVisit::DELIVERY_DELIVERED,
        ]);
        $this->assertDatabaseHas('task_engagements', [
            'id' => $engagementId,
            'task_id' => $task->id,
            'engagement_type' => TaskEngagement::TYPE_BILL_DELIVERED,
            'officer_id' => $officer->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => EnforcementVisit::class,
            'auditable_id' => $visitId,
            'action' => 'enforcement.visit_recorded',
        ]);
        $this->assertSame(1, TaskEngagement::where('task_id', $task->id)->count());
        $this->assertSame('Delivered', $task->fresh()->status);
        $this->assertSame('Delivered', $bill->fresh()->case_status);

        $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            'activity_category' => 'bill_delivery',
            'delivery_outcome' => 'Delivered',
            'recipient_name' => 'Unified activity taxpayer',
            'local_transaction_id' => 'WEB-UNIFIED-DELIVERED-1',
        ])->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame(1, EnforcementVisit::where('task_id', $task->id)->count());
        $this->assertSame(1, TaskEngagement::where('task_id', $task->id)->count());
    }

    public function test_unified_failed_delivery_does_not_advance_task_or_bill_case_status(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('UNIFIED-FAILED');
        Sanctum::actingAs($officer);

        $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            'activity_category' => 'bill_delivery',
            'delivery_outcome' => 'Not Delivered',
            'delivery_failure_code' => EnforcementVisit::DELIVERY_UNDELIVERED,
            'failure_reason' => 'The premises were locked.',
            'local_transaction_id' => 'WEB-UNIFIED-FAILED-1',
        ])->assertCreated();

        $this->assertSame(EnforcementVisit::DELIVERY_UNDELIVERED, $bill->fresh()->delivery_status);
        $this->assertSame('Assigned', $bill->fresh()->case_status);
        $this->assertSame('Assigned', $task->fresh()->status);
        $this->assertSame(1, $task->engagements()->count());
        $this->assertSame(1, $task->engagements()->firstOrFail()->visit()->count());
    }

    public function test_successful_delivery_retry_updates_bill_after_an_unsuccessful_attempt(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('UNIFIED-RETRY-DELIVERY');
        Sanctum::actingAs($officer);

        $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            'activity_category' => 'bill_delivery',
            'delivery_outcome' => 'Not Delivered',
            'delivery_failure_code' => EnforcementVisit::DELIVERY_UNDELIVERED,
            'failure_reason' => 'The premises were locked.',
            'local_transaction_id' => 'WEB-UNIFIED-RETRY-FAIL-1',
        ])->assertCreated();

        $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            'activity_category' => 'bill_delivery',
            'delivery_outcome' => 'Delivered',
            'recipient_name' => 'Taxpayer Name',
            'local_transaction_id' => 'WEB-UNIFIED-RETRY-SUCCESS-1',
        ])->assertCreated();

        $this->assertSame(EnforcementVisit::DELIVERY_DELIVERED, $bill->fresh()->delivery_status);
        $this->assertSame('Delivered', $bill->fresh()->case_status);
        $this->assertSame('Delivered', $task->fresh()->status);
    }

    public function test_unified_payment_follow_up_records_activity_without_changing_financial_or_task_state(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('UNIFIED-PAYMENT-FOLLOWUP');
        Sanctum::actingAs($officer);

        $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            'activity_category' => 'payment_follow_up',
            'contact_outcome' => 'promised_payment',
            'payment_commitment' => true,
            'promised_payment_date' => now()->addDays(7)->toDateString(),
            'notes' => 'Taxpayer expects to pay next week.',
            'local_transaction_id' => 'WEB-UNIFIED-PAYMENT-1',
        ])->assertCreated();

        $engagement = $task->engagements()->firstOrFail();
        $this->assertSame(TaskEngagement::TYPE_PAYMENT_FOLLOW_UP, $engagement->engagement_type);
        $this->assertSame('promised_payment', $engagement->outcome);
        $this->assertNull($engagement->visit()->first());
        $this->assertSame('Assigned', $task->fresh()->status);
        $this->assertSame('Unpaid', $bill->fresh()->payment_status);
        $this->assertSame(0, PaymentVerification::where('bill_id', $bill->id)->count());
    }

    public function test_unified_telephone_and_message_activities_do_not_change_bill_or_task_state(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('UNIFIED-CONTACT');
        Sanctum::actingAs($officer);

        foreach ([
            ['telephone_engagement', 'contact_made', 'PHONE'],
            ['message_engagement', 'left_message', 'MESSAGE'],
        ] as [$category, $outcome, $suffix]) {
            $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
                'activity_category' => $category,
                'contact_outcome' => $outcome,
                'notes' => "{$category} recorded.",
                'local_transaction_id' => "WEB-UNIFIED-CONTACT-{$suffix}",
            ])->assertCreated();
        }

        $this->assertSame(2, $task->engagements()->count());
        $this->assertSame(0, EnforcementVisit::where('task_id', $task->id)->count());
        $this->assertSame('Assigned', $task->fresh()->status);
        $this->assertSame('Assigned', $bill->fresh()->case_status);
        $this->assertSame('Logged', $bill->fresh()->delivery_status);
        $this->assertSame('Unpaid', $bill->fresh()->payment_status);
        $this->assertSame(0, PaymentVerification::where('bill_id', $bill->id)->count());
    }

    public function test_legacy_mobile_bill_delivery_replays_through_unified_activity_without_losing_evidence(): void
    {
        [$officer, $bill, $task] = $this->fieldTask('LEGACY-MOBILE-DELIVERY');
        Sanctum::actingAs($officer);
        Storage::fake('local');
        $payload = [
            'engagement_type' => TaskEngagement::TYPE_BILL_DELIVERED,
            'outcome' => 'delivered',
            'notes' => 'Migrated from the offline engagement outbox.',
            'occurred_at' => now()->toISOString(),
            'local_transaction_id' => 'MOB-LEGACY-DELIVERY-1',
            'delivery_outcome' => 'Delivered',
            'recipient_name' => 'Legacy taxpayer',
            'proof_photo' => 'data:image/jpeg;base64,ZmFrZS1sZWdhY3ktcGhvdG8=',
        ];

        $first = $this->postJson("/api/v1/tasks/{$task->id}/engagements", $payload)
            ->assertCreated()
            ->json('data');
        $replay = $this->postJson("/api/v1/tasks/{$task->id}/engagements", $payload)
            ->assertOk()
            ->assertJsonPath('data.replayed', true)
            ->json('data');

        $this->assertSame($first['id'], $replay['id']);
        $this->assertSame($first['visit_id'], $replay['visit_id']);
        $this->assertSame($first['engagement_id'], $replay['engagement_id']);
        $this->assertSame(1, EnforcementVisit::where('task_id', $task->id)->count());
        $this->assertSame(1, TaskEngagement::where('task_id', $task->id)->count());
        $this->assertDatabaseHas('enforcement_visits', [
            'id' => $first['visit_id'],
            'task_id' => $task->id,
            'bill_id' => $bill->id,
            'engagement_id' => $first['engagement_id'],
            'delivery_status' => EnforcementVisit::DELIVERY_DELIVERED,
        ]);
        $this->assertDatabaseHas('evidence_photos', [
            'visit_id' => $first['visit_id'],
            'task_id' => $task->id,
            'bill_id' => $bill->id,
            'officer_id' => $officer->id,
        ]);
        $this->assertDatabaseHas('sync_transactions', [
            'user_id' => $officer->id,
            'local_transaction_id' => 'MOB-LEGACY-DELIVERY-1',
            'entity_type' => 'visit',
            'entity_id' => $first['visit_id'],
        ]);
    }

    public function test_legacy_mobile_activity_rejects_unsupported_events_and_preserves_task_scope(): void
    {
        [$officer, , $task] = $this->fieldTask('LEGACY-MOBILE-REJECT');
        Sanctum::actingAs($officer);

        $this->postJson("/api/v1/tasks/{$task->id}/engagements", [
            'engagement_type' => TaskEngagement::TYPE_VERIFICATION,
            'local_transaction_id' => 'MOB-LEGACY-VERIFICATION-1',
        ])->assertUnprocessable()
            ->assertJsonPath('message', 'This legacy activity type is not an officer-entered activity. Submit it through its dedicated workflow.');

        $otherOfficer = $this->localRoleUser('legacy.other.officer@test.lra', 'Enforcement Officer', 'ENF');
        $task->update(['assigned_to' => $otherOfficer->id]);
        $this->postJson("/api/v1/tasks/{$task->id}/engagements", [
            'engagement_type' => TaskEngagement::TYPE_FOLLOW_UP,
            'outcome' => 'no_contact',
            'local_transaction_id' => 'MOB-LEGACY-OUT-OF-SCOPE-1',
        ])->assertForbidden();

        $this->assertSame(0, TaskEngagement::where('task_id', $task->id)->count());
        $this->assertSame(0, EnforcementVisit::where('task_id', $task->id)->count());
    }
}
