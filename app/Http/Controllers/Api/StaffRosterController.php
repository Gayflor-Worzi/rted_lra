<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EnforcementOrganizationService;
use Illuminate\Http\Request;

/**
 * Neutral, read-only Team Leads & Officers roster.
 *
 * Section placement stays in users.section_id; Enforcement team membership is a
 * read-only overlay. This controller intentionally exposes GET only - roster
 * visibility never grants staff management or organization mutation rights.
 */
class StaffRosterController extends Controller
{
    public function __construct(
        private readonly EnforcementOrganizationService $organization,
    ) {}

    public function index(Request $request)
    {
        return response()->json(['data' => $this->organization->rosterFor($request->user())]);
    }
}
