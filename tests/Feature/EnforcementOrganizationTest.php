<?php

namespace Tests\Feature;

use App\Models\EnforcementCounty;
use App\Models\EnforcementDistrict;
use App\Models\EnforcementOrgRecommendation;
use App\Models\EnforcementRegionSupervisor;
use App\Models\EnforcementTaxRegion;
use App\Models\EnforcementTeam;
use App\Models\EnforcementTeamDistrictHistory;
use App\Models\EnforcementTeamMembership;
use App\Models\Notification;
use App\Models\PropertyBill;
use App\Models\Role;
use App\Models\Section;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\LocalDemoUsers;
use Tests\TestCase;

class EnforcementOrganizationTest extends TestCase
{
    use LocalDemoUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function manager(): User
    {
        return $this->localRoleUser('org.manager@test.lra', 'Enforcement Manager', 'ENF');
    }

    private function supervisor(): User
    {
        return $this->localEnforcementSupervisor();
    }

    private function officer(): User
    {
        return User::where('email', 'enf.officer@test.lra')->firstOrFail();
    }

    private function commissioner(): User
    {
        return User::where('email', 'ac@test.lra')->firstOrFail();
    }

    private function recommend(User $submitter, array $payload): EnforcementOrgRecommendation
    {
        Sanctum::actingAs($submitter);
        $response = $this->postJson('/api/v1/enforcement/organization/recommendations', $payload)
            ->assertCreated();

        return EnforcementOrgRecommendation::findOrFail($response->json('data.id'));
    }

    private function approve(EnforcementOrgRecommendation $recommendation): void
    {
        Sanctum::actingAs($this->commissioner());
        $this->postJson("/api/v1/enforcement/organization/recommendations/{$recommendation->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }

    private function approveAsManager(EnforcementOrgRecommendation $recommendation): void
    {
        Sanctum::actingAs($this->manager());
        $this->postJson("/api/v1/enforcement/organization/recommendations/{$recommendation->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }

    private function createRegion(string $name, ?User $supervisor = null): EnforcementTaxRegion
    {
        $code = strtoupper(str_replace(' ', '-', $name));
        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_region',
            'name' => $name,
            'code' => $code,
            'classification' => 'Urban',
        ]);
        $this->assertSame('approved', $recommendation->status);
        $region = EnforcementTaxRegion::where('code', $code)->firstOrFail();
        $assignment = $this->recommend($this->manager(), [
            'change_type' => 'assign_region_supervisor',
            'region_id' => $region->id,
            'supervisor_id' => ($supervisor ?? $this->supervisor())->id,
            'reason' => 'Initial authorized Region Supervisor assignment.',
        ]);
        $this->assertSame('regional_supervisor_assignment', $assignment->payload['approval_category'] ?? null);
        $this->assertSame('pending', $assignment->status);
        $this->approve($assignment);

        return $region->fresh();
    }

    private function createDistrict(string $name, ?EnforcementTaxRegion $region = null, ?User $supervisor = null): EnforcementDistrict
    {
        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_district',
            'name' => $name,
        ]);
        $this->assertSame('approved', $recommendation->status);
        $district = EnforcementDistrict::where('name', $name)->firstOrFail();
        $region ??= $this->createRegion("{$name} Region", $supervisor);
        $assignRecommendation = $this->recommend($this->manager(), [
            'change_type' => 'assign_districts_to_region',
            'region_id' => $region->id,
            'district_ids' => [$district->id],
        ]);
        $this->assertSame('approved', $assignRecommendation->status);
        $county = EnforcementCounty::query()->where('region_id', $region->id)->first();
        if (! $county) {
            $countyRecommendation = $this->recommend($this->manager(), [
                'change_type' => 'create_county',
                'region_id' => $region->id,
                'name' => "Test County {$region->id}",
            ]);
            $this->assertSame('approved', $countyRecommendation->status);
            $county = EnforcementCounty::query()->where('region_id', $region->id)->firstOrFail();
        }
        $this->assertNull($district->county_id);
        $mapping = $this->recommend($this->manager(), [
            'change_type' => 'map_district_to_county',
            'district_id' => $district->id,
            'county_id' => $county->id,
            'reason' => 'Verified County mapping for the isolated feature-test fixture.',
        ]);
        $this->assertSame('approved', $mapping->status);

        return $district->fresh();
    }

    private function createRegionOnlyDistrict(string $name, EnforcementTaxRegion $region): EnforcementDistrict
    {
        return EnforcementDistrict::create([
            'name' => $name,
            'region_id' => $region->id,
            'is_active' => true,
        ]);
    }

