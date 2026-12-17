<?php

namespace App\Services;

use App\Models\EnforcementEscalationRequest;
use Illuminate\Support\Facades\DB;
use JsonException;

class EnforcementEscalationExecutionBackfill
{
    private const RESULT_STAGES = [
        'issue_thirty_day' => '30-Day Warning',
        'issue_seventy_two_hour' => '72-Hour Warning',
        'final_enforcement' => 'Escalated',
        'closure' => 'Closure',
    ];

    public function backfill(): void
    {
        EnforcementEscalationRequest::query()
            ->where('status', EnforcementEscalationRequest::STATUS_APPROVED)
            ->whereNull('executed_at')
            ->orderBy('id')
            ->chunkById(500, function ($requests): void {
                foreach ($requests as $request) {
                    $this->backfillRequest($request);
                }
            });
    }

    private function backfillRequest(EnforcementEscalationRequest $request): void
    {
        if (! $request->decided_by
            || ! $request->decided_at
            || (int) $request->decided_by === (int) $request->requested_by) {
            return;
        }

        $approvalEvents = DB::table('audit_logs')
            ->where('auditable_type', EnforcementEscalationRequest::class)
            ->where('auditable_id', $request->id)
            ->where('action', 'enforcement.escalation_approved')
            ->orderBy('id')
            ->limit(2)
            ->get(['actor_id', 'old_values', 'new_values', 'created_at']);

        $executionEvents = DB::table('audit_logs')
            ->where('auditable_type', EnforcementEscalationRequest::class)
            ->where('auditable_id', $request->id)
            ->where('action', 'enforcement.escalation_action_executed')
            ->orderBy('id')
            ->limit(2)
            ->get(['actor_id', 'new_values', 'created_at']);

        if ($approvalEvents->count() !== 1 || $executionEvents->count() !== 1) {
            return;
        }

        $approval = $approvalEvents->first();
        $execution = $executionEvents->first();
        $approvalOld = $this->decodeValues($approval->old_values);
        $approvalNew = $this->decodeValues($approval->new_values);
        $executionNew = $this->decodeValues($execution->new_values);
        $expectedStage = self::RESULT_STAGES[$request->requested_action] ?? null;

        if (! $approvalOld
            || ! $approvalNew
            || ! $executionNew
            || ! $expectedStage
            || ! $approval->created_at
            || ! $execution->created_at
            || ! $this->timestampIsAfterOrEqual($approval->created_at, $request->decided_at)
            || ! $this->approvalMatchesRequest($approval, $approvalOld, $approvalNew, $request)
            || ! $this->executionMatchesRequest($execution, $executionNew, $request, $expectedStage)
            || ! $this->timestampIsAfter($execution->created_at, $approval->created_at)) {
            return;
        }

        $transition = $this->matchingTaskTransition($request, $approval->created_at, $execution->created_at);
        if (! $transition) {
            return;
        }

        DB::table('enforcement_escalation_requests')
            ->where('id', $request->id)
            ->where('status', EnforcementEscalationRequest::STATUS_APPROVED)
            ->whereNull('executed_at')
            ->update(['executed_at' => $execution->created_at]);
    }

    private function approvalMatchesRequest(
        object $event,
        array $oldValues,
        array $newValues,
        EnforcementEscalationRequest $request,
    ): bool {
        return (int) $event->actor_id === (int) $request->decided_by
            && ($oldValues['status'] ?? null) === EnforcementEscalationRequest::STATUS_PENDING
            && ($newValues['status'] ?? null) === EnforcementEscalationRequest::STATUS_APPROVED
            && (int) ($newValues['task_id'] ?? 0) === (int) $request->task_id
            && ($newValues['requested_action'] ?? null) === $request->requested_action
            && ($newValues['target_status'] ?? null) === $request->target_status;
    }

    private function executionMatchesRequest(
        object $event,
        array $newValues,
        EnforcementEscalationRequest $request,
        string $expectedStage,
    ): bool {
        return (int) $event->actor_id === (int) $request->decided_by
            && (int) ($newValues['task_id'] ?? 0) === (int) $request->task_id
            && ($newValues['requested_action'] ?? null) === $request->requested_action
            && ($newValues['target_status'] ?? null) === $request->target_status
            && ($newValues['result_stage'] ?? null) === $expectedStage
            && $this->targetMatchesAction($request->requested_action, $request->target_status);
    }

    private function matchingTaskTransition(
        EnforcementEscalationRequest $request,
        string $approvalAt,
        string $executionAt,
    ): ?object {
        $allowedFromStatuses = match ($request->requested_action) {
            'issue_thirty_day' => ['Payment Follow-up'],
            'issue_seventy_two_hour' => ['30-Day Warning', 'Payment Follow-up'],
            'final_enforcement' => ['30-Day Warning', '72-Hour Warning', 'Payment Follow-up'],
            'closure' => ['Escalated'],
            default => [],
        };

        $transitions = DB::table('task_histories')
            ->where('task_id', $request->task_id)
            ->whereIn('from_status', $allowedFromStatuses)
            ->where('to_status', $request->target_status)
            ->where('action', 'auto')
            ->where('performed_by', $request->decided_by)
            ->whereNotNull('created_at')
            ->where('created_at', '>', $approvalAt)
            ->where('created_at', '<', $executionAt)
            ->orderBy('id')
            ->limit(2)
            ->get(['created_at']);

        return $transitions->count() === 1 ? $transitions->first() : null;
    }

    private function decodeValues(mixed $values): ?array
    {
        if (is_array($values)) {
            return $values;
        }

        if (! is_string($values) || $values === '') {
            return null;
        }

        try {
            $decoded = json_decode($values, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function timestampIsAfter(string $timestamp, string $earlier): bool
    {
        return strtotime($timestamp) > strtotime($earlier);
    }

    private function timestampIsAfterOrEqual(string $timestamp, string $earlier): bool
    {
        return strtotime($timestamp) >= strtotime($earlier);
    }

    private function targetMatchesAction(string $action, string $targetStatus): bool
    {
        return match ($action) {
            'issue_thirty_day' => $targetStatus === '30-Day Warning',
            'issue_seventy_two_hour' => $targetStatus === '72-Hour Warning',
            'final_enforcement' => $targetStatus === 'Escalated',
            'closure' => $targetStatus === 'Closed',
            default => false,
        };
    }
}
