<?php

namespace App\Console\Commands;

use App\Models\PropertyBill;
use App\Services\EscalationService;
use Illuminate\Console\Command;

/**
 * Reports eligible statutory escalation steps. Execution requires an approved
 * request through the manager decision workflow, never this scheduled command.
 */
class EscalationAdvanceCommand extends Command
{
    protected $signature = 'enforcement:escalate {--dry-run : Report eligibility without mutating}';

    protected $description = 'Report eligible escalation steps without bypassing manager approval';

    public function handle(EscalationService $escalation): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $bills = PropertyBill::query()
            ->whereNotNull('delivery_date')
            ->whereNotIn('case_status', ['Under Verification', 'Resolved', 'Closed'])
            ->where('payment_status', '!=', 'Paid')
            ->orderByDesc('id')
            ->get();

        $moved = 0;
        $awaitingApproval = 0;
        foreach ($bills as $bill) {
            $result = $escalation->evaluate($bill);

            if (! $result['eligible_action']) {
                continue;
            }

            if ($dryRun) {
                $this->line("  [DRY-RUN] Bill {$bill->document_number}: {$result['eligible_action']} requires an approved escalation request ({$result['reason']})");

                continue;
            }

            $stage = $escalation->autoAdvance($bill, null);
            if ($stage) {
                $moved++;
                $this->line("  Advanced bill {$bill->document_number} → {$stage}");
            } else {
                $awaitingApproval++;
            }
        }

        $this->info($dryRun
            ? "Dry-run complete. {$bills->count()} bills evaluated; eligible actions require an approved escalation request."
            : "Escalation pass complete — {$moved} bills advanced; {$awaitingApproval} awaiting approved requests.");

        return self::SUCCESS;
    }
}
