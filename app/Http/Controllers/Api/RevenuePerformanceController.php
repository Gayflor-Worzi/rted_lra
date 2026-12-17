<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentVerification;
use App\Models\RevenueTarget;
use App\Services\AuditService;
use App\Services\PerformanceAccessService;
use App\Services\RevenuePerformanceService;
use App\Support\BusinessClock;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class RevenuePerformanceController extends Controller
{
    public function __construct(
        private readonly RevenuePerformanceService $revenue,
        private readonly PerformanceAccessService $access,
        private readonly AuditService $audit,
    ) {}

    public function summary(Request $request)
    {
        $actor = $request->user();
        abort_unless($this->access->canViewRevenue($actor), 403, 'Revenue performance access is restricted.');

        $window = $this->window($request);

        return response()->json(['data' => $this->revenue->summary($actor, $window)]);
    }

    public function drill(Request $request)
    {
        $actor = $request->user();
        abort_unless($this->access->canViewRevenue($actor), 403, 'Revenue performance access is restricted.');
        $data = $request->validate([
            'scope' => ['required', 'string'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        return response()->json([
            'data' => $this->revenue->drill($actor, $this->window($request), $data['scope'], (int) ($data['limit'] ?? 500)),
        ]);
    }

    public function paymentRegister(Request $request)
    {
        $actor = $request->user();
        abort_unless($this->access->canViewRevenue($actor), 403, 'Revenue performance access is restricted.');

        $data = $request->validate([
            'staff_id' => ['nullable', 'integer', 'exists:users,id'],
            'tin' => ['nullable', 'string', 'max:100'],
            'property_id' => ['nullable', 'string', 'max:100'],
            'verification_status' => ['nullable', 'string', Rule::in([
                PaymentVerification::STATUS_PENDING,
                PaymentVerification::STATUS_CONFIRMED,
                PaymentVerification::STATUS_REJECTED,
                PaymentVerification::STATUS_EXCEPTION,
            ])],
            'submitted_from' => ['nullable', 'date'],
            'submitted_to' => ['nullable', 'date', 'after_or_equal:submitted_from'],
            'verified_from' => ['nullable', 'date'],
            'verified_to' => ['nullable', 'date', 'after_or_equal:verified_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = PaymentVerification::query()
            ->with([
                'bill:id,document_number,property_id,tin,taxpayer_name,property_address,tax_period,total_tax_due,outstanding_balance,payment_status',
                'claimant:id,full_name',
                'verifier:id,full_name',
                'payment:id,payment_verification_id,amount',
            ]);

        if (! empty($data['staff_id'])) {
            $query->where('payment_verifications.claimed_by', (int) $data['staff_id']);
        }
        if (! empty($data['tin'])) {
            $query->whereHas('bill', fn ($q) => $q->where('tin', trim((string) $data['tin'])));
        }
        if (! empty($data['property_id'])) {
            $query->whereHas('bill', fn ($q) => $q->where('property_id', trim((string) $data['property_id'])));
        }
        if (! empty($data['verification_status'])) {
            $query->where('payment_verifications.verification_status', $data['verification_status']);
        }
        if (! empty($data['submitted_from'])) {
            $query->where('payment_verifications.created_at', '>=', Carbon::parse($data['submitted_from'], BusinessClock::TIMEZONE)->startOfDay());
        }
        if (! empty($data['submitted_to'])) {
            $query->where('payment_verifications.created_at', '<=', Carbon::parse($data['submitted_to'], BusinessClock::TIMEZONE)->endOfDay());
        }
        if (! empty($data['verified_from'])) {
            $query->where('payment_verifications.verified_at', '>=', Carbon::parse($data['verified_from'], BusinessClock::TIMEZONE)->startOfDay());
        }
        if (! empty($data['verified_to'])) {
            $query->where('payment_verifications.verified_at', '<=', Carbon::parse($data['verified_to'], BusinessClock::TIMEZONE)->endOfDay());
        }

        $summaryQuery = clone $query;
        // Canonical ledger amounts only. The unique claim-to-payment foreign key
        // guarantees one payment row per claim, so this join cannot duplicate totals.
        $verifiedPaymentsQuery = clone $summaryQuery;
        $verifiedPaymentsQuery
            ->join('payments', 'payments.payment_verification_id', '=', 'payment_verifications.id')
            ->where('payment_verifications.verification_status', PaymentVerification::STATUS_CONFIRMED);

        $summary = [
            'total_claims' => (int) (clone $summaryQuery)->count(),
            'pending_claims' => (int) (clone $summaryQuery)->where('payment_verifications.verification_status', PaymentVerification::STATUS_PENDING)->count(),
            'confirmed_claims' => (int) (clone $summaryQuery)->where('payment_verifications.verification_status', PaymentVerification::STATUS_CONFIRMED)->count(),
            'rejected_claims' => (int) (clone $summaryQuery)->where('payment_verifications.verification_status', PaymentVerification::STATUS_REJECTED)->count(),
            'total_amount_claimed' => round((float) (clone $summaryQuery)->sum('payment_verifications.amount_claimed'), 2),
            'total_verified_payments' => round((float) $verifiedPaymentsQuery->sum('payments.amount'), 2),
        ];

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 25))
            ->withQueryString();

        $paginator->through(fn (PaymentVerification $v) => $this->presentPaymentRegisterRow($v));

        // Staff filter options: submitting enforcement officers present in authorized records.
        $staff = PaymentVerification::query()
            ->whereNotNull('claimed_by')
            ->select('claimed_by')
            ->distinct()
            ->with('claimant:id,full_name')
            ->get()
            ->map(fn ($v) => $v->claimant)
            ->filter()
            ->unique('id')
            ->sortBy('full_name')
            ->values()
            ->map(fn ($u) => ['id' => $u->id, 'full_name' => $u->full_name]);

        return response()->json(['data' => [
            'rows' => $paginator,
            'summary' => $summary,
            'filters' => [
                'staff' => $staff,
                'statuses' => [
                    PaymentVerification::STATUS_PENDING,
                    PaymentVerification::STATUS_CONFIRMED,
                    PaymentVerification::STATUS_REJECTED,
                    PaymentVerification::STATUS_EXCEPTION,
                ],
            ],
        ]]);
    }

    private function presentPaymentRegisterRow(PaymentVerification $v): array
    {
        $isConfirmed = $v->verification_status === PaymentVerification::STATUS_CONFIRMED;
        $payment = $v->payment;

        return [
            'id' => $v->id,
            'receipt_number' => $v->receipt_number,
            'source_reference' => $v->source_reference,
            'tin' => $v->bill?->tin,
            'property_id' => $v->bill?->property_id ?? $v->property_id,
            'document_number' => $v->bill?->document_number ?? $v->document_number,
            'taxpayer_name' => $v->bill?->taxpayer_name,
            'property_address' => $v->bill?->property_address,
            'tax_period' => $v->bill?->tax_period ?? $v->payment_period,
            'amount_claimed' => (float) $v->amount_claimed,
            // The canonical ledger entry is authoritative. A confirmed claim with no
            // linked payment is a reconciliation exception, not verified revenue.
            'verified_payment_amount' => $isConfirmed && $payment ? (float) $payment->amount : 0.0,
            'reconciliation_status' => ! $isConfirmed ? 'Not applicable' : ($payment ? 'Linked' : 'Ledger link missing'),
            'canonical_payment_id' => $payment?->id,
            'claim_verified_amount' => $isConfirmed ? (float) ($v->verified_amount ?? 0) : null,
            'payment_status' => $v->bill?->payment_status,
            'verification_status' => $v->verification_status,
            'submitted_by' => $v->claimant?->full_name,
            'submitted_by_id' => $v->claimed_by,
            'verified_by' => $v->verifier?->full_name,
            'date_submitted' => optional($v->created_at)->toDateTimeString(),
            'date_verified' => optional($v->verified_at)->toDateTimeString(),
            'bill_outstanding_balance' => $v->bill ? (float) $v->bill->outstanding_balance : null,
            'bill_id' => $v->bill_id,
        ];
    }

    public function targetIndex(Request $request)
    {
        $actor = $request->user();
        abort_unless($this->access->canViewRevenue($actor), 403, 'Revenue performance access is restricted.');

        $query = RevenueTarget::query()->with(['section:id,name,code', 'creator:id,full_name', 'approver:id,full_name']);

        if ($level = $request->query('level')) {
            $query->where('level', $level);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $targets = $query->orderByDesc('period_start')->orderByDesc('id')->paginate(50)->withQueryString();

        return response()->json(['data' => $targets]);
    }

    public function storeTarget(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('performance.revenue_target.manage'), 403);

        $data = $request->validate([
            'level' => ['required', Rule::in(RevenueTarget::LEVELS)],
            'section_id' => ['required_if:level,section', 'nullable', 'integer', Rule::exists('sections', 'id')],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'amount' => ['required', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'period_label' => ['nullable', 'string', 'max:60'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);

        $sectionId = $data['level'] === RevenueTarget::LEVEL_SECTION ? (int) $data['section_id'] : null;
        $this->assertTargetScope($actor, $data['level'], $sectionId);

        $target = RevenueTarget::create([
            ...$data,
            'section_id' => $sectionId,
            'currency' => strtoupper($data['currency'] ?? 'USD'),
            'status' => RevenueTarget::STATUS_DRAFT,
            'created_by' => $actor->id,
        ]);

        $this->audit->record($target, 'performance.revenue_target.created', $actor->id, [], [
            'level' => $target->level,
            'section_id' => $target->section_id,
            'amount' => (float) $target->amount,
            'period_start' => $target->period_start->toDateString(),
            'period_end' => $target->period_end->toDateString(),
            'status' => $target->status,
        ]);

        return response()->json(['data' => $target->load(['section', 'creator', 'approver']), 'message' => 'Revenue target created.'], 201);
    }

    public function approveTarget(Request $request, RevenueTarget $target)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('performance.revenue_target.approve'), 403);
        abort_unless($target->status === RevenueTarget::STATUS_DRAFT, 422, 'Only a draft revenue target can be approved.');
        $this->assertTargetScope($actor, $target->level, $target->section_id);

        $conflict = RevenueTarget::query()
            ->whereKeyNot($target->id)
            ->where('status', RevenueTarget::STATUS_APPROVED)
            ->where('scope_key', $target->scope_key)
            ->whereDate('period_start', '<=', $target->period_end->toDateString())
            ->whereDate('period_end', '>=', $target->period_start->toDateString())
            ->exists();
        abort_if($conflict, 422, 'An approved revenue target already conflicts with this organizational scope and period.');

        $oldStatus = $target->status;
        $target->approve($actor);
        $this->audit->record($target, 'performance.revenue_target.approved', $actor->id, [
            'status' => $oldStatus,
        ], [
            'status' => $target->status,
            'level' => $target->level,
            'section_id' => $target->section_id,
            'amount' => (float) $target->amount,
            'period_start' => $target->period_start->toDateString(),
            'period_end' => $target->period_end->toDateString(),
        ]);

        return response()->json(['data' => $target->fresh(['section', 'creator', 'approver']), 'message' => 'Revenue target approved.']);
    }

    public function archiveTarget(Request $request, RevenueTarget $target)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('performance.revenue_target.approve'), 403);
        $this->assertTargetScope($actor, $target->level, $target->section_id);
        $oldStatus = $target->status;
        $target->update(['status' => RevenueTarget::STATUS_ARCHIVED]);
        $this->audit->record($target, 'performance.revenue_target.archived', $actor->id, [
            'status' => $oldStatus,
        ], ['status' => $target->status]);

        return response()->json(['data' => $target->fresh(), 'message' => 'Revenue target archived.']);
    }

    private function assertTargetScope($actor, string $level, ?int $sectionId): void
    {
        if ($actor->isSystemAdministrator() || $actor->scopeLevel() === 'division') {
            return;
        }
        if ($actor->scopeLevel() === 'section') {
            abort_unless($level === RevenueTarget::LEVEL_SECTION && (int) $sectionId === (int) $actor->section_id, 403, 'Target is outside your authorized section.');

            return;
        }
        abort(403, 'Organizational revenue targets require division or section scope.');
    }

    private function window(Request $request): array
    {
        $data = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        if ($data['start_date'] ?? null) {
            $start = Carbon::parse($data['start_date'], BusinessClock::TIMEZONE)->startOfDay();
            $end = Carbon::parse($data['end_date'] ?? $data['start_date'], BusinessClock::TIMEZONE)->endOfDay();

            return [
                'key' => 'custom',
                'label' => $start->toDateString().' to '.$end->toDateString().' (Africa/Monrovia)',
                'start' => $start,
                'end' => $end,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'timezone' => BusinessClock::TIMEZONE,
            ];
        }

        $range = BusinessClock::monthRange(BusinessClock::today());

        return [
            'key' => 'month',
            'label' => $range['label'].' (Africa/Monrovia)',
            'start' => $range['start'],
            'end' => $range['end']->subMicrosecond(),
            'start_date' => $range['start']->toDateString(),
            'end_date' => $range['end']->subDay()->toDateString(),
            'timezone' => BusinessClock::TIMEZONE,
        ];
    }
}
