<?php

namespace App\Console\Commands;

use App\Models\PropertyBill;
use App\Models\Task;
use App\Services\EscalationService;
use App\Services\TaskWorkflowService;
use Illuminate\Console\Command;

/**
 * Evaluates date-gated bill workflow steps. Escalation actions require a
 * manager-approved request and are not executed by this scheduled command.
 */
class TaskAdvanceCommand extends Command
{
    protected $signature = 'tasks:advance {--dry-run : Report eligibility without mutating}';

    protected $description = 'Evaluate due bill workflow steps without bypassing escalation approval';

    public function handle(TaskWorkflowService $workflow, EscalationService $escalation): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $eligible = 0;

            $bills = PropertyBill::query()
                ->whereNotNull('delivery_date')
                ->whereNotIn('case_status', ['Under Verification', 'Resolved', 'Closed'])
                ->where('payment_status', '!=', 'Paid')
                ->get();

            foreach ($bills as $bill) {
                $result = $escalation->evaluate($bill);

                if ($result['eligible_action']) {
                    $eligible++;
                    $this->line("  [DRY-RUN] Bill {$bill->document_number}: {$result['eligible_action']} requires an approved escalation request ({$result['reason']})");
                }
            }

            // A dry run also reports tasks that are merely awaiting their window.
            $awaiting = Task::query()
                ->where('reference_type', 'property_bill')
                ->whereNotIn('status', ['Resolved', 'Closed', 'Paid', 'Logged'])
                ->with('bill')
                ->get()
                ->filter(fn ($task) => $task->bill && ! $task->bill->delivery_date)
                ->count();

            $this->info("Dry-run complete. {$eligible} bill(s) eligible for escalation approval; {$awaiting} awaiting delivery. Scheduled processing will not execute escalation actions.");

            return self::SUCCESS;
        }

        $moved = $workflow->advanceDue();

        $this->info("Workflow pass complete — {$moved} task(s) advanced. Escalation actions require an approved request.");

        return self::SUCCESS;
    }
}
