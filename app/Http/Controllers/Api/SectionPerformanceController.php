<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Section;
use App\Models\StaffTarget;
use App\Models\User;
use App\Services\AuditService;
use App\Services\SectionPerformanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SectionPerformanceController extends Controller
{
    public function __construct(
        private readonly SectionPerformanceService $performance,
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('performance.view'), 403, 'Missing permission: performance.view');

        $data = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'section_id' => ['nullable', 'integer', Rule::exists('sections', 'id')],
            'metric' => ['nullable', 'string', Rule::in(StaffTarget::sectionMetricValues())],
        ]);
        abort_if(($data['start_date'] ?? null) xor ($data['end_date'] ?? null), 422, 'Select both dates to filter by a target period.');

        return response()->json([
            'data' => $this->performance->summary(
                $actor,
                $data['start_date'] ?? null,
                $data['end_date'] ?? null,
                isset($data['section_id']) ? (int) $data['section_id'] : null,
                $data['metric'] ?? null,
                $actor->hasAnyPermission(['targets.create', 'targets.approve']),
            ),
        ]);
    }

    public function store(Request $request)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('performance.view') && $actor->canPermission('targets.create'), 403);

        $data = $request->validate([
            'section_id' => ['required', 'integer', Rule::exists('sections', 'id')],
            'metric' => ['required', 'string'],
            'target_value' => ['required', 'numeric', 'min:0'],
            'measurement_unit' => ['required', 'string', 'max:50'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'frequency' => ['nullable', Rule::in(StaffTarget::FREQUENCIES)],
            'period' => ['nullable', 'string', 'max:20'],
        ]);

        $section = $this->authorizedSection($actor, (int) $data['section_id']);
        $this->assertMetricForSection($section, $data['metric']);

        $target = StaffTarget::create([
            'target_scope' => 'section',
            'section_id' => $section->id,
            'user_id' => null,
            'metric' => $data['metric'],
            'target_value' => $data['target_value'],
            'achieved_value' => 0,
            'measurement_unit' => $data['measurement_unit'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'frequency' => $data['frequency'] ?? 'Monthly',
            'period' => $data['period'] ?? $this->periodLabel($data['start_date'], $data['end_date']),
            'status' => 'Draft',
            'created_by' => $actor->id,
        ]);

        $this->audit->record($target, 'performance.section_target.created', $actor->id, [], [
            'section_id' => $section->id,
            'metric' => $target->metric,
            'target_value' => (float) $target->target_value,
            'measurement_unit' => $target->measurement_unit,
            'start_date' => $target->start_date->toDateString(),
            'end_date' => $target->end_date->toDateString(),
            'status' => $target->status,
        ]);

        return response()->json([
            'data' => [
                'id' => $target->id,
                'section_id' => $target->section_id,
                'metric' => $target->metric,
                'target_value' => (float) $target->target_value,
                'measurement_unit' => $target->measurement_unit,
                'start_date' => $target->start_date->toDateString(),
                'end_date' => $target->end_date->toDateString(),
                'status' => $target->status,
            ],
            'message' => 'Section target created as a draft.',
        ], 201);
    }

    public function approve(Request $request, StaffTarget $target)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('performance.view') && $actor->canPermission('targets.approve'), 403);
        abort_unless($target->target_scope === 'section', 404);
        abort_unless($target->status === 'Draft', 422, 'Only a draft section target can be approved.');
        $this->authorizedSection($actor, (int) $target->section_id);

        DB::transaction(function () use ($actor, $target): void {
            Section::query()->whereKey($target->section_id)->lockForUpdate()->firstOrFail();
            $conflict = StaffTarget::query()
                ->where('target_scope', 'section')
                ->where('status', 'Approved')
                ->where('section_id', $target->section_id)
                ->where('metric', $target->metric)
                ->whereKeyNot($target->id)
                ->whereDate('start_date', '<=', $target->end_date->toDateString())
                ->whereDate('end_date', '>=', $target->start_date->toDateString())
                ->exists();
            abort_if($conflict, 422, 'An approved section target already conflicts with this metric and period.');

            $target->approve($actor);
        });
        $this->audit->record($target, 'performance.section_target.approved', $actor->id, [
            'status' => 'Draft',
        ], [
            'status' => $target->status,
            'section_id' => $target->section_id,
            'metric' => $target->metric,
            'target_value' => (float) $target->target_value,
            'measurement_unit' => $target->measurement_unit,
            'start_date' => $target->start_date->toDateString(),
            'end_date' => $target->end_date->toDateString(),
        ]);

        return response()->json(['message' => 'Section target approved.']);
    }

    public function update(Request $request, StaffTarget $target)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('performance.view') && $actor->canPermission('targets.edit'), 403);
        abort_unless($target->target_scope === 'section', 404);
        abort_if(in_array($target->status, ['Approved', 'Archived'], true), 422, 'Approved section targets cannot be edited directly.');
        $section = $this->authorizedSection($actor, (int) $target->section_id);

        $data = $request->validate([
            'metric' => ['sometimes', 'required', 'string'],
            'target_value' => ['sometimes', 'required', 'numeric', 'min:0'],
            'measurement_unit' => ['sometimes', 'required', 'string', 'max:50'],
            'start_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'frequency' => ['sometimes', Rule::in(StaffTarget::FREQUENCIES)],
            'period' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);

        $metric = $data['metric'] ?? $target->metric;
        $this->assertMetricForSection($section, $metric);
        $before = $target->only(['metric', 'target_value', 'measurement_unit', 'start_date', 'end_date', 'frequency', 'period']);
        $target->update($data);
        $this->audit->record($target, 'performance.section_target.updated', $actor->id, $before, $target->only(array_keys($before)));

        return response()->json(['message' => 'Section target updated.']);
    }

    public function archive(Request $request, StaffTarget $target)
    {
        $actor = $request->user();
        abort_unless($actor->canPermission('performance.view') && $actor->canPermission('targets.approve'), 403);
        abort_unless($target->target_scope === 'section', 404);
        $this->authorizedSection($actor, (int) $target->section_id);

        $before = ['status' => $target->status];
        $target->update(['status' => 'Archived']);
        $this->audit->record($target, 'performance.section_target.archived', $actor->id, $before, ['status' => $target->status]);

        return response()->json(['message' => 'Section target archived.']);
    }

    private function authorizedSection(User $actor, int $sectionId): Section
    {
        abort_unless(in_array($sectionId, $this->performance->visibleSectionIds($actor), true), 403, 'Section is outside your authorized scope.');

        $section = Section::query()->whereKey($sectionId)->firstOrFail();
        abort_unless($section->is_active && ! in_array($section->code, ['MGT', 'SYS'], true), 422, 'Targets require an active operational section.');

        return $section;
    }

    private function assertMetricForSection(Section $section, string $metric): void
    {
        abort_unless(
            StaffTarget::supportsSectionMetric($section->code, $metric),
            422,
            'This metric is not supported for the selected section.'
        );
    }

    private function periodLabel(string $start, string $end): string
    {
        return $start.' to '.$end;
    }
}
