<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\PropertyDiscovery;
use App\Models\StaffTarget;
use App\Models\Task;
use App\Models\User;
use App\Models\Valuation;
use App\Services\AssignmentEligibilityService;
use App\Services\BillScopeService;
use App\Services\EnforcementTaskScopeService;
use App\Services\ManagementPerformanceService;
use App\Services\PropertyRecordAccess;
use App\Services\ReportPdfExporter;
use App\Services\SectionWorkspaceService;
use App\Services\XlsxReportExporter;
use App\Traits\SafeCsv;
use App\Traits\ScopeDateFilter;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Operational reports — bills, collections, enforcement, valuations, tasks.
 */
class ReportsController extends Controller
{
    use SafeCsv;
    use ScopeDateFilter;

    private const REPORT_SORT_COLUMNS = [
        'bills' => [
            'property_id' => 'property_bills.property_id',
            'tin' => 'property_bills.tin',
            'document_number' => 'property_bills.document_number',
            'taxpayer_name' => 'property_bills.taxpayer_name',
            'total_tax_due' => 'property_bills.total_tax_due',
            'payment_status' => 'property_bills.payment_status',
            'recipient_type' => 'property_bills.recipient_type',
            'case_status' => 'property_bills.case_status',
            'date_logged' => 'property_bills.date_logged',
        ],
        'collections' => [
            'document_number' => 'payments.document_number',
            'amount' => 'payments.amount',
            'payment_period' => 'payments.payment_period',
            'receipt_number' => 'payments.receipt_number',
            'verified_at' => 'payments.verified_at',
        ],
        'enforcement' => [
            'task_reference' => 'tasks.task_reference',
            'task_type' => 'tasks.task_type',
            'status' => 'tasks.status',
            'due_date' => 'tasks.due_date',
            'created_at' => 'tasks.created_at',
        ],
        'valuations' => [
            'valuation_reference' => 'valuations.valuation_reference',
            'property_id' => 'valuations.property_id',
            'owner_name' => 'valuations.owner_name',
            'status' => 'valuations.status',
            'assessed_value' => 'valuations.assessed_value',
            'annual_tax' => 'valuations.annual_tax',
            'created_at' => 'valuations.created_at',
        ],
        'discoveries' => [
            'discovery_reference' => 'property_discoveries.discovery_reference',
            'property_id' => 'property_discoveries.property_id',
            'tin' => 'property_discoveries.tin',
            'owner_name' => 'property_discoveries.owner_name',
            'property_classification' => 'property_discoveries.property_classification',
            'value_declaration_type' => 'property_discoveries.value_declaration_type',
            'decision_path' => 'property_discoveries.decision_path',
            'status' => 'property_discoveries.status',
            'discovery_date' => 'property_discoveries.discovery_date',
        ],
        'payment-queue' => [
            'property_id' => 'payment_verifications.property_id',
            'tin' => 'payment_verifications.tin',
            'document_number' => 'payment_verifications.document_number',
            'receipt_number' => 'payment_verifications.receipt_number',
            'amount_claimed' => 'payment_verifications.amount_claimed',
            'match_status' => 'payment_verifications.match_status',
            'verification_status' => 'payment_verifications.verification_status',
            'created_at' => 'payment_verifications.created_at',
        ],
    ];

    public function bills(Request $request)
    {
        $user = $request->user();
        abort_unless($user->canPermission('reports.view'), 403, 'Missing permission: reports.view');
        $perPage = $this->validatedPerPage($request);

        $query = PropertyBill::query();
        $this->applyDateFilter($request, $query, 'date_logged');
        $this->applyReportFilters($request, $query, 'bills');

        $rows = $query->orderBy('tin')->orderByDesc('id');
        $this->applyReportSorting($rows, $request, 'bills');
        $rows = $rows->paginate($perPage)->withQueryString();

        return response()->json(['data' => ['rows' => $rows]]);
    }

    public function collections(Request $request)
    {
        $user = $request->user();
        abort_unless($user->canPermission('reports.view'), 403, 'Missing permission: reports.view');
        $perPage = $this->validatedPerPage($request);

        $query = Payment::query()->with('verifier:id,full_name');
        $this->applyDateFilter($request, $query, 'verified_at');
        $this->applyReportFilters($request, $query, 'collections');

        $rows = $query->orderByDesc('id');
        $this->applyReportSorting($rows, $request, 'collections');
        $rows = $rows->paginate($perPage)->withQueryString();
        $rows->getCollection()->transform(fn ($p) => [
            'id' => $p->id,
            'property_id' => $p->bill?->property_id,
            'tin' => $p->bill?->tin,
            'document_number' => $p->document_number,
            'amount' => $p->amount,
            'payment_period' => $p->payment_period,
            'receipt_number' => $p->receipt_number,
            'verified_by' => $p->relationLoaded('verifier') ? $p->verifier?->full_name : null,
            'verified_at' => $p->verified_at?->toISOString(),
        ]);

        $totals = [
            'verified_amount' => (clone $query)->sum('amount'),
            'count' => (clone $query)->count(),
        ];

        return response()->json(['data' => ['rows' => $rows, 'totals' => $totals]]);
    }

    public function enforcement(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission(['reports.view', 'enforcement.view_assignments']), 403, 'Missing permission.');
        abort_unless(SectionWorkspaceService::canViewWorkspace($user, SectionWorkspaceService::ENFORCEMENT), 403, 'Enforcement report is outside your workspace.');
        $perPage = $this->validatedPerPage($request);

        $query = Task::query()->with('assignedTo:id,full_name')->where('section', 'Enforcement');
        app(EnforcementTaskScopeService::class)->apply($query, $user, true);
        $this->applyDateFilter($request, $query, 'created_at');
        $this->applyReportFilters($request, $query, 'enforcement');

        $rows = $query->orderByDesc('id');
        $this->applyReportSorting($rows, $request, 'enforcement');
        $rows = $rows->paginate($perPage)->withQueryString();
        $rows->getCollection()->transform(fn ($t) => [
            'id' => $t->id,
            'property_id' => $t->bill?->property_id,
            'tin' => $t->bill?->tin,
            'task_reference' => $t->task_reference,
            'task_type' => $t->task_type,
            'status' => $t->status,
            'assigned_to' => $t->relationLoaded('assignedTo') ? $t->assignedTo?->full_name : null,
            'due_date' => $t->due_date?->toDateString(),
            'created_at' => $t->created_at?->toISOString(),
        ]);

