<?php

namespace App\Services;

use App\Models\EnforcementEscalationRequest;
use App\Models\EnforcementLegalReferral;
use App\Models\PropertyBill;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Enforcement escalation engine.
 *
 * BILL DELIVERED â†’ 30 DAYS â†’ 30-DAY REMINDER â†’ 72-HOUR DEMAND â†’ FINAL
 * ENFORCEMENT â†’ CLOSURE â†’ LEGAL RECOVERY.
 *
 * Eligibility is derived from dates + payment/verification state â€” an officer
 * never manually advances 30 â†’ 72; the state machine and this engine decide.
 */
class EscalationService
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    /**
     * Evaluate the bill's next eligible escalation step.
     *
     * @return array{stage: string, eligible_action: ?string, reason: ?string}
     */
    public function evaluate(PropertyBill $bill): array
    {
        $outstanding = (float) $bill->outstanding_balance;

        // Paid / nothing left -> no escalation.
        if ($outstanding <= 0 || in_array($bill->payment_status, ['Paid'], true)) {
            return ['stage' => $bill->escalation_stage ?? $bill->case_status, 'eligible_action' => null, 'reason' => 'No outstanding balance.'];
        }

        // Hold while a payment claim is pending verification.
        if ($bill->case_status === 'Under Verification'
            || $bill->verifications()->where('verification_status', 'Pending')->exists()) {
            return ['stage' => $bill->escalation_stage ?? $bill->case_status, 'eligible_action' => null, 'reason' => 'Payment claim pending verification.'];
        }

        if (! $bill->delivery_date) {
            return ['stage' => $bill->escalation_stage ?? $bill->case_status, 'eligible_action' => null, 'reason' => 'Bill not yet delivered.'];
        }

        $daysSinceDelivery = Carbon::parse($bill->delivery_date)->startOfDay()->diffInDays(now()->startOfDay());

        // 30-DAY REMINDER: 30 days after delivery.
        if (! $bill->thirty_day_notice_date && $daysSinceDelivery >= 30) {
            return ['stage' => '30-Day Warning', 'eligible_action' => 'issue_thirty_day', 'reason' => "30 days elapsed since delivery ({$daysSinceDelivery}d)."];
        }

        $notice = $bill->thirty_day_notice_date ? Carbon::parse($bill->thirty_day_notice_date)->startOfDay() : null;
        $daysSinceNotice = $notice?->diffInDays(now()->startOfDay()) ?? 0;

        // 72-HOUR DEMAND: 30 days after the 30-day notice.
        if ($bill->thirty_day_notice_date && ! $bill->final_notice_date && $daysSinceNotice >= 30) {
            return ['stage' => '72-Hour Warning', 'eligible_action' => 'issue_seventy_two_hour', 'reason' => "30 days elapsed since 30-day notice ({$daysSinceNotice}d)."];
        }

        $final = $bill->final_notice_date ? Carbon::parse($bill->final_notice_date)->startOfDay() : null;
        $daysSinceFinal = $final?->diffInDays(now()->startOfDay()) ?? 0;

        // FINAL ENFORCEMENT: 3 days after the 72-hour demand.
        if ($bill->final_notice_date && $bill->escalation_stage !== 'Escalated' && $daysSinceFinal >= 3) {
            return ['stage' => 'Escalated', 'eligible_action' => 'final_enforcement', 'reason' => "72-hour demand window elapsed ({$daysSinceFinal}d)."];
        }

        // SOP 5.2.6: unresolved after 72-hour warning -> Manager forwards case to
        // Legal Department for closure (Section 78). Referral is not closure.
        // The 72-hour warning period is the 3-day window after the warning issue date.
        if ($bill->escalation_stage === 'Escalated' && $bill->final_notice_date && $daysSinceFinal >= 3) {
            return ['stage' => 'Referred to Legal', 'eligible_action' => 'closure', 'reason' => '72-hour warning period expired and debt remains unresolved; refer to Legal Department for closure (SOP 5.2.6).'];
        }

        return ['stage' => $bill->escalation_stage ?? $bill->case_status, 'eligible_action' => null, 'reason' => 'Not yet eligible.'];
    }

    /**
     * Advance the bill (and its task) to the eligible escalation step.
     * Returns the new escalation stage, or null when not eligible.
     */
    public function autoAdvance(
        PropertyBill $bill,
        ?User $actor = null,
        ?EnforcementEscalationRequest $approval = null,
    ): ?string {
        return DB::transaction(function () use ($bill, $actor, $approval) {
            $task = Task::query()
                ->where('reference_type', 'property_bill')
                ->where('reference_id', $bill->id)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $task) {
                return null;
            }

            $bill = PropertyBill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            $result = $this->evaluate($bill);

            if (! $result['eligible_action'] || in_array($bill->case_status, ['Under Verification', 'Resolved', 'Closed'], true)) {
                return null;
            }

            if (in_array($task->status, ['Resolved', 'Closed', 'Paid'], true)) {
                return null;
            }

            if (! $this->canApplyAction($task, $result['eligible_action'])) {
                return null;
            }

            if (! $approval) {
                return null;
            }

            $actor ??= auth()->user();
            $lockedApproval = EnforcementEscalationRequest::query()
                ->whereKey($approval->id)
                ->lockForUpdate()
                ->first();
            $targetStatus = match ($result['eligible_action']) {
                'issue_thirty_day' => '30-Day Warning',
                'issue_seventy_two_hour' => '72-Hour Warning',
                'final_enforcement' => 'Escalated',
                'closure' => 'Referred to Legal',
                default => null,
            };

            if (! $lockedApproval
                || (int) $lockedApproval->task_id !== (int) $task->id
                || $lockedApproval->status !== EnforcementEscalationRequest::STATUS_APPROVED
                || ! $lockedApproval->execution_authorized_at
                || $lockedApproval->executed_at !== null
                || ! $lockedApproval->decided_by
                || (int) $lockedApproval->decided_by !== (int) $actor?->id
                || (int) $lockedApproval->decided_by === (int) $lockedApproval->requested_by
                || $lockedApproval->requested_action !== $result['eligible_action']
                || $lockedApproval->target_status !== $targetStatus) {
                return null;
            }

            switch ($result['eligible_action']) {
                case 'issue_thirty_day':
                    // Flow the task to Payment Follow-up first if it is a fresh delivery.
                    if ($task->status === 'Delivered') {
                        $task->transitionTo('Payment Follow-up', 'auto', $actor, 'Auto: bill due for collection.');
                    }
                    $task->transitionTo('30-Day Warning', 'auto', $actor, "Auto: {$result['reason']}");
                    $bill->update([
                        'thirty_day_notice_date' => now()->toDateString(),
                        'escalation_stage' => '30-Day Warning',
                    ]);
                    $stage = '30-Day Warning';
                    break;

                case 'issue_seventy_two_hour':
                    if ($task->status === '30-Day Warning' || $task->status === 'Payment Follow-up') {
                        $task->transitionTo('72-Hour Warning', 'auto', $actor, "Auto: {$result['reason']}");
                    }
                    $bill->update([
                        'final_notice_date' => now()->toDateString(),
                        'escalation_stage' => '72-Hour Warning',
                    ]);
                    $stage = '72-Hour Warning';
                    break;

                case 'final_enforcement':
                    if (in_array($task->status, ['30-Day Warning', '72-Hour Warning', 'Payment Follow-up'], true)) {
                        $task->transitionTo('Escalated', 'auto', $actor, "Auto: {$result['reason']}");
                    }
                    $bill->update(['escalation_stage' => 'Escalated']);
                    $stage = 'Escalated';
                    break;

                case 'closure':
                    // SOP 5.2.6: forward to Legal Department for closure. This is a
                    // referral, not completed closure; Legal/Court actions remain distinct.
                    $task->transitionTo('Referred to Legal', 'auto', $actor, "Auto: {$result['reason']}");
                    $bill->update(['escalation_stage' => 'Referred to Legal']);
                    $this->recordLegalReferral($task, $bill, $lockedApproval, $actor, $result['reason'] ?? null);
                    $stage = 'Referred to Legal';
                    break;

                default:
                    return null;
            }

            $lockedApproval->forceFill(['executed_at' => now()])->save();
            $this->audit->record($lockedApproval, 'enforcement.escalation_action_executed', $actor?->id, [], [
                'task_id' => $task->id,
                'requested_action' => $lockedApproval->requested_action,
                'target_status' => $lockedApproval->target_status,
                'result_stage' => $stage,
            ]);

            return $stage;
        });
    }

    private function canApplyAction(Task $task, string $action): bool
    {
        return match ($action) {
            'issue_thirty_day' => $task->status === 'Delivered'
                ? $task->canTransitionTo('Payment Follow-up')
                    && in_array('30-Day Warning', Task::TRANSITIONS['Payment Follow-up'], true)
                : $task->status === 'Payment Follow-up'
                    && $task->canTransitionTo('30-Day Warning'),
            'issue_seventy_two_hour' => in_array($task->status, ['30-Day Warning', 'Payment Follow-up'], true)
                && $task->canTransitionTo('72-Hour Warning'),
            'final_enforcement' => in_array($task->status, ['30-Day Warning', '72-Hour Warning', 'Payment Follow-up'], true)
                && $task->canTransitionTo('Escalated'),
            'closure' => $task->status === 'Escalated'
                && $task->canTransitionTo('Referred to Legal'),
            default => false,
        };
    }

    private function recordLegalReferral(
        Task $task,
        PropertyBill $bill,
        EnforcementEscalationRequest $approval,
        ?User $actor,
        ?string $reason,
    ): void {
        $referral = EnforcementLegalReferral::query()->firstOrCreate(
            ['escalation_request_id' => $approval->id],
            [
                'task_id' => $task->id,
                'bill_id' => $bill->id,
                'referred_by' => $actor?->id,
                'referral_date' => now()->toDateString(),
                'destination' => 'Legal Department',
                'case_reference' => $bill->document_number ?: $task->task_reference,
                'supporting_documents' => array_values(array_filter([
                    $bill->document_number ? 'Bill: '.$bill->document_number : null,
                    $task->task_reference ? 'Task: '.$task->task_reference : null,
                    $approval->id ? 'Escalation Request #'.$approval->id : null,
                ])),
                // RETD handover record only (not Legal case management).
                // Referral execution records the referral decision; actual evidence
                // handover/acknowledgement is recorded separately when it occurs.
                'handover_status' => null,
                'handover_date' => null,
                'recipient_department' => 'Legal Department',
                'notes' => $reason,
            ]
        );

        if ($referral->wasRecentlyCreated) {
            $this->audit->record($referral, 'enforcement.legal_referral_recorded', $actor?->id, [], [
                'task_id' => $task->id,
                'bill_id' => $bill->id,
                'escalation_request_id' => $approval->id,
                'destination' => $referral->destination,
                'referral_date' => $referral->referral_date?->toDateString(),
                'case_reference' => $referral->case_reference,
            ]);
        }
    }
}
