<?php

namespace App\Services;

use App\Models\EnforcementEscalationRequest;
use App\Models\PropertyBill;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EnforcementEscalationRequestService
{
    private const TARGET_STATUSES = [
        'issue_thirty_day' => '30-Day Warning',
        'issue_seventy_two_hour' => '72-Hour Warning',
        'final_enforcement' => 'Escalated',
        'closure' => 'Referred to Legal',
    ];

    private const RESULT_STAGES = [
        'issue_thirty_day' => '30-Day Warning',
        'issue_seventy_two_hour' => '72-Hour Warning',
        'final_enforcement' => 'Escalated',
        'closure' => 'Referred to Legal',
    ];

    public function __construct(
        private readonly EnforcementTaskScopeService $taskScope,
        private readonly EscalationService $escalation,
        private readonly TaskWorkflowService $workflow,
        private readonly AuditService $audit,
    ) {}

    public function requestsFor(User $user): Collection
    {
        if ($this->isSupervisor($user)) {
            $requests = EnforcementEscalationRequest::query()
                ->where('requested_by', $user->id);
        } elseif ($this->isManager($user)) {
            $tasks = Task::query()
                ->where('reference_type', 'property_bill')
                ->whereIn('task_type', [Task::TYPE_BILL_DELIVERY, Task::TYPE_PAYMENT_FOLLOWUP]);
            $this->taskScope->apply($tasks, $user);
            $requests = EnforcementEscalationRequest::query()->whereIn('task_id', $tasks->select('id'));
        } else {
            abort(403, 'Only scoped Enforcement Supervisors and Enforcement Managers may view escalation requests.');
        }

        return $requests->with([
            'task:id,task_reference,task_type,reference_type,reference_id,status,assigned_to',
            'requester:id,full_name',
            'decider:id,full_name',
        ])->orderByDesc('id')->get();
    }

    public function submit(Task $task, User $user, string $reason, ?string $supportingInformation): EnforcementEscalationRequest
    {
        $this->authorizeSupervisorTask($task, $user);
        $this->assertEscalationTask($task);

        return DB::transaction(function () use ($task, $user, $reason, $supportingInformation) {
            $lockedTask = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            $bill = $this->currentBillForTask($lockedTask, true);
            $this->assertLatestBillTask($lockedTask, $bill);
            // Only the next eligible ladder action can be requested for a task,
            // so the workflow permits one pending request per task.
            abort_if(
                EnforcementEscalationRequest::query()
                    ->where('task_id', $lockedTask->id)
                    ->where('status', EnforcementEscalationRequest::STATUS_PENDING)
                    ->exists(),
                409,
                'This task already has a pending escalation request.'
            );

            $eligible = $this->escalation->evaluate($bill);
            $action = $eligible['eligible_action'];
            abort_unless($action && isset(self::TARGET_STATUSES[$action]), 422, 'This task is not currently eligible for escalation.');
            $this->assertTargetTransition($lockedTask, $action);

            $request = EnforcementEscalationRequest::query()->create([
                'task_id' => $lockedTask->id,
                'requested_by' => $user->id,
                'status' => EnforcementEscalationRequest::STATUS_PENDING,
                'requested_action' => $action,
                'target_status' => self::TARGET_STATUSES[$action],
                'reason' => $reason,
                'supporting_information' => $supportingInformation,
            ]);

            $this->audit->record($request, 'enforcement.escalation_requested', $user->id, [], [
                'task_id' => $lockedTask->id,
                'requested_action' => $action,
                'target_status' => self::TARGET_STATUSES[$action],
                'reason' => $reason,
            ]);

            return $request;
        });
    }

    public function approve(EnforcementEscalationRequest $request, User $manager, ?string $remarks): EnforcementEscalationRequest
    {
        return DB::transaction(function () use ($request, $manager, $remarks) {
            $task = Task::query()->whereKey($request->task_id)->lockForUpdate()->firstOrFail();
            $bill = $this->currentBillForTask($task, true);
            $lockedRequest = EnforcementEscalationRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedRequest->task_id === (int) $task->id, 409, 'The request task has changed.');
            abort_unless($lockedRequest->status === EnforcementEscalationRequest::STATUS_PENDING, 409, 'Only pending escalation requests may be approved.');
            abort_if((int) $lockedRequest->requested_by === (int) $manager->id, 403, 'A requester cannot approve their own escalation request.');
            $this->authorizeManagerTask($task, $manager);
            $this->assertEscalationTask($task);
            $this->assertLatestBillTask($task, $bill);

            $eligible = $this->escalation->evaluate($bill);
            abort_unless(
                $eligible['eligible_action'] === $lockedRequest->requested_action
                    && self::TARGET_STATUSES[$eligible['eligible_action']] === $lockedRequest->target_status,
                409,
                'The task eligibility has changed since this request was submitted.'
            );

            $lockedRequest->forceFill([
                'status' => EnforcementEscalationRequest::STATUS_APPROVED,
                'decided_by' => $manager->id,
                'decided_at' => now(),
                'execution_authorized_at' => now(),
                'decision_remarks' => $remarks,
            ])->save();

            $this->audit->record($lockedRequest, 'enforcement.escalation_approved', $manager->id, [
                'status' => EnforcementEscalationRequest::STATUS_PENDING,
            ], [
                'status' => EnforcementEscalationRequest::STATUS_APPROVED,
                'task_id' => $task->id,
                'requested_action' => $lockedRequest->requested_action,
                'target_status' => $lockedRequest->target_status,
                'decision_remarks' => $remarks,
            ]);

            $result = $this->workflow->advanceTask($task, $manager, $lockedRequest);
            abort_unless(
                $result['advanced']
                    && $result['result']['action'] === $lockedRequest->requested_action
                    && $result['result']['stage'] === self::RESULT_STAGES[$lockedRequest->requested_action],
                409,
                'The requested escalation action could not be completed.'
            );

            return $lockedRequest->fresh(['task', 'requester', 'decider']);
        });
    }

    public function reject(EnforcementEscalationRequest $request, User $manager, string $remarks): EnforcementEscalationRequest
    {
        return DB::transaction(function () use ($request, $manager, $remarks) {
            $task = Task::query()->whereKey($request->task_id)->lockForUpdate()->firstOrFail();
            $lockedRequest = EnforcementEscalationRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedRequest->task_id === (int) $task->id, 409, 'The request task has changed.');
            abort_unless($lockedRequest->status === EnforcementEscalationRequest::STATUS_PENDING, 409, 'Only pending escalation requests may be rejected.');
            abort_if((int) $lockedRequest->requested_by === (int) $manager->id, 403, 'A requester cannot reject their own escalation request.');
            $this->authorizeManagerTask($task, $manager);

            $lockedRequest->forceFill([
                'status' => EnforcementEscalationRequest::STATUS_REJECTED,
                'decided_by' => $manager->id,
                'decided_at' => now(),
                'decision_remarks' => $remarks,
            ])->save();

            $this->audit->record($lockedRequest, 'enforcement.escalation_rejected', $manager->id, [
                'status' => EnforcementEscalationRequest::STATUS_PENDING,
            ], [
                'status' => EnforcementEscalationRequest::STATUS_REJECTED,
                'task_id' => $task->id,
                'requested_action' => $lockedRequest->requested_action,
                'target_status' => $lockedRequest->target_status,
                'decision_remarks' => $remarks,
            ]);

            return $lockedRequest->fresh(['task', 'requester', 'decider']);
        });
    }

    private function authorizeSupervisorTask(Task $task, User $user): void
    {
        abort_unless($this->isSupervisor($user), 403, 'Only an Enforcement Supervisor may request escalation.');
        abort_unless($this->taskScope->canViewTask($task, $user), 403, 'Task outside your organizational scope.');
    }

    private function authorizeManagerTask(Task $task, User $user): void
    {
        abort_unless($this->isManager($user), 403, 'Only an Enforcement Manager may decide escalation requests.');
        abort_unless($this->taskScope->canViewTask($task, $user), 403, 'Task outside your organizational scope.');
    }

    private function isSupervisor(User $user): bool
    {
        return $user->is_active
            && $user->role?->name === 'Enforcement Supervisor'
            && $user->section?->code === 'ENF'
            && $user->canPermission('enforcement.escalate');
    }

    private function isManager(User $user): bool
    {
        return $user->is_active
            && $user->role?->name === 'Enforcement Manager'
            && $user->section?->code === 'ENF'
            && $user->canPermission('enforcement.escalation.approve');
    }

    private function assertEscalationTask(Task $task): void
    {
        abort_unless(
            in_array($task->task_type, [Task::TYPE_BILL_DELIVERY, Task::TYPE_PAYMENT_FOLLOWUP], true)
                && $task->reference_type === 'property_bill'
                && $task->reference_id,
            422,
            'Only an Enforcement task linked to a property bill may be escalated.'
        );
    }

    private function currentBillForTask(Task $task, bool $lock): PropertyBill
    {
        $query = PropertyBill::query()->whereKey($task->reference_id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function assertLatestBillTask(Task $task, PropertyBill $bill): void
    {
        abort_unless(
            (int) $bill->tasks()->orderByDesc('id')->value('id') === (int) $task->id,
            409,
            'Only the current bill workflow task may be escalated.'
        );
    }

    private function assertTargetTransition(Task $task, string $action): void
    {
        $target = self::TARGET_STATUSES[$action];
        $eligibleByTransition = $task->canTransitionTo($target)
            || ($action === 'issue_thirty_day'
                && $task->status === 'Delivered'
                && $task->canTransitionTo('Payment Follow-up'));

        abort_unless($eligibleByTransition, 409, 'The eligible escalation step does not match the task’s current status.');
    }
}
