<?php

namespace Tests\Feature\Concerns;

use App\Models\EnforcementCounty;
use App\Models\EnforcementDistrict;
use App\Models\EnforcementTaxRegion;
use App\Models\EnforcementTeam;
use App\Models\EnforcementTeamMembership;
use App\Models\Role;
use App\Models\Section;
use App\Models\User;
use App\Services\EnforcementOrganizationService;
use Illuminate\Support\Str;

trait ApprovedEnforcementAssignments
{
    /**
     * Build an eligible field officer through the same organization approval
     * service used by the manager and Commissioner workflows.
     *
     * @return array{0: User, 1: User, 2: EnforcementTeamMembership}
     */
    private function approveEnforcementAssignment(User $officer): array
    {
        $manager = $this->organizationFixtureUser(
            'Enforcement Manager',
            'ENF',
            'test.enforcement.manager@test.lra'
        );
        $supervisor = $this->organizationFixtureUser(
            'Enforcement Supervisor',
            'ENF',
            'enf.supervisor@test.lra'
        );
        $commissioner = User::where('email', 'ac@test.lra')->firstOrFail();
        $organization = app(EnforcementOrganizationService::class);
        $suffix = Str::upper(Str::random(8));

        $regionRecommendation = $organization->submit($manager, [
            'change_type' => 'create_region',
            'name' => "Test Region {$suffix}",
            'code' => "TEST-REGION-{$suffix}",
            'classification' => 'Urban',
        ]);
        $this->assertSame('approved', $regionRecommendation->status);
        $region = EnforcementTaxRegion::where('code', "TEST-REGION-{$suffix}")->firstOrFail();

        $supervisorAssignment = $organization->submit($manager, [
            'change_type' => 'assign_region_supervisor',
            'region_id' => $region->id,
            'supervisor_id' => $supervisor->id,
            'reason' => 'Assign the Supervisor for this isolated test Region.',
        ]);
        $this->assertSame('pending', $supervisorAssignment->status);
        $organization->approve($commissioner, $supervisorAssignment);

        $districtRecommendation = $organization->submit($manager, [
            'change_type' => 'create_district',
            'name' => "Test District {$suffix}",
        ]);
        $this->assertSame('approved', $districtRecommendation->status);
        $district = EnforcementDistrict::where('name', "Test District {$suffix}")->firstOrFail();

        $districtRegionRecommendation = $organization->submit($manager, [
            'change_type' => 'assign_districts_to_region',
            'region_id' => $region->id,
            'district_ids' => [$district->id],
        ]);
        $this->assertSame('approved', $districtRegionRecommendation->status);

        $countyRecommendation = $organization->submit($manager, [
            'change_type' => 'create_county',
            'region_id' => $region->id,
            'name' => "Test County {$suffix}",
        ]);
        $this->assertSame('approved', $countyRecommendation->status);
        $county = EnforcementCounty::where('name', "Test County {$suffix}")->firstOrFail();
        $mappingRecommendation = $organization->submit($manager, [
            'change_type' => 'map_district_to_county',
            'district_id' => $district->id,
            'county_id' => $county->id,
            'reason' => 'Verify the test District County mapping.',
        ]);
        $this->assertSame('approved', $mappingRecommendation->status);

        $teamLead = $this->organizationFixtureUser(
            'Enforcement Officer',
            'ENF',
            "test.enforcement.teamlead.{$suffix}@test.lra"
        );
        $teamRecommendation = $organization->submit($manager, [
            'change_type' => 'create_team',
            'name' => "Test Team {$suffix}",
            'district_ids' => [$district->id],
        ]);
        $this->assertSame('approved', $teamRecommendation->status);
        $team = EnforcementTeam::where('name', "Test Team {$suffix}")->firstOrFail();

        $teamLeadAssignment = $organization->submit($manager, [
            'change_type' => 'assign_officer',
            'team_id' => $team->id,
            'officer_id' => $teamLead->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => true,
            'reason' => 'Assign an approved Team Lead for this test Team.',
        ]);
        $this->assertSame('pending', $teamLeadAssignment->status);
        $organization->approve($commissioner, $teamLeadAssignment);

        $membershipRecommendation = $organization->submit($manager, [
            'change_type' => 'assign_officer',
            'team_id' => $team->id,
            'officer_id' => $officer->id,
            'primary_district_id' => $district->id,
            'is_team_lead' => false,
        ]);

        $this->assertSame('approved', $membershipRecommendation->status);

        return [
            $manager,
            $supervisor,
            EnforcementTeamMembership::query()
                ->where('officer_id', $officer->id)
                ->whereNull('ended_at')
                ->firstOrFail(),
        ];
    }

    private function organizationFixtureUser(string $roleName, string $sectionCode, string $email): User
    {
        return User::updateOrCreate(
            ['email' => $email],
            [
                'staff_id' => 'TST'.Str::upper(Str::random(7)),
                'full_name' => "Test {$roleName}",
                'password' => bcrypt('officer123'),
                'role_id' => Role::where('name', $roleName)->value('id'),
                'section_id' => Section::where('code', $sectionCode)->value('id'),
                'is_active' => true,
                'must_reset_password' => false,
            ]
        );
    }
}
