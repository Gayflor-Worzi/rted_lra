<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EnforcementEscalationRequest;
use App\Models\Task;
use App\Services\EnforcementEscalationRequestService;
use Illuminate\Http\Request;

class EnforcementEscalationController extends Controller
{
    public function __construct(
        private readonly EnforcementEscalationRequestService $requests,
    ) {}

    public function index(Request $request)
    {
        return response()->json(['data' => $this->requests->requestsFor($request->user())]);
    }

    public function store(Request $request, Task $task)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'supporting_information' => ['nullable', 'string', 'max:4000'],
        ]);

        $escalationRequest = $this->requests->submit(
            $task,
            $request->user(),
            $data['reason'],
            $data['supporting_information'] ?? null,
        );

        return response()->json([
            'data' => $escalationRequest->load(['task', 'requester']),
            'message' => 'Escalation request submitted for Enforcement Manager review.',
        ], 201);
    }

    public function approve(Request $request, EnforcementEscalationRequest $escalationRequest)
    {
        $data = $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $this->requests->approve($escalationRequest, $request->user(), $data['remarks'] ?? null);

        return response()->json([
            'data' => $updated,
            'message' => 'Escalation request approved and eligible workflow action completed.',
        ]);
    }

    public function reject(Request $request, EnforcementEscalationRequest $escalationRequest)
    {
        $data = $request->validate([
            'remarks' => ['required', 'string', 'max:2000'],
        ]);

        $updated = $this->requests->reject($escalationRequest, $request->user(), $data['remarks']);

        return response()->json([
            'data' => $updated,
            'message' => 'Escalation request rejected.',
        ]);
    }
}
