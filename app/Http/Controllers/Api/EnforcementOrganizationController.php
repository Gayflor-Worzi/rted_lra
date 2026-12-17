<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EnforcementOrgRecommendation;
use App\Services\AuditService;
use App\Services\EnforcementOrganizationService;
use Illuminate\Http\Request;

class EnforcementOrganizationController extends Controller
{
    public function __construct(
        private readonly EnforcementOrganizationService $organization,
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $staffRosterRole = in_array($user->role?->name, ['Account Manager', 'Valuation Manager'], true);
        $hasOrganizationPermission = $user->hasAnyPermission([
            'enforcement.org.manage',
            'enforcement.org.recommend',
            'enforcement.org.review',
        ]);
        abort_unless(
            $hasOrganizationPermission || ($staffRosterRole && $user->canPermission('staff.view')),
            403,
            'Missing organization or staff roster permission.'
        );

        $pagination = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:5000'],
            'membership_page' => ['sometimes', 'integer', 'min:1', 'max:5000'],
        ]);

        return response()->json(['data' => $this->organization->index(
            $user,
            (int) ($pagination['page'] ?? 1),
            (int) ($pagination['membership_page'] ?? 1),
        )]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless(
            $user->isSystemAdministrator()
                || in_array($user->role?->name, ['Enforcement Manager', 'Enforcement Supervisor'], true),
            403,
            'Only authorized Enforcement organization managers may submit changes.'
        );
        abort_unless($user->hasAnyPermission(['enforcement.org.manage', 'enforcement.org.recommend']), 403);

        $data = $request->all();
        $recommendation = $this->organization->submit($user, $data);
        if ($recommendation->status === 'pending') {
            $this->audit->record($recommendation, 'enforcement.organization.submitted', $user->id, [], [
                'change_type' => $recommendation->change_type,
                'team_id' => $recommendation->team_id,
                'payload' => $recommendation->payload,
            ], $request->ip());
        }

        return response()->json([
            'data' => [
                'id' => $recommendation->id,
                'change_type' => $recommendation->change_type,
                'status' => $recommendation->status,
                'status_label' => $recommendation->status === 'pending'
                    ? (isset($recommendation->payload['approval_category']) ? 'Pending AC Approval' : 'Pending Manager Review')
                    : 'Approved',
                'submitted_at' => $recommendation->submitted_at?->toISOString(),
            ],
            'message' => $recommendation->status === 'approved'
                ? 'Organization change applied and recorded.'
                : (isset($recommendation->payload['approval_category'])
                    ? 'Request submitted successfully. Pending AC Approval.'
                    : 'Request submitted successfully. Pending Manager Review.'),
        ], 201);
    }

    public function approve(Request $request, EnforcementOrgRecommendation $recommendation)
    {
        $user = $request->user();
        abort_unless(
            $user->isSystemAdministrator()
                || in_array($user->role?->name, ['Enforcement Manager', 'Assistant Commissioner'], true),
            403
        );
        abort_unless($user->hasAnyPermission(['enforcement.org.manage', 'enforcement.org.review']), 403);
        $result = $this->organization->approve($user, $recommendation);

        return response()->json([
            'data' => [
                'id' => $result->id,
                'status' => $result->status,
                'applied_record_id' => $result->applied_record_id,
                'previous_values' => $result->previous_values,
            ],
            'message' => 'Organization change approved and applied.',
        ]);
    }

    public function reject(Request $request, EnforcementOrgRecommendation $recommendation)
    {
        $user = $request->user();
        abort_unless(
            $user->isSystemAdministrator()
                || in_array($user->role?->name, ['Enforcement Manager', 'Assistant Commissioner'], true),
            403
        );
        abort_unless($user->hasAnyPermission(['enforcement.org.manage', 'enforcement.org.review']), 403);
        $data = $request->validate(['notes' => ['required', 'string', 'max:2000']]);
        $result = $this->organization->reject($user, $recommendation, $data['notes']);

        return response()->json([
            'data' => [
                'id' => $result->id,
                'status' => $result->status,
                'decision_notes' => $result->decision_notes,
            ],
            'message' => 'Organization change rejected.',
        ]);
    }
}
