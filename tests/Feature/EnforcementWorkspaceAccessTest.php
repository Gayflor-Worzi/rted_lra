<?php

namespace Tests\Feature;

use App\Models\EnforcementDistrict;
use App\Models\EnforcementTaxRegion;
use App\Models\EnforcementTaxRegionSupervisorHistory;
use App\Models\EnforcementTeam;
use App\Models\EnforcementTeamMembership;
use App\Models\PropertyBill;
use App\Models\Task;
use App\Models\User;
use App\Services\SectionWorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\LocalDemoUsers;
use Tests\TestCase;

/**
 * UAT receipt: Enforcement Supervisors assign queued and reassign open
 * bill-delivery work only within their team; managers and register viewers are read-only.
 *
 * The Enforcement Supervisor may assign from the unassigned queue only to
 * their own approved team. Read access is scoped independently from assignment.
 */
class EnforcementWorkspaceAccessTest extends TestCase
{
    use LocalDemoUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $supervisor = $this->enforcementSupervisor();
        $manager = $this->enforcementManager();
        $officer = $this->enforcementOfficer();
        $region = EnforcementTaxRegion::create([
            'name' => 'Workspace Test Region',
            'code' => 'WORKSPACE-TEST',
            'classification' => 'Urban',
            'supervisor_id' => $supervisor->id,
            'created_by' => $manager->id,
        ]);
        EnforcementTaxRegionSupervisorHistory::create([
            'region_id' => $region->id,
            'supervisor_id' => $supervisor->id,
            'assigned_by' => $manager->id,
            'started_at' => now(),
        ]);
        $district = EnforcementDistrict::create(['name' => 'Workspace Test District', 'region_id' => $region->id]);
        $team = EnforcementTeam::create([
            'name' => 'Workspace Test Team',
            'manager_id' => $manager->id,
            'supervisor_id' => $supervisor->id,
        ]);
        $team->districts()->attach($district->id);
        EnforcementTeamMembership::create([
            'team_id' => $team->id,
            'officer_id' => $officer->id,
            'supervisor_id' => $supervisor->id,
            'primary_district_id' => $district->id,
            'prior_supervisor_id' => $supervisor->id,
            'is_team_lead' => true,
            'assigned_by' => $manager->id,
            'started_at' => now(),
        ]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function accountManager(): User
    {
        return $this->user('account.manager@test.lra');
    }

    private function accountOfficer(): User
    {
        return $this->user('account.officer@test.lra');
    }

    private function enforcementOfficer(): User
    {
        return $this->user('enf.officer@test.lra');
    }

    private function enforcementSupervisor(): User
    {
        return $this->localEnforcementSupervisor();
    }

    private function enforcementManager(): User
    {
        return $this->localRoleUser('enf.manager@test.lra', 'Enforcement Manager', 'ENF');
    }

    /** Log a bill as the Account & Records Officer, then use the Supervisor queue if requested. */
    private function logBill(string $document, ?User $officer = null): PropertyBill
    {
        Sanctum::actingAs($this->accountOfficer());

        $created = $this->postJson('/api/v1/property-bills', array_filter([
            'document_number' => $document,
            'property_id' => 'P-ENF-'.$document,
            'taxpayer_name' => "Taxpayer {$document}",
            'tin' => 'TIN-'.$document,
            'property_address' => "Address {$document}",
            'tax_amount' => 8000.00,
            'tax_period' => '2025',
        ]))->assertStatus(201)->json('data');

        $bill = PropertyBill::findOrFail($created['id']);
        if ($officer) {
            Sanctum::actingAs($this->enforcementSupervisor());
            $task = $bill->tasks()->firstOrFail();
            $this->postJson("/api/v1/me/tasks/{$task->id}/assign-walkin", ['officer_id' => $officer->id])
                ->assertOk();
            $bill->refresh();
        }

        return $bill;
    }

    public function test_account_manager_cannot_browse_the_enforcement_register(): void
    {
        Sanctum::actingAs($this->accountManager());

        $this->getJson('/api/v1/tasks?workspace=enforcement&view=all&per_page=25')
            ->assertForbidden();
    }

    public function test_regional_supervisor_and_team_lead_officer_lookup_is_limited_to_current_assignments(): void
    {
        $supervisor = $this->enforcementSupervisor();
        $manager = $this->enforcementManager();
        $lead = $this->enforcementOfficer();
        $leadMembership = EnforcementTeamMembership::where('officer_id', $lead->id)
            ->whereNull('ended_at')
            ->firstOrFail();
        $teamMember = $this->localRoleUser('lookup.same.team@test.lra', 'Enforcement Officer', 'ENF');
        EnforcementTeamMembership::create([
            'team_id' => $leadMembership->team_id,
            'officer_id' => $teamMember->id,
            'supervisor_id' => $supervisor->id,
            'primary_district_id' => $leadMembership->primary_district_id,
            'assigned_by' => $manager->id,
            'started_at' => now(),
        ]);

        $outsideSupervisor = $this->localRoleUser('lookup.outside.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $outsideOfficer = $this->localRoleUser('lookup.outside.officer@test.lra', 'Enforcement Officer', 'ENF');
        $outsideRegion = EnforcementTaxRegion::create([
            'name' => 'Lookup Outside Region',
            'code' => 'LOOKUP-OUTSIDE',
            'classification' => 'Rural',
            'supervisor_id' => $outsideSupervisor->id,
            'created_by' => $manager->id,
        ]);
        $outsideDistrict = EnforcementDistrict::create([
            'name' => 'Lookup Outside District',
            'region_id' => $outsideRegion->id,
        ]);
        $outsideTeam = EnforcementTeam::create([
            'name' => 'Lookup Outside Team',
            'manager_id' => $manager->id,
            'supervisor_id' => $outsideSupervisor->id,
        ]);
        $outsideTeam->districts()->attach($outsideDistrict->id);
        EnforcementTeamMembership::create([
            'team_id' => $outsideTeam->id,
            'officer_id' => $outsideOfficer->id,
            'supervisor_id' => $outsideSupervisor->id,
            'primary_district_id' => $outsideDistrict->id,
            'assigned_by' => $manager->id,
            'started_at' => now(),
        ]);

        Sanctum::actingAs($supervisor);
        $supervisorIds = collect($this->getJson('/api/v1/lookup/enforcement-officers?role=all&section=all')
            ->assertOk()->json('data'))->pluck('id');
        $this->assertContains($lead->id, $supervisorIds);
        $this->assertContains($teamMember->id, $supervisorIds);
        $this->assertNotContains($outsideOfficer->id, $supervisorIds);

        Sanctum::actingAs($lead);
        $leadIds = collect($this->getJson('/api/v1/lookup/enforcement-officers?per_page=9999')
            ->assertOk()->json('data'))->pluck('id');
        $this->assertContains($lead->id, $leadIds);
        $this->assertContains($teamMember->id, $leadIds);
        $this->assertNotContains($outsideOfficer->id, $leadIds);

        Sanctum::actingAs($teamMember);
        $memberIds = collect($this->getJson('/api/v1/lookup/enforcement-officers?section=all&role=all')
            ->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$teamMember->id], $memberIds->all());
        $this->assertNotContains($outsideOfficer->id, $memberIds);
    }

    public function test_assignable_lookup_requires_authority_and_uses_current_enforcement_scope(): void
    {
        $supervisor = $this->enforcementSupervisor();
        $lead = $this->enforcementOfficer();
        $member = $this->localRoleUser('assignable.team.member@test.lra', 'Enforcement Officer', 'ENF');
        $outsideSupervisor = $this->localRoleUser('assignable.outside.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $outsideOfficer = $this->localRoleUser('assignable.outside.officer@test.lra', 'Enforcement Officer', 'ENF');
        $leadMembership = EnforcementTeamMembership::query()
            ->where('officer_id', $lead->id)
            ->whereNull('ended_at')
            ->firstOrFail();

        EnforcementTeamMembership::create([
            'team_id' => $leadMembership->team_id,
            'officer_id' => $member->id,
            'supervisor_id' => $supervisor->id,
            'primary_district_id' => $leadMembership->primary_district_id,
            'assigned_by' => $this->enforcementManager()->id,
            'started_at' => now(),
        ]);
        $outsideRegion = EnforcementTaxRegion::create([
            'name' => 'Assignable Outside Region',
            'code' => 'ASSIGNABLE-OUTSIDE',
            'classification' => 'Rural',
            'supervisor_id' => $outsideSupervisor->id,
            'created_by' => $this->enforcementManager()->id,
        ]);
        $outsideDistrict = EnforcementDistrict::create([
            'name' => 'Assignable Outside District',
            'region_id' => $outsideRegion->id,
        ]);
        $outsideTeam = EnforcementTeam::create([
            'name' => 'Assignable Outside Team',
            'manager_id' => $this->enforcementManager()->id,
            'supervisor_id' => $outsideSupervisor->id,
        ]);
        $outsideTeam->districts()->attach($outsideDistrict->id);
        EnforcementTeamMembership::create([
            'team_id' => $outsideTeam->id,
            'officer_id' => $outsideOfficer->id,
            'supervisor_id' => $outsideSupervisor->id,
            'primary_district_id' => $outsideDistrict->id,
            'assigned_by' => $this->enforcementManager()->id,
            'started_at' => now(),
        ]);

        Sanctum::actingAs($member);
        $this->getJson('/api/v1/lookup/assignable?task_type=Enforcement%20Visit')
            ->assertForbidden();

        Sanctum::actingAs($supervisor);
        $supervisorIds = collect($this->getJson('/api/v1/lookup/assignable?task_type=Enforcement%20Visit')
            ->assertOk()->json('data'))->pluck('id');
        $this->assertContains($member->id, $supervisorIds);
        $this->assertNotContains($outsideOfficer->id, $supervisorIds);

        Sanctum::actingAs($this->accountManager());
        $managerIds = collect($this->getJson('/api/v1/lookup/assignable?task_type=Enforcement%20Visit')
            ->assertOk()->json('data'))->pluck('id');
        $this->assertContains($outsideOfficer->id, $managerIds);
    }

    public function test_read_only_staff_view_does_not_expose_contact_or_authentication_metadata(): void
    {
        Sanctum::actingAs($this->user('ac@test.lra'));
        $row = $this->getJson('/api/v1/users?per_page=1')
            ->assertOk()
            ->json('data.data.0');

        $this->assertArrayNotHasKey('email', $row);
        $this->assertArrayNotHasKey('phone', $row);
        $this->assertArrayNotHasKey('must_reset_password', $row);
        $this->assertArrayNotHasKey('last_login_at', $row);

        Sanctum::actingAs($this->accountManager());
        $adminRow = $this->getJson('/api/v1/users?per_page=1')
            ->assertOk()
            ->json('data.data.0');
        $this->assertArrayHasKey('email', $adminRow);
        $this->assertArrayHasKey('phone', $adminRow);
    }

    public function test_authorized_assignment_administrators_keep_the_enforcement_officer_lookup(): void
    {
        foreach ([
            $this->accountManager(),
            $this->accountOfficer(),
            $this->user('ac@test.lra'),
            $this->enforcementManager(),
        ] as $administrator) {
            Sanctum::actingAs($administrator);
            $rows = $this->getJson('/api/v1/lookup/enforcement-officers')->assertOk()->json('data');
            $this->assertNotEmpty($rows, $administrator->role?->name);
            $this->assertContains('Enforcement Officer', array_column($rows, 'role'));
        }
    }

    public function test_enforcement_unassigned_view_lists_only_bills_actually_awaiting_assignment(): void
    {
        $queued = $this->logBill('3020');
        $notQueued = $this->logBill('3021');
        $notQueued->update(['case_status' => 'Assigned']);

        Sanctum::actingAs($this->enforcementManager());

        $response = $this->getJson('/api/v1/tasks?workspace=enforcement&view=unassigned&per_page=25')
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $this->assertSame(
            $queued->id,
            $response->json('data.data.0.bill.id'),
            'The read-only manager queue contains only bills whose task and bill are awaiting assignment.'
        );
    }

    public function test_account_manager_cannot_assign_or_reassign_enforcement_tasks(): void
    {
        $this->logBill('3003', $this->enforcementOfficer());
        $waiting = $this->logBill('3004');
        $unassignedTask = $waiting->tasks()->firstOrFail();

        Sanctum::actingAs($this->accountManager());

        $assignResponse = $this->postJson("/api/v1/tasks/{$unassignedTask->id}/assign", ['assigned_to' => $this->enforcementOfficer()->id]);
        $this->assertSame(403, $assignResponse->status(), 'Account Manager cannot assign a Bill Delivery task.');

        $enforcementTask = $this->logBill('3005', $this->enforcementOfficer())->tasks()->firstOrFail();
        Sanctum::actingAs($this->accountManager());
        $reassignResponse = $this->postJson("/api/v1/me/tasks/{$enforcementTask->id}/reassign", ['officer_id' => $this->enforcementOfficer()->id]);
        $this->assertSame(403, $reassignResponse->status(), 'Account Manager cannot reassign a Bill Delivery task.');

        $this->assertNull($unassignedTask->fresh()->assigned_to, 'account manager must never move an unassigned case');
    }

    public function test_account_officer_can_lodge_a_bill_with_an_eligible_initial_assignee_but_cannot_reassign_it(): void
    {
        $officer = $this->enforcementOfficer();
        Sanctum::actingAs($this->accountOfficer());
        $lookup = collect($this->getJson('/api/v1/lookup/enforcement-officers?bill_lodging=1')
            ->assertOk()
            ->json('data'));
        $this->assertSame([$officer->id], $lookup->pluck('id')->all());
        $this->assertSame(['id', 'full_name', 'staff_id'], array_keys($lookup->first()));

        $response = $this->postJson('/api/v1/property-bills', [
            'document_number' => '3014',
            'property_id' => 'P-ENF-3014',
            'taxpayer_name' => 'Initial direct assignment',
            'tin' => 'TIN-3014',
            'property_address' => 'Address 3014',
            'tax_amount' => 100,
            'tax_period' => '2025',
            'assigned_enforcement_officer_id' => $officer->id,
        ])->assertCreated();

        $bill = PropertyBill::where('document_number', '3014')->firstOrFail();
        $task = $bill->tasks()->firstOrFail();
        $this->assertSame($officer->id, $bill->assigned_enforcement_officer_id);
        $this->assertSame($officer->id, $task->assigned_to);
        $this->assertSame($this->accountOfficer()->id, $task->assigned_by);
        $this->assertDatabaseHas('task_engagements', [
            'task_id' => $task->id,
            'engagement_type' => 'assignment',
            'outcome' => 'assigned',
            'officer_id' => $this->accountOfficer()->id,
        ]);

        $replacement = $this->localRoleUser('enf.replacement@test.lra', 'Enforcement Officer', 'ENF');
        $membership = EnforcementTeamMembership::where('officer_id', $officer->id)
            ->whereNull('ended_at')
            ->firstOrFail();
        EnforcementTeamMembership::create([
            'team_id' => $membership->team_id,
            'officer_id' => $replacement->id,
            'supervisor_id' => $this->enforcementSupervisor()->id,
            'primary_district_id' => $membership->primary_district_id,
            'assigned_by' => $this->enforcementManager()->id,
            'started_at' => now(),
        ]);

        $this->putJson("/api/v1/property-bills/{$bill->id}", [
            'assigned_enforcement_officer_id' => $replacement->id,
        ])->assertForbidden();
        $this->postJson("/api/v1/property-bills/{$bill->id}/assign", ['officer_id' => $replacement->id])
            ->assertForbidden();
        $this->postJson("/api/v1/tasks/{$task->id}/assign", ['assigned_to' => $replacement->id])
            ->assertForbidden();
        $this->postJson("/api/v1/me/tasks/{$task->id}/reassign", ['officer_id' => $replacement->id])
            ->assertForbidden();
        $this->assertSame($officer->id, $bill->fresh()->assigned_enforcement_officer_id);

        Sanctum::actingAs($this->enforcementSupervisor());
        $this->postJson("/api/v1/property-bills/{$bill->id}/assign", ['officer_id' => $replacement->id])
            ->assertOk();
        $this->assertSame($replacement->id, $bill->fresh()->assigned_enforcement_officer_id);
        $this->assertSame('reassign', $task->fresh()->history()->latest('id')->value('action'));
    }

    public function test_enforcement_manager_cannot_initially_assign_or_reassign_a_bill(): void
    {
        $officer = $this->enforcementOfficer();
        $queuedBill = $this->logBill('3023');
        $assignedBill = $this->logBill('3024', $officer);
        $queuedTask = $queuedBill->tasks()->firstOrFail();
        $assignedTask = $assignedBill->tasks()->firstOrFail();

        $replacement = $this->localRoleUser('enf.manager.replacement@test.lra', 'Enforcement Officer', 'ENF');
        $membership = EnforcementTeamMembership::where('officer_id', $officer->id)
            ->whereNull('ended_at')
            ->firstOrFail();
        EnforcementTeamMembership::create([
            'team_id' => $membership->team_id,
            'officer_id' => $replacement->id,
            'supervisor_id' => $this->enforcementSupervisor()->id,
            'primary_district_id' => $membership->primary_district_id,
            'assigned_by' => $this->enforcementManager()->id,
            'started_at' => now(),
        ]);

        Sanctum::actingAs($this->enforcementManager());
        $this->postJson('/api/v1/property-bills', [
            'document_number' => '3025',
            'property_id' => 'P-ENF-3025',
            'taxpayer_name' => 'Manager initial assignment attempt',
            'tin' => 'TIN-3025',
            'property_address' => 'Address 3025',
            'tax_amount' => 100,
            'tax_period' => '2025',
            'assigned_enforcement_officer_id' => $officer->id,
        ])->assertForbidden();
        $this->assertDatabaseMissing('property_bills', ['document_number' => '3025']);

        $this->putJson("/api/v1/property-bills/{$assignedBill->id}", [
            'assigned_enforcement_officer_id' => $replacement->id,
        ])->assertForbidden();
        $this->postJson("/api/v1/property-bills/{$queuedBill->id}/assign", ['officer_id' => $replacement->id])
            ->assertForbidden();
        $this->postJson("/api/v1/tasks/{$queuedTask->id}/assign", ['assigned_to' => $replacement->id])
            ->assertForbidden();
        $this->postJson("/api/v1/me/tasks/{$queuedTask->id}/assign-walkin", ['officer_id' => $replacement->id])
            ->assertForbidden();
        $this->postJson("/api/v1/me/tasks/{$assignedTask->id}/reassign", ['officer_id' => $replacement->id])
            ->assertForbidden();

        $this->assertNull($queuedTask->fresh()->assigned_to);
        $this->assertSame($officer->id, $assignedTask->fresh()->assigned_to);
        $this->assertSame($officer->id, $assignedBill->fresh()->assigned_enforcement_officer_id);
    }

    public function test_system_administrator_can_make_initial_and_subsequent_bill_assignments(): void
    {
        $officer = $this->enforcementOfficer();
        $replacement = $this->localRoleUser('enf.admin.replacement@test.lra', 'Enforcement Officer', 'ENF');
        $membership = EnforcementTeamMembership::where('officer_id', $officer->id)
            ->whereNull('ended_at')
            ->firstOrFail();
        EnforcementTeamMembership::create([
            'team_id' => $membership->team_id,
            'officer_id' => $replacement->id,
            'supervisor_id' => $this->enforcementSupervisor()->id,
            'primary_district_id' => $membership->primary_district_id,
            'assigned_by' => $this->enforcementManager()->id,
            'started_at' => now(),
        ]);
        $administrator = $this->localRoleUser('assignment.admin@test.lra', 'System Administrator', 'SYS');

        Sanctum::actingAs($administrator);
        $this->postJson('/api/v1/property-bills', [
            'document_number' => '3026',
            'property_id' => 'P-ENF-3026',
            'taxpayer_name' => 'Administrator initial assignment',
            'tin' => 'TIN-3026',
            'property_address' => 'Address 3026',
            'tax_amount' => 100,
            'tax_period' => '2025',
            'assigned_enforcement_officer_id' => $officer->id,
        ])->assertCreated();

        $bill = PropertyBill::where('document_number', '3026')->firstOrFail();
        $this->postJson("/api/v1/property-bills/{$bill->id}/assign", ['officer_id' => $replacement->id])
            ->assertOk();
        $this->assertSame($replacement->id, $bill->fresh()->assigned_enforcement_officer_id);
    }

    public function test_supervisor_cannot_reassign_an_existing_bill_outside_their_organizational_scope(): void
    {
        $bill = $this->logBill('3022', $this->enforcementOfficer());
        $outsideSupervisor = $this->localRoleUser('reassign.outside.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $outsideOfficer = $this->localRoleUser('reassign.outside.officer@test.lra', 'Enforcement Officer', 'ENF');
        $region = EnforcementTaxRegion::create([
            'name' => 'Reassignment Outside Region',
            'code' => 'REASSIGN-OUTSIDE',
            'classification' => 'Rural',
            'supervisor_id' => $outsideSupervisor->id,
            'created_by' => $this->enforcementManager()->id,
        ]);
        $district = EnforcementDistrict::create([
            'name' => 'Reassignment Outside District',
            'region_id' => $region->id,
        ]);
        $team = EnforcementTeam::create([
            'name' => 'Reassignment Outside Team',
            'manager_id' => $this->enforcementManager()->id,
            'supervisor_id' => $outsideSupervisor->id,
        ]);
        $team->districts()->attach($district->id);
        EnforcementTeamMembership::create([
            'team_id' => $team->id,
            'officer_id' => $outsideOfficer->id,
            'supervisor_id' => $outsideSupervisor->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => true,
            'assigned_by' => $this->enforcementManager()->id,
            'started_at' => now(),
        ]);

        Sanctum::actingAs($this->enforcementSupervisor());
        $this->postJson("/api/v1/property-bills/{$bill->id}/assign", ['officer_id' => $outsideOfficer->id])
            ->assertForbidden();

        $this->assertSame($this->enforcementOfficer()->id, $bill->fresh()->assigned_enforcement_officer_id);
    }

    public function test_assistant_commissioner_can_view_the_enforcement_register_read_only(): void
    {
        $bill = $this->logBill('3015', $this->enforcementOfficer());
        $ac = $this->user('ac@test.lra');

        $this->assertTrue($ac->canPermission('enforcement.view_assignments'), 'AC shares the register permission');
        $this->assertTrue(SectionWorkspaceService::isWorkspaceViewer($ac, 'enforcement'));

        Sanctum::actingAs($ac);
        $this->getJson('/api/v1/tasks?workspace=enforcement&view=all')
            ->assertOk()
            ->assertJsonFragment(['id' => $bill->tasks()->value('id')]);
    }

    public function test_supervisor_assigns_unassigned_bills_and_manager_is_read_only(): void
    {
        $walkIn = $this->logBill('3006');
        $walkIn->update([
            'primary_tax_district_id' => EnforcementTeamMembership::where('officer_id', $this->enforcementOfficer()->id)
                ->whereNull('ended_at')->value('primary_district_id'),
        ]);
        $task = $walkIn->tasks()->firstOrFail();
        $payload = ['officer_id' => $this->enforcementOfficer()->id];

        Sanctum::actingAs($this->enforcementSupervisor());
        $this->getJson('/api/v1/tasks?workspace=enforcement&view=unassigned')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.task_type', Task::TYPE_BILL_DELIVERY);
        $this->getJson('/api/v1/property-bills?case_status=Awaiting Assignment&per_page=25')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $walkIn->id);
        $this->postJson("/api/v1/me/tasks/{$task->id}/assign-walkin", $payload)->assertOk();

        $walkInTwo = $this->logBill('3007');
        $taskTwo = $walkInTwo->tasks()->firstOrFail();
        Sanctum::actingAs($this->enforcementManager());
        $this->assertFalse($this->enforcementManager()->canPermission('bills.assign'));
        $this->assertFalse($this->enforcementManager()->canPermission('tasks.assign'));
        $this->getJson('/api/v1/property-bills?case_status=Awaiting Assignment&per_page=25')
            ->assertOk()
            ->assertJsonPath('data.total', 1);
        $this->postJson("/api/v1/me/tasks/{$taskTwo->id}/assign-walkin", $payload)->assertForbidden();
        $this->postJson("/api/v1/property-bills/{$walkInTwo->id}/assign", $payload)->assertForbidden();
        $this->postJson("/api/v1/tasks/{$taskTwo->id}/assign", ['assigned_to' => $this->enforcementOfficer()->id])
            ->assertForbidden();
        $this->postJson("/api/v1/me/tasks/{$taskTwo->id}/reassign", $payload)->assertForbidden();

        $assignedBill = $this->logBill('3015', $this->enforcementOfficer());
        Sanctum::actingAs($this->enforcementSupervisor());
        $this->postJson("/api/v1/property-bills/{$assignedBill->id}/assign", $payload)->assertOk();
        $this->postJson("/api/v1/me/tasks/{$assignedBill->tasks()->firstOrFail()->id}/reassign", $payload)
            ->assertOk();

        $walkInThree = $this->logBill('3008');
        $taskThree = $walkInThree->tasks()->firstOrFail();
        Sanctum::actingAs($this->accountOfficer());
        $this->postJson("/api/v1/me/tasks/{$taskThree->id}/assign-walkin", $payload)->assertStatus(403);

        $walkInFour = $this->logBill('3009');
        $taskFour = $walkInFour->tasks()->firstOrFail();
        Sanctum::actingAs($this->enforcementOfficer());
        $this->postJson("/api/v1/me/tasks/{$taskFour->id}/assign-walkin", $payload)->assertStatus(403);
    }

    public function test_reassigning_a_queued_bill_syncs_the_bill_case_status(): void
    {
        $walkIn = $this->logBill('3010');
        $task = $walkIn->tasks()->firstOrFail();
        $this->assertSame('Awaiting Assignment', $walkIn->case_status);

        Sanctum::actingAs($this->enforcementSupervisor());
        $this->postJson("/api/v1/me/tasks/{$task->id}/reassign", ['officer_id' => $this->enforcementOfficer()->id])
            ->assertOk();

        $walkIn->refresh();
        $this->assertSame('Assigned', $walkIn->case_status, 'reassigning the delivery task must advance the queued bill');
        $this->assertSame($this->enforcementOfficer()->id, $walkIn->assigned_enforcement_officer_id);
        $this->assertNotNull($walkIn->primary_tax_district_id, 'explicit assignment snapshots the officer primary district');
        $this->assertSame($this->enforcementOfficer()->id, $task->fresh()->assigned_to);
    }

    public function test_task_assignment_history_records_the_real_previous_status(): void
    {
        $bill = $this->logBill('3012');
        $task = $bill->tasks()->firstOrFail();
        $this->assertSame('Awaiting Assignment', $task->status);

        Sanctum::actingAs($this->localRoleUser('task.history.admin@test.lra', 'System Administrator', 'SYS'));
        $this->postJson("/api/v1/tasks/{$task->id}/assign", ['assigned_to' => $this->enforcementOfficer()->id])
            ->assertOk();

        $history = $task->fresh()->history()->latest('id')->firstOrFail();
        $this->assertSame('Awaiting Assignment', $history->from_status);
        $this->assertSame('Assigned', $history->to_status);
    }

    public function test_team_workspace_view_includes_direct_reports_without_exposing_other_staff_or_workspaces(): void
    {
        $bill = $this->logBill('3013', $this->enforcementOfficer());
        $otherOfficer = $this->localRoleUser('enf.other.officer@test.lra', 'Enforcement Officer', 'ENF');
        $otherTask = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => 999,
            'assigned_to' => $otherOfficer->id,
            'status' => 'Assigned',
        ]);
        $outsideWorkspaceTask = Task::create([
            'task_type' => Task::TYPE_ACCOUNT_PROCESSING,
            'section' => 'Account & Records',
            'reference_type' => 'property_bill',
            'reference_id' => 1000,
            'assigned_to' => $this->enforcementOfficer()->id,
            'status' => 'Assigned',
        ]);

        Sanctum::actingAs($this->enforcementSupervisor());
        $response = $this->getJson('/api/v1/tasks?workspace=enforcement&view=team&per_page=200')
            ->assertOk();
        $rows = collect($response->json('data.data'));

        $this->assertTrue($rows->contains('id', $bill->tasks()->value('id')));
        $this->assertFalse($rows->contains('id', $otherTask->id));
        $this->assertFalse($rows->contains('id', $outsideWorkspaceTask->id));
    }

