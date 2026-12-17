<?php

namespace App\Console\Commands;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Section;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GrantStaffPasswordResetPermissionCommand extends Command
{
    protected $signature = 'retd:grant-staff-password-reset {--dry-run : Report the change without writing to the database}';

    protected $description = 'Restrict administrative password resets to System Administrator';

    public function handle(): int
    {
        $definition = collect(config('permissions', []))
            ->firstWhere('name', 'staff.force_password_reset');

        if (! $definition) {
            $this->error('staff.force_password_reset is missing from the permission catalog.');

            return self::FAILURE;
        }

        $systemSection = Section::query()->where('code', 'SYS')->first();
        $accountSection = Section::query()->where('code', 'ACCT')->first();
        $systemAdministrator = Role::query()->where('name', Role::SYSTEM_ADMIN)->first();
        $accountManager = Role::query()->where('name', 'Account Manager')->first();

        if (! $systemSection || ! $systemAdministrator
            || ! $systemAdministrator->is_active
            || ! $systemAdministrator->is_system_role
            || $systemAdministrator->default_scope !== User::SCOPE_SYSTEM
            || (int) $systemAdministrator->section_id !== (int) $systemSection->id) {
            $this->error('The canonical System Administrator role is missing or conflicts with the expected SYS system role.');

            return self::FAILURE;
        }

        if (! $accountSection || ! $accountManager
            || ! $accountManager->is_active
            || $accountManager->is_system_role
            || $accountManager->isSystemAdministrator()
            || (int) $accountManager->section_id !== (int) $accountSection->id) {
            $this->error('The active Account Manager role is missing or conflicts with the expected ACCT role.');

            return self::FAILURE;
        }

        $permission = Permission::query()->where('name', $definition['name'])->first();
        if ($permission && (
            $permission->module !== $definition['module']
            || $permission->action !== $definition['action']
            || $permission->description !== $definition['description']
        )) {
            $this->error('The existing staff.force_password_reset permission conflicts with the permission catalog.');

            return self::FAILURE;
        }

        $adminHasPermission = $permission
            && $systemAdministrator->permissions()->whereKey($permission->id)->exists();
        $managerHasPermission = $permission
            && $accountManager->permissions()->whereKey($permission->id)->exists();

        if ($this->option('dry-run')) {
            $this->info($adminHasPermission && ! $managerHasPermission
                ? 'No change required; only System Administrator has staff.force_password_reset.'
                : 'Would grant staff.force_password_reset to System Administrator and remove it from Account Manager.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($definition, $systemAdministrator, $accountManager): void {
            $permission = Permission::query()->firstOrCreate(
                ['name' => $definition['name']],
                [
                    'module' => $definition['module'],
                    'action' => $definition['action'],
                    'description' => $definition['description'],
                ],
            );

            $systemAdministrator->permissions()->syncWithoutDetaching([$permission->id]);
            $accountManager->permissions()->detach($permission->id);
        });

        $this->info('staff.force_password_reset is restricted to System Administrator.');

        return self::SUCCESS;
    }
}
