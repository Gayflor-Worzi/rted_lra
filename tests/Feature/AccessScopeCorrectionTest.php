<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\PropertyDiscovery;
use App\Models\Role;
use App\Models\StaffTarget;
use App\Models\User;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\LocalDemoUsers;
use Tests\Feature\Concerns\SystemAdministratorFixture;
use Tests\TestCase;

class AccessScopeCorrectionTest extends TestCase
{
    use LocalDemoUsers;
    use RefreshDatabase;
    use SystemAdministratorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function discoveryPayload(string $suffix): array
    {
        return [
            'owner_name' => 'Owner '.$suffix,
            'owner_contact' => '0770-100-110',
            'tin' => 'TIN-'.$suffix,
            'property_address' => 'Address '.$suffix,
            'county' => 'Montserrado',
            'district' => 'Greater Monrovia',
            'property_classification' => 'Residential',
            'property_type' => 'House',
            'discovery_date' => now()->toDateString(),
        ];
    }

    public function test_section_scoped_discovery_detail_list_and_export_exclude_other_sections(): void
    {
        Sanctum::actingAs($this->user('val.officer@test.lra'));
        $discoveryId = $this->postJson('/api/v1/discoveries', $this->discoveryPayload('CROSS-SECTION'))
            ->assertCreated()
            ->json('data.id');
        $discovery = PropertyDiscovery::findOrFail($discoveryId);

        Sanctum::actingAs($this->user('account.manager@test.lra'));
        $this->getJson('/api/v1/discoveries?per_page=200')
            ->assertOk()
            ->assertJsonMissing(['id' => $discovery->id]);
        $this->getJson("/api/v1/discoveries/{$discovery->id}")->assertForbidden();
        $this->get($this->propertyRecordUrl($discovery->id))->assertForbidden();
    }

    public function test_targets_cannot_be_read_or_changed_across_sections_by_changing_ids(): void
    {
        $officer = $this->user('val.officer@test.lra');
        $target = StaffTarget::create([
            'user_id' => $officer->id,
            'section' => 'Valuation',
            'metric' => 'valuations',
            'target_value' => 10,
            'achieved_value' => 0,
            'frequency' => 'Monthly',
            'period' => (string) now()->year,
            'status' => 'Draft',
        ]);

        Sanctum::actingAs($this->user('account.manager@test.lra'));
        $this->getJson("/api/v1/targets?user_id={$officer->id}")
            ->assertOk()
            ->assertJsonPath('data.total', 0);
        $this->putJson("/api/v1/targets/{$target->id}", [
            'user_id' => $officer->id,
            'metric' => 'valuations',
            'target_value' => 20,
            'period' => (string) now()->year,
        ])->assertForbidden();
    }

    public function test_account_manager_can_force_roster_password_change_but_cannot_assign_temporary_passwords(): void
    {
        $manager = $this->user('account.manager@test.lra');
        $manager->role->grant('staff.force_password_reset');
        $staff = $this->user('account.officer@test.lra');
        $originalHash = $staff->password;
        $staff->createToken('existing-staff-session');
        $this->assertSame(1, $staff->tokens()->count());

        Sanctum::actingAs($manager);
        $this->putJson("/api/v1/users/{$staff->id}", [
            'password' => 'NotTheAllowedPath123',
        ])->assertStatus(422);
        $this->assertSame($originalHash, $staff->fresh()->password);

        $this->postJson("/api/v1/users/{$staff->id}/force-password-reset")
            ->assertOk()
            ->assertJsonPath('data.must_reset_password', true)
            ->assertJsonMissingPath('data.temporary_password');
        $this->assertSame($originalHash, $staff->fresh()->password);
        $this->assertTrue($staff->fresh()->must_reset_password);
        $this->assertSame(0, $staff->tokens()->count());

        $this->putJson("/api/v1/users/{$staff->id}", [
            'temporary_password' => 'ManagerCannotSet123!',
        ])->assertForbidden();
        $this->assertSame($originalHash, $staff->fresh()->password);
    }

