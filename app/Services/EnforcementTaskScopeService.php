<?php

namespace App\Services;

use App\Models\EnforcementDistrict;
use App\Models\EnforcementRegionSupervisor;
use App\Models\EnforcementTaxRegion;
use App\Models\EnforcementTeam;
use App\Models\EnforcementTeamMembership;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class EnforcementTaskScopeService
{
    public function isTeamLead(User $user): bool
    {
        if ($user->role?->name !== 'Enforcement Officer' || $user->section?->code !== 'ENF') {
            return false;
        }

        return EnforcementTeamMembership::query()
            ->where('officer_id', $user->id)
            ->where('is_team_lead', true)
            ->whereNull('ended_at')
            ->exists();
    }

    /** @return int[] Staff ids within the actor's current team/supervisory scope. */
    public function memberIdsFor(User $user): array
    {
        if ($user->role?->name === 'Enforcement Supervisor') {
            return collect([$user->id, ...$this->supervisedMemberIds($user, $this->supervisedTeamIds($user))])
                ->map(fn ($id) => (int) $id)->unique()->values()->all();
        }

        if ($this->isTeamLead($user)) {
            $teamIds = EnforcementTeamMembership::query()
                ->where('officer_id', $user->id)
                ->where('is_team_lead', true)
                ->whereNull('ended_at')
                ->pluck('team_id');

            return EnforcementTeamMembership::query()
                ->whereIn('team_id', $teamIds)
                ->whereNull('ended_at')
                ->whereHas('officer', fn (Builder $officer) => $officer
                    ->where('is_active', true)
                    ->whereHas('role', fn (Builder $role) => $role->where('name', 'Enforcement Officer'))
                    ->whereHas('section', fn (Builder $section) => $section->where('code', 'ENF')))
                ->pluck('officer_id')
                ->map(fn ($id) => (int) $id)
                ->push((int) $user->id)
                ->unique()
                ->values()
                ->all();
        }

        if ($user->scopeLevel() === 'section') {
            return User::query()->where('section_id', $user->section_id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        if ($user->scopeLevel() === 'team') {
            return User::query()->where(fn (Builder $query) => $query
                ->whereKey($user->id)->orWhere('supervisor_id', $user->id))
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return [(int) $user->id];
    }

    /** @return int[] Active enforcement teams within the actor's current scope. */
    public function teamIdsFor(User $user): array
    {
        if ($user->role?->name === 'Enforcement Supervisor') {
            return $this->supervisedTeamIds($user);
        }

        if ($this->isTeamLead($user)) {
            return EnforcementTeamMembership::query()
                ->where('officer_id', $user->id)
                ->where('is_team_lead', true)
                ->whereNull('ended_at')
                ->pluck('team_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        return [];
    }

    /**
     * Restrict an Enforcement task query to the actor's current organizational
     * assignments. Global register viewers are handled by their explicit scope
     * or role; section/team scopes never become global through a view parameter.
     */
    public function apply(Builder $query, User $user, bool $includeUnassigned = false): void
    {
        if (in_array($user->scopeLevel(), ['system', 'division'], true)) {
            return;
        }

        if ($user->role?->name === 'Enforcement Supervisor') {
            $teamIds = $this->supervisedTeamIds($user);
            $memberIds = $this->memberIdsFor($user);
            $regionIds = $this->supervisedRegionIds($user);
            $districtIds = EnforcementTeam::query()
                ->whereIn('id', $teamIds)
                ->with('districts:id')
                ->get()
                ->flatMap(fn (EnforcementTeam $team) => $team->districts->pluck('id'))
                ->unique()
                ->values()
                ->all();

            $query->where(function (Builder $scope) use ($memberIds, $includeUnassigned, $regionIds, $districtIds) {
                if ($memberIds !== []) {
                    $scope->whereIn('tasks.assigned_to', $memberIds);
                } else {
                    $scope->whereRaw('1 = 0');
                }

                if ($includeUnassigned) {
                    $scope->orWhere(function (Builder $unassigned) use ($regionIds, $districtIds) {
                        $unassigned->whereNull('tasks.assigned_to')
                            ->whereHas('bill', function (Builder $bill) use ($regionIds, $districtIds) {
                                $bill->where(function (Builder $district) use ($regionIds, $districtIds) {
                                    if ($districtIds !== []) {
                                        $district->whereIn('primary_tax_district_id', $districtIds);
                                    } else {
                                        $district->whereRaw('1 = 0');
                                    }

                                    if ($regionIds !== []) {
                                        $district->orWhereHas('primaryTaxDistrict', fn (Builder $region) => $region->whereIn('region_id', $regionIds));
                                    }
                                });
                            });
                    });
                }
            });

            return;
        }

        if ($this->isTeamLead($user)) {
            $memberIds = $this->memberIdsFor($user);

            $query->whereIn('tasks.assigned_to', $memberIds ?: [$user->id]);

            return;
        }

        if ($user->scopeLevel() === 'section') {
            $query->where(function (Builder $sectionScope) use ($user, $includeUnassigned) {
                $user->applyScope($sectionScope, 'assigned_to');
                if ($includeUnassigned) {
                    $sectionScope->orWhereNull('tasks.assigned_to');
                }
            });

            return;
        }

        $user->applyScope($query, 'assigned_to');
    }

    public function canViewTask(Task $task, User $user): bool
    {
        return Task::query()
            ->whereKey($task->getKey())
            ->where(function (Builder $query) use ($user) {
                $this->apply($query, $user, true);
            })
            ->exists();
    }

    private function supervisedRegionIds(User $user): array
    {
        $assigned = EnforcementRegionSupervisor::query()
            ->where('supervisor_id', $user->id)
            ->whereNull('ended_at')
            ->pluck('region_id')
            ->map(fn ($id) => (int) $id);
        $legacy = EnforcementTaxRegion::query()
            ->where('supervisor_id', $user->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id);

        return $assigned->merge($legacy)->unique()->values()->all();
    }

    private function supervisedTeamIds(User $user): array
    {
        $regionIds = $this->supervisedRegionIds($user);

        return EnforcementTeam::query()
            ->where('supervisor_id', $user->id)
            ->orWhereHas('districts', fn (Builder $district) => $district->whereIn('region_id', $regionIds))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function supervisedMemberIds(User $user, array $teamIds): array
    {
        $members = EnforcementTeamMembership::query()
            ->whereIn('team_id', $teamIds)
            ->whereNull('ended_at')
            ->whereHas('officer', fn (Builder $officer) => $officer
                ->where('is_active', true)
                ->whereHas('role', fn (Builder $role) => $role->where('name', 'Enforcement Officer'))
                ->whereHas('section', fn (Builder $section) => $section->where('code', 'ENF')))
            ->pluck('officer_id')
            ->map(fn ($id) => (int) $id);
        $directReports = User::query()
            ->where('supervisor_id', $user->id)
            ->where('is_active', true)
            ->whereHas('role', fn (Builder $role) => $role->where('name', 'Enforcement Officer'))
            ->whereHas('section', fn (Builder $section) => $section->where('code', 'ENF'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id);

        return $members->merge($directReports)->unique()->values()->all();
    }
}