    private function createCounty(EnforcementTaxRegion $region, string $name): EnforcementCounty
    {
        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_county',
            'region_id' => $region->id,
            'name' => $name,
        ]);
        $this->assertSame('approved', $recommendation->status);

        return EnforcementCounty::query()->where('region_id', $region->id)->where('name', $name)->firstOrFail();
    }

    private function createTeam(EnforcementDistrict $district, string $name = 'Organization Test Team'): EnforcementTeam
    {
        $lead = $this->localRoleUser(
            "org.team.lead.{$district->id}@test.lra",
            'Enforcement Officer',
            'ENF'
        );
        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_team',
            'name' => $name,
            'district_ids' => [$district->id],
        ]);
        $this->assertSame('approved', $recommendation->status);
        $team = EnforcementTeam::where('name', $name)->firstOrFail();
        $leadAssignment = $this->recommend($this->manager(), [
            'change_type' => 'assign_officer',
            'team_id' => $team->id,
            'officer_id' => $lead->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => true,
            'reason' => 'Initial Team Lead assignment.',
        ]);
        $this->approve($leadAssignment);

        return $team->fresh();
    }

    private function assignOfficer(EnforcementTeam $team, EnforcementDistrict $district): EnforcementTeamMembership
    {
        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'assign_officer',
            'team_id' => $team->id,
            'officer_id' => $this->officer()->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => true,
            'reason' => 'Assigning the Team Lead for this test team.',
        ]);
        $this->approve($recommendation);
        $this->assertSame('approved', $recommendation->fresh()->status);

        return EnforcementTeamMembership::where('officer_id', $this->officer()->id)
            ->whereNull('ended_at')
            ->firstOrFail();
    }

    public function test_routine_district_creation_is_applied_without_commissioner_approval(): void
    {
        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_district',
            'name' => 'Approval Test District',
        ]);

        $this->assertSame('approved', $recommendation->status);
        $this->assertDatabaseHas('enforcement_districts', ['name' => 'Approval Test District']);
    }

    public function test_only_authorized_organizational_roles_can_access_recommendation_api(): void
    {
        Sanctum::actingAs($this->officer());
        $this->getJson('/api/v1/enforcement/organization')->assertForbidden();
        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'create_district',
            'name' => 'Unauthorized District',
        ])->assertForbidden();
    }

    public function test_manager_supervisor_and_commissioner_can_access_team_management_api(): void
    {
        Sanctum::actingAs($this->manager());
        $this->getJson('/api/v1/enforcement/organization')
            ->assertOk()
            ->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.can_administer_geography', true)
            ->assertJsonPath('data.can_review_membership', true);

        Sanctum::actingAs($this->supervisor());
        $this->getJson('/api/v1/enforcement/organization')
            ->assertOk()
            ->assertJsonPath('data.can_recommend', true);

        Sanctum::actingAs($this->commissioner());
        $this->getJson('/api/v1/enforcement/organization')
            ->assertOk()
            ->assertJsonPath('data.can_review', true);
    }

    public function test_account_and_valuation_managers_receive_only_their_current_section_roster(): void
    {
        $accountManager = $this->localRoleUser('org.account.manager@test.lra', 'Account Manager', 'ACCT');
        $valuationManager = $this->localRoleUser('org.valuation.manager@test.lra', 'Valuation Manager', 'VAL');
        $accountStaff = $this->localRoleUser('org.account.staff@test.lra', 'Account & Records Officer', 'ACCT');
        $valuationStaff = $this->localRoleUser('org.valuation.staff@test.lra', 'Valuation Officer', 'VAL');
        $enforcementStaff = $this->localRoleUser('org.enforcement.staff@test.lra', 'Enforcement Officer', 'ENF');

        Sanctum::actingAs($accountManager);
        $accountResponse = $this->getJson('/api/v1/enforcement/organization')->assertOk();
        $accountResponse->assertJsonPath('data.roster_only', true);
        $accountResponse->assertJsonFragment(['id' => $accountStaff->id, 'section_code' => 'ACCT']);
        $accountRosterIds = collect($accountResponse->json('data.staff_roster'))->pluck('id')->all();
        $this->assertNotContains($valuationStaff->id, $accountRosterIds);
        $this->assertNotContains($enforcementStaff->id, $accountRosterIds);
        $this->assertArrayNotHasKey('teams', $accountResponse->json('data'));

        Sanctum::actingAs($valuationManager);
        $valuationResponse = $this->getJson('/api/v1/enforcement/organization')->assertOk();
        $valuationResponse->assertJsonPath('data.roster_only', true);
        $valuationResponse->assertJsonFragment(['id' => $valuationStaff->id, 'section_code' => 'VAL']);
        $valuationRosterIds = collect($valuationResponse->json('data.staff_roster'))->pluck('id')->all();
        $this->assertNotContains($accountStaff->id, $valuationRosterIds);
        $this->assertNotContains($enforcementStaff->id, $valuationRosterIds);
        $this->assertArrayNotHasKey('teams', $valuationResponse->json('data'));
    }

    public function test_commissioner_and_system_administrator_rosters_include_all_operational_sections(): void
    {
        $accountStaff = $this->localRoleUser('org.department.account.staff@test.lra', 'Account & Records Officer', 'ACCT');
        $valuationStaff = $this->localRoleUser('org.department.valuation.staff@test.lra', 'Valuation Officer', 'VAL');
        $enforcementStaff = $this->localRoleUser('org.department.enforcement.staff@test.lra', 'Enforcement Officer', 'ENF');
        $systemAdministrator = $this->localRoleUser(
            'org.department.admin@test.lra',
            'System Administrator',
            'SYS',
        );

        foreach ([$this->commissioner(), $systemAdministrator] as $viewer) {
            Sanctum::actingAs($viewer);
            $response = $this->getJson('/api/v1/enforcement/organization')->assertOk();
            $response->assertJsonFragment(['id' => $accountStaff->id, 'section_code' => 'ACCT']);
            $response->assertJsonFragment(['id' => $valuationStaff->id, 'section_code' => 'VAL']);
            $response->assertJsonFragment(['id' => $enforcementStaff->id, 'section_code' => 'ENF']);
        }
    }

    public function test_section_changes_in_staff_are_reflected_without_changing_enforcement_membership_history(): void
    {
        $staff = $this->localRoleUser('org.section.change.staff@test.lra', 'Enforcement Officer', 'ENF');
        $manager = $this->manager();
        $supervisor = $this->supervisor();
        $district = EnforcementDistrict::create([
            'name' => 'Section Change History District',
            'created_by' => $manager->id,
        ]);
        $team = EnforcementTeam::create([
            'name' => 'Section Change History Team',
            'manager_id' => $manager->id,
            'supervisor_id' => $supervisor->id,
        ]);
        $team->districts()->attach($district->id);
        $membership = EnforcementTeamMembership::create([
            'team_id' => $team->id,
            'officer_id' => $staff->id,
            'supervisor_id' => $supervisor->id,
            'primary_district_id' => $district->id,
            'assigned_by' => $manager->id,
            'started_at' => now()->subDay(),
        ]);
        $userCount = User::where('email', $staff->email)->count();
        $accountSectionId = Section::where('code', 'ACCT')->value('id');
        $accountOfficerRoleId = Role::where('name', 'Account & Records Officer')->value('id');
        $systemAdministrator = $this->localRoleUser(
            'org.section.change.admin@test.lra',
            'System Administrator',
            'SYS',
        );

        Sanctum::actingAs($systemAdministrator);
        $this->putJson("/api/v1/users/{$staff->id}", [
            'section_id' => $accountSectionId,
            'role_id' => $accountOfficerRoleId,
        ])->assertOk()->assertJsonPath('data.section_id', $accountSectionId);

        Sanctum::actingAs($this->localRoleUser('org.section.change.account.manager@test.lra', 'Account Manager', 'ACCT'));
        $response = $this->getJson('/api/v1/enforcement/organization')->assertOk();
        $response->assertJsonFragment(['id' => $staff->id, 'section_code' => 'ACCT']);
        $this->assertSame($userCount, User::where('email', $staff->email)->count());
        $this->assertDatabaseHas('enforcement_team_memberships', [
            'id' => $membership->id,
            'officer_id' => $staff->id,
            'team_id' => $team->id,
            'ended_at' => null,
        ]);
    }

    public function test_section_managers_cannot_submit_or_review_enforcement_organization_changes(): void
    {
        $accountManager = $this->localRoleUser('org.read.only.account.manager@test.lra', 'Account Manager', 'ACCT');
        $accountManager->syncPermissionOverrides([
            'enforcement.org.manage' => true,
            'enforcement.org.review' => true,
        ]);
        $recommendation = EnforcementOrgRecommendation::create([
            'change_type' => 'create_region',
            'payload' => ['name' => 'Pending restricted region'],
            'submitted_by' => $this->manager()->id,
            'status' => 'pending',
            'submitted_at' => now(),
        ]);

        Sanctum::actingAs($accountManager);
        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'create_district',
            'name' => 'Account Manager Unauthorized District',
        ])->assertForbidden();
        $this->postJson("/api/v1/enforcement/organization/recommendations/{$recommendation->id}/approve")
            ->assertForbidden();
        $this->postJson("/api/v1/enforcement/organization/recommendations/{$recommendation->id}/reject", [
            'notes' => 'Not authorized.',
        ])->assertForbidden();

        $this->assertDatabaseHas('enforcement_org_recommendations', [
            'id' => $recommendation->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseMissing('enforcement_districts', [
            'name' => 'Account Manager Unauthorized District',
        ]);
    }

    public function test_supervisor_organization_view_only_returns_their_assigned_regions_teams_and_staff(): void
    {
        $supervisor = $this->supervisor();
        $otherSupervisor = $this->localRoleUser('org.other.region.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $otherSupervisor->update(['full_name' => 'Other Regional Supervisor']);
        $manager = $this->manager();

        $region = EnforcementTaxRegion::create([
            'name' => 'Supervisor Scoped Region',
            'code' => 'SUPERVISOR-SCOPED',
            'classification' => 'Urban',
            'created_by' => $manager->id,
        ]);
        $otherRegion = EnforcementTaxRegion::create([
            'name' => 'Other Supervisor Region',
            'code' => 'OTHER-SUPERVISOR-REGION',
            'classification' => 'Rural',
            'created_by' => $manager->id,
        ]);
        EnforcementRegionSupervisor::create([
            'region_id' => $region->id,
            'supervisor_id' => $supervisor->id,
            'assigned_by' => $manager->id,
            'started_at' => now(),
        ]);
        EnforcementRegionSupervisor::create([
            'region_id' => $region->id,
            'supervisor_id' => $otherSupervisor->id,
            'assigned_by' => $manager->id,
            'started_at' => now(),
        ]);
        EnforcementRegionSupervisor::create([
            'region_id' => $otherRegion->id,
            'supervisor_id' => $otherSupervisor->id,
            'assigned_by' => $manager->id,
            'started_at' => now(),
        ]);

        $district = $this->createRegionOnlyDistrict('Supervisor Scoped District', $region);
        $otherDistrict = $this->createRegionOnlyDistrict('Other Supervisor District', $otherRegion);
        $team = EnforcementTeam::create([
            'name' => 'Supervisor Scoped Team',
            'manager_id' => $manager->id,
            'supervisor_id' => $supervisor->id,
        ]);
        $team->districts()->attach($district->id);
        $otherTeam = EnforcementTeam::create([
            'name' => 'Other Supervisor Team',
            'manager_id' => $manager->id,
            'supervisor_id' => $otherSupervisor->id,
        ]);
        $otherTeam->districts()->attach($otherDistrict->id);

        $officer = $this->localRoleUser('org.scoped.officer@test.lra', 'Enforcement Officer', 'ENF');
        $otherOfficer = $this->localRoleUser('org.other.scoped.officer@test.lra', 'Enforcement Officer', 'ENF');
        $otherOfficer->update(['full_name' => 'Other Region Officer']);
        EnforcementTeamMembership::create([
            'team_id' => $team->id,
            'officer_id' => $officer->id,
            'supervisor_id' => $supervisor->id,
            'primary_district_id' => $district->id,
            'assigned_by' => $manager->id,
            'started_at' => now(),
        ]);
        EnforcementTeamMembership::create([
            'team_id' => $otherTeam->id,
            'officer_id' => $otherOfficer->id,
            'supervisor_id' => $otherSupervisor->id,
            'primary_district_id' => $otherDistrict->id,
            'assigned_by' => $manager->id,
            'started_at' => now(),
        ]);

        Sanctum::actingAs($supervisor);
        $response = $this->getJson('/api/v1/enforcement/organization')->assertOk();
        $response->assertJsonPath('data.regions.0.id', $region->id);
        $response->assertJsonPath('data.region_supervisor_assignments.0.supervisor_id', $supervisor->id);
        $response->assertJsonPath('data.teams.0.id', $team->id);
        $response->assertJsonFragment(['id' => $officer->id, 'full_name' => $officer->full_name]);
        $response->assertJsonFragment(['id' => $officer->id, 'section_code' => 'ENF']);
        $response->assertJsonMissing(['id' => $otherSupervisor->id, 'full_name' => $otherSupervisor->full_name]);
        $response->assertJsonMissing(['id' => $otherRegion->id]);
        $response->assertJsonMissing(['id' => $otherTeam->id]);
        $response->assertJsonMissing(['id' => $otherOfficer->id, 'full_name' => $otherOfficer->full_name]);
        $staffRosterIds = collect($response->json('data.staff_roster'))->pluck('id')->all();
        $this->assertNotContains($otherOfficer->id, $staffRosterIds);
    }

    public function test_routine_region_and_district_setup_does_not_require_commissioner_approval(): void
    {
        $regionRecommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_region',
            'name' => 'Rural North Region',
            'code' => 'RURAL-NORTH',
            'classification' => 'Rural',
            'description' => 'Test region description',
        ]);
        $this->assertSame('approved', $regionRecommendation->status);
        $region = EnforcementTaxRegion::where('code', 'RURAL-NORTH')->firstOrFail();
        $this->assertSame('Rural', $region->classification);

        $districtRecommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_district',
            'name' => 'North Example District',
        ]);
        $this->assertSame('approved', $districtRecommendation->status);
        $district = EnforcementDistrict::where('name', 'North Example District')->firstOrFail();
        $this->assertNull($district->region_id, 'district geography remains unconfigured until explicitly assigned');

        $assignment = $this->recommend($this->manager(), [
            'change_type' => 'assign_districts_to_region',
            'region_id' => $region->id,
            'district_ids' => [$district->id],
        ]);
        $this->assertSame('approved', $assignment->status);

        $this->assertSame($region->id, $district->fresh()->region_id);
        $this->assertDatabaseHas('enforcement_district_region_history', [
            'district_id' => $district->id,
            'region_id' => $region->id,
            'ended_at' => null,
        ]);
    }

    public function test_legacy_region_only_records_remain_unmapped_and_preserve_team_memberships(): void
    {
        $region = $this->createRegion('Legacy Preservation Region');
        $district = $this->createRegionOnlyDistrict('Legacy Pending District', $region);
        $manager = $this->manager();
        $team = EnforcementTeam::create([
            'name' => 'Legacy Pending Team',
            'manager_id' => $manager->id,
            'supervisor_id' => $region->supervisor_id,
            'is_active' => false,
        ]);
        $team->districts()->attach($district->id);
        $officer = $this->officer();
        $membership = EnforcementTeamMembership::create([
            'team_id' => $team->id,
            'officer_id' => $officer->id,
            'supervisor_id' => $region->supervisor_id,
            'primary_district_id' => $district->id,
            'assigned_by' => $manager->id,
            'started_at' => now()->subDay(),
        ]);

        $this->assertSame($region->id, $district->fresh()->region_id);
        $this->assertNull($district->fresh()->county_id);
        $this->assertSame('mapping_pending', $district->fresh()->county_mapping_status);
        $this->assertSame('mapping_pending', $team->fresh()->county_review_status);
        $this->assertFalse($team->fresh()->is_active);
        $this->assertSame([$district->id], $team->fresh()->districts()->pluck('enforcement_districts.id')->all());
        $this->assertDatabaseHas('enforcement_team_memberships', ['id' => $membership->id, 'team_id' => $team->id]);
        $this->assertDatabaseMissing('enforcement_counties', ['region_id' => $region->id]);
    }

    public function test_county_mapping_is_routine_geographical_setup_and_records_history(): void
    {
        $region = $this->createRegion('County Mapping Region');
        $otherRegion = $this->createRegion('County Mapping Other Region');
        $district = $this->createRegionOnlyDistrict('County Mapping District', $region);
        $county = $this->createCounty($region, 'Verified County');
        $wrongCounty = $this->createCounty($otherRegion, 'Wrong Region County');

        Sanctum::actingAs($this->manager());
        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'map_district_to_county',
            'district_id' => $district->id,
            'county_id' => $wrongCounty->id,
            'reason' => 'Must not cross the District’s Region.',
        ])->assertStatus(422);

        $mapping = $this->recommend($this->manager(), [
            'change_type' => 'map_district_to_county',
            'district_id' => $district->id,
            'county_id' => $county->id,
            'reason' => 'Verified against the authoritative geographic source.',
        ]);
        $this->assertSame($region->id, $district->fresh()->region_id);
        $this->assertSame($county->id, $district->fresh()->county_id);
        $this->assertSame('approved', $mapping->status);
        $this->assertSame('verified', $district->fresh()->county_mapping_status);
        $this->assertSame($region->id, $district->fresh()->region_id);
        $this->assertDatabaseHas('enforcement_district_county_history', [
            'district_id' => $district->id,
            'region_id' => $region->id,
            'previous_county_id' => null,
            'county_id' => $county->id,
            'submitted_by' => $this->manager()->id,
            'decided_by' => $this->manager()->id,
            'status' => 'approved',
        ]);
    }

    public function test_existing_team_requires_explicit_county_review_and_cross_county_assignments_remain_intact(): void
    {
        $region = $this->createRegion('Team County Review Region');
        $firstDistrict = $this->createRegionOnlyDistrict('Team County First District', $region);
        $secondDistrict = $this->createRegionOnlyDistrict('Team County Second District', $region);
        $team = EnforcementTeam::create([
            'name' => 'Legacy County Review Team',
            'manager_id' => $this->manager()->id,
            'supervisor_id' => $region->supervisor_id,
            'is_active' => true,
        ]);
        $team->districts()->attach([$firstDistrict->id, $secondDistrict->id]);
        $firstCounty = $this->createCounty($region, 'County One');
        $secondCounty = $this->createCounty($region, 'County Two');

        $firstMapping = $this->recommend($this->manager(), [
            'change_type' => 'map_district_to_county',
            'district_id' => $firstDistrict->id,
            'county_id' => $firstCounty->id,
            'reason' => 'Verified mapping one.',
        ]);
        $this->assertSame('approved', $firstMapping->status);
        $this->assertSame('mapping_pending', $team->fresh()->county_review_status);

        $secondMapping = $this->recommend($this->manager(), [
            'change_type' => 'map_district_to_county',
            'district_id' => $secondDistrict->id,
            'county_id' => $firstCounty->id,
            'reason' => 'Verified mapping two.',
        ]);
        $this->assertSame('approved', $secondMapping->status);
        $this->assertSame('ready_for_review', $team->fresh()->county_review_status);
        $verify = $this->recommend($this->manager(), [
            'change_type' => 'verify_team_county',
            'team_id' => $team->id,
            'reason' => 'Confirming all assigned Districts are within County One.',
        ]);
        $this->assertSame('approved', $verify->status);
        $this->assertSame('county_verified', $team->fresh()->county_review_status);

        $move = $this->recommend($this->manager(), [
            'change_type' => 'map_district_to_county',
            'district_id' => $secondDistrict->id,
            'county_id' => $secondCounty->id,
            'reason' => 'Correcting the verified source mapping.',
        ]);
        $this->assertSame('approved', $move->status);
        $this->assertSame('cross_county_resolution_required', $team->fresh()->county_review_status);
        $this->assertSame(
            [$firstDistrict->id, $secondDistrict->id],
            $team->fresh()->districts()->orderBy('enforcement_districts.id')->pluck('enforcement_districts.id')->all()
        );
        $this->assertTrue($team->fresh()->is_active);
    }

    public function test_one_regional_supervisor_can_cover_multiple_regions(): void
    {
        $supervisor = $this->supervisor();
        $firstRegion = $this->createRegion('Shared Supervisor Region One', $supervisor);
        $secondRegion = $this->createRegion('Shared Supervisor Region Two', $supervisor);

        $this->assertSame($supervisor->id, $firstRegion->fresh()->supervisor_id);
        $this->assertSame($supervisor->id, $secondRegion->fresh()->supervisor_id);
        $this->assertDatabaseHas('enforcement_region_supervisors', [
            'region_id' => $firstRegion->id,
            'supervisor_id' => $supervisor->id,
            'ended_at' => null,
        ]);
        $this->assertDatabaseHas('enforcement_region_supervisors', [
            'region_id' => $secondRegion->id,
            'supervisor_id' => $supervisor->id,
            'ended_at' => null,
        ]);
    }

    public function test_officer_can_be_reassigned_across_regions_without_changing_tasks(): void
    {
        $sourceDistrict = $this->createDistrict('Reassign Source District');
        $sourceTeam = $this->createTeam($sourceDistrict, 'Reassignment Source Team');
        $officer = User::where('email', "org.team.lead.{$sourceDistrict->id}@test.lra")->firstOrFail();
        $sourceMembership = $officer->enforcementTeamMemberships()->whereNull('ended_at')->firstOrFail();
        $destinationSupervisor = $this->localRoleUser('org.reassignment.destination.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $destinationDistrict = $this->createDistrict('Reassign Destination District', null, $destinationSupervisor);
        $destinationTeam = $this->createTeam($destinationDistrict, 'Reassignment Destination Team');
        $task = Task::create([
            'task_reference' => 'COUNTY-REASSIGNMENT-TASK',
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => 999999,
            'assigned_to' => $officer->id,
            'status' => 'In Progress',
        ]);

        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'reassign_officer',
            'team_id' => $destinationTeam->id,
            'officer_id' => $officer->id,
            'primary_district_id' => $destinationDistrict->id,
            'is_team_lead' => false,
            'effective_date' => now()->toDateString(),
            'reason' => 'Approved cross-region staffing reassignment.',
        ]);

        $this->assertSame('pending', $recommendation->status);
        $this->assertNull($sourceMembership->fresh()->ended_at);
        $this->approve($recommendation);
        $this->assertNotNull($sourceMembership->fresh()->ended_at);
        $newMembership = EnforcementTeamMembership::query()
            ->where('officer_id', $officer->id)
            ->where('team_id', $destinationTeam->id)
            ->whereNull('ended_at')
            ->sole();
        $this->assertSame($destinationDistrict->id, (int) $newMembership->primary_district_id);
        $this->assertSame($this->manager()->id, (int) $newMembership->initiated_by);
        $this->assertSame($this->commissioner()->id, (int) $newMembership->approved_by);
        $this->assertSame('Approved cross-region staffing reassignment.', $newMembership->assignment_reason);
        $this->assertSame(now()->toDateString(), $newMembership->effective_at->toDateString());
        $this->assertSame($officer->id, $task->fresh()->assigned_to);
        $this->assertSame('In Progress', $task->fresh()->status);
        $this->assertSame($sourceTeam->id, (int) $sourceMembership->fresh()->team_id);
    }

    public function test_team_creation_is_immediate_without_members_and_inherits_region_scope(): void
    {
        $firstDistrict = $this->createDistrict('Multi District One');
        $region = EnforcementTaxRegion::findOrFail($firstDistrict->region_id);
        $secondDistrict = $this->createDistrict('Multi District Two', $region);
        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_team',
            'name' => 'Multi District Regional Team',
            'district_ids' => [$firstDistrict->id, $secondDistrict->id],
        ]);

        $this->assertSame($this->supervisor()->id, (int) $recommendation->payload['supervisor_id']);
        $this->assertSame('approved', $recommendation->status);
        $team = EnforcementTeam::where('name', 'Multi District Regional Team')->firstOrFail();

        $this->assertSame($region->supervisor_id, $team->supervisor_id);
        $this->assertSame(2, $team->districts()->count());
    }

    public function test_team_cannot_span_multiple_tax_regions(): void
    {
        $firstDistrict = $this->createDistrict('First Region District');
        $secondDistrict = $this->createDistrict('Second Region District');

        Sanctum::actingAs($this->manager());
        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'create_team',
            'name' => 'Cross Region Team',
            'district_ids' => [$firstDistrict->id, $secondDistrict->id],
        ])->assertStatus(422);
    }

    public function test_team_district_assignments_are_historised_and_preserved_when_a_team_moves(): void
    {
        $district = $this->createDistrict('History Origin District');
        $team = $this->createTeam($district);

        $initial = EnforcementTeamDistrictHistory::query()
            ->where('team_id', $team->id)
            ->whereNull('ended_at')
            ->sole();
        $this->assertSame($district->id, (int) $initial->district_id);
        $this->assertSame($this->manager()->id, (int) $initial->assigned_by);

        $region = EnforcementTaxRegion::findOrFail($district->region_id);
        $destination = $this->createDistrict('History Destination District', $region);
        $expand = $this->recommend($this->manager(), [
            'change_type' => 'update_team',
            'team_id' => $team->id,
            'district_ids' => [$district->id, $destination->id],
            'reason' => 'Move the team to the adjoining district.',
        ]);
        Sanctum::actingAs($this->manager());
        $this->postJson("/api/v1/enforcement/organization/recommendations/{$expand->id}/approve")
            ->assertForbidden();
        $this->approve($expand);

        $lead = User::where('email', "org.team.lead.{$district->id}@test.lra")->firstOrFail();
        $leadAssignment = $this->recommend($this->manager(), [
            'change_type' => 'assign_officer',
            'team_id' => $team->id,
            'officer_id' => $lead->id,
            'primary_district_id' => $destination->id,
            'is_team_lead' => true,
            'reason' => 'Keep the Team Lead assigned to an in-scope District.',
        ]);
        $this->approve($leadAssignment);
        $move = $this->recommend($this->manager(), [
            'change_type' => 'update_team',
            'team_id' => $team->id,
            'district_ids' => [$destination->id],
            'reason' => 'Move the team to the adjoining district.',
        ]);
        $this->approve($move);

        $this->assertSame(
            [$destination->id],
            $team->fresh()->districts()->pluck('enforcement_districts.id')->map(fn ($id) => (int) $id)->all()
        );
        $this->assertNotNull($initial->fresh()->ended_at);
        $this->assertSame($this->commissioner()->id, (int) $initial->fresh()->ended_by);
        // The ended row keeps the reason it was created with; the move reason is
        // recorded on the new assignment, matching the other organization histories.
        $this->assertNull($initial->fresh()->reason);

        $this->assertDatabaseHas('enforcement_team_district_history', [
            'team_id' => $team->id,
            'district_id' => $destination->id,
            'ended_at' => null,
            'reason' => 'Move the team to the adjoining district.',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => EnforcementTeam::class,
            'auditable_id' => $team->id,
            'action' => 'enforcement.team.updated',
        ]);
    }

    public function test_team_creation_is_immediate_and_membership_uses_separate_actions(): void
    {
        $region = $this->createRegion('Lead Capture Region');
        $district = $this->createDistrict('Lead Capture District', $region);
        $lead = $this->localRoleUser('org.capture.lead@test.lra', 'Enforcement Officer', 'ENF');
        $officer = $this->officer();

        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_team',
            'name' => 'Lead Capture Team',
            'district_ids' => [$district->id],
            'reason' => 'Initial team setup.',
        ]);

        $this->assertSame('approved', $recommendation->status);
        $team = EnforcementTeam::where('name', 'Lead Capture Team')->firstOrFail();
        $this->assertSame($region->supervisor_id, $team->supervisor_id);

        $leadAssignment = $this->recommend($this->manager(), [
            'change_type' => 'assign_officer',
            'team_id' => $team->id,
            'officer_id' => $lead->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => true,
            'reason' => 'Assigning the initial Team Lead.',
        ]);
        $this->assertSame('pending', $leadAssignment->status);
        $this->approve($leadAssignment);
        $leadMembership = EnforcementTeamMembership::query()
            ->where('team_id', $team->id)
            ->where('officer_id', $lead->id)
            ->whereNull('ended_at')
            ->firstOrFail();
        $this->assertTrue($leadMembership->is_team_lead);
        $this->assertSame($district->id, (int) $leadMembership->primary_district_id);
        $this->assertSame($this->commissioner()->id, (int) $leadMembership->assigned_by);

        $memberAssignment = $this->recommend($this->manager(), [
            'change_type' => 'assign_officer',
            'team_id' => $team->id,
            'officer_id' => $officer->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => false,
        ]);
        $this->assertSame('approved', $memberAssignment->status);
        $this->assertDatabaseHas('enforcement_team_memberships', [
            'team_id' => $team->id,
            'officer_id' => $officer->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => false,
            'ended_at' => null,
        ]);
        $this->assertSame($team->supervisor_id, $lead->fresh()->supervisor_id);
        $this->assertSame($team->supervisor_id, $officer->fresh()->supervisor_id);

        $this->assertDatabaseHas('enforcement_team_district_history', [
            'team_id' => $team->id,
            'district_id' => $district->id,
            'reason' => 'Initial team setup.',
            'ended_at' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => EnforcementTeam::class,
            'auditable_id' => $team->id,
            'action' => 'enforcement.team.created',
        ]);
        // Membership does not assign every bill in the district.
        $this->assertSame(0, PropertyBill::where('assigned_enforcement_officer_id', $lead->id)->count());
    }

    public function test_team_creation_rejects_bundled_member_assignments(): void
    {
        $district = $this->createDistrict('No Lead District');
        Sanctum::actingAs($this->manager());

        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'create_team',
            'name' => 'No Lead Team',
            'district_ids' => [$district->id],
            'members' => [
                ['officer_id' => $this->officer()->id, 'primary_district_id' => $district->id, 'is_team_lead' => false],
            ],
        ])->assertStatus(422);

        $this->assertDatabaseMissing('enforcement_teams', ['name' => 'No Lead Team']);
        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'create_team',
            'name' => 'No Members Team',
            'district_ids' => [$district->id],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseHas('enforcement_teams', ['name' => 'No Members Team']);
    }

    public function test_team_creation_rejects_a_member_already_assigned_to_another_team(): void
    {
        $district = $this->createDistrict('Existing Team District');
        $team = $this->createTeam($district);
        $this->assignOfficer($team, $district);

        $region = EnforcementTaxRegion::findOrFail($district->region_id);
        $destination = $this->createDistrict('New Team District', $region);
        Sanctum::actingAs($this->manager());

        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'create_team',
            'name' => 'Conflicting Team',
            'district_ids' => [$destination->id],
            'members' => [
                ['officer_id' => $this->officer()->id, 'primary_district_id' => $destination->id, 'is_team_lead' => true],
            ],
        ])->assertStatus(422);

        $this->assertDatabaseMissing('enforcement_teams', ['name' => 'Conflicting Team']);
        $this->assertSame(1, EnforcementTeamMembership::query()
            ->where('officer_id', $this->officer()->id)
            ->whereNull('ended_at')
            ->count());
    }

    public function test_reassigning_a_district_updates_supervision_without_erasing_membership_history(): void
    {
        $district = $this->createDistrict('Reassignment Source District');
        $team = $this->createTeam($district);
        $membership = $this->assignOfficer($team, $district);
        $newSupervisor = $this->localRoleUser('org.region.new.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $destinationDistrict = $this->createDistrict('Reassignment Destination District', null, $newSupervisor);
        $destinationRegion = EnforcementTaxRegion::findOrFail($destinationDistrict->region_id);

        $move = $this->recommend($this->manager(), [
            'change_type' => 'assign_districts_to_region',
            'region_id' => $destinationRegion->id,
            'district_ids' => [$district->id],
            'reason' => 'Approved test reassignment',
        ]);
        $this->assertSame('approved', $move->status);

        $this->assertSame($destinationRegion->id, $district->fresh()->region_id);
        $this->assertSame($newSupervisor->id, $team->fresh()->supervisor_id);
        $this->assertNotNull($membership->fresh()->ended_at);
        $this->assertDatabaseHas('enforcement_team_memberships', [
            'team_id' => $team->id,
            'officer_id' => $this->officer()->id,
            'supervisor_id' => $newSupervisor->id,
            'ended_at' => null,
        ]);
        $this->assertDatabaseHas('enforcement_district_region_history', [
            'district_id' => $district->id,
            'region_id' => $destinationRegion->id,
            'ended_at' => null,
        ]);
    }

    public function test_supervisor_can_see_pending_team_updates_within_their_scope(): void
    {
        $district = $this->createDistrict('Pending Team Visibility District');
        $supervisor = $this->supervisor();
        $otherSupervisor = $this->localRoleUser('org.unassigned.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $team = $this->createTeam($district, 'Pending Supervisor Team');
        Sanctum::actingAs($supervisor);
        $recommendation = EnforcementOrgRecommendation::findOrFail($this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'update_team',
            'team_id' => $team->id,
            'name' => 'Pending Supervisor Team Updated',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->json('data.id'));

        $this->getJson('/api/v1/enforcement/organization')
            ->assertOk()
            ->assertJsonFragment(['id' => $recommendation->id, 'status' => 'pending'])
            ->assertJsonFragment(['team_id' => $team->id]);

        Sanctum::actingAs($otherSupervisor);
        $this->getJson('/api/v1/enforcement/organization')
            ->assertOk()
            ->assertJsonPath('data.recommendations', []);

        $this->approveAsManager($recommendation);

        Sanctum::actingAs($supervisor);
        $this->getJson('/api/v1/enforcement/organization')
            ->assertOk()
            ->assertJsonPath('data.teams.0.name', 'Pending Supervisor Team Updated');
    }

    public function test_system_administrator_has_full_team_management_authority(): void
    {
        $administrator = $this->localRoleUser('org.admin@test.lra', 'System Administrator', 'SYS');

        Sanctum::actingAs($administrator);
        $this->getJson('/api/v1/enforcement/organization')
            ->assertOk()
            ->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.can_administer_geography', true)
            ->assertJsonPath('data.can_recommend', false)
            ->assertJsonPath('data.can_review', true)
            ->assertJsonPath('data.can_review_membership', true);
    }

    public function test_system_administrator_can_directly_execute_a_controlled_action_with_audit_record(): void
    {
        $district = $this->createDistrict('Admin Action District');
        $team = $this->createTeam($district, 'Administrator Controlled Action Team');
        $administrator = $this->localRoleUser('org.action.admin@test.lra', 'System Administrator', 'SYS');
        $officer = $this->localRoleUser('org.action.officer@test.lra', 'Enforcement Officer', 'ENF');

        $recommendation = $this->recommend($administrator, [
            'change_type' => 'assign_officer',
            'team_id' => $team->id,
            'officer_id' => $officer->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => true,
            'reason' => 'System Administrator controlled action test.',
        ]);

        $this->assertSame('approved', $recommendation->status);
        $this->assertSame('team_lead_assignment', $recommendation->payload['approval_category']);
        $this->assertDatabaseHas('enforcement_team_memberships', [
            'team_id' => $team->id,
            'officer_id' => $officer->id,
            'is_team_lead' => true,
            'assigned_by' => $administrator->id,
            'approved_by' => $administrator->id,
            'ended_at' => null,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => EnforcementOrgRecommendation::class,
            'auditable_id' => $recommendation->id,
            'action' => 'enforcement.organization.approved',
        ]);
    }

    public function test_assistant_commissioner_cannot_approve_routine_geographical_setup(): void
    {
        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_district',
            'name' => 'Routine Setup No AC District',
        ]);
        $this->assertSame('approved', $recommendation->status);

        Sanctum::actingAs($this->commissioner());
        $this->postJson("/api/v1/enforcement/organization/recommendations/{$recommendation->id}/approve")
            ->assertForbidden();
    }

    public function test_supervisor_can_recommend_membership_changes_only_within_their_scope(): void
    {
        $district = $this->createDistrict('Supervisor Scope District');
        $team = $this->createTeam($district);
        $otherSupervisor = $this->localRoleUser('org.other.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $otherDistrict = $this->createDistrict('Other Supervisor Scope District', null, $otherSupervisor);
        $otherTeamRecommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_team',
            'name' => 'Other Supervisor Team',
            'district_ids' => [$otherDistrict->id],
        ]);
        $this->assertSame('approved', $otherTeamRecommendation->status);
        $otherTeam = EnforcementTeam::where('name', 'Other Supervisor Team')->firstOrFail();

        $membershipPayload = [
            'change_type' => 'assign_officer',
            'team_id' => $team->id,
            'officer_id' => $this->officer()->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => false,
        ];
        Sanctum::actingAs($this->supervisor());
        $recommendation = EnforcementOrgRecommendation::findOrFail($this->postJson('/api/v1/enforcement/organization/recommendations', $membershipPayload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->json('data.id'));

        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            ...$membershipPayload,
            'team_id' => $otherTeam->id,
        ])->assertForbidden();
        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'create_district',
            'name' => 'Supervisor Cannot Create District',
        ])->assertForbidden();

        Sanctum::actingAs($this->supervisor());
        $this->postJson("/api/v1/enforcement/organization/recommendations/{$recommendation->id}/approve")
            ->assertForbidden();
        $this->approveAsManager($recommendation);
        $this->assertDatabaseHas('enforcement_team_memberships', [
            'officer_id' => $this->officer()->id,
            'team_id' => $team->id,
            'ended_at' => null,
        ]);
    }

    public function test_supervisor_can_recommend_a_team_update_within_their_tax_region(): void
    {
        $district = $this->createDistrict('Supervisor Update Origin District');
        $region = EnforcementTaxRegion::findOrFail($district->region_id);
        $team = $this->createTeam($district);
        $destination = $this->createDistrict('Supervisor Update Destination District', $region);

        $recommendation = $this->recommend($this->supervisor(), [
            'change_type' => 'update_team',
            'team_id' => $team->id,
            'name' => 'Renamed By Supervisor Team',
            'district_ids' => [$district->id, $destination->id],
            'reason' => 'Supervisor recommends the adjoining district.',
        ]);

        $this->assertSame('pending', $recommendation->status);
        $this->assertSame('Organization Test Team', $team->fresh()->name);
        $this->assertSame(
            [$district->id],
            $team->fresh()->districts()->pluck('enforcement_districts.id')->map(fn ($id) => (int) $id)->all()
        );

        Sanctum::actingAs($this->manager());
        $this->getJson('/api/v1/enforcement/organization')
            ->assertOk()
            ->assertJsonPath('data.can_review', true)
            ->assertJsonFragment(['id' => $recommendation->id, 'status' => 'pending']);

        Sanctum::actingAs($this->manager());
        $this->postJson("/api/v1/enforcement/organization/recommendations/{$recommendation->id}/approve")
            ->assertForbidden();
        $this->approve($recommendation);

        $this->assertSame('Renamed By Supervisor Team', $team->fresh()->name);
        $this->assertSame(
            [$district->id, $destination->id],
            $team->fresh()->districts()->pluck('enforcement_districts.id')->map(fn ($id) => (int) $id)->all()
        );
        $this->assertDatabaseHas('enforcement_team_district_history', [
            'team_id' => $team->id,
            'district_id' => $destination->id,
            'reason' => 'Supervisor recommends the adjoining district.',
            'ended_at' => null,
        ]);
    }

    public function test_supervisor_cannot_update_a_team_outside_their_tax_region(): void
    {
        $otherSupervisor = $this->localRoleUser('org.tranche2.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');
        $otherDistrict = $this->createDistrict('Tranche Two Other District', null, $otherSupervisor);
        $otherTeamRecommendation = $this->recommend($this->manager(), [
            'change_type' => 'create_team',
            'name' => 'Tranche Two Other Team',
            'district_ids' => [$otherDistrict->id],
        ]);
        $this->assertSame('approved', $otherTeamRecommendation->status);
        $otherTeam = EnforcementTeam::where('name', 'Tranche Two Other Team')->firstOrFail();

        Sanctum::actingAs($this->supervisor());
        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'update_team',
            'team_id' => $otherTeam->id,
            'name' => 'Unauthorized Rename Team',
        ])->assertForbidden();

        $this->assertSame('Tranche Two Other Team', $otherTeam->fresh()->name);
    }

    public function test_supervisor_cannot_move_a_team_into_another_tax_region(): void
    {
        $district = $this->createDistrict('Tranche Two Origin District');
        $team = $this->createTeam($district);
        $otherSupervisor = $this->localRoleUser('org.tranche2.destination@test.lra', 'Enforcement Supervisor', 'ENF');
        $destination = $this->createDistrict('Tranche Two Destination District', null, $otherSupervisor);

        Sanctum::actingAs($this->supervisor());
        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'update_team',
            'team_id' => $team->id,
            'district_ids' => [$destination->id],
            'reason' => 'Attempting an out-of-scope District assignment.',
        ])->assertForbidden();

        $this->assertSame(
            [$district->id],
            $team->fresh()->districts()->pluck('enforcement_districts.id')->map(fn ($id) => (int) $id)->all()
        );
    }

    public function test_supervisor_cannot_create_a_team(): void
    {
        $district = $this->createDistrict('Tranche Two Create District');

        Sanctum::actingAs($this->supervisor());
        $this->postJson('/api/v1/enforcement/organization/recommendations', [
            'change_type' => 'create_team',
            'name' => 'Supervisor Created Team',
            'district_ids' => [$district->id],
        ])->assertForbidden();

        $this->assertDatabaseMissing('enforcement_teams', ['name' => 'Supervisor Created Team']);
    }

    public function test_bill_assignment_is_rejected_without_an_approved_active_membership(): void
    {
        $manager = $this->manager();
        $bill = PropertyBill::create([
            'document_number' => 'ORG-BILL-NO-TEAM',
            'property_id' => 'ORG-PROP-NO-TEAM',
            'taxpayer_name' => 'Unassigned officer taxpayer',
            'tin' => 'ORG-TIN-NO-TEAM',
            'property_address' => 'No team address',
            'recipient_type' => PropertyBill::RECIPIENT_WALK_IN,
            'delivery_status' => 'Logged',
            'case_status' => 'Awaiting Assignment',
            'payment_status' => 'Unpaid',
            'date_logged' => now()->toDateString(),
            'tax_amount' => 100,
            'total_tax_due' => 100,
            'outstanding_balance' => 100,
        ]);
        $task = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => $bill->id,
            'status' => 'Awaiting Assignment',
        ]);

        Sanctum::actingAs($this->supervisor());
        $this->postJson("/api/v1/me/tasks/{$task->id}/assign-walkin", ['officer_id' => $this->officer()->id])
            ->assertStatus(422);

        $this->assertNull($task->fresh()->assigned_to);
        $this->assertNull($bill->fresh()->assigned_enforcement_officer_id);
        $this->assertNull($bill->fresh()->primary_tax_district_id);
    }

    public function test_bill_assignment_captures_primary_district_without_backfilling_or_reallocation(): void
    {
        $firstDistrict = $this->createDistrict('Primary District One');
        $team = $this->createTeam($firstDistrict);
        $this->assignOfficer($team, $firstDistrict);

        $bill = PropertyBill::create([
            'document_number' => 'ORG-BILL-1',
            'property_id' => 'ORG-PROP-1',
            'taxpayer_name' => 'Organization test taxpayer',
            'tin' => 'ORG-TIN-1',
            'property_address' => 'Organization test address',
            'recipient_type' => PropertyBill::RECIPIENT_WALK_IN,
            'delivery_status' => 'Logged',
            'case_status' => 'Awaiting Assignment',
            'payment_status' => 'Unpaid',
            'date_logged' => now()->toDateString(),
            'tax_amount' => 100,
            'total_tax_due' => 100,
            'outstanding_balance' => 100,
        ]);
        $this->assertNull($bill->primary_tax_district_id, 'existing bills are not inferred or backfilled');

        $task = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => $bill->id,
            'status' => 'Awaiting Assignment',
        ]);

        Sanctum::actingAs($this->supervisor());
        $this->postJson("/api/v1/me/tasks/{$task->id}/assign-walkin", ['officer_id' => $this->officer()->id])
            ->assertOk();
        $bill->refresh();
        $this->assertSame($firstDistrict->id, $bill->primary_tax_district_id);

        $secondDistrict = $this->createDistrict(
            'Primary District Two',
            EnforcementTaxRegion::findOrFail($firstDistrict->region_id)
        );
        $teamUpdate = $this->recommend($this->manager(), [
            'change_type' => 'update_team',
            'team_id' => $team->id,
            'district_ids' => [$firstDistrict->id, $secondDistrict->id],
            'reason' => 'Add the adjoining District to the Team.',
        ]);
        $this->approve($teamUpdate);
        $this->assignOfficer($team->fresh(), $secondDistrict);

        $this->assertSame($firstDistrict->id, $bill->fresh()->primary_tax_district_id, 'changing the officer primary district does not reallocate existing bills');
        $this->assertSame(2, EnforcementTeamMembership::where('officer_id', $this->officer()->id)->count());
    }

    public function test_supervisor_cannot_assign_an_officer_outside_their_team_scope(): void
    {
        $district = $this->createDistrict('Manager Scope District');
        $team = $this->createTeam($district);
        $this->assignOfficer($team, $district);
        $bill = PropertyBill::create([
            'document_number' => 'ORG-BILL-SCOPE',
            'property_id' => 'ORG-PROP-SCOPE',
            'taxpayer_name' => 'Manager scope taxpayer',
            'tin' => 'ORG-TIN-SCOPE',
            'property_address' => 'Manager scope address',
            'recipient_type' => PropertyBill::RECIPIENT_WALK_IN,
            'delivery_status' => 'Logged',
            'case_status' => 'Awaiting Assignment',
            'payment_status' => 'Unpaid',
            'date_logged' => now()->toDateString(),
            'tax_amount' => 100,
            'total_tax_due' => 100,
            'outstanding_balance' => 100,
        ]);
        $task = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => $bill->id,
            'status' => 'Awaiting Assignment',
        ]);
        $otherSupervisor = $this->localRoleUser('org.other.supervisor@test.lra', 'Enforcement Supervisor', 'ENF');

        Sanctum::actingAs($otherSupervisor);
        $this->postJson("/api/v1/me/tasks/{$task->id}/assign-walkin", ['officer_id' => $this->officer()->id])
            ->assertForbidden();

        $this->assertNull($bill->fresh()->assigned_enforcement_officer_id);
        $this->assertNull($bill->tasks()->firstOrFail()->assigned_to);
    }

    public function test_organization_review_notifications_reach_the_commissioner_and_the_submitter(): void
    {
        Notification::query()->delete();

        $region = $this->createRegion('Notification Review Region');
        Notification::query()->delete();
        $recommendation = $this->recommend($this->manager(), [
            'change_type' => 'assign_region_supervisor',
            'region_id' => $region->id,
            'supervisor_id' => $this->supervisor()->id,
            'reason' => 'Assigning the regional supervisor for notification coverage.',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->commissioner()->id,
            'type' => Notification::TYPE_ORGANIZATION,
            'title' => 'Enforcement organization change awaiting review',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $this->manager()->id,
            'type' => Notification::TYPE_ORGANIZATION,
        ]);

        $this->approve($recommendation);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->manager()->id,
            'type' => Notification::TYPE_ORGANIZATION,
            'title' => 'Enforcement organization request approved',
        ]);
    }

    public function test_supervisor_team_update_notifies_the_responsible_manager_and_decision_reaches_the_supervisor(): void
    {
        $district = $this->createDistrict('Notification Scope District');
        $team = $this->createTeam($district);
        Notification::query()->delete();

        $recommendation = $this->recommend($this->supervisor(), [
            'change_type' => 'update_team',
            'team_id' => $team->id,
            'name' => 'Notification Renamed Team',
            'district_ids' => [$district->id],
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $team->manager_id,
            'type' => Notification::TYPE_ORGANIZATION,
            'title' => 'Enforcement organization change awaiting review',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $this->commissioner()->id,
            'type' => Notification::TYPE_ORGANIZATION,
        ]);

        $this->approveAsManager($recommendation);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->supervisor()->id,
            'type' => Notification::TYPE_ORGANIZATION,
            'title' => 'Enforcement organization request approved',
        ]);
    }

    public function test_organization_notifications_link_to_the_team_management_workspace(): void
    {
        Notification::query()->delete();
        $region = $this->createRegion('Notification Link Region');
        $this->recommend($this->manager(), [
            'change_type' => 'assign_region_supervisor',
            'region_id' => $region->id,
            'supervisor_id' => $this->supervisor()->id,
            'reason' => 'Assigning the regional supervisor for notification coverage.',
        ]);

        Sanctum::actingAs($this->commissioner());
        $response = $this->getJson('/api/v1/notifications')->assertOk();
        $row = collect($response->json('data.data'))->firstWhere('type', Notification::TYPE_ORGANIZATION);

        $this->assertNotNull($row);
        $this->assertSame('organization', $row['detail']['kind']);
        $this->assertSame('/enforcement?tab=organization', $row['detail']['link']);
    }
}
