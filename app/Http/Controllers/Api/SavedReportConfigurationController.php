<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SavedReportConfiguration;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SavedReportConfigurationController extends Controller
{
    private const REGISTER_PERMISSIONS = [
        'bills' => ['reports.view'],
        'collections' => ['reports.view'],
        'enforcement' => ['reports.view', 'enforcement.view_assignments'],
        'valuations' => ['reports.view', 'valuation.view_history'],
        'discoveries' => ['reports.view', 'discovery.view', 'discovery.create'],
        'payment-queue' => ['reports.view', 'payments.view_queue', 'payments.view_history'],
    ];

    private const ANALYTICS_PERMISSIONS = [
        'tasks' => ['tasks.view_division', 'tasks.view_section', 'tasks.view_own'],
        'bills' => ['bills.view', 'enforcement.bill_delivery'],
        'collections' => ['reports.view', 'bills.view'],
        'payments' => ['payments.view_queue', 'payments.view_history'],
        'discoveries' => ['discovery.view', 'discovery.create'],
        'valuations' => ['valuation.view_history', 'valuation.review', 'valuation.create'],
        'visits' => ['enforcement.view_assignments', 'enforcement.record_visit'],
        'targets' => ['targets.view'],
    ];

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(
            $user->hasAnyPermission(['reports.view', 'dashboard.view_own', 'dashboard.view_section', 'dashboard.view_division']),
            403,
            'Missing report view permission.'
        );

        $validated = $request->validate([
            'report_type' => ['sometimes', Rule::in(['register', 'analytics'])],
            'report_key' => ['sometimes', 'string', 'max:40'],
        ]);

        $query = SavedReportConfiguration::query()
            ->where('user_id', $user->id)
            ->orderBy('name');

        if (isset($validated['report_type'])) {
            $query->where('report_type', $validated['report_type']);
        }
        if (isset($validated['report_key'])) {
            $query->where('report_key', $validated['report_key']);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request)
    {
        $data = $this->validatedConfiguration($request);
        $this->authorizeConfiguration($request->user(), $data['report_type'], $data['report_key']);

        $saved = SavedReportConfiguration::create([
            ...$data,
            'user_id' => $request->user()->id,
        ]);

        return response()->json(['data' => $saved, 'message' => 'Report configuration saved.'], 201);
    }

    public function update(Request $request, SavedReportConfiguration $savedReport)
    {
        $this->authorizeOwner($request->user(), $savedReport);
        $data = $this->validatedConfiguration($request, $savedReport);
        $this->authorizeConfiguration($request->user(), $data['report_type'], $data['report_key']);
        $savedReport->update($data);

        return response()->json(['data' => $savedReport->refresh(), 'message' => 'Report configuration updated.']);
    }

    public function destroy(Request $request, SavedReportConfiguration $savedReport)
    {
        $this->authorizeOwner($request->user(), $savedReport);
        $savedReport->delete();

        return response()->json(['message' => 'Report configuration deleted.']);
    }

    private function validatedConfiguration(Request $request, ?SavedReportConfiguration $existing = null): array
    {
        $userId = $request->user()->id;
        $reportType = (string) $request->input('report_type', $existing?->report_type);
        $allowedKeys = $reportType === 'register'
            ? array_keys(self::REGISTER_PERMISSIONS)
            : array_keys(self::ANALYTICS_PERMISSIONS);

        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('saved_report_configurations', 'name')
                    ->where(fn ($query) => $query
                        ->where('user_id', $userId)
                        ->where('report_type', $reportType)
                        ->where('report_key', $request->input('report_key', $existing?->report_key)))
                    ->ignore($existing?->id),
            ],
            'report_type' => ['required', Rule::in(['register', 'analytics'])],
            'report_key' => ['required', 'string', Rule::in($allowedKeys)],
            'configuration' => [
                'required',
                'array:quick,startDate,endDate,filters,sort,columns,range,from,to,staffId,section,propertyId,tin,docNum,classification,propertyType,taxPeriod,deliveryStatus,paymentStatus,groupBy,pie,compare',
            ],
            'configuration.quick' => ['sometimes', 'nullable', 'string', Rule::in(['', 'today', 'last_7_days', 'last_30_days', 'this_week', 'this_month', 'quarter', 'previous_quarter', 'yearly', 'previous_year'])],
            'configuration.startDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'configuration.endDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'configuration.filters' => ['sometimes', 'array', 'max:20'],
            'configuration.filters.*' => ['nullable', 'string', 'max:255'],
            'configuration.sort' => ['sometimes', 'array:key,direction'],
            'configuration.sort.key' => ['nullable', 'string', 'max:80'],
            'configuration.sort.direction' => ['required_with:configuration.sort', Rule::in(['asc', 'desc'])],
            'configuration.columns' => ['sometimes', 'array', 'max:20'],
            'configuration.columns.*' => ['string', 'max:80'],
            'configuration.range' => ['sometimes', Rule::in(['today', 'yesterday', 'last_7_days', 'last_30_days', 'week', 'month', 'quarter', 'previous_quarter', 'year', 'previous_year', 'custom'])],
            'configuration.from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'configuration.to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'configuration.staffId' => ['sometimes', 'nullable', 'integer'],
            'configuration.section' => ['sometimes', 'nullable', 'string', 'max:100'],
            'configuration.propertyId' => ['sometimes', 'nullable', 'string', 'max:100'],
            'configuration.tin' => ['sometimes', 'nullable', 'string', 'max:100'],
            'configuration.docNum' => ['sometimes', 'nullable', 'string', 'max:100'],
            'configuration.classification' => ['sometimes', 'nullable', 'string', 'max:100'],
            'configuration.propertyType' => ['sometimes', 'nullable', 'string', 'max:100'],
            'configuration.taxPeriod' => ['sometimes', 'nullable', 'string', 'max:40'],
            'configuration.deliveryStatus' => ['sometimes', 'nullable', 'string', 'max:100'],
            'configuration.paymentStatus' => ['sometimes', 'nullable', 'string', 'max:100'],
            'configuration.groupBy' => ['sometimes', 'nullable', 'string', 'max:60'],
            'configuration.pie' => ['sometimes', 'nullable', 'string', 'max:60'],
            'configuration.compare' => ['sometimes', 'boolean'],
        ]);

        $configuration = $data['configuration'];
        $start = $data['report_type'] === 'register'
            ? ($configuration['startDate'] ?? null)
            : (($configuration['range'] ?? null) === 'custom' ? ($configuration['from'] ?? null) : null);
        $end = $data['report_type'] === 'register'
            ? ($configuration['endDate'] ?? null)
            : (($configuration['range'] ?? null) === 'custom' ? ($configuration['to'] ?? null) : null);

        if ($start && $end && $start > $end) {
            $field = $data['report_type'] === 'register' ? 'configuration.endDate' : 'configuration.to';
            throw ValidationException::withMessages([
                $field => 'The end date must be on or after the start date.',
            ]);
        }

        return $data;
    }

    private function authorizeConfiguration(User $user, string $reportType, string $reportKey): void
    {
        $permissions = $reportType === 'register'
            ? self::REGISTER_PERMISSIONS[$reportKey]
            : self::ANALYTICS_PERMISSIONS[$reportKey];

        abort_unless($user->hasAnyPermission($permissions), 403, 'You cannot save this report configuration.');
    }

    private function authorizeOwner(User $user, SavedReportConfiguration $savedReport): void
    {
        abort_unless((int) $savedReport->user_id === (int) $user->id, 404);
    }
}