        $summary = [
            'total' => (clone $query)->count(),
            'assigned' => (clone $query)->where('status', 'Assigned')->count(),
            'delivered' => (clone $query)->whereIn('status', ['Delivered', 'Resolved', 'Closed'])->count(),
            'escalated' => (clone $query)->where('status', 'Escalated')->count(),
        ];

        return response()->json(['data' => ['rows' => $rows, 'summary' => $summary]]);
    }

    public function valuations(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission(['reports.view', 'valuation.view_history']), 403, 'Missing permission.');
        $perPage = $this->validatedPerPage($request);

        $query = Valuation::query()->with('valuationOfficer:id,full_name');
        $this->applyDateFilter($request, $query, 'created_at');
        $this->applyReportFilters($request, $query, 'valuations');

        $rows = $query->orderByDesc('id');
        $this->applyReportSorting($rows, $request, 'valuations');
        $rows = $rows->paginate($perPage)->withQueryString();
        $rows->getCollection()->transform(fn ($v) => [
            'id' => $v->id,
            'valuation_reference' => $v->valuation_reference,
            'property_id' => $v->property_id,
            'owner_name' => $v->owner_name,
            'status' => $v->status,
            'assessed_value' => $v->assessed_value,
            'annual_tax' => $v->annual_tax,
            'valuation_officer' => $v->relationLoaded('valuationOfficer') ? $v->valuationOfficer?->full_name : null,
            'created_at' => $v->created_at?->toISOString(),
        ]);

        return response()->json(['data' => ['rows' => $rows]]);
    }

    public function discoveries(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission(['reports.view', 'discovery.view', 'discovery.create']), 403, 'Missing permission: reports.view');
        $perPage = $this->validatedPerPage($request);

        $query = PropertyDiscovery::query()->with('discoverer:id,full_name');
        $this->applyDateFilter($request, $query, 'discovery_date');
        $this->applyReportFilters($request, $query, 'discoveries');

        $rows = $query->orderByDesc('id');
        $this->applyReportSorting($rows, $request, 'discoveries');
        $rows = $rows->paginate($perPage)->withQueryString();
        $rows->getCollection()->transform(fn ($d) => [
            'id' => $d->id,
            'discovery_reference' => $d->discovery_reference,
            'property_id' => $d->property_id,
            'tin' => $d->tin,
            'owner_name' => $d->owner_name,
            'property_address' => $d->property_address,
            'property_classification' => $d->property_classification,
            'value_declaration_type' => $d->value_declaration_type,
            'declared_assessed_value' => $d->declared_assessed_value,
            'documentary_value' => $d->documentary_value,
            'official_assessed_value' => $d->official_assessed_value,
            'decision_path' => $d->decision_path,
            'status' => $d->status,
            'discovered_by' => $d->relationLoaded('discoverer') ? $d->discoverer?->full_name : null,
            'discovery_date' => $d->discovery_date?->toDateString(),
        ]);

        return response()->json(['data' => ['rows' => $rows]]);
    }

    public function paymentQueue(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission(['reports.view', 'payments.view_queue', 'payments.view_history']), 403, 'Missing permission.');
        $perPage = $this->validatedPerPage($request);

        $query = PaymentVerification::query()->with('verifier:id,full_name');
        $this->applyDateFilter($request, $query, 'created_at');
        $this->applyReportFilters($request, $query, 'payment-queue');

        $rows = $query->orderBy('tin')->orderByDesc('id');
        $this->applyReportSorting($rows, $request, 'payment-queue');
        $rows = $rows->paginate($perPage)->withQueryString();
        $rows->getCollection()->transform(fn ($v) => [
            'id' => $v->id,
            'property_id' => $v->property_id,
            'tin' => $v->tin,
            'document_number' => $v->document_number,
            'receipt_number' => $v->receipt_number,
            'amount_claimed' => $v->amount_claimed,
            'match_status' => $v->match_status,
            'verification_status' => $v->verification_status,
            'created_at' => $v->created_at?->toISOString(),
        ]);

        return response()->json(['data' => ['rows' => $rows]]);
    }

    public function myTasks(Request $request)
    {
        $user = $request->user();
        abort_unless($user->canPermission('tasks.view_own'), 403, 'Missing permission: tasks.view_own');
        $perPage = $this->validatedPerPage($request, 50);

        $rows = $this->myTaskQuery($request)
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();
        $rows->getCollection()->transform(fn ($task) => [
            'id' => $task->id,
            'task_reference' => $task->task_reference,
            'task_type' => $task->task_type,
            'status' => $task->status,
            'due_date' => $task->due_date?->toDateString(),
            'created_at' => $task->created_at?->toISOString(),
            'completed_at' => $task->completed_at?->toISOString(),
        ]);

        return response()->json(['data' => ['rows' => $rows]]);
    }

    public function myPerformance(Request $request)
    {
        abort_unless(! app(ManagementPerformanceService::class)->isManagementRole($request->user()), 403, 'Management roles use the management performance report.');

        $targets = $this->myPerformanceRows($request->user());
        $metricGroups = collect($targets)
            ->groupBy(fn (array $target): string => json_encode([
                $target['metric'],
                trim((string) ($target['measurement_unit'] ?? '')) ?: null,
            ], JSON_THROW_ON_ERROR))
            ->map(function ($group): array {
                $first = $group->first();
                $calculated = $group->every(fn (array $target): bool => $target['calculation_status'] === 'calculated'
                    && $target['achieved_value'] !== null);
                $targetValue = round((float) $group->sum('target_value'), 2);
                $achievedValue = $calculated ? round((float) $group->sum('achieved_value'), 2) : null;

                return [
                    'metric' => $first['metric'],
                    'measurement_unit' => trim((string) ($first['measurement_unit'] ?? '')) ?: null,
                    'targets_count' => $group->count(),
                    'target_value' => $targetValue,
                    'achieved_value' => $achievedValue,
                    'completion_rate' => $achievedValue === null || $targetValue <= 0
                        ? null
                        : round(($achievedValue / $targetValue) * 100, 1),
                    'calculation_status' => $calculated ? 'calculated' : 'unsupported',
                    'verification_status' => $calculated ? 'verified' : 'unavailable',
                ];
            })
            ->values();
        $singleGroup = $metricGroups->count() === 1 ? $metricGroups->first() : null;
        $targetsCount = count($targets);

        return response()->json(['data' => [
            'targets' => $targets,
            'overall' => [
                'target_value' => $singleGroup['target_value'] ?? ($targetsCount === 0 ? 0.0 : null),
                'achieved_value' => $singleGroup['achieved_value'] ?? ($targetsCount === 0 ? 0.0 : null),
                'completion_rate' => $singleGroup['completion_rate'] ?? null,
                'targets_count' => $targetsCount,
                'calculation_status' => match (true) {
                    $targetsCount === 0 => 'no_targets',
                    $metricGroups->count() > 1 => 'grouped',
                    default => $singleGroup['calculation_status'],
                },
                'metric_groups' => $metricGroups->all(),
            ],
        ]]);
    }

    public function exportMyTasks(Request $request, XlsxReportExporter $xlsx, ReportPdfExporter $pdf)
    {
        $user = $request->user();
        abort_unless($user->canPermission('tasks.view_own'), 403, 'Missing permission: tasks.view_own');

        $rows = $this->myTaskQuery($request)->orderByDesc('created_at')->get()->map(fn ($task) => [
            'Task Reference' => $task->task_reference,
            'Task Type' => $task->task_type,
            'Status' => $task->status,
            'Due Date' => $task->due_date?->toDateString(),
            'Created At' => $task->created_at?->toISOString(),
            'Completed At' => $task->completed_at?->toISOString(),
        ])->all();

        return $this->downloadPersonalReport('My Tasks', array_keys($rows[0] ?? [
            'Task Reference' => null,
            'Task Type' => null,
            'Status' => null,
            'Due Date' => null,
            'Created At' => null,
            'Completed At' => null,
        ]), $rows, $request, $xlsx, $pdf);
    }

    public function exportMyPerformance(Request $request, XlsxReportExporter $xlsx, ReportPdfExporter $pdf)
    {
        abort_unless(! app(ManagementPerformanceService::class)->isManagementRole($request->user()), 403, 'Management roles use the management performance report.');

        $rows = array_map(fn ($target) => [
            'Metric' => $target['metric'],
            'Target' => $target['target_value'],
            'Achieved' => $target['achieved_value'],
            'Completion Rate' => $target['completion_rate'],
            'Measurement Unit' => $target['measurement_unit'],
            'Frequency' => $target['frequency'],
            'Period' => $target['period'],
            'Start Date' => $target['start_date'],
            'End Date' => $target['end_date'],
        ], $this->myPerformanceRows($request->user()));

        return $this->downloadPersonalReport('My Performance', array_keys($rows[0] ?? [
            'Metric' => null,
            'Target' => null,
            'Achieved' => null,
            'Completion Rate' => null,
            'Measurement Unit' => null,
            'Frequency' => null,
            'Period' => null,
            'Start Date' => null,
            'End Date' => null,
        ]), $rows, $request, $xlsx, $pdf);
    }

    public function managementPerformance(Request $request, ManagementPerformanceService $performance)
    {
        return response()->json(['data' => $performance->summarize($request->user())]);
    }

    public function exportManagementPerformance(
        Request $request,
        ManagementPerformanceService $performance,
        XlsxReportExporter $xlsx,
        ReportPdfExporter $pdf
    ) {
        $summary = $performance->summarize($request->user());
        $rows = array_map(fn (array $period) => [
            'Metric' => $period['metric'],
            'Measurement Unit' => $period['measurement_unit'],
            'Period Start' => $period['start_date'],
            'Period End' => $period['end_date'],
            'Eligible Target' => $period['target_value'],
            'Eligible Achievement' => $period['achieved_value'],
            'Achievement Rate' => $period['completion_rate'] ?? 'Unavailable',
            'Contributing Staff' => $period['contributing_staff_count'],
            'Attribution Limited' => $period['attribution_limited'] ? 'Yes' : 'No',
        ], $summary['periods']);

        return $this->downloadPersonalReport(
            'Management Performance',
            array_keys($rows[0] ?? [
                'Metric' => null,
                'Measurement Unit' => null,
                'Period Start' => null,
                'Period End' => null,
                'Eligible Target' => null,
                'Eligible Achievement' => null,
                'Achievement Rate' => null,
                'Contributing Staff' => null,
                'Attribution Limited' => null,
            ]),
            $rows,
            $request,
            $xlsx,
            $pdf,
            [['label' => 'Reporting periods', 'value' => count($summary['periods'])]]
        );
    }

    private function myTaskQuery(Request $request)
    {
        $query = Task::query()->where('assigned_to', $request->user()->id);
        $viewableTypes = AssignmentEligibilityService::viewableTypes($request->user());
        if ($viewableTypes !== null) {
            $query->whereIn('task_type', $viewableTypes);
        }

        $this->applyDateFilter($request, $query, 'created_at');
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return $query;
    }

    private function validatedPerPage(Request $request, int $default = 20): int
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return (int) ($validated['per_page'] ?? $default);
    }

    private function applyReportSorting($query, Request $request, string $kind): void
    {
        $columns = self::REPORT_SORT_COLUMNS[$kind];
        $validated = $request->validate([
            'sort_by' => ['sometimes', 'required_with:sort_direction', 'string', Rule::in(array_keys($columns))],
            'sort_direction' => ['sometimes', 'required_with:sort_by', Rule::in(['asc', 'desc'])],
        ]);

        if (! isset($validated['sort_by'])) {
            return;
        }

        $query->reorder()
            ->orderBy($columns[$validated['sort_by']], $validated['sort_direction'])
            ->orderByDesc('id');
    }

    private function myPerformanceRows(User $user): array
    {
        return StaffTarget::query()
            ->where('user_id', $user->id)
            ->where('status', 'Approved')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (StaffTarget $target) {
                [$start, $end] = $target->effectiveWindow();
                $supported = $target->isComputedMetric();
                $achieved = $supported ? round($target->computeAchievedValue(), 2) : null;
                $targetValue = (float) $target->target_value;

                return [
                    'id' => $target->id,
                    'metric' => $target->metric,
                    'target_value' => $targetValue,
                    'achieved_value' => $achieved,
                    'completion_rate' => $supported && $targetValue > 0 ? round(($achieved / $targetValue) * 100, 1) : null,
                    'calculation_status' => $supported ? 'calculated' : 'unsupported',
                    'measurement_unit' => $target->measurement_unit,
                    'frequency' => $target->frequency,
                    'period' => $target->period,
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                ];
            })
            ->all();
    }

    private function downloadPersonalReport(
        string $title,
        array $headers,
        array $rows,
        Request $request,
        XlsxReportExporter $xlsx,
        ReportPdfExporter $pdf,
        array $kpis = []
    ) {
        $format = $request->query('format', 'csv');
        abort_unless(in_array($format, ['csv', 'pdf', 'xlsx'], true), 422, 'format must be csv, pdf, or xlsx.');

        $filename = 'retd_'.strtolower(str_replace(' ', '_', $title)).'_'.date('Ymd_His').'.'.$format;
        if ($format === 'csv') {
            return response($this->csvDocument($headers, $rows))
                ->header('Content-Type', 'text/csv; charset=UTF-8')
                ->header('Content-Disposition', "attachment; filename=\"{$filename}\"");
        }

        if ($format === 'xlsx') {
            return $xlsx->download($filename, [
                ['name' => 'Summary', 'header_row' => 5, 'rows' => [
                    ['Report', $title],
                    ['Reporting period', $this->reportingPeriod($request)],
                    ['Generated by', $request->user()->full_name ?? 'System'],
                    [],
                    ['KPI', 'Value'],
                    ...array_map(fn ($kpi) => [$kpi['label'], $kpi['value']], $kpis),
                ]],
                ['name' => 'Details', 'rows' => array_merge([$headers], array_map('array_values', $rows))],
            ]);
        }

        return $pdf->download([
            'title' => $title,
            'description' => 'Personal report',
            'period' => $this->reportingPeriod($request),
            'filters' => $this->filterContext($request),
            'prepared_by' => $request->user()->full_name ?? 'System',
            'kpis' => $kpis,
            'sections' => [[
                'title' => 'Detailed Records',
                'headers' => $headers,
                'rows' => array_map('array_values', $rows),
                'record_count' => count($rows),
            ]],
        ], $filename, 'landscape');
    }

    /**
     * Titled CSV/PDF export that honours the same date filters as the lists.
     */
    public function export(Request $request, string $kind, XlsxReportExporter $xlsx, ReportPdfExporter $pdf)
    {
        $user = $request->user();
        $canExport = $user->canPermission('reports.export');

        $guards = [
            'bills' => fn () => abort_unless($canExport && $user->canPermission('reports.view'), 403, 'Missing report view or export permission.'),
            'collections' => fn () => abort_unless($canExport && $user->canPermission('reports.view'), 403, 'Missing report view or export permission.'),
            'enforcement' => fn () => abort_unless(
                $canExport
                    && $user->hasAnyPermission(['reports.view', 'enforcement.view_assignments'])
                    && SectionWorkspaceService::canViewWorkspace($user, SectionWorkspaceService::ENFORCEMENT),
                403,
                'Missing report view or export permission.'
            ),
            'valuations' => fn () => abort_unless($canExport && $user->hasAnyPermission(['reports.view', 'valuation.view_history']), 403, 'Missing report view or export permission.'),
            'discoveries' => fn () => abort_unless($canExport && $user->hasAnyPermission(['reports.view', 'discovery.view', 'discovery.create']), 403, 'Missing report view or export permission.'),
            'payment-queue' => fn () => abort_unless($canExport && $user->hasAnyPermission(['reports.view', 'payments.view_queue', 'payments.view_history']), 403, 'Missing report view or export permission.'),
        ];

        abort_unless(isset($guards[$kind]), 422, 'Unknown report kind.');
        $guards[$kind]();

        $format = $request->query('format', 'csv');
        abort_unless(in_array($format, ['csv', 'pdf', 'xlsx'], true), 422, 'format must be csv, pdf, or xlsx.');

        [$title, $headers, $rows] = $this->dataset($kind, $request);
        [$headers, $rows] = $this->applySelectedColumns($kind, $headers, $rows, $request);
        $kpis = $this->summarize($kind, $request);

        $filename = $this->reportFilename($kind, $format, $request);

        if ($format === 'xlsx') {
            $summaryRows = [
                ['Report', $title],
                ['Reporting period', $this->reportingPeriod($request)],
                ['Generated by', $user->full_name ?? 'System'],
                [],
                ['KPI', 'Value'],
            ];
            foreach ($kpis as $kpi) {
                if ($kpi['label'] !== 'Generated by') {
                    $summaryRows[] = [$kpi['label'], $kpi['value']];
                }
            }

            return $xlsx->download($filename, [
                ['name' => 'Summary', 'header_row' => 5, 'rows' => $summaryRows],
                ['name' => 'Detailed Records', 'rows' => array_merge([$headers], array_map('array_values', $rows))],
            ]);
        }

        if ($format === 'csv') {
            $csv = $this->csvDocument($headers, $rows);

            return response($csv)
                ->header('Content-Type', 'text/csv; charset=UTF-8')
                ->header('Content-Disposition', "attachment; filename=\"{$filename}\"");
        }

        return $pdf->download([
            'title' => $title,
            'description' => 'Operational register',
            'period' => $this->reportingPeriod($request),
            'filters' => $this->filterContext($request),
            'prepared_by' => $user->full_name ?? 'System',
            'kpis' => array_values(array_filter($kpis, fn ($kpi) => $kpi['label'] !== 'Generated by')),
            'sections' => [[
                'title' => 'Detailed Records',
                'headers' => $headers,
                'rows' => array_map('array_values', $rows),
                'record_count' => count($rows),
            ]],
        ], $filename, 'landscape');
    }

    /**
     * KPI block for the export header — recomputed from the same filtered
     * dataset as the report so the exported summary equals the on-screen one.
     */
    /**
     * KPI block for the export header — recomputed from the SAME filtered
     * dataset as the report rows, so the exported summary equals the on-screen
     * figures (Req: Dashboard Value = Query Result = Underlying Records).
     */
    private function summarize(string $kind, Request $request): array
    {
        $kpis = [['label' => 'Generated by', 'value' => $request->user()->full_name ?? 'System']];

        if ($kind === 'bills') {
            $query = PropertyBill::query();
            $this->applyDateFilter($request, $query, 'date_logged');
            $this->applyReportFilters($request, $query, 'bills');
            $kpis[] = ['label' => 'Total bills', 'value' => (clone $query)->count()];
            $kpis[] = ['label' => 'Total tax due', 'value' => (float) ($clone = clone $query)->sum('total_tax_due')];
            $kpis[] = ['label' => 'Outstanding balance', 'value' => (float) (clone $query)->sum('outstanding_balance')];
            $kpis[] = ['label' => 'Paid', 'value' => (clone $query)->where('payment_status', 'Paid')->count()];
            $kpis[] = ['label' => 'Awaiting assignment', 'value' => (clone $query)->where('case_status', 'Awaiting Assignment')->count()];
        } elseif ($kind === 'collections') {
            $query = Payment::query();
            $this->applyDateFilter($request, $query, 'verified_at');
            $this->applyReportFilters($request, $query, 'collections');
            $kpis[] = ['label' => 'Verified amount', 'value' => (float) (clone $query)->sum('amount')];
            $kpis[] = ['label' => 'Records', 'value' => (clone $query)->count()];
        } elseif ($kind === 'enforcement') {
            $query = Task::query()->where('section', 'Enforcement');
            $this->applyDateFilter($request, $query, 'created_at');
            $this->applyReportFilters($request, $query, 'enforcement');
            $kpis[] = ['label' => 'Total tasks', 'value' => (clone $query)->count()];
            $kpis[] = ['label' => 'Assigned', 'value' => (clone $query)->where('status', 'Assigned')->count()];
            $kpis[] = ['label' => 'Delivered/settled', 'value' => (clone $query)->whereIn('status', ['Delivered', 'Resolved', 'Closed'])->count()];
            $kpis[] = ['label' => 'Escalated', 'value' => (clone $query)->where('status', 'Escalated')->count()];
        } elseif ($kind === 'valuations') {
            $query = Valuation::query();
            $this->applyDateFilter($request, $query, 'created_at');
            $this->applyReportFilters($request, $query, 'valuations');
            $kpis[] = ['label' => 'Total valuations', 'value' => (clone $query)->count()];
            $kpis[] = ['label' => 'Assessed value', 'value' => (float) (clone $query)->sum('assessed_value')];
            $kpis[] = ['label' => 'In review', 'value' => (clone $query)->whereIn('status', [Valuation::STATUS_SUBMITTED_TO_MANAGER, Valuation::STATUS_UNDER_MANAGER_REVIEW])->count()];
            $kpis[] = ['label' => 'AC approval', 'value' => (clone $query)->whereIn('status', [Valuation::STATUS_SUBMITTED_TO_AC, Valuation::STATUS_AWAITING_AC_APPROVAL])->count()];
        } elseif ($kind === 'discoveries') {
            $query = PropertyDiscovery::query();
            $this->applyDateFilter($request, $query, 'discovery_date');
            $this->applyReportFilters($request, $query, 'discoveries');
            $kpis[] = ['label' => 'Total discoveries', 'value' => (clone $query)->count()];
            $kpis[] = ['label' => 'Self declared', 'value' => (clone $query)->where('value_declaration_type', PropertyDiscovery::VALUE_DECLARATION_SELF_DECLARED)->count()];
            $kpis[] = ['label' => 'Documentary', 'value' => (clone $query)->where('value_declaration_type', PropertyDiscovery::VALUE_DECLARATION_DOCUMENTARY)->count()];
            $kpis[] = ['label' => 'Valuation-required', 'value' => (clone $query)->where('value_declaration_type', PropertyDiscovery::VALUE_DECLARATION_VALUATION)->count()];
            $kpis[] = ['label' => 'Total declared value', 'value' => (float) (clone $query)->whereNotNull('declared_assessed_value')->sum('declared_assessed_value')];
            $kpis[] = ['label' => 'Requiring valuation', 'value' => (clone $query)->where('decision_path', 'valuation')->whereIn('status', [PropertyDiscovery::STATUS_AWAITING_VALUATION, PropertyDiscovery::STATUS_REFERRED_VALUATION, PropertyDiscovery::STATUS_UNDER_VALUATION, PropertyDiscovery::STATUS_AWAITING_AC_APPROVAL])->count()];
            $kpis[] = ['label' => 'Awaiting AC approval', 'value' => (clone $query)->where('status', PropertyDiscovery::STATUS_AWAITING_AC_APPROVAL)->count()];
            $kpis[] = ['label' => 'Registered', 'value' => (clone $query)->whereNotNull('property_id')->where('property_id', '!=', '')->count()];
        } else {
            $query = PaymentVerification::query();
            $this->applyDateFilter($request, $query, 'created_at');
            $this->applyReportFilters($request, $query, 'payment-queue');
            $kpis[] = ['label' => 'Pending', 'value' => (clone $query)->where('verification_status', 'Pending')->count()];
            $kpis[] = ['label' => 'Verified', 'value' => (clone $query)->whereIn('verification_status', ['Verified', 'Confirmed'])->count()];
            $kpis[] = ['label' => 'Amount claimed', 'value' => (float) (clone $query)->sum('amount_claimed')];
        }

        return $kpis;
    }

    private function dataset(string $kind, Request $request): array
    {
        $titles = [
            'bills' => 'Property Bills Register',
            'collections' => 'Collections Register',
            'enforcement' => 'Enforcement Task Register',
            'valuations' => 'Valuations Register',
            'discoveries' => 'Property Discovery Register',
            'payment-queue' => 'Payment Verification Queue',
        ];
        $title = $titles[$kind];

        if ($kind === 'bills') {
            $query = PropertyBill::query();
            $this->applyDateFilter($request, $query, 'date_logged');
            $this->applyReportFilters($request, $query, 'bills');
            $query->orderBy('tin')->orderByDesc('id');
            $this->applyReportSorting($query, $request, 'bills');
            $rows = $query->get()->map(fn ($b) => [
                'Property ID' => $b->property_id,
                'TIN' => $b->tin,
                'Reference' => $b->document_number ?? $b->bill_reference,
                'Taxpayer' => $b->taxpayer_name ?? $b->owner_name ?? $b->owner_id,
                'Total Due' => (float) ($b->total_tax_due ?? 0),
                'Payment Status' => $b->payment_status,
                'Recipient Type' => $b->recipient_type,
                'Status' => $b->case_status,
                'Date Logged' => $b->date_logged?->toDateString(),
            ])->toArray();

            return [$title, ['Property ID', 'TIN', 'Reference', 'Taxpayer', 'Total Due', 'Payment Status', 'Recipient Type', 'Status', 'Date Logged'], $rows];
        }

        if ($kind === 'collections') {
            $query = Payment::query()->with(['verifier:id,full_name', 'bill:id,property_id,tin']);
            $this->applyDateFilter($request, $query, 'verified_at');
            $this->applyReportFilters($request, $query, 'collections');
            $query->orderBy(
                \DB::raw('(SELECT `tin` FROM `property_bills` WHERE `property_bills`.`id` = `payments`.`bill_id` LIMIT 1)')
            )->orderByDesc('id');
            $this->applyReportSorting($query, $request, 'collections');
            $rows = $query->get()->map(fn ($p) => [
                'Property ID' => $p->bill?->property_id,
                'TIN' => $p->bill?->tin,
                'Document #' => $p->document_number,
                'Amount' => (float) $p->amount,
                'Payment Period' => $p->payment_period,
                'Receipt #' => $p->receipt_number,
                'Verified By' => $p->relationLoaded('verifier') ? $p->verifier?->full_name : null,
                'Verified At' => $p->verified_at?->toISOString(),
            ])->toArray();

            return [$title, ['Property ID', 'TIN', 'Document #', 'Amount', 'Payment Period', 'Receipt #', 'Verified By', 'Verified At'], $rows];
        }

        if ($kind === 'enforcement') {
            $query = Task::query()->with(['assignedTo:id,full_name', 'bill:id,property_id,tin'])->where('section', 'Enforcement');
            $this->applyDateFilter($request, $query, 'created_at');
            $this->applyReportFilters($request, $query, 'enforcement');
            $query->orderBy(
                \DB::raw('(SELECT `tin` FROM `property_bills` WHERE `property_bills`.`id` = `tasks`.`reference_id` LIMIT 1)')
            );
            $this->applyReportSorting($query, $request, 'enforcement');
            $rows = $query->get()->map(fn ($t) => [
                'Property ID' => $t->bill?->property_id,
                'TIN' => $t->bill?->tin,
                'Reference' => $t->task_reference,
                'Type' => $t->task_type,
                'Status' => $t->status,
                'Assigned To' => $t->relationLoaded('assignedTo') ? $t->assignedTo?->full_name : null,
                'Due Date' => $t->due_date?->toDateString(),
                'Created At' => $t->created_at?->toISOString(),
            ])->toArray();

            return [$title, ['Property ID', 'TIN', 'Reference', 'Type', 'Status', 'Assigned To', 'Due Date', 'Created At'], $rows];
        }

        if ($kind === 'valuations') {
            $query = Valuation::query()->with('valuationOfficer:id,full_name');
            $this->applyDateFilter($request, $query, 'created_at');
            $this->applyReportFilters($request, $query, 'valuations');
            $query->orderByDesc('id');
            $this->applyReportSorting($query, $request, 'valuations');
            $rows = $query->get()->map(fn ($v) => [
                'Reference' => $v->valuation_reference,
                'Property ID' => $v->property_id,
                'Owner' => $v->owner_name,
                'Status' => $v->status,
                'Assessed Value' => (float) $v->assessed_value,
                'Annual Tax' => (float) $v->annual_tax,
                'Officer' => $v->relationLoaded('valuationOfficer') ? $v->valuationOfficer?->full_name : null,
                'Created At' => $v->created_at?->toISOString(),
            ])->toArray();

            return [$title, ['Reference', 'Property ID', 'Owner', 'Status', 'Assessed Value', 'Annual Tax', 'Officer', 'Created At'], $rows];
        }

        if ($kind === 'discoveries') {
            $query = PropertyDiscovery::query()->with('discoverer:id,full_name');
            $this->applyDateFilter($request, $query, 'discovery_date');
            $this->applyReportFilters($request, $query, 'discoveries');
            $query->orderByDesc('id');
            $this->applyReportSorting($query, $request, 'discoveries');
            $rows = $query->get()->map(fn ($d) => [
                'Reference' => $d->discovery_reference,
                'Property ID' => $d->property_id ?: '— (unregistered)',
                'TIN' => $d->tin ?: '—',
                'Owner' => $d->owner_name ?: '—',
                'Address' => $d->property_address ?: '—',
                'Classification' => $d->property_classification ?: '—',
                'Value Declaration' => $d->value_declaration_type ?: '—',
                'Declared / Assessed' => $d->declared_assessed_value ?? $d->declared_value,
                'Documentary' => $d->documentary_value,
                'Official Assessed' => $d->official_assessed_value,
                'Path' => $d->decision_path ?: '—',
                'Status' => $d->status,
                'Discovered By' => $d->relationLoaded('discoverer') ? $d->discoverer?->full_name : '—',
                'Date' => $d->discovery_date?->toDateString(),
            ])->toArray();

            return [$title, ['Reference', 'Property ID', 'TIN', 'Owner', 'Address', 'Classification', 'Value Declaration', 'Declared / Assessed', 'Documentary', 'Official Assessed', 'Path', 'Status', 'Discovered By', 'Date'], $rows];
        }

        $query = PaymentVerification::query()->with('verifier:id,full_name');
        $this->applyDateFilter($request, $query, 'created_at');
        $this->applyReportFilters($request, $query, 'payment-queue');
        $query->orderBy('tin')->orderByDesc('id');
        $this->applyReportSorting($query, $request, 'payment-queue');
        $rows = $query->get()->map(fn ($v) => [
            'Property ID' => $v->property_id,
            'TIN' => $v->tin,
            'Document #' => $v->document_number,
            'Receipt #' => $v->receipt_number,
            'Amount Claimed' => (float) $v->amount_claimed,
            'Match Status' => $v->match_status,
            'Verification Status' => $v->verification_status,
            'Verified By' => $v->relationLoaded('verifier') ? $v->verifier?->full_name : null,
            'Created At' => $v->created_at?->toISOString(),
        ])->toArray();

        return [$title, ['Property ID', 'TIN', 'Document #', 'Receipt #', 'Amount Claimed', 'Match Status', 'Verification Status', 'Verified By', 'Created At'], $rows];
    }

    /**
     * Data scope for every report dataset, keyed by report kind.
     *
     * Custodians of the full register (System/Division scopes, Account
     * Manager) are unrestricted; everyone else is bounded to the records they
     * could open in the working UI — bills/payments via the canonical bill
     * scope, valuations/discoveries via the staffing scope.
     */
    private function applyReportScope($query, string $kind, User $user): void
    {
        $billIds = BillScopeService::visibleBillIds($user);

        if ($billIds === null) {
            return;
        }

        switch ($kind) {
            case 'bills':
                $query->whereIn('id', $billIds);

                return;

            case 'collections':
            case 'payment-queue':
                $query->whereIn('bill_id', $billIds);

                return;

            case 'enforcement':
                app(EnforcementTaskScopeService::class)->apply($query, $user, true);

                return;

            case 'valuations':
                $staffIds = $this->staffIdsFor($user);
                $query->where(function ($q) use ($billIds, $staffIds) {
                    $q->whereIn('bill_id', $billIds)
                        ->orWhere(function ($qq) use ($staffIds) {
                            $qq->whereNull('bill_id')->whereIn('valuation_officer_id', $staffIds);
                        });
                });

                return;

            case 'discoveries':
                app(PropertyRecordAccess::class)->scopeDiscoveries($query, $user);

                return;
        }
    }

    /** Active staff ids within the user's own/team/section data scope. */
    private function staffIdsFor(User $user): array
    {
        $scope = $user->scopeLevel();

        if ($scope === 'section') {
            return User::where('section_id', $user->section_id)->pluck('id')->all();
        }

        if ($scope === 'team') {
            return app(EnforcementTaskScopeService::class)->memberIdsFor($user);
        }

        return [$user->id];
    }

    /**
     * Additional report filters (beyond the shared date range) — applied both
     * to the on-screen list and to CSV/PDF exports.
     */
    private function applyReportFilters(Request $request, $query, string $kind)
    {
        // Every report surface (on-screen lists AND CSV/PDF exports, which all
        // share this filter builder) is data-scoped to the caller — a
        // section/team/own-scope user must not enumerate records they could not
        // open elsewhere. Custodians of the whole register stay unrestricted.
        $this->applyReportScope($query, $kind, $request->user());

        $map = [
            'bills' => [
                'case_status' => 'case_status',
                'payment_status' => 'payment_status',
                'recipient_type' => 'recipient_type',
                'logged_by' => 'account_staff_id',
                'assigned_to' => 'assigned_enforcement_officer_id',
            ],
            'collections' => [
                'verified_by' => 'verified_by',
            ],
            'enforcement' => [
                'status' => 'status',
                'assigned_to' => 'assigned_to',
            ],
            'valuations' => [
                'status' => 'status',
                'valuation_officer' => 'valuation_officer_id',
            ],
            'discoveries' => [
                'status' => 'status',
                'decision_path' => 'decision_path',
                'discovered_by' => 'discovered_by',
                'property_classification' => 'property_classification',
                'value_declaration_type' => 'value_declaration_type',
            ],
            'payment-queue' => [
                'verification_status' => 'verification_status',
                'match_status' => 'match_status',
            ],
        ];

        foreach ($map[$kind] ?? [] as $param => $column) {
            $value = $request->query($param);
            if ($value !== null && $value !== '') {
                $query->where($column, $value);
            }
        }
    }

    private function applySelectedColumns(string $kind, array $headers, array $rows, Request $request): array
    {
        $columns = [
            'bills' => [
                'property_id' => 'Property ID', 'tin' => 'TIN', 'document_number' => 'Reference',
                'taxpayer_name' => 'Taxpayer', 'total_tax_due' => 'Total Due', 'payment_status' => 'Payment Status',
                'recipient_type' => 'Recipient Type', 'case_status' => 'Status', 'date_logged' => 'Date Logged',
            ],
            'collections' => [
                'property_id' => 'Property ID', 'tin' => 'TIN', 'document_number' => 'Document #',
                'amount' => 'Amount', 'payment_period' => 'Payment Period', 'receipt_number' => 'Receipt #',
                'verified_by' => 'Verified By', 'verified_at' => 'Verified At',
            ],
            'enforcement' => [
                'property_id' => 'Property ID', 'tin' => 'TIN', 'task_reference' => 'Reference',
                'task_type' => 'Type', 'status' => 'Status', 'assigned_to' => 'Assigned To',
                'due_date' => 'Due Date', 'created_at' => 'Created At',
            ],
            'valuations' => [
                'valuation_reference' => 'Reference', 'property_id' => 'Property ID', 'owner_name' => 'Owner',
                'status' => 'Status', 'assessed_value' => 'Assessed Value', 'annual_tax' => 'Annual Tax',
                'valuation_officer' => 'Officer', 'created_at' => 'Created At',
            ],
            'discoveries' => [
                'discovery_reference' => 'Reference', 'property_id' => 'Property ID', 'tin' => 'TIN',
                'owner_name' => 'Owner', 'property_address' => 'Address', 'property_classification' => 'Classification',
                'value_declaration_type' => 'Value Declaration', 'declared_assessed_value' => 'Declared / Assessed',
                'documentary_value' => 'Documentary', 'official_assessed_value' => 'Official Assessed',
                'decision_path' => 'Path', 'status' => 'Status', 'discovered_by' => 'Discovered By',
                'discovery_date' => 'Date',
            ],
            'payment-queue' => [
                'property_id' => 'Property ID', 'tin' => 'TIN', 'document_number' => 'Document #',
                'receipt_number' => 'Receipt #', 'amount_claimed' => 'Amount Claimed', 'match_status' => 'Match Status',
                'verification_status' => 'Verification Status', 'verified_by' => 'Verified By', 'created_at' => 'Created At',
            ],
        ][$kind];

        $selected = $request->query('columns');
        if ($selected === null) {
            return [$headers, $rows];
        }

        $request->validate([
            'columns' => ['required', 'array', 'min:1'],
            'columns.*' => ['required', 'string', Rule::in(array_keys($columns))],
        ]);
        $selectedLabels = array_intersect_key($columns, array_flip($selected));
        $selectedHeaders = array_values($selectedLabels);
        $filteredRows = array_map(
            fn (array $row) => array_intersect_key($row, array_flip($selectedHeaders)),
            $rows
        );

        return [$selectedHeaders, $filteredRows];
    }

    private function reportingPeriod(Request $request): string
    {
        if ($request->filled('start_date') || $request->filled('end_date')) {
            return ($request->query('start_date') ?: 'Beginning')
                .' to '.($request->query('end_date') ?: 'Present');
        }

        if ($request->filled('date')) {
            return (string) $request->query('date');
        }

        if ($request->filled('quarter')) {
            return strtoupper((string) $request->query('quarter')).' '.$request->query('year', now()->year);
        }

        if ($request->filled('month')) {
            return (string) $request->query('month');
        }

        if ($request->filled('year')) {
            return (string) $request->query('year');
        }

        $presets = [
            'today' => 'Today',
            'this_week' => 'This week',
            'last_7_days' => 'Last 7 days',
            'last_30_days' => 'Last 30 days',
            'this_month' => 'This month',
            'quarter' => 'Current quarter',
            'previous_quarter' => 'Previous quarter',
            'yearly' => 'Current year',
            'previous_year' => 'Previous year',
        ];

        return $presets[$request->query('filter')] ?? 'All available records';
    }

    private function reportFilename(string $kind, string $format, Request $request): string
    {
        $period = $request->query('start_date') && $request->query('end_date')
            ? $request->query('start_date').'_to_'.$request->query('end_date')
            : ($request->query('date') ?: $request->query('filter') ?: date('Y-m-d'));
        $safePeriod = preg_replace('/[^A-Za-z0-9_-]/', '_', $period);

        return 'RETD_'.ucwords(str_replace('-', '_', $kind)).'_Report_'.$safePeriod.'.'.$format;
    }

    private function filterContext(Request $request): string
    {
        $parts = [];
        $labels = [
            'filter' => 'Period preset',
            'date' => 'Date',
            'month' => 'Month',
            'quarter' => 'Quarter',
            'year' => 'Year',
            'start_date' => 'From',
            'end_date' => 'To',
            'status' => 'Status',
            'case_status' => 'Case status',
            'payment_status' => 'Payment status',
            'recipient_type' => 'Recipient type',
            'logged_by' => 'Logged by',
            'assigned_to' => 'Assigned to',
            'verified_by' => 'Verified by',
            'assigned_to_id' => 'Assigned to',
            'valuation_officer' => 'Valuation officer',
            'verification_status' => 'Verification status',
            'match_status' => 'Match status',
            'decision_path' => 'Decision path',
            'discovered_by' => 'Discovered by',
            'property_classification' => 'Property classification',
            'value_declaration_type' => 'Value declaration',
        ];
        foreach ($labels as $key => $label) {
            if ($request->filled($key)) {
                $parts[] = "{$label}: {$request->query($key)}";
            }
        }

        return $parts ? implode(' | ', $parts) : 'All records';
    }

    private function exportTitle(string $title, Request $request): string
    {
        $context = $this->filterContext($request);

        return $title.' — '.$context;
    }

    private function toCsv(string $title, array $headers, array $rows, $user, Request $request, array $kpis = []): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        $this->writeCsvRow($out, [$this->exportTitle($title, $request)]);
        $this->writeCsvRow($out, ['Generated '.now('Africa/Monrovia')->format('Y-m-d H:i').' by '.$user->full_name]);
        $this->writeCsvRow($out, ['Endpoint', $request->path()]);
        $this->writeCsvRow($out, ['Summary: '.count($rows).' record(s)', 'Filters: '.$this->filterContext($request)]);
        $this->writeCsvRow($out, []);
        if ($kpis) {
            $this->writeCsvRow($out, ['KPI', 'Value']);
            foreach ($kpis as $k) {
                $this->writeCsvRow($out, [$k['label'], $k['value']]);
            }
            $this->writeCsvRow($out, []);
        }
        $this->writeCsvRow($out, $headers);
        foreach ($rows as $row) {
            $this->writeCsvRow($out, array_values($row));
        }
        $this->writeCsvRow($out, []);
        $this->writeCsvRow($out, ['Total records', count($rows)]);
        rewind($out);

        return stream_get_contents($out);
    }

    private function toPdfHtml(string $title, array $headers, array $rows, $user, Request $request, array $kpis = []): string
    {
        $heading = $this->exportTitle($title, $request);
        $meta = 'Generated '.now('Africa/Monrovia')->format('Y-m-d H:i').' by '.e($user->full_name ?? 'System');
        $meta .= ' · Endpoint '.$request->path().' · Summary: '.count($rows).' record(s) · Filters: '.$this->escape($this->filterContext($request));

        $head = '<tr>'.collect($headers)->map(fn ($h) => '<th>'.e($h).'</th>')->join('').'</tr>';
        $body = collect($rows)->map(fn ($row) => '<tr>'.collect($row)->map(fn ($v) => '<td>'.e((string) ($v ?? '')).'</td>')->join('').'</tr>')->join('');

        $kpiBand = collect($kpis)->map(fn ($k) => '<div style="display:inline-block;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;padding:6px 10px;margin:0 4px 6px 0"><span style="color:#475569;font-size:8px;display:block">'.e($k['label']).'</span><span style="font-size:12px;font-weight:800;color:#0f172a">'.e((string) $k['value']).'</span></div>')->join('');

        $html = <<<'HTML'
        <!DOCTYPE html>
        <html><head><meta charset="utf-8"><style>
        @page { size: A4 landscape; margin: 14mm 10mm 18mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; }
        h1 { font-size: 15px; margin: 0 0 2px 0; }
        .meta { font-size: 9px; color: #6b7280; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th { background: #111827; color: #fff; padding: 5px 6px; text-align: left; font-size: 9px; }
        td { padding: 4px 6px; border-bottom: 1px solid #e5e7eb; }
        tr:nth-child(even) td { background: #f9fafb; }
        </style></head>
        <body>
        <h1>__TITLE__</h1>
        <div class="meta">__META__</div>
        <div>__KPIBAND__</div>
        <table><thead>__HEAD__</thead><tbody>__BODY__</tbody></table>
        <div class="meta">Total records: __COUNT__</div>
        <script type="text/php">
            if (isset($pdf)) {
                $font = $fontMetrics->get_font("DejaVu Sans", "normal");
                $pdf->page_text(400, $pdf->get_height() - 16, "Page {PAGE_NUM} of {PAGE_COUNT}", $font, 8, array(0.35, 0.41, 0.51));
                $pdf->page_text(30, $pdf->get_height() - 16, "RETD Report", $font, 8, array(0.35, 0.41, 0.51));
            }
        </script>
        </body></html>
        HTML;

        return strtr($html, [
            '__TITLE__' => $this->escape($heading),
            '__META__' => $meta,
            '__KPIBAND__' => $kpiBand,
            '__HEAD__' => $head,
            '__BODY__' => $body,
            '__COUNT__' => $this->escape((string) count($rows)),
        ]);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