    public function test_supervisor_all_view_and_detail_are_limited_to_assigned_regions(): void
    {
        $localBill = $this->logBill('3025', $this->enforcementOfficer());
        $outsideSupervisor = $this->localRoleUser('enf.outside.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $outsideOfficer = $this->localRoleUser('enf.outside.officer@test.lra', 'Enforcement Officer', 'ENF');
        $region = EnforcementTaxRegion::create([
            'name' => 'Outside Supervisor Region',
            'code' => 'OUTSIDE-SUPERVISOR',
            'classification' => 'Rural',
            'supervisor_id' => $outsideSupervisor->id,
            'created_by' => $this->enforcementManager()->id,
        ]);
        $district = EnforcementDistrict::create(['name' => 'Outside Supervisor District', 'region_id' => $region->id]);
        $team = EnforcementTeam::create([
            'name' => 'Outside Supervisor Team',
            'manager_id' => $this->enforcementManager()->id,
            'supervisor_id' => $outsideSupervisor->id,
        ]);
        $team->districts()->attach($district->id);
        EnforcementTeamMembership::create([
            'team_id' => $team->id,
            'officer_id' => $outsideOfficer->id,
            'supervisor_id' => $outsideSupervisor->id,
            'primary_district_id' => $district->id,
            'assigned_by' => $this->enforcementManager()->id,
            'started_at' => now(),
        ]);
        $outsideTask = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => 999,
            'assigned_to' => $outsideOfficer->id,
            'status' => 'Assigned',
        ]);

