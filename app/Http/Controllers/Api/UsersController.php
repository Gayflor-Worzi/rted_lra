<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Services\AssignmentEligibilityService;
use App\Services\AuditService;
use App\Services\EffectivePermissionResolver;
use App\Services\EnforcementOrganizationService;
use App\Services\EnforcementTaskScopeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UsersController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly EffectivePermissionResolver $effectivePermissions,
    ) {}

    public function index(Request $request)
    {
        $viewer = $request->user();
        abort_unless($viewer->canPermission('staff.view'), 403, 'Missing permission: staff.view');

        $pagination = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = User::query()->with(['role', 'section', 'supervisor:id,full_name']);

        if (in_array($viewer->scopeLevel(), ['own', 'team', 'section'], true)) {
            $viewer->applyScope($query, 'id');
        }

        if ($request->query('section') || $request->query('role')) {
            $roleName = $request->query('role');

            $query->when($request->query('section'), fn ($q, $v) => $q->where('section_id', $v))
                ->when($roleName, function ($q, $v) {
                    if (is_numeric($v)) {
                        $q->where('role_id', (int) $v);
                    } else {
                        $q->whereHas('role', fn ($r) => $r->where('name', $v));
                    }
                });
        }

        $canSearchEmail = $viewer->hasAnyPermission(['staff.create', 'staff.edit']);
        $query->when($request->query('q'), fn ($q, $v) => $q->where(function ($b) use ($v, $canSearchEmail) {
            $b->where('full_name', 'like', like_term($v))
                ->orWhere('staff_id', 'like', like_term($v))
                ->when($canSearchEmail, fn ($search) => $search->orWhere('email', 'like', like_term($v)));
        }));

        $rows = $query->orderBy('full_name')->paginate($pagination['per_page'] ?? 25)->withQueryString();
        $rows->getCollection()->transform(fn ($u) => $this->presentForStaffList($u, $viewer));

        return response()->json(['data' => $rows]);
    }

    public function supervisors(Request $request)
    {
        $query = User::query()->with(['role', 'section'])->where('is_active', true);

        if (in_array($request->user()->scopeLevel(), ['own', 'team', 'section'], true)) {
            $request->user()->applyScope($query, 'id');
        }

        $rows = $query->orderBy('full_name')->get([
            'id', 'full_name', 'staff_id', 'role_id', 'section_id',
        ])->map(fn ($u) => [
            'id' => $u->id,
            'full_name' => $u->full_name,
            'staff_id' => $u->staff_id,
            'role' => $u->role?->name,
            'section' => $u->section?->name,
        ]);

        return response()->json(['data' => $rows]);
    }

    /**
     * Active Enforcement Officers for authorized assignment and organization
     * workflows. Regional Supervisors and Team Leads are restricted to their
     * current organizational membership; assignment administrators retain the
     * roster needed to route bills to Enforcement.
     */
    public function enforcementOfficers(Request $request)
    {
        $actor = $request->user();
        $scope = app(EnforcementTaskScopeService::class);
        $query = User::query()->with(['role', 'section'])
            ->where('is_active', true)
            ->whereHas('role', fn ($r) => $r->where('name', 'Enforcement Officer'))
            ->whereHas('section', fn ($section) => $section->where('code', 'ENF'));

        if ($actor->role?->name === 'Enforcement Supervisor' || $scope->isTeamLead($actor)) {
            $query->whereIn('id', $scope->memberIdsFor($actor));
        } elseif ($actor->role?->name === 'Enforcement Officer') {
            $query->whereKey($actor->id);
        } elseif (
            $actor->canPermission('bills.create')
            || $actor->canPermission('bills.assign')
            || ($actor->canPermission('staff.view')
                && in_array($actor->scopeLevel(), ['system', 'division'], true))
            || ($actor->canPermission('staff.view')
                && $actor->scopeLevel() === 'section'
                && $actor->section?->code === 'ENF')
        ) {
            // These permissions/scopes cover the existing cross-section bill
            // routing, enforcement management, and administrative workflows.
        } else {
            abort(403, 'Missing permission to view Enforcement officers.');
        }

        $rows = $query->orderBy('full_name')
            ->get(['id', 'full_name', 'staff_id', 'email', 'role_id', 'section_id', 'is_active']);

        if ($request->boolean('bill_lodging')) {
            abort_unless($actor->canPermission('bills.create'), 403, 'Missing permission: bills.create');
            $eligibleIds = app(EnforcementOrganizationService::class)->eligibleBillDeliveryOfficerIds($rows);

            return response()->json([
                'data' => $rows
                    ->whereIn('id', $eligibleIds)
                    ->map(fn (User $officer) => [
                        'id' => $officer->id,
                        'full_name' => $officer->full_name,
                        'staff_id' => $officer->staff_id,
                    ])
                    ->values(),
            ]);
        }

        $data = $rows->map(fn ($u) => array_filter([
            'id' => $u->id,
            'full_name' => $u->full_name,
            'staff_id' => $u->staff_id,
            'role' => $u->role?->name,
            'section' => $u->section?->name,
            'email' => $request->user()->canPermission('staff.view') ? $u->email : null,
        ]));

        return response()->json(['data' => $data]);
    }

    /**
     * Staff who may actually be assigned a task of the given type.
     *
     * The assignment dropdowns used to be filled from the staff.view-gated
     * /users list, which broke them twice over: a manager-less user such as an
     * Account & Records Officer gets a 403 there, and the payload exposes
     * `role` as a string, so a client filtering on `role.name` silently matched
     * nobody and the picker rendered empty. Eligibility is decided here by the
     * same AssignmentEligibilityService the mutation endpoints enforce, so a
     * person who cannot be assigned is never offered, and the returned role is
     * always a string for display.
     */
    public function assignable(Request $request)
    {
        $data = $request->validate([
            'task_type' => ['required', 'string', Rule::in(AssignmentEligibilityService::assignableTaskTypes())],
        ]);
        $actor = $request->user();
        $hasStaffVisibility = $actor->canPermission('staff.view');
        $hasAssignmentAuthority = $actor->hasAnyPermission([
            'tasks.assign',
            'tasks.reassign',
            'bills.assign',
            'bills.reassign',
            'discovery.assign',
            'discovery.review',
            'valuation.account_review',
            'valuation.review',
            'valuation.approve',
            'me.assign_walkin',
            'me.reassign',
        ]);
        abort_unless($hasStaffVisibility || $hasAssignmentAuthority, 403, 'Missing permission to view assignable staff.');

        $taskType = $data['task_type'];
        $isEnforcementTask = in_array($taskType, [
            Task::TYPE_BILL_DELIVERY,
            Task::TYPE_ENFORCEMENT_VISIT,
            Task::TYPE_PAYMENT_FOLLOWUP,
        ], true);

        $rows = User::query()->with(['role', 'section'])
            ->where('is_active', true)
            ->orderBy('full_name')
            ->when($isEnforcementTask && ($actor->role?->name === 'Enforcement Supervisor'
                || app(EnforcementTaskScopeService::class)->isTeamLead($actor)), fn ($query) => $query
                ->whereIn('id', app(EnforcementTaskScopeService::class)->memberIdsFor($actor)))
            ->when($isEnforcementTask && $actor->role?->name === 'Enforcement Officer'
                && ! app(EnforcementTaskScopeService::class)->isTeamLead($actor), fn ($query) => $query->whereKey($actor->id))
            ->when($isEnforcementTask && ! $actor->canPermission('bills.assign')
                && $actor->role?->name !== 'Enforcement Supervisor'
                && ! app(EnforcementTaskScopeService::class)->isTeamLead($actor)
                && $actor->role?->name !== 'Enforcement Officer'
                && in_array($actor->scopeLevel(), ['own', 'team', 'section'], true), function ($query) use ($actor) {
                    $actor->applyScope($query, 'id');
                })
            ->when(! $isEnforcementTask && in_array($actor->scopeLevel(), ['own', 'team', 'section'], true), function ($query) use ($actor) {
                $actor->applyScope($query, 'id');
            })
            ->get(['id', 'full_name', 'staff_id', 'is_active', 'role_id', 'section_id'])
            ->filter(fn (User $u) => AssignmentEligibilityService::canExecuteTaskType($u, $taskType))
            ->map(fn (User $u) => [
                'id' => $u->id,
                'full_name' => $u->full_name,
                'staff_id' => $u->staff_id,
                'role' => $u->role?->name,
                'section' => $u->section?->name,
            ])
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->canPermission('staff.create'), 403, 'Missing permission: staff.create');
        $data = $request->validate([
            'full_name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:40'],
            'password' => 'required|string|min:8',
            'section_id' => ['required', 'integer', Rule::exists('sections', 'id')],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')],
            'supervisor_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'staff_id' => ['nullable', 'string', 'max:40', Rule::unique('users', 'staff_id')],
        ]);

        $actor = $request->user();
        abort_unless($actor->canPermission('staff.assign_role'), 403, 'Missing permission: staff.assign_role');

        $this->assertAssignmentScope($actor, (int) $data['section_id'], $data['supervisor_id'] ?? null);
        $this->assertCanAssignRole($actor, Role::find($data['role_id']), (int) $data['section_id']);

        $user = User::create(array_merge($data, [
            'is_active' => false,
            'must_reset_password' => true,
        ]));

        $this->audit->record($user, 'user.created', $actor->id, [], [
            'full_name' => $user->full_name,
            'staff_id' => $user->staff_id,
            'section_id' => $user->section_id,
            'role_id' => $user->role_id,
            'role' => Role::find($user->role_id)?->name,
            'supervisor_id' => $user->supervisor_id,
        ]);

        return response()->json([
            'data' => $this->present($user),
            'message' => 'Account created. It is inactive until activated; first login forces a password change.',
        ], 201);
    }

    public function update(Request $request, User $user)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('staff.edit'), 403, 'Missing permission: staff.edit');

        $this->assertTargetInScope($actor, $user);
        abort_if($request->exists('password'), 422, 'Password changes must use the dedicated password-reset action.');

        $setsTemporaryPassword = $request->filled('temporary_password');
        if ($setsTemporaryPassword) {
            abort_unless($actor->isSystemAdministrator(), 403, 'Only the System Administrator can assign a temporary password.');
            abort_if((int) $actor->id === (int) $user->id, 403, 'You cannot assign a temporary password to your own account.');
        }

        $data = $request->validate([
            'full_name' => 'sometimes|string|max:255',
            'section_id' => ['sometimes', 'integer', Rule::exists('sections', 'id')],
            'role_id' => ['sometimes', 'integer', Rule::exists('roles', 'id')],
            'supervisor_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'staff_id' => ['sometimes', 'nullable', 'string', 'max:40', Rule::unique('users', 'staff_id')->ignore($user->id)],
            'temporary_password' => 'sometimes|nullable|string|min:8',
        ]);
        $temporaryPassword = $data['temporary_password'] ?? null;
        unset($data['temporary_password']);

        $sectionId = (int) ($data['section_id'] ?? $user->section_id);
        $supervisorId = array_key_exists('supervisor_id', $data) ? $data['supervisor_id'] : $user->supervisor_id;
        $this->assertAssignmentScope($request->user(), $sectionId, $supervisorId);

        if (isset($data['role_id']) && $data['role_id'] != $user->role_id) {
            abort_unless($request->user()->canPermission('staff.assign_role'), 403, 'Missing permission: staff.assign_role');
            $this->assertCanAssignRole($request->user(), Role::find($data['role_id']), $sectionId);
        }

        $oldRoleId = $user->role_id;
        $oldRole = $user->role?->name;
        $wasResetRequired = $user->must_reset_password;

        DB::transaction(function () use ($actor, $data, $oldRole, $oldRoleId, $request, $setsTemporaryPassword, $temporaryPassword, $user, $wasResetRequired): void {
            if ($setsTemporaryPassword) {
                $data['password'] = Hash::make($temporaryPassword);
                $data['must_reset_password'] = true;
            }

            $user->update($data);

            if ($setsTemporaryPassword) {
                $user->tokens()->delete();
                $this->audit->record($user, 'user.temporary_password_assigned', $actor->id, [
                    'must_reset_password' => $wasResetRequired,
                ], [
                    'must_reset_password' => true,
                    'outcome' => 'temporary_password_assigned',
                ], $request->ip());
            }

            if (isset($data['role_id']) && (int) $data['role_id'] !== (int) $oldRoleId) {
                $this->audit->record($user, 'user.role_changed', $actor->id, [
                    'role_id' => $oldRoleId,
                    'role' => $oldRole,
                ], [
                    'role_id' => (int) $data['role_id'],
                    'role' => Role::find($data['role_id'])?->name,
                ]);
            }
        });

        return response()->json([
            'data' => $this->present($user->fresh(['role', 'section'])),
            'message' => $setsTemporaryPassword
                ? 'Account updated. The temporary password is assigned and must be changed at next login.'
                : 'Account updated.',
        ]);
    }

    public function setActive(Request $request, User $user)
    {
        abort_unless($request->user()->canPermission('staff.activate'), 403, 'Missing permission: staff.activate');

        $this->assertTargetInScope($request->user(), $user);

        $data = $request->validate([
            'is_active' => 'required|boolean',
        ]);

        if ($user->id === $request->user()->id && ! $data['is_active']) {
            return response()->json(['message' => 'You cannot deactivate your own account.'], 422);
        }

        $user->update(['is_active' => $data['is_active']]);

        // Deactivation must take effect immediately: purge live sessions so no
        // previously-issued token can keep using the API (EnsureActiveUser is
        // the belt-and-suspenders guard for anything that slips through).
        if (! $data['is_active']) {
            $user->tokens()->delete();
        }

        $this->audit->record($user, 'user.'.($data['is_active'] ? 'activated' : 'deactivated'), $request->user()->id, [
            'is_active' => ! $data['is_active'],
        ], [
            'is_active' => $data['is_active'],
        ]);

        return response()->json([
            'data' => ['id' => $user->id, 'is_active' => $user->is_active],
            'message' => $data['is_active'] ? 'Account activated.' : 'Account deactivated.',
        ]);
    }

    /**
     * Force the account holder to choose a new password before they can use the
     * system again (first-login reset). Ends existing sessions so the change is
     * effective immediately.
     */
    public function forcePasswordReset(Request $request, User $user)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('staff.edit'), 403, 'Missing permission: staff.edit');
        abort_unless($user->is_active, 422, 'Cannot force a password reset on a deactivated account.');

        $this->audit->record($user, 'user.password_reset_forced', $actor->id, [
            'must_reset_password' => $user->must_reset_password,
        ], [
            'must_reset_password' => true,
        ]);

        $user->update(['must_reset_password' => true]);
        $user->tokens()->delete();

        return response()->json([
            'data' => ['id' => $user->id, 'must_reset_password' => true],
            'message' => "Password reset forced for {$user->full_name}. They must set a new password on their next sign-in.",
        ]);
    }

    /**
     * Effective permission view for a staff member (spec 12): role, section,
     * data scope and the full granular catalogue marked granted/denied.
     */
    public function effectivePermissions(Request $request, User $user)
    {
        $actor = $request->user();
        abort_unless($actor->hasAnyPermission(['staff.view', 'rbac.assign_role_to_user', 'rbac.assign_permissions']), 403, 'Missing permission: staff/view RBAC.');

        if (in_array($actor->scopeLevel(), ['own', 'team', 'section'], true)) {
            $scoped = User::query()->where('id', $user->id);
            $actor->applyScope($scoped, 'id');
            if (! $scoped->exists()) {
                abort(403, 'Staff member outside your data scope.');
            }
        }

        $isAdmin = $user->isSystemAdministrator();
        $canEdit = $actor->hasAnyPermission(['rbac.assign_permissions', 'rbac.assign_role_to_user']);

        $resolved = $this->effectivePermissions->resolve($user);

        return response()->json(['data' => array_merge($resolved, [
            'user' => [
                'id' => $user->id,
                'full_name' => $user->full_name,
                'staff_id' => $user->staff_id,
                'email' => $user->email,
                'is_active' => $user->is_active,
            ],
            'can_edit' => $canEdit && ! $isAdmin,
        ])]);
    }

    /**
     * Replace a user's individual permission overrides (grants/denies on top of
     * their role). Expects a map of permission name => allow (bool).
     */
    public function setPermissions(Request $request, User $user)
    {
        $actor = $request->user();
        abort_unless($actor->isSystemAdministrator() || $actor->hasAnyPermission(['rbac.assign_permissions', 'rbac.assign_role_to_user']), 403, 'Missing permission: rbac.assign_permissions');

        if ($user->isSystemAdministrator()) {
            return response()->json(['message' => 'The System Administrator role has full access and cannot be overridden.'], 422);
        }

        if (in_array($actor->scopeLevel(), ['own', 'team', 'section'], true)) {
            $scoped = User::query()->where('id', $user->id);
            $actor->applyScope($scoped, 'id');
            if (! $scoped->exists()) {
                abort(403, 'Staff member outside your data scope.');
            }
        }

        $data = $request->validate([
            'overrides' => 'array',
            'overrides.*' => 'boolean',
        ]);

        $overrides = $data['overrides'] ?? [];

        $user->syncPermissionOverrides($overrides);

        $this->audit->record($user, 'user.permissions_updated', $actor->id, [], [
            'overrides' => $overrides,
        ]);

        $fresh = $user->fresh(['role', 'permissionOverridesRelation.permission']);

        return response()->json([
            'data' => [
                'id' => $fresh->id,
                'full_name' => $fresh->full_name,
                'role' => $fresh->role?->name,
                'permissions' => $fresh->permissions(),
                'overrides' => $fresh->permissionOverrides(),
            ],
            'message' => $fresh->full_name.' permission overrides updated. They take effect on the next request/refresh.',
        ]);
    }

    /**
     * Guard role assignment: System Administrator may only be granted by another
     * System Administrator; other creators are limited to operational roles.
     */
    /**
     * Staff-management actions (edit/activate) are only valid on staff within
     * the actor's own data scope — a section/team-scoped staff.editor cannot
     * quietly modify accounts outside their authority.
     */
    private function assertTargetInScope(User $actor, User $target): void
    {
        if (in_array($actor->scopeLevel(), ['own', 'team', 'section'], true)) {
            $scoped = User::query()->where('id', $target->id);
            $actor->applyScope($scoped, 'id');
            abort_unless($scoped->exists(), 403, 'Staff member outside your data scope.');
        }
    }

    private function assertCanAssignRole(User $actor, ?Role $role, int $sectionId): void
    {
        abort_unless($role, 422, 'Role not found.');

        if (! $role->is_active) {
            abort(422, 'Role is inactive.');
        }

        if ($actor->isSystemAdministrator()) {
            return;
        }

        if ($role->isSystemAdministrator()) {
            abort(403, 'Only a System Administrator can grant that role.');
        }
        abort_unless((int) $role->section_id === $sectionId, 403, 'Role belongs to a different section.');

        $operational = [
            'Account & Records Officer', 'Account Supervisor', 'Enforcement Officer',
            'Enforcement Supervisor', 'M&E Officer', 'Valuation Officer', 'Valuation Supervisor',
        ];

        abort_unless(in_array($role->name, $operational, true), 403, "You may not create that role's accounts.");
    }

    private function assertAssignmentScope(User $actor, int $sectionId, ?int $supervisorId): void
    {
        if ($actor->isSystemAdministrator()) {
            return;
        }

        abort_unless((int) $actor->section_id === $sectionId, 403, 'You may only assign staff within your own section.');

        if ($supervisorId === null) {
            return;
        }

        $supervisor = User::query()->findOrFail($supervisorId);
        abort_unless((int) $supervisor->section_id === $sectionId, 403, 'Supervisor must belong to the assigned section.');

        if (in_array($actor->scopeLevel(), ['own', 'team'], true)) {
            $scoped = User::query()->whereKey($supervisor->id);
            $actor->applyScope($scoped, 'id');
            abort_unless($scoped->exists(), 403, 'Supervisor is outside your data scope.');
        }
    }

    private function present(User $user): array
    {
        return [
            'id' => $user->id,
            'staff_id' => $user->staff_id,
            'full_name' => $user->full_name,
            'email' => $user->email,
            'phone' => $user->phone,
            'is_active' => $user->is_active,
            'must_reset_password' => $user->must_reset_password,
            'last_login_at' => $user->last_login_at?->toISOString(),
            'role' => $user->relationLoaded('role') ? $user->role?->name : null,
            'role_id' => $user->role_id,
            'section' => $user->relationLoaded('section') ? $user->section?->name : null,
            'section_id' => $user->section_id,
            'supervisor' => $user->relationLoaded('supervisor') ? $user->supervisor?->full_name : null,
            'supervisor_id' => $user->supervisor_id,
        ];
    }

    private function presentForStaffList(User $user, User $viewer): array
    {
        $data = [
            'id' => $user->id,
            'staff_id' => $user->staff_id,
            'full_name' => $user->full_name,
            'is_active' => $user->is_active,
            'role' => $user->relationLoaded('role') ? $user->role?->name : null,
            'role_id' => $user->role_id,
            'section' => $user->relationLoaded('section') ? $user->section?->name : null,
            'section_id' => $user->section_id,
            'supervisor' => $user->relationLoaded('supervisor') ? $user->supervisor?->full_name : null,
            'supervisor_id' => $user->supervisor_id,
        ];

        if ($viewer->hasAnyPermission(['staff.create', 'staff.edit'])) {
            $data['email'] = $user->email;
            $data['phone'] = $user->phone;
            $data['must_reset_password'] = $user->must_reset_password;
            $data['last_login_at'] = $user->last_login_at?->toISOString();
        }

        return $data;
    }
}
