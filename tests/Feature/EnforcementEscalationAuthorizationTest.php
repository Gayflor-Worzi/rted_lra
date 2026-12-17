<?php

namespace Tests\Feature;

use App\Models\EnforcementEscalationRequest;
use App\Models\EvidencePhoto;
use App\Models\PropertyBill;
use App\Models\Task;
use App\Models\TaskEngagement;
use App\Models\User;
use App\Services\EscalationService;
use App\Services\AuditService;
use App\Services\EnforcementEscalationExecutionBackfill;
use App\Services\TaskWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\LocalDemoUsers;
use Tests\TestCase;

class EnforcementEscalationAuthorizationTest extends TestCase
{
    use LocalDemoUsers;
    use RefreshDatabase;

    private User $supervisor;

    private User $manager;

    private User $officer;

    private User $assistantCommissioner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->supervisor = $this->localEnforcementSupervisor();
        $this->manager = $this->localRoleUser('escalation.manager@test.lra', 'Enforcement Manager', 'ENF');
        $this->officer = User::where('email', 'enf.officer@test.lra')->firstOrFail();
        $this->assistantCommissioner = User::where('email', 'ac@test.lra')->firstOrFail();
    }

    private function eligibleTask(string $suffix = 'A'): array
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());

        $bill = PropertyBill::create([
            'document_number' => 'ESC-REQ-'.$suffix,
            'property_id' => 'P-ESC-REQ-'.$suffix,
            'taxpayer_name' => 'Escalation Request Taxpayer',
            'tin' => 'TIN-ESC-REQ-'.$suffix,
            'property_address' => 'Escalation Request Address',
            'date_logged' => '2026-08-01',
            'delivery_date' => '2026-10-01',
            'delivery_status' => 'Delivered',
            'total_tax_due' => 5000,
            'outstanding_balance' => 5000,
            'tax_amount' => 5000,
            'payment_status' => 'Unpaid',
            'case_status' => 'Delivered',
        ]);
        $task = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => $bill->id,
            'assigned_to' => $this->officer->id,
            'status' => 'Delivered',
        ]);

        return [$bill, $task];
    }

    private function submit(Task $task): array
    {
        Sanctum::actingAs($this->supervisor);

        $response = $this->postJson("/api/v1/tasks/{$task->id}/escalation-requests", [
            'reason' => 'The bill remains unpaid after the applicable period.',
            'supporting_information' => 'Delivery evidence is attached to the task history.',
            'task_id' => $task->id + 1000,
            'requested_by' => $this->manager->id,
            'status' => 'approved',
            'target_status' => 'Closed',
        ])->assertCreated();

        return $response->json('data');
    }

    private function approvedRequest(Task $task, string $action, string $targetStatus): EnforcementEscalationRequest
    {
        $request = EnforcementEscalationRequest::query()->create([
            'task_id' => $task->id,
            'requested_by' => $this->supervisor->id,
            'status' => EnforcementEscalationRequest::STATUS_APPROVED,
            'requested_action' => $action,
            'target_status' => $targetStatus,
            'reason' => 'Approved test escalation request.',
        ]);

        $request->forceFill([
            'decided_by' => $this->manager->id,
            'decided_at' => now(),
            'execution_authorized_at' => now(),
        ])->save();

        return $request;
    }

    private function historicalApproval(
        EnforcementEscalationRequest $request,
        string $approvedAt,
        ?int $eventTaskId = null,
        ?string $eventAction = null,
        ?string $eventTarget = null,
    ): void {
        $request->forceFill([
            'decided_at' => $approvedAt,
            'execution_authorized_at' => null,
        ])->save();
        $this->travelTo(\Illuminate\Support\Carbon::parse($approvedAt));

        app(AuditService::class)->record(
            $request,
            'enforcement.escalation_approved',
            $this->manager->id,
            ['status' => EnforcementEscalationRequest::STATUS_PENDING],
            [
                'status' => EnforcementEscalationRequest::STATUS_APPROVED,
                'task_id' => $eventTaskId ?? $request->task_id,
                'requested_action' => $eventAction ?? $request->requested_action,
                'target_status' => $eventTarget ?? $request->target_status,
            ],
        );
    }

    private function historicalTransition(Task $task, string $transitionedAt, string $from = 'Payment Follow-up'): void
    {
        $task->history()->create([
            'from_status' => $from,
            'to_status' => '30-Day Warning',
            'action' => 'auto',
            'performed_by' => $this->manager->id,
            'remarks' => 'Historical escalation transition.',
            'created_at' => $transitionedAt,
        ]);
    }

    private function historicalExecution(
        EnforcementEscalationRequest $request,
        string $executedAt,
        ?int $eventTaskId = null,
        ?string $eventAction = null,
        ?string $eventTarget = null,
        ?string $eventStage = null,
    ): void {
        $this->travelTo(\Illuminate\Support\Carbon::parse($executedAt));
        app(AuditService::class)->record(
            $request,
            'enforcement.escalation_action_executed',
            $this->manager->id,
            [],
            [
                'task_id' => $eventTaskId ?? $request->task_id,
                'requested_action' => $eventAction ?? $request->requested_action,
                'target_status' => $eventTarget ?? $request->target_status,
                'result_stage' => $eventStage ?? '30-Day Warning',
            ],
        );
    }

    public function test_assistant_commissioner_retains_bill_status_read_access_but_cannot_escalate_or_advance(): void
    {
        [$bill, $task] = $this->eligibleTask('AC');
        Sanctum::actingAs($this->assistantCommissioner);

        $this->getJson("/api/v1/property-bills/{$bill->id}")
            ->assertOk()
            ->assertJsonPath('data.case_status', 'Delivered');

        $this->postJson("/api/v1/tasks/{$task->id}/escalation-requests", [
            'reason' => 'Request from oversight.',
        ])->assertForbidden();

        $this->postJson("/api/v1/tasks/{$task->id}/transition", [
            'to_status' => 'Closed',
            'action' => 'escalate',
        ])->assertForbidden();
        Sanctum::actingAs($this->officer);
        $this->postJson("/api/v1/enforcement-assignments/{$task->id}/action", [
            'action' => 'escalate',
            'notes' => 'Direct field escalation must use manager review.',
        ])->assertUnprocessable();
        $this->postJson("/api/v1/tasks/{$task->id}/transition", [
            'to_status' => 'Closed',
            'action' => 'complete',
        ])->assertForbidden();

        Sanctum::actingAs($this->assistantCommissioner);
        $this->postJson("/api/v1/tasks/{$task->id}/advance")
            ->assertForbidden();
        $this->postJson("/api/v1/tasks/{$task->id}/assign", [
            'assigned_to' => $this->officer->id,
        ])->assertForbidden();
        $this->postJson("/api/v1/tasks/{$task->id}/engagements", [
            'engagement_type' => 'note',
            'notes' => 'An oversight user must not record an operational engagement.',
        ])->assertForbidden();

        $created = $this->submit($task);
        Sanctum::actingAs($this->assistantCommissioner);
        $this->postJson("/api/v1/enforcement/escalation-requests/{$created['id']}/approve", [
            'remarks' => 'An oversight user cannot approve escalations.',
        ])->assertForbidden();

        $this->assertFalse($this->assistantCommissioner->canPermission('enforcement.escalate'));
        $this->assertFalse($this->assistantCommissioner->canPermission('enforcement.escalation_override'));
        $this->assertSame('Delivered', $task->fresh()->status);
    }

    public function test_supervisor_can_submit_scoped_request_but_cannot_approve_it(): void
    {
        [, $task] = $this->eligibleTask('SUP');
        $this->assertTrue($this->supervisor->canPermission('enforcement.escalate'));
        $this->assertTrue($this->manager->canPermission('enforcement.escalation.approve'));
        $this->assertFalse($this->assistantCommissioner->canPermission('enforcement.escalation.approve'));
        $created = $this->submit($task);

        $this->assertSame($task->id, $created['task_id']);
        $this->assertSame($this->supervisor->id, $created['requested_by']);
        $this->assertSame('pending', $created['status']);
        $this->assertSame('30-Day Warning', $created['target_status']);
        $this->assertSame('Delivered', $task->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'enforcement.escalation_requested',
            'actor_id' => $this->supervisor->id,
            'auditable_type' => EnforcementEscalationRequest::class,
            'auditable_id' => $created['id'],
        ]);
        Sanctum::actingAs($this->supervisor);
        $this->postJson("/api/v1/tasks/{$task->id}/escalation-requests", [
            'reason' => 'A second pending request for the same task is not allowed.',
        ])->assertStatus(409);

        $this->postJson("/api/v1/enforcement/escalation-requests/{$created['id']}/approve", [
            'remarks' => 'Cannot approve own request.',
        ])->assertForbidden();

        $otherSupervisor = $this->localRoleUser('another.escalation.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        Sanctum::actingAs($otherSupervisor);
        $this->postJson("/api/v1/enforcement/escalation-requests/{$created['id']}/approve", [
            'remarks' => 'Another supervisor cannot approve.',
        ])->assertForbidden();

        $this->assertSame('pending', $this->requestRecord($created['id'])->status);

        Sanctum::actingAs($this->officer);
        $this->postJson("/api/v1/tasks/{$task->id}/escalation-requests", [
            'reason' => 'An enforcement officer cannot submit on behalf of the supervisor.',
        ])->assertForbidden();
    }

    public function test_enforcement_manager_can_approve_eligible_request_and_decision_is_attributed(): void
    {
        [$bill, $task] = $this->eligibleTask('APPROVE');
        $created = $this->submit($task);
        Sanctum::actingAs($this->manager);

        $this->postJson("/api/v1/enforcement/escalation-requests/{$created['id']}/approve", [
            'remarks' => 'Eligibility confirmed.',
            'status' => 'rejected',
            'decided_by' => $this->supervisor->id,
            'requested_by' => $this->manager->id,
            'task_id' => $task->id + 1000,
        ])->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decided_by', $this->manager->id)
            ->assertJsonPath('data.decision_remarks', 'Eligibility confirmed.');

        $this->assertSame('30-Day Warning', $task->fresh()->status);
        $this->assertNotNull($this->requestRecord($created['id'])->execution_authorized_at);
        $this->assertNotNull($this->requestRecord($created['id'])->executed_at);
        $this->assertSame('30-Day Warning', $bill->fresh()->escalation_stage);
        $this->assertSame('Unpaid', $bill->fresh()->payment_status);
        $this->assertSame($this->manager->id, $this->requestRecord($created['id'])->decided_by);
        $this->assertNotNull($this->requestRecord($created['id'])->decided_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'enforcement.escalation_approved',
            'actor_id' => $this->manager->id,
            'auditable_type' => EnforcementEscalationRequest::class,
            'auditable_id' => $created['id'],
        ]);
        $this->assertFalse($this->manager->canPermission('tasks.assign'));
        $this->assertFalse($this->manager->canPermission('payments.verify'));
    }

    public function test_rejected_and_pending_requests_do_not_trigger_escalation(): void
    {
        [$pendingBill, $pendingTask] = $this->eligibleTask('PENDING');
        $pending = $this->submit($pendingTask);

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/tasks/{$pendingTask->id}/advance")
            ->assertStatus(409);
        $this->postJson("/api/v1/tasks/{$pendingTask->id}/transition", [
            'to_status' => 'Escalated',
            'action' => 'escalate',
        ])->assertForbidden();
        $this->assertSame('Delivered', $pendingTask->fresh()->status);
        $this->assertNull(app(EscalationService::class)->autoAdvance(
            $pendingBill,
            $this->manager,
            $this->requestRecord($pending['id']),
        ));

        [$rejectedBill, $rejectedTask] = $this->eligibleTask('REJECTED');
        $rejected = $this->submit($rejectedTask);
        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/enforcement/escalation-requests/{$rejected['id']}/reject", [
            'remarks' => 'Supporting information is insufficient.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.decided_by', $this->manager->id)
            ->assertJsonPath('data.decision_remarks', 'Supporting information is insufficient.');

        $this->postJson("/api/v1/enforcement/escalation-requests/{$rejected['id']}/approve", [
            'remarks' => 'Late approval attempt.',
        ])->assertStatus(409);
        $this->postJson("/api/v1/tasks/{$rejectedTask->id}/transition", [
            'to_status' => 'Escalated',
            'action' => 'escalate',
        ])->assertForbidden();
        $this->postJson("/api/v1/tasks/{$rejectedTask->id}/advance")
            ->assertStatus(409);

        $this->assertSame('Delivered', $rejectedTask->fresh()->status);
        $this->assertNull(app(EscalationService::class)->autoAdvance(
            $rejectedBill,
            $this->manager,
            $this->requestRecord($rejected['id']),
        ));
        $this->assertFalse(app(TaskWorkflowService::class)->advanceTask($rejectedTask->fresh(), $this->manager)['advanced']);
        $this->assertSame('pending', $this->requestRecord($pending['id'])->status);
        $this->assertNotNull($this->requestRecord($rejected['id'])->decided_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'enforcement.escalation_rejected',
            'actor_id' => $this->manager->id,
            'auditable_type' => EnforcementEscalationRequest::class,
            'auditable_id' => $rejected['id'],
        ]);
    }

    public function test_manager_and_scheduled_advancement_cannot_escalate_without_approval(): void
    {
        [$bill, $task] = $this->eligibleTask('AUTO');
        $service = app(EscalationService::class);

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/tasks/{$task->id}/advance")->assertStatus(409);
        $this->assertNull($service->autoAdvance($bill, $this->manager));
        $this->assertFalse(app(TaskWorkflowService::class)->advanceTask($task->fresh(), $this->manager)['advanced']);
        $this->assertSame(0, app(TaskWorkflowService::class)->advanceDue());

        $this->artisan('tasks:advance')->assertSuccessful();
        $this->artisan('enforcement:escalate')->assertSuccessful();

        $this->assertSame('Delivered', $task->fresh()->status);
        $this->assertNull($bill->fresh()->thirty_day_notice_date);
        $this->assertSame(0, $task->fresh()->history()->count());
    }

    public function test_ordinary_task_transition_remains_available_to_an_authorized_user(): void
    {
        $administrator = $this->localRoleUser('workflow.admin@test.lra', 'System Administrator', 'ADM');
        $task = Task::create([
            'task_type' => Task::TYPE_OTHER,
            'section' => 'Administration',
            'reference_type' => 'other',
            'reference_id' => 999,
            'assigned_to' => $administrator->id,
            'status' => 'Assigned',
        ]);

        Sanctum::actingAs($administrator);
        $this->postJson("/api/v1/tasks/{$task->id}/transition", [
            'to_status' => 'Out for Delivery',
            'action' => 'complete',
        ])->assertOk();

        $this->assertSame('Out for Delivery', $task->fresh()->status);
    }

    public function test_matching_approved_request_executes_the_escalation_once(): void
    {
        [$bill, $task] = $this->eligibleTask('ONCE');
        $request = $this->approvedRequest($task, 'issue_thirty_day', '30-Day Warning');
        $service = app(EscalationService::class);

        $this->assertSame('30-Day Warning', $service->autoAdvance($bill, $this->manager, $request));
        $this->assertNotNull($request->fresh()->executed_at);
        $this->assertNull($service->autoAdvance($bill->fresh(), $this->manager, $request->fresh()));
        $this->assertSame('30-Day Warning', $task->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'enforcement.escalation_action_executed',
            'actor_id' => $this->manager->id,
            'auditable_type' => EnforcementEscalationRequest::class,
            'auditable_id' => $request->id,
        ]);
    }

    public function test_stale_wrong_task_and_mismatched_approved_requests_cannot_execute(): void
    {
        [$staleBill, $staleTask] = $this->eligibleTask('STALE');
        $staleRequest = $this->approvedRequest($staleTask, 'issue_thirty_day', '30-Day Warning');
        $staleBill->update(['outstanding_balance' => 0, 'payment_status' => 'Paid']);
        $this->assertNull(app(EscalationService::class)->autoAdvance($staleBill, $this->manager, $staleRequest));
        $this->assertSame('Delivered', $staleTask->fresh()->status);
        $this->assertNull($staleRequest->fresh()->executed_at);

        [$billA, $taskA] = $this->eligibleTask('MISMATCH-A');
        [, $taskB] = $this->eligibleTask('MISMATCH-B');
        $wrongTaskRequest = $this->approvedRequest($taskB, 'issue_thirty_day', '30-Day Warning');
        $wrongActionRequest = $this->approvedRequest($taskA, 'closure', 'Closed');
        $service = app(EscalationService::class);

        $this->assertNull($service->autoAdvance($billA, $this->manager, $wrongTaskRequest));
        $this->assertNull($service->autoAdvance($billA, $this->manager, $wrongActionRequest));
        $this->assertSame('Delivered', $taskA->fresh()->status);
        $this->assertSame('Delivered', $taskB->fresh()->status);
        $this->assertNull($wrongTaskRequest->fresh()->executed_at);
        $this->assertNull($wrongActionRequest->fresh()->executed_at);
    }

    public function test_legacy_approved_request_without_execution_authorization_is_quarantined(): void
    {
        [$bill, $task] = $this->eligibleTask('LEGACY');
        $request = $this->approvedRequest($task, 'issue_thirty_day', '30-Day Warning');
        $request->forceFill(['execution_authorized_at' => null])->save();

        $this->assertNull(app(EscalationService::class)->autoAdvance($bill, $this->manager, $request->fresh()));
        $this->assertSame('Delivered', $task->fresh()->status);
        $this->assertNull($request->fresh()->executed_at);
    }

    public function test_historical_execution_backfill_correlates_approval_transition_and_execution(): void
    {
        [, $task] = $this->eligibleTask('BACKFILL-VALID');
        $request = $this->approvedRequest($task, 'issue_thirty_day', '30-Day Warning');
        $this->historicalApproval($request, '2026-12-01 10:00:00');
        $this->historicalTransition($task, '2026-12-01 10:01:00');
        $this->historicalExecution($request, '2026-12-01 10:02:00');

        app(EnforcementEscalationExecutionBackfill::class)->backfill();

        $executedAt = $request->fresh()->executed_at?->format('Y-m-d H:i:s');
        $this->assertSame('2026-12-01 10:02:00', $executedAt);

        app(EnforcementEscalationExecutionBackfill::class)->backfill();

        $this->assertSame($executedAt, $request->fresh()->executed_at?->format('Y-m-d H:i:s'));
    }

    public function test_historical_transition_before_approval_does_not_authorize_backfill(): void
    {
        [, $task] = $this->eligibleTask('BACKFILL-PREAPPROVAL');
        $request = $this->approvedRequest($task, 'issue_thirty_day', '30-Day Warning');
        $this->historicalTransition($task, '2026-12-01 10:00:00');
        $this->historicalApproval($request, '2026-12-01 10:01:00');
        $this->historicalExecution($request, '2026-12-01 10:02:00');

        app(EnforcementEscalationExecutionBackfill::class)->backfill();

        $this->assertNull($request->fresh()->executed_at);
    }

    public function test_execution_event_without_approval_evidence_does_not_backfill(): void
    {
        [, $task] = $this->eligibleTask('BACKFILL-NO-APPROVAL');
        $request = $this->approvedRequest($task, 'issue_thirty_day', '30-Day Warning');
        $request->forceFill(['execution_authorized_at' => null])->save();
        $this->historicalTransition($task, '2026-12-01 10:01:00');
        $this->historicalExecution($request, '2026-12-01 10:02:00');

        app(EnforcementEscalationExecutionBackfill::class)->backfill();

        $this->assertNull($request->fresh()->executed_at);
    }

    public function test_unrelated_request_audit_events_cannot_correlate_another_request(): void
    {
        [, $taskA] = $this->eligibleTask('BACKFILL-UNRELATED-A');
        [, $taskB] = $this->eligibleTask('BACKFILL-UNRELATED-B');
        $requestA = $this->approvedRequest($taskA, 'issue_thirty_day', '30-Day Warning');
        $requestB = $this->approvedRequest($taskB, 'issue_thirty_day', '30-Day Warning');

        $this->historicalApproval(
            $requestA,
            '2026-12-01 10:00:00',
            $taskB->id,
            'issue_thirty_day',
            '30-Day Warning',
        );
        $this->historicalTransition($taskB, '2026-12-01 10:01:00');
        $this->historicalExecution(
            $requestA,
            '2026-12-01 10:02:00',
            $taskB->id,
            'issue_thirty_day',
            '30-Day Warning',
            '30-Day Warning',
        );

        app(EnforcementEscalationExecutionBackfill::class)->backfill();

        $this->assertNull($requestA->fresh()->executed_at);
        $this->assertNull($requestB->fresh()->executed_at);
    }

    public function test_ambiguous_or_inconsistent_historical_evidence_stays_quarantined(): void
    {
        [, $ambiguousTask] = $this->eligibleTask('BACKFILL-AMBIGUOUS');
        $ambiguousRequest = $this->approvedRequest($ambiguousTask, 'issue_thirty_day', '30-Day Warning');
        $this->historicalApproval($ambiguousRequest, '2026-12-01 10:00:00');
        $this->historicalApproval($ambiguousRequest, '2026-12-01 10:00:30');
        $this->historicalTransition($ambiguousTask, '2026-12-01 10:01:00');
        $this->historicalExecution($ambiguousRequest, '2026-12-01 10:02:00');

        [, $inconsistentTask] = $this->eligibleTask('BACKFILL-INCONSISTENT');
        $inconsistentRequest = $this->approvedRequest($inconsistentTask, 'issue_thirty_day', '30-Day Warning');
        $this->historicalApproval($inconsistentRequest, '2026-12-01 11:00:00');
        $this->historicalTransition($inconsistentTask, '2026-12-01 11:02:00');
        $this->historicalExecution($inconsistentRequest, '2026-12-01 11:01:00');

        app(EnforcementEscalationExecutionBackfill::class)->backfill();

        $this->assertNull($ambiguousRequest->fresh()->executed_at);
        $this->assertNull($inconsistentRequest->fresh()->executed_at);
    }

    public function test_system_administrator_keeps_wildcard_access_but_is_not_an_escalation_approver(): void
    {
        [, $task] = $this->eligibleTask('SYSADMIN');
        $request = $this->submit($task);
        $administrator = $this->localRoleUser('system.admin@test.lra', 'System Administrator', 'ADM');

        $this->assertTrue($administrator->canPermission('users.view'));
        $this->assertTrue($administrator->canPermission('enforcement.escalation.approve'));

        Sanctum::actingAs($administrator);
        $this->postJson("/api/v1/enforcement/escalation-requests/{$request['id']}/approve", [
            'remarks' => 'Wildcard permission must not replace the designated approving authority.',
        ])->assertForbidden();
        $this->assertSame('pending', $this->requestRecord($request['id'])->status);
    }

    public function test_escalation_request_schema_rejects_invalid_status_and_duplicate_pending_action(): void
    {
        [, $task] = $this->eligibleTask('CONSTRAINT');
        $created = $this->submit($task);
        $row = $this->requestRecord($created['id']);

        try {
            DB::table('enforcement_escalation_requests')->insert([
                'task_id' => $row->task_id,
                'requested_by' => $row->requested_by,
                'status' => 'tampered',
                'requested_action' => $row->requested_action,
                'target_status' => $row->target_status,
                'reason' => 'Invalid status probe.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Invalid request status should be rejected by the database.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        try {
            DB::table('enforcement_escalation_requests')->insert([
                'task_id' => $row->task_id,
                'requested_by' => $row->requested_by,
                'status' => EnforcementEscalationRequest::STATUS_PENDING,
                'requested_action' => 'closure',
                'target_status' => 'Closed',
                'reason' => 'A task has only one eligible next action and pending decision.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('A task cannot have a different pending action while its current request is pending.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        try {
            DB::table('enforcement_escalation_requests')->insert([
                'task_id' => $row->task_id,
                'requested_by' => $row->requested_by,
                'status' => null,
                'requested_action' => $row->requested_action,
                'target_status' => $row->target_status,
                'reason' => 'Null status probe.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('A null request status should be rejected by the database.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        try {
            DB::table('enforcement_escalation_requests')->insert([
                'task_id' => $row->task_id,
                'requested_by' => $row->requested_by,
                'status' => EnforcementEscalationRequest::STATUS_PENDING,
                'requested_action' => $row->requested_action,
                'target_status' => $row->target_status,
                'reason' => 'Duplicate pending action probe.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('A second pending request for the same task and action should be rejected.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        try {
            DB::table('enforcement_escalation_requests')->insert([
                'task_id' => $row->task_id + 100000,
                'requested_by' => $row->requested_by,
                'status' => EnforcementEscalationRequest::STATUS_REJECTED,
                'requested_action' => $row->requested_action,
                'target_status' => $row->target_status,
                'reason' => 'Orphan task reference probe.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('A request must reference an existing task.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_request_list_is_limited_to_submitter_or_in_scope_manager(): void
    {
        [$bill, $task] = $this->eligibleTask('LIST');
        $created = $this->submit($task);

        Sanctum::actingAs($this->supervisor);
        $this->getJson('/api/v1/enforcement/escalation-requests')
            ->assertOk()
            ->assertJsonPath('data.0.id', $created['id']);

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/v1/enforcement/escalation-requests')
            ->assertOk()
            ->assertJsonPath('data.0.task_id', $task->id);

        Sanctum::actingAs($this->assistantCommissioner);
        $this->getJson('/api/v1/enforcement/escalation-requests')->assertForbidden();
        $this->assertSame('Delivered', $bill->fresh()->case_status);
    }

    public function test_supervisor_cannot_submit_for_a_task_outside_their_organizational_scope(): void
    {
        [, $task] = $this->eligibleTask('OUTSIDE');
        $outsideSupervisor = $this->localRoleUser(
            'outside.escalation.supervisor@test.lra',
            'Enforcement Supervisor',
            'ENF',
            ['enf.officer@test.lra']
        );
        $this->officer->refresh()->update(['supervisor_id' => $outsideSupervisor->id]);

        Sanctum::actingAs($this->supervisor);
        $this->postJson("/api/v1/tasks/{$task->id}/escalation-requests", [
            'reason' => 'Out-of-scope request.',
        ])->assertForbidden();

        $this->assertDatabaseCount('enforcement_escalation_requests', 0);
    }

    public function test_officer_records_and_replays_execution_only_against_an_approved_initiated_notice(): void
    {
        Storage::fake('local');
        [$bill, $task] = $this->eligibleTask('EXECUTION');
        $bill->update([
            'case_status' => '30-Day Warning',
            'thirty_day_notice_date' => today()->toDateString(),
        ]);
        $task->update(['status' => '30-Day Warning']);
        $request = $this->approvedRequest($task, 'issue_thirty_day', '30-Day Warning');
        $request->forceFill(['executed_at' => now()])->save();

        Sanctum::actingAs($this->officer);
        $this->getJson("/api/v1/tasks/{$task->id}")
            ->assertOk()
            ->assertJsonPath('data.available_formal_actions.0.id', $request->id)
            ->assertJsonPath('data.available_formal_actions.0.label', '30-Day Reminder Notice');

        $payload = [
            'activity_category' => 'formal_action_execution',
            'formal_action_request_id' => $request->id,
            'taxpayer_response' => 'refuse',
            'notes' => 'The notice was refused and service was documented.',
            'proof_photo' => 'data:image/jpeg;base64,ZmFrZQ==',
            'local_transaction_id' => 'NOTICE-EXECUTION-REPLAY',
        ];
        $first = $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", $payload)
            ->assertCreated()
            ->json('data');
        $replay = $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", $payload)
            ->assertOk()
            ->json('data');

        $this->assertSame($first['id'], $replay['id']);
        $this->assertSame(1, TaskEngagement::where('formal_action_request_id', $request->id)->count());
        $evidence = EvidencePhoto::where('task_id', $task->id)->where('photo_type', 'WARNING_NOTICE')->firstOrFail();
        Storage::disk('local')->assertExists($evidence->file_path);
        $this->assertSame($request->id, $first['formal_action_request_id']);
        $this->assertSame('30-Day Warning', $task->fresh()->status);
        $this->assertSame('Unpaid', $bill->fresh()->payment_status);

        $unauthorized = $this->localRoleUser('notice.execution.other@test.lra', 'Enforcement Officer', 'ENF');
        Sanctum::actingAs($unauthorized);
        $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            ...$payload,
            'local_transaction_id' => 'NOTICE-EXECUTION-UNAUTHORIZED',
        ])->assertForbidden();

        $finalAction = $this->approvedRequest($task, 'final_enforcement', 'Escalated');
        $finalAction->forceFill(['executed_at' => now()])->save();
        Sanctum::actingAs($this->officer);
        $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            ...$payload,
            'formal_action_request_id' => $finalAction->id,
            'local_transaction_id' => 'NOTICE-EXECUTION-FINAL-UNSUPPORTED',
        ])->assertUnprocessable();

        [$demandBill, $demandTask] = $this->eligibleTask('EXECUTION-72H');
        $demandBill->update([
            'case_status' => '72-Hour Warning',
            'final_notice_date' => today()->toDateString(),
        ]);
        $demandTask->update(['status' => '72-Hour Warning']);
        $demandRequest = $this->approvedRequest($demandTask, 'issue_seventy_two_hour', '72-Hour Warning');
        $demandRequest->forceFill(['executed_at' => now()])->save();
        $this->postJson("/api/v1/tasks/{$demandTask->id}/enforcement-activities", [
            'activity_category' => 'formal_action_execution',
            'formal_action_request_id' => $demandRequest->id,
            'notes' => '72-hour notice service documented.',
            'local_transaction_id' => 'NOTICE-EXECUTION-72H',
        ])->assertCreated()
            ->assertJsonPath('data.formal_action_request_id', $demandRequest->id)
            ->assertJsonPath('data.engagement_type', TaskEngagement::TYPE_DEMAND_72_HOUR);
        $this->assertSame('72-Hour Warning', $demandTask->fresh()->status);
        $this->assertSame('Unpaid', $demandBill->fresh()->payment_status);
    }

    private function requestRecord(int $id): EnforcementEscalationRequest
    {
        return EnforcementEscalationRequest::findOrFail($id);
    }
}
