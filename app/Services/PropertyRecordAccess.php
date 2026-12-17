<?php

namespace App\Services;

use App\Models\PropertyDiscovery;
use App\Models\User;
use App\Models\Valuation;
use Illuminate\Database\Eloquent\Builder;

/**
 * Single authority on "may this user see this property record".
 *
 * The Property View and the Property Record export must never disagree about who
 * may see a record. Left as two private controller methods, they drift: the
 * supervisor scope change (own → team_view) had to be applied twice by hand, and
 * a third copy inside the export endpoint would have been a third chance to forget.
 * So the rules live here once, and every caller — the discovery screen, the
 * valuation screen and the exporter — asks this object.
 *
 * Note the deliberate split between *seeing* a record and *changing* it. A
 * supervisor may see everything their staff are working on, which is what these
 * methods grant, but visibility never confers write authority; that is enforced
 * separately by the write guards on the mutating endpoints.
 */
class PropertyRecordAccess
{
    /**
     * May the user open this discovery in the Property View?
     *
     * Mirrors the rule the discovery screen has always used, with one correction:
     * SCOPE_TEAM_VIEW is treated as a team scope here, matching the valuation
     * side. Today every supervisory role also holds discovery.review and so
     * already passes on the permission branch, so this is a no-op for the seeded
     * roles — it exists so that a future view-only supervisor role cannot end up
     * able to see valuations for their staff but not the discoveries behind them.
     */
    public function canViewDiscovery(PropertyDiscovery $discovery, User $user): bool
    {
        $query = PropertyDiscovery::query()->whereKey($discovery->getKey());
        $this->scopeDiscoveries($query, $user);

        return $query->exists();
    }

    /**
     * Apply the same current organizational visibility used by detail/export
     * checks to list, report, and synchronization queries.
     */
    public function scopeDiscoveries(Builder $query, User $user): void
    {
        $scope = $user->scopeLevel();

        if (in_array($scope, ['system', 'division'], true)) {
            return;
        }

        $staff = User::query();
        if ($scope === 'section') {
            $staff->where('section_id', $user->section_id);
        } elseif (in_array($scope, [User::SCOPE_TEAM, User::SCOPE_TEAM_VIEW], true)) {
            if ($user->role?->name === 'Enforcement Supervisor'
                || app(EnforcementTaskScopeService::class)->isTeamLead($user)) {
                $staff->whereIn('id', app(EnforcementTaskScopeService::class)->memberIdsFor($user));
            } else {
                $staff->where(fn (Builder $team) => $team
                    ->whereKey($user->id)->orWhere('supervisor_id', $user->id));
            }
        } else {
            $staff->whereKey($user->id);
        }

        $query->where(function (Builder $visible) use ($staff, $scope) {
            $visible->whereIn('discovered_by', (clone $staff)->select('id'))
                ->orWhereIn('current_owner_id', (clone $staff)->select('id'))
                ->orWhereHas('valuation', fn (Builder $valuation) => $valuation
                    ->whereIn('valuation_officer_id', (clone $staff)->select('id')));
        });
    }

    /**
     * May the user open this valuation in the Property View?
     *
     * A section-scoped Account & Records user sees the valuations of their own
     * section plus the ones that have progressed far enough to have become an
     * A&R record (approved, sent to account, registered, complete) — an assessment
     * still in progress is another section's work in progress and is not theirs to
     * read.
     */
    public function canViewValuation(Valuation $valuation, User $user): bool
    {
        $scope = $user->scopeLevel();

        if (in_array($scope, ['system', 'division'], true)) {
            return true;
        }

        if ($scope === 'section') {
            $sectionUserIds = User::where('section_id', $user->section_id)->pluck('id')->all();

            if ($user->section?->code === 'ACCT') {
                return in_array($valuation->status, [
                    Valuation::STATUS_AC_APPROVED,
                    Valuation::STATUS_SENT_TO_ACCT,
                    Valuation::STATUS_REGISTERED,
                    Valuation::STATUS_COMPLETED,
                ], true) || in_array($valuation->valuation_officer_id, $sectionUserIds);
            }

            return in_array($valuation->valuation_officer_id, $sectionUserIds);
        }

        if (in_array($scope, [User::SCOPE_TEAM, User::SCOPE_TEAM_VIEW], true)) {
            $staffIds = $user->role?->name === 'Enforcement Supervisor'
                || app(EnforcementTaskScopeService::class)->isTeamLead($user)
                ? app(EnforcementTaskScopeService::class)->memberIdsFor($user)
                : User::where('supervisor_id', $user->id)->pluck('id')->push($user->id)->all();

            return in_array((int) $valuation->valuation_officer_id, $staffIds, true);
        }

        return $valuation->valuation_officer_id == $user->id;
    }

    /**
     * May the user take a copy of a property record out of the system as a
     * printed sheet or a PDF?
     *
     * This is a separate decision from seeing the record. A Property Record
     * carries the property's photographs, TIN, GPS fix and value figures in a form
     * that looks official and travels easily, so it gets its own permission
     * rather than being inherited from whatever let the user open the screen.
     */
    public function canExport(User $user): bool
    {
        return $user->canPermission('property.export');
    }
}
