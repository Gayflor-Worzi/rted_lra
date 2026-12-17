<?php

namespace Tests\Feature;

use App\Models\EnforcementDistrict;
use App\Models\EnforcementTaxRegion;
use App\Models\EnforcementTeam;
use App\Models\EnforcementTeamMembership;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\LocalDemoUsers;
use Tests\TestCase;

/**
 * Shared workspace navigation, read-only roster scopes and role-specific
 * discovery/task surfaces introduced for the section-workspace alignment.
 */
class SharedWorkspaceRosterTest extends TestCase
{
    use LocalDemoUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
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

    private function valuationManager(): User
    {
        return $this->user('val.manager@test.lra');
    }

    private function valuationOfficer(): User
    {
        return $this->user('val.officer@test.lra');
    }

    private function commissioner(): User
    {
        return $this->user('ac@test.lra');
    }

    private function enforcementOfficer(): User
    {
        return $this->user('enf.officer@test.lra');
    }

    private function enforcementManager(): User
    {
        return $this->localRoleUser('shared.enf.manager@test.lra', 'Enforcement Manager', 'ENF');
    }

    private function enforcementSupervisor(): User
    {
        return $this->localRoleUser('shared.enf.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
    }

    private function systemAdministrator(): User
    {
        return $this->localRoleUser('shared.system.admin@test.lra', 'System Administrator', 'SYS');
    }

    private function rosterIds(User $actor): array
    {
        Sanctum::actingAs($actor);

        return collect($this->getJson('/api/v1/roster')->assertOk()->json('data.staff_roster'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return array{0: EnforcementTaxRegion, 1: EnforcementDistrict} */
    private function regionAndDistrict(string $suffix): array
    {
        $region = EnforcementTaxRegion::create([
            'name' => "Shared Region {$suffix}",
            'code' => 'SHARED-'.strtoupper($suffix),
            'classification' => 'Urban',
            'created_by' => $this->enforcementManager()->id,
        ]);
        $district = EnforcementDistrict::create([
            'name' => "Shared District {$suffix}",
            'region_id' => $region->id,
        ]);

        return [$region, $district];
    }

    private function team(string $name, User $supervisor, User $manager, EnforcementDistrict $district, array $members, ?User $teamLead = null): EnforcementTeam
    {
        $team = EnforcementTeam::create([
            'name' => $name,
            'manager_id' => $manager->id,
            'supervisor_id' => $supervisor->id,
        ]);
        $team->districts()->attach($district->id);

        foreach ($members as $member) {
            EnforcementTeamMembership::create([
                'team_id' => $team->id,
                'officer_id' => $member->id,
                'supervisor_id' => $supervisor->id,
                'primary_district_id' => $district->id,
                'prior_supervisor_id' => $supervisor->id,
                'is_team_lead' => $teamLead && $teamLead->id === $member->id,
                'assigned_by' => $manager->id,
                'started_at' => now(),
            ]);
        }

        return $team;
    }

    public function test_enforcement_workspace_operators_can_browse_and_non_operators_are_denied(): void
    {
        $operators = [
            $this->enforcementManager(),
            $this->enforcementSupervisor(),
            $this->enforcementOfficer(),
            $this->systemAdministrator(),
        ];

        foreach ($operators as $operator) {
            Sanctum::actingAs($operator);
            $this->getJson('/api/v1/tasks?workspace=enforcement')
                ->assertOk();
        }

        $outsiders = [
            $this->accountManager(),
            $this->accountOfficer(),
            $this->localRoleUser('shared.account.supervisor@test.lra', 'Account Supervisor', 'ACCT'),
            $this->valuationManager(),
            $this->valuationOfficer(),
            $this->localRoleUser('shared.valuation.supervisor@test.lra', 'Valuation Supervisor', 'VAL'),
        ];

        foreach ($outsiders as $outsider) {
            Sanctum::actingAs($outsider);
            $this->getJson('/api/v1/tasks?workspace=enforcement')
                ->assertForbidden();
        }

        // The Assistant Commissioner keeps the existing chartered read-only
        // oversight view; this is deliberately not operational workspace access.
        Sanctum::actingAs($this->commissioner());
        $this->getJson('/api/v1/tasks?workspace=enforcement')->assertOk();
    }

    public function test_follow_up_personal_list_is_filtered_to_enforcement_task_types(): void
    {
        $officer = $this->enforcementOfficer();

        $enforcement = Task::create([
            'task_reference' => 'TASK-SHARED-0001',
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'ENF',
            'status' => 'Assigned',
            'assigned_to' => $officer->id,
        ]);
        $account = Task::create([
            'task_reference' => 'TASK-SHARED-0002',
            'task_type' => Task::TYPE_ACCOUNT_PROCESSING,
            'section' => 'ACCT',
            'status' => 'Assigned',
            'assigned_to' => $officer->id,
        ]);
        $valuation = Task::create([
            'task_reference' => 'TASK-SHARED-0003',
            'task_type' => Task::TYPE_VALUATION,
            'section' => 'VAL',
            'status' => 'Assigned',
            'assigned_to' => $officer->id,
        ]);

        Sanctum::actingAs($officer);

        $all = $this->getJson('/api/v1/tasks/my?per_page=200')->assertOk()->json('data.data');
        $this->assertCount(3, $all);

        $filtered = $this->getJson('/api/v1/tasks/my?workspace=enforcement&per_page=200')
            ->assertOk()
            ->json('data.data');

        $this->assertSame([$enforcement->id], array_column($filtered, 'id'));
        $this->assertNotContains($account->id, array_column($filtered, 'id'));
        $this->assertNotContains($valuation->id, array_column($filtered, 'id'));

        Sanctum::actingAs($this->accountManager());
        $this->getJson('/api/v1/tasks/my?workspace=enforcement')->assertForbidden();
        $this->getJson('/api/v1/tasks/my?workspace=spooky')->assertStatus(422);
    }

    public function test_account_and_valuation_managers_see_only_their_section_roster(): void
    {
        $accountIds = $this->rosterIds($this->accountManager());
        $this->assertContains($this->accountOfficer()->id, $accountIds);
        $this->assertNotContains($this->valuationOfficer()->id, $accountIds);
        $this->assertNotContains($this->enforcementOfficer()->id, $accountIds);

        $valuationIds = $this->rosterIds($this->valuationManager());
        $this->assertContains($this->valuationOfficer()->id, $valuationIds);
        $this->assertNotContains($this->accountOfficer()->id, $valuationIds);
        $this->assertNotContains($this->enforcementOfficer()->id, $valuationIds);
    }

    public function test_assistant_commissioner_and_system_administrator_see_division_wide_roster(): void
    {
        foreach ([$this->commissioner(), $this->systemAdministrator()] as $actor) {
            $ids = $this->rosterIds($actor);
            $this->assertContains($this->accountOfficer()->id, $ids);
            $this->assertContains($this->valuationOfficer()->id, $ids);
            $this->assertContains($this->enforcementOfficer()->id, $ids);
        }
    }

    public function test_enforcement_manager_roster_is_limited_to_the_enforcement_section(): void
    {
        $ids = $this->rosterIds($this->enforcementManager());

        $this->assertContains($this->enforcementOfficer()->id, $ids);
        $this->assertNotContains($this->accountOfficer()->id, $ids);
        $this->assertNotContains($this->valuationOfficer()->id, $ids);
    }

    public function test_enforcement_supervisor_sees_only_assigned_team_members(): void
    {
        $manager = $this->enforcementManager();
        $supervisor = $this->enforcementSupervisor();
        $assignedOfficer = $this->localRoleUser('shared.assigned.officer@test.lra', 'Enforcement Officer', 'ENF');
        $otherSupervisor = $this->localRoleUser('shared.other.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $otherOfficer = $this->localRoleUser('shared.other.officer@test.lra', 'Enforcement Officer', 'ENF');

        [$region, $district] = $this->regionAndDistrict('SUPERVISOR');
        [, $otherDistrict] = $this->regionAndDistrict('OTHER');
        $this->team('Shared Assigned Team', $supervisor, $manager, $district, [$assignedOfficer]);
        $this->team('Shared Other Team', $otherSupervisor, $manager, $otherDistrict, [$otherOfficer]);

        $ids = $this->rosterIds($supervisor);

        $this->assertContains($assignedOfficer->id, $ids);
        $this->assertNotContains($otherOfficer->id, $ids);
        $this->assertNotContains($supervisor->id, $ids, 'The roster lists supervised members, not the supervisor themself.');
    }

    public function test_enforcement_team_lead_sees_only_assigned_team_members(): void
    {
        $manager = $this->enforcementManager();
        $supervisor = $this->enforcementSupervisor();
        $teamLead = $this->localRoleUser('shared.team.lead@test.lra', 'Enforcement Officer', 'ENF');
        $teammate = $this->localRoleUser('shared.team.member@test.lra', 'Enforcement Officer', 'ENF');
        $otherOfficer = $this->localRoleUser('shared.unrelated.officer@test.lra', 'Enforcement Officer', 'ENF');

        [$region, $district] = $this->regionAndDistrict('LEAD');
        [, $otherDistrict] = $this->regionAndDistrict('LEAD-OTHER');
        $this->team('Shared Lead Team', $supervisor, $manager, $district, [$teamLead, $teammate], $teamLead);
        $this->team('Shared Unrelated Team', $supervisor, $manager, $otherDistrict, [$otherOfficer]);

        $ids = $this->rosterIds($teamLead->fresh());

        $this->assertContains($teammate->id, $ids);
        $this->assertNotContains($otherOfficer->id, $ids);

        Sanctum::actingAs($this->localRoleUser('shared.plain.officer@test.lra', 'Enforcement Officer', 'ENF'));
        $this->getJson('/api/v1/roster')->assertForbidden();
    }

    public function test_roster_includes_staff_automatically_from_section_placement(): void
    {
        $newAccount = $this->localRoleUser('shared.new.account@test.lra', 'Account & Records Officer', 'ACCT');
        $newValuation = $this->localRoleUser('shared.new.valuation@test.lra', 'Valuation Officer', 'VAL');

        $this->assertContains($newAccount->id, $this->rosterIds($this->accountManager()));
        $this->assertContains($newValuation->id, $this->rosterIds($this->valuationManager()));
    }

    public function test_roster_is_read_only_and_does_not_grant_staff_management(): void
    {
        $manager = $this->enforcementManager();
        $supervisor = $this->enforcementSupervisor();
        $officer = $this->enforcementOfficer();

        foreach ([$manager, $supervisor, $officer] as $actor) {
            Sanctum::actingAs($actor);
            $this->postJson('/api/v1/roster', [])->assertStatus(405);
            $this->putJson('/api/v1/roster', [])->assertStatus(405);
            $this->deleteJson('/api/v1/roster')->assertStatus(405);
        }

        Sanctum::actingAs($manager);
        $this->postJson('/api/v1/users', [
            'full_name' => 'Roster Attempt',
            'email' => 'roster.attempt@test.lra',
            'role_id' => $officer->role_id,
            'section_id' => $officer->section_id,
        ])->assertForbidden();

        Sanctum::actingAs($supervisor);
        $this->putJson("/api/v1/users/{$officer->id}", ['full_name' => 'Changed'])->assertForbidden();
    }

    public function test_neutral_discoveries_route_is_available_and_action_authority_stays_role_specific(): void
    {
        foreach ([
            $this->accountManager(),
            $this->valuationManager(),
            $this->commissioner(),
            $this->enforcementOfficer(),
        ] as $viewer) {
            Sanctum::actingAs($viewer);
            $this->getJson('/api/v1/discoveries')->assertOk();
        }

        foreach ([
            $this->accountManager(),
            $this->valuationManager(),
            $this->enforcementOfficer(),
        ] as $creator) {
            Sanctum::actingAs($creator);
            $this->postJson('/api/v1/discoveries', [
                'owner_name' => 'Discovery Owner',
                'property_address' => '1 Shared Workspace Street',
            ])->assertCreated();
        }

        // Oversight roles may view and approve but do not acquire field-capture
        // authority owned by another section.
        Sanctum::actingAs($this->commissioner());
        $this->postJson('/api/v1/discoveries', [
            'owner_name' => 'Oversight Attempt',
            'property_address' => '2 Shared Workspace Street',
        ])->assertForbidden();
    }

    public function test_task_workspaces_never_cross_section_boundaries(): void
    {
        Sanctum::actingAs($this->enforcementOfficer());
        $this->getJson('/api/v1/tasks?workspace=account')->assertForbidden();
        $this->getJson('/api/v1/tasks?workspace=valuation')->assertForbidden();

        Sanctum::actingAs($this->accountManager());
        $this->getJson('/api/v1/tasks?workspace=valuation')->assertForbidden();
        $this->getJson('/api/v1/tasks?workspace=enforcement')->assertForbidden();

        Sanctum::actingAs($this->valuationManager());
        $this->getJson('/api/v1/tasks?workspace=account')->assertForbidden();
        $this->getJson('/api/v1/tasks?workspace=enforcement')->assertForbidden();
    }
}
