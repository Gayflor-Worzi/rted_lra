<?php

namespace Tests\Feature;

use App\Models\EnforcementVisit;
use App\Models\PropertyBill;
use App\Models\Task;
use App\Models\TaskEngagement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\LocalDemoUsers;
use Tests\TestCase;

class UnifiedActivityReportingTest extends TestCase
{
    use LocalDemoUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_analytics_separates_physical_visits_delivery_outcomes_and_unclassified_history(): void
    {
        $officer = User::where('email', 'enf.officer@test.lra')->firstOrFail();
        $replacement = $this->localRoleUser('report.replacement.officer@test.lra', 'Enforcement Officer', 'ENF');
        $bill = PropertyBill::create([
            'document_number' => 'REPORT-UNIFIED-ACTIVITY',
            'property_id' => 'P-REPORT-UNIFIED-ACTIVITY',
            'taxpayer_name' => 'Reporting taxpayer',
            'property_address' => 'Reporting address',
            'delivery_status' => 'Logged',
            'case_status' => 'Assigned',
            'payment_status' => 'Unpaid',
            'date_logged' => today()->toDateString(),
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
        Sanctum::actingAs($officer);

        $physical = $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            'activity_category' => 'physical_visit',
            'visit_outcome' => 'Visited - Payment Follow-up',
            'local_transaction_id' => 'REPORT-PHYSICAL-1',
        ])->assertCreated()->json('data');
        $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            'activity_category' => 'bill_delivery',
            'delivery_outcome' => 'Not Delivered',
            'delivery_failure_code' => EnforcementVisit::DELIVERY_UNDELIVERED,
            'failure_reason' => 'The premises were locked.',
            'local_transaction_id' => 'REPORT-FAILED-DELIVERY-1',
        ])->assertCreated();
        $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", [
            'activity_category' => 'bill_delivery',
            'delivery_outcome' => 'Delivered',
            'recipient_name' => 'Reporting taxpayer',
            'local_transaction_id' => 'REPORT-DELIVERED-1',
        ])->assertCreated();

        $historical = EnforcementVisit::create([
            'task_id' => $task->id,
            'bill_id' => $bill->id,
            'officer_id' => $officer->id,
            'visit_date' => today()->toDateString(),
            'visit_status' => 'Historical visit',
            'delivery_status' => null,
        ]);

        $this->assertSame(1, EnforcementVisit::whereKey($physical['visit_id'])
            ->where('engagement_id', $physical['engagement_id'])->count());
        $this->assertSame(3, TaskEngagement::where('task_id', $task->id)->count());

        $task->update(['assigned_to' => $replacement->id]);
        $this->assertSame($officer->id, EnforcementVisit::where('task_id', $task->id)->whereNotNull('engagement_id')->firstOrFail()->officer_id);
        $this->assertSame(3, TaskEngagement::where('task_id', $task->id)->where('officer_id', $officer->id)->count());

        Sanctum::actingAs($officer);
        $report = $this->getJson('/api/v1/dashboard/analytics?metric=visits&range=custom&from='.today()->toDateString().'&to='.today()->toDateString())
            ->assertOk()
            ->json('data');
        $kpis = collect($report['kpis'])->keyBy('key');

        $this->assertSame(1, $kpis['physical_visits']['value']);
        $this->assertSame(2, $kpis['total']['value']);
        $this->assertSame(1, $kpis['delivered']['value']);
        $this->assertSame(1, $kpis['delivery_attempts']['value']);
        $this->assertSame(4, $report['records']['total']);

        $categoryIndex = array_search('Activity category', $report['records']['columns'], true);
        $officerIndex = array_search('Officer', $report['records']['columns'], true);
        $categories = array_column($report['records']['rows'], $categoryIndex);
        $this->assertContains('physical_visit', $categories);
        $this->assertSame(1, count(array_filter($categories, fn ($category) => $category === 'Unclassified (historical)')));
        $historicalRow = collect($report['records']['rows'])->firstWhere($categoryIndex, 'Unclassified (historical)');
        $this->assertSame($historical->visit_reference, $historicalRow[0]);
        $this->assertSame($officer->full_name, $historicalRow[$officerIndex]);
    }
}