    public function test_system_administrator_assigns_temporary_password_through_account_edit_and_force_change_flow(): void
    {
        $administrator = $this->systemAdministratorFixture();
        $staff = $this->user('account.officer@test.lra');
        $unrelatedStaff = $this->user('account.manager@test.lra');
        $originalHash = $staff->password;
        $unrelatedHash = $unrelatedStaff->password;
        $staff->createToken('existing-staff-session-one');
        $staff->createToken('existing-staff-session-two');
        $unrelatedStaff->createToken('unrelated-staff-session');

        Sanctum::actingAs($administrator);
        $this->putJson("/api/v1/users/{$staff->id}", [
            'full_name' => 'Updated account name',
        ])->assertOk();
        $this->assertSame($originalHash, $staff->fresh()->password);
        $this->assertFalse($staff->fresh()->must_reset_password);
        $this->assertSame(2, $staff->tokens()->count());

        $this->putJson("/api/v1/users/{$staff->id}", [
            'password' => 'NotTheAllowedPath123',
        ])->assertStatus(422);
        $this->assertSame($originalHash, $staff->fresh()->password);

        $this->putJson("/api/v1/users/{$staff->id}", [
            'temporary_password' => 'short',
        ])->assertStatus(422);
        $this->assertSame($originalHash, $staff->fresh()->password);
        $this->assertFalse($staff->fresh()->must_reset_password);
        $this->assertSame(2, $staff->tokens()->count());

        $temporaryPassword = 'AdminEntered-Temp123!';
        $response = $this->putJson("/api/v1/users/{$staff->id}", [
            'full_name' => 'Updated account name',
            'temporary_password' => $temporaryPassword,
        ])
            ->assertOk()
            ->assertJsonPath('data.must_reset_password', true)
            ->assertJsonPath('data.id', $staff->id)
            ->assertJsonMissingPath('data.temporary_password');
        $this->assertNotSame($originalHash, $staff->fresh()->password);
        $this->assertTrue(Hash::check($temporaryPassword, $staff->fresh()->password));
        $this->assertTrue($staff->fresh()->must_reset_password);
        $this->assertSame(0, $staff->tokens()->count());
        $this->assertSame($unrelatedHash, $unrelatedStaff->fresh()->password);
        $this->assertSame(1, $unrelatedStaff->tokens()->count());

        $audit = AuditLog::where('action', 'user.temporary_password_assigned')->latest('id')->firstOrFail();
        $this->assertSame($administrator->id, $audit->actor_id);
        $this->assertSame($staff->id, $audit->auditable_id);
        $this->assertSame('temporary_password_assigned', $audit->new_values['outcome']);
        $this->assertArrayNotHasKey('password', $audit->new_values);
        $this->assertArrayNotHasKey('temporary_password', $audit->new_values);
        $this->assertStringNotContainsString($temporaryPassword, $audit->toJson());
        $this->assertStringNotContainsString($staff->fresh()->password, $audit->toJson());

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $staff->email,
            'password' => $temporaryPassword,
        ])->assertOk()
            ->assertJsonPath('data.must_reset', true);
        $this->assertNotEmpty($login->json('data.token'));
        Sanctum::actingAs($staff->fresh());
        $this->getJson('/api/v1/users')->assertForbidden();
        $this->postJson('/api/v1/auth/reset-password', [
            'password' => 'StaffChosenPassword123!',
            'password_confirmation' => 'StaffChosenPassword123!',
        ])->assertOk();
        $this->assertFalse($staff->fresh()->must_reset_password);
        $this->assertTrue(Hash::check('StaffChosenPassword123!', $staff->fresh()->password));
        $this->postJson('/api/v1/auth/login', [
            'email' => $staff->email,
            'password' => 'StaffChosenPassword123!',
        ])->assertOk()->assertJsonPath('data.must_reset', false);
    }

    public function test_system_administrator_cannot_assign_temporary_password_to_their_own_account(): void
    {
        $administrator = $this->systemAdministratorFixture();
        $originalHash = $administrator->password;
        Sanctum::actingAs($administrator);

        $this->putJson("/api/v1/users/{$administrator->id}", [
            'temporary_password' => 'AdminCannotResetSelf123!',
        ])->assertForbidden();

        $this->assertSame($originalHash, $administrator->fresh()->password);
        $this->assertFalse($administrator->fresh()->must_reset_password);
        $this->assertSame(0, AuditLog::where('action', 'user.temporary_password_assigned')->count());
    }

    public function test_configuration_seeder_preserves_a_legacy_account_manager_reset_grant(): void
    {
        $managerRole = $this->user('account.manager@test.lra')->role;
        $managerRole->grant('staff.force_password_reset');

        $this->seed(ConfigurationSeeder::class);

        $this->assertTrue($managerRole->fresh()->permissions()->where('name', 'staff.force_password_reset')->exists());
    }

    public function test_roles_without_staff_edit_cannot_force_roster_password_changes(): void
    {
        $staff = $this->user('account.officer@test.lra');
        $unauthorizedRoles = Role::query()
            ->where('name', '!=', Role::SYSTEM_ADMIN)
            ->whereDoesntHave('permissions', fn ($query) => $query->where('name', 'staff.edit'))
            ->orderBy('name')
            ->get();

        $this->assertNotEmpty($unauthorizedRoles);
        foreach ($unauthorizedRoles as $index => $role) {
            $actor = User::create([
                'staff_id' => 'RESET-UNAUTH-'.$index,
                'full_name' => $role->name.' Test User',
                'email' => 'reset-unauthorized-'.$index.'@test.lra',
                'password' => 'AValidTestPassword123!',
                'role_id' => $role->id,
                'section_id' => $role->section_id,
                'is_active' => true,
                'must_reset_password' => false,
            ]);

            $this->assertFalse($actor->canPermission('staff.edit'), $role->name);
            Sanctum::actingAs($actor);
            $this->postJson("/api/v1/users/{$staff->id}/force-password-reset")->assertForbidden();
        }
    }

    public function test_targeted_permission_command_is_idempotent_and_preserves_existing_role_grants(): void
    {
        $managerRole = $this->user('account.manager@test.lra')->role;
        $administratorRole = Role::where('name', Role::SYSTEM_ADMIN)->firstOrFail();
        $permission = Permission::where('name', 'staff.force_password_reset')->firstOrFail();
        $managerRole->revoke($permission);
        $administratorRole->revoke($permission);
        $permission->delete();
        $managerRole->refresh();
        $administratorRole->refresh();
        $existingPermissions = $managerRole->permissions()->pluck('permissions.id')->sort()->values()->all();
        $existingAdministratorPermissions = $administratorRole->permissions()->pluck('permissions.id')->sort()->values()->all();

        $this->artisan('retd:grant-staff-password-reset')->assertExitCode(0);

        $permission = Permission::where('name', 'staff.force_password_reset')->firstOrFail();
        $this->assertSame('staff', $permission->module);
        $this->assertSame('force_password_reset', $permission->action);
        $this->assertFalse($managerRole->fresh()->permissions()->whereKey($permission->id)->exists());
        $this->assertSame($existingPermissions, $managerRole->fresh()->permissions()->pluck('permissions.id')->sort()->values()->all());
        $this->assertTrue($administratorRole->fresh()->permissions()->whereKey($permission->id)->exists());
        $this->assertSame(
            [...$existingAdministratorPermissions, $permission->id],
            $administratorRole->fresh()->permissions()->pluck('permissions.id')->sort()->values()->all(),
        );
        $this->assertSame(
            0,
            Role::query()
                ->whereNotIn('id', [$managerRole->id, $administratorRole->id])
                ->whereHas('permissions', fn ($query) => $query->where('name', 'staff.force_password_reset'))
                ->count(),
        );

        $permissionCount = Permission::count();
        $grantCount = $managerRole->fresh()->permissions()->count();
        $administratorGrantCount = $administratorRole->fresh()->permissions()->count();
        $this->artisan('retd:grant-staff-password-reset')->assertExitCode(0);
        $this->assertSame($permissionCount, Permission::count());
        $this->assertSame($grantCount, $managerRole->fresh()->permissions()->count());
        $this->assertSame($administratorGrantCount, $administratorRole->fresh()->permissions()->count());
    }

    public function test_audit_list_and_export_respect_record_scope_and_redact_credentials(): void
    {
        Sanctum::actingAs($this->user('val.officer@test.lra'));
        $discoveryId = $this->postJson('/api/v1/discoveries', $this->discoveryPayload('AUDIT-SCOPE'))
            ->assertCreated()
            ->json('data.id');

        $visibleStaffId = $this->user('account.officer@test.lra')->id;
        AuditLog::create([
            'actor_id' => $visibleStaffId,
            'action' => 'Visible staff audit',
            'auditable_type' => User::class,
            'auditable_id' => $visibleStaffId,
            'new_values' => ['password' => 'must-not-leak', 'full_name' => 'Safe'],
            'created_at' => now(),
        ]);
        AuditLog::create([
            'actor_id' => $this->user('val.officer@test.lra')->id,
            'action' => 'CROSS_SECTION_AUDIT_SHOULD_NOT_APPEAR',
            'auditable_type' => PropertyDiscovery::class,
            'auditable_id' => $discoveryId,
            'new_values' => ['full_name' => 'Hidden'],
            'created_at' => now()->addSecond(),
        ]);

        $manager = $this->user('account.manager@test.lra');
        $manager->role->grant('audit.export');
        Sanctum::actingAs($manager);

        $response = $this->getJson('/api/v1/audit-logs')->assertOk();
        $this->assertStringNotContainsString('CROSS_SECTION_AUDIT_SHOULD_NOT_APPEAR', $response->getContent());
        $this->assertStringNotContainsString('must-not-leak', $response->getContent());
        $this->assertStringContainsString('Visible staff audit', $response->getContent());

        $export = $this->get('/api/v1/audit-logs/export')->assertOk()->getContent();
        $this->assertStringNotContainsString('CROSS_SECTION_AUDIT_SHOULD_NOT_APPEAR', $export);
    }

    private function propertyRecordUrl(int $id): string
    {
        return "/api/v1/property-record/discovery/{$id}/pdf";
    }
}
