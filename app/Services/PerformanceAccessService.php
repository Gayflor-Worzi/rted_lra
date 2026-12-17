<?php

namespace App\Services;

use App\Models\Role;
use App\Models\Section;
use App\Models\User;

/**
 * Single resolution point for who may see which part of the Performance area.
 *
 * Staff performance follows the established RBAC permission and data scope.
 * Revenue performance is limited to the two roles explicitly authorized for
 * full organizational revenue reporting.
 */
class PerformanceAccessService
{
    /** Scopes that supervise other staff and therefore read management performance. */
    private const MANAGEMENT_SCOPES = [
        User::SCOPE_DIVISION,
        User::SCOPE_SECTION,
        User::SCOPE_TEAM,
        User::SCOPE_TEAM_VIEW,
    ];

    /**
     * Return the management-performance scope for this user, or null.
     *
     * division → whole department, section → own section, team/team_view →
     * supervised staff. own/system never get management aggregation.
     */
    public function managementScope(User $user): ?string
    {
        if (! $user->canPermission('performance.view')) {
            return null;
        }

        return match ($user->scopeLevel()) {
            User::SCOPE_DIVISION => 'division',
            User::SCOPE_SECTION => 'section',
            User::SCOPE_TEAM, User::SCOPE_TEAM_VIEW => 'supervisor',
            default => null,
        };
    }

    public function isManagement(User $user): bool
    {
        return $this->managementScope($user) !== null;
    }

    /**
     * Only the Account Manager and System Administrator receive the full
     * division-wide revenue reporting view.
     *
     * @return array{level: string, section_id: int|null}|null
     */
    public function revenueScope(User $user): ?array
    {
        if (! in_array($user->role?->name, ['Account Manager', Role::SYSTEM_ADMIN], true)) {
            return null;
        }

        return ['level' => 'division', 'section_id' => null];
    }

    public function canViewRevenue(User $user): bool
    {
        return $this->revenueScope($user) !== null;
    }

    /**
     * Active operational sections that participate in division reporting.
     *
     * @return array<int, Section>
     */
    public function operationalSections(): array
    {
        return Section::query()
            ->where('is_active', true)
            ->whereNotIn('code', ['MGT', 'SYS'])
            ->orderBy('name')
            ->get()
            ->all();
    }

    public function scopeLabel(User $user): string
    {
        return match ($this->managementScope($user)) {
            'section' => Section::query()->whereKey($user->role?->section_id)->value('name')
                ?? Section::query()->whereKey($user->section_id)->value('name')
                ?? 'Assigned section',
            'supervisor' => 'Supervised operational staff',
            'division' => 'All operational sections',
            default => 'No management scope',
        };
    }
}