        Sanctum::actingAs($this->enforcementSupervisor());
        $rows = collect($this->getJson('/api/v1/tasks?workspace=enforcement&view=all&per_page=200')
            ->assertOk()->json('data.data'));
        $this->assertTrue($rows->contains('id', $localBill->tasks()->value('id')));
        $this->assertFalse($rows->contains('id', $outsideTask->id));
        $this->getJson("/api/v1/tasks/{$outsideTask->id}")->assertForbidden();
    }

    public function test_team_lead_task_list_and_detail_are_limited_to_current_team_members(): void
    {
        $teamLead = $this->enforcementOfficer();
        $sameTeamOfficer = $this->localRoleUser('enf.same.team@test.lra', 'Enforcement Officer', 'ENF');
        $sameTeamMembership = EnforcementTeamMembership::where('officer_id', $teamLead->id)->firstOrFail();
        EnforcementTeamMembership::create([
            'team_id' => $sameTeamMembership->team_id,
            'officer_id' => $sameTeamOfficer->id,
            'supervisor_id' => $this->enforcementSupervisor()->id,
            'primary_district_id' => $sameTeamMembership->primary_district_id,
            'assigned_by' => $this->enforcementManager()->id,
            'started_at' => now(),
        ]);
        $sameTeamTask = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => 1001,
            'assigned_to' => $sameTeamOfficer->id,
            'status' => 'Assigned',
        ]);
        $otherOfficer = $this->localRoleUser('enf.other.team@test.lra', 'Enforcement Officer', 'ENF');
        $otherTask = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => 1002,
            'assigned_to' => $otherOfficer->id,
            'status' => 'Assigned',
        ]);

        Sanctum::actingAs($teamLead);
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.is_team_lead', true);
        $rows = collect($this->getJson('/api/v1/tasks?workspace=enforcement&view=team&per_page=200')
            ->assertOk()->json('data.data'));
        $this->assertTrue($rows->contains('id', $sameTeamTask->id));
        $this->assertFalse($rows->contains('id', $otherTask->id));
        $this->getJson("/api/v1/tasks/{$otherTask->id}")->assertForbidden();
    }

    public function test_a_delivered_bill_task_cannot_be_reassigned(): void
    {
        $bill = $this->logBill('3011', $this->enforcementOfficer());
        $task = $bill->tasks()->firstOrFail();
        $task->update(['status' => 'Delivered']);
        $bill->update(['case_status' => 'Delivered']);

        Sanctum::actingAs($this->enforcementSupervisor());
        $this->postJson("/api/v1/me/tasks/{$task->id}/reassign", ['officer_id' => $this->enforcementOfficer()->id])
            ->assertStatus(422);

        $this->assertSame('Delivered', $task->fresh()->status, 'a delivered delivery task keeps its terminal status');
        $this->assertSame('Delivered', $bill->fresh()->case_status, 'a delivered bill keeps its stage');
    }
}
