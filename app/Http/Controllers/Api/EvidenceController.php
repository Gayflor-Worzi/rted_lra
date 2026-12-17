<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EnforcementVisit;
use App\Models\EvidencePhoto;
use App\Models\PropertyBill;
use App\Models\PropertyDiscovery;
use App\Models\Task;
use App\Models\User;
use App\Models\Valuation;
use App\Services\AssignmentEligibilityService;
use App\Services\AuditService;
use App\Services\BillScopeService;
use App\Services\EnforcementTaskScopeService;
use App\Services\PropertyRecordAccess;
use App\Services\SyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Photo evidence capture — GPS + camera from field (mobile) or uploaded files
 * (web). Photos are stored under storage/app/evidence; references link the shot
 * to a bill, task, visit or valuation. Property ID is always the source-system value.
 */
class EvidenceController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly SyncService $sync,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission(['enforcement.upload_evidence', 'payments.claim', 'valuation.create', 'valuation.view_history']), 403, 'Missing permission.');

        $query = EvidencePhoto::query()->with('officer:id,full_name')->orderByDesc('id');

        if ($billId = $request->query('bill_id')) {
            $query->where('bill_id', $billId);
        }
        if ($taskId = $request->query('task_id')) {
            $query->where('task_id', $taskId);
        }
        if ($visitId = $request->query('visit_id')) {
            $query->where('visit_id', $visitId);
        }
        if ($valuationId = $request->query('valuation_id')) {
            $query->where('valuation_id', $valuationId);
        }
        if ($discoveryId = $request->query('discovery_id')) {
            $query->where('discovery_id', $discoveryId);
        }
        if ($q = $request->query('q')) {
            $query->where(function ($b) use ($q) {
                $b->where('photo_reference', 'like', like_term($q))
                    ->orWhere('property_id', 'like', like_term($q));
            });
        }

        // Always apply data scope — no user can enumerate all evidence photos
        // regardless of their permissions. Officers see only their own photos +
        // bills they're authorized for; managers see their section/team.
        // System/division-wide evidence managers may browse the full store.
        if (! $this->isEvidenceManager($user)) {
            $query->where(function ($b) use ($user) {
                $b->where('officer_id', $user->id);
                if ($ids = $this->visibleBillIds($user)) {
                    $b->orWhereIn('bill_id', $ids);
                }
            });
        }

        $rows = $query->paginate($request->query('per_page', 20))->withQueryString();
        $rows->getCollection()->each(fn (EvidencePhoto $photo) => $photo->makeHidden('file_path'));

        return response()->json(['data' => $rows]);
    }

    /**
     * Upload one photo. Accepts a multipart `file`, a base64 `data_uri`, or a
     * device `path` reference (mobile may send a phone URI that the server cannot
     * access — stored as evidence of capture with the GPS stamp).
     */
    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission(['enforcement.upload_evidence', 'discovery.upload_photo', 'valuation.edit', 'valuation.create']), 403, 'Missing permission.');

        // Idempotency guard — replays of an already-committed offline transaction
        // (device retry / auto-resubmission) are short-circuited, never duplicated.
        $syncId = $this->sync->localId($request);
        if ($syncId && ($replay = $this->sync->findForReplay($user->id, $syncId))) {
            return $this->sync->replayResponse($replay);
        }

        $data = $request->validate([
            'photo_type' => ['required', Rule::in(EvidencePhoto::TYPES)],
            'file' => 'nullable|image|max:10240',
            'data_uri' => 'nullable|string',
            'path' => 'nullable|string|max:255',
            'local_transaction_id' => 'nullable|string|max:80',
            'bill_id' => 'nullable|integer|exists:property_bills,id',
            'task_id' => 'nullable|integer|exists:tasks,id',
            'visit_id' => 'nullable|integer|exists:enforcement_visits,id',
            'valuation_id' => 'nullable|integer|exists:valuations,id',
            'discovery_id' => 'nullable|integer|exists:property_discoveries,id',
            'property_id' => 'nullable|string|max:60',
            'gps_lat' => 'nullable|numeric',
            'gps_lng' => 'nullable|numeric',
            'gps_coordinate' => 'nullable|string|max:100',
            'captured_at' => 'nullable|date',
            'remarks' => 'nullable|string|max:2000',
        ]);

        abort_unless($data['bill_id'] ?? $data['task_id'] ?? $data['visit_id'] ?? $data['valuation_id'] ?? $data['discovery_id'] ?? null, 422, 'A bill, task, visit, valuation or discovery must be attached.');

        if (! $request->hasFile('file') && empty($data['data_uri']) && empty($data['path'])) {
            abort(422, 'A file, data_uri or path is required.');
        }

        $this->assertEvidenceReferencesInScope($data, $user);

        $filePath = null;
        $originalName = null;
        $mime = null;
        $size = null;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $originalName = $file->getClientOriginalName();
            $mime = $file->getMimeType();
            $size = $file->getSize();
            $filePath = $file->store('evidence', 'local');
        } elseif (! empty($data['data_uri'])) {
            [$mime, $bytes] = $this->decodeDataUri($data['data_uri']);
            $decodedSize = strlen($bytes);
            abort_if($decodedSize > 10240 * 1024, 422, 'Photo exceeds the 10 MB limit.');
            $name = 'evidence/'.Str::lower(Str::random(1)).'/'.date('Ymd_His').'_'.Str::random(16).'.'.Str::after($mime, '/');
            Storage::disk('local')->put($name, $bytes);
            $filePath = $name;
            $size = $decodedSize;
        } else {
            $filePath = $data['path']; // device path — reference only
        }

        $gps = $data['gps_coordinate'] ?? (isset($data['gps_lat'], $data['gps_lng'])
            ? trim($data['gps_lat'].','.$data['gps_lng'])
            : null);

        $propertyId = $data['property_id'] ?? null;
        if (! $propertyId && ! empty($data['task_id'])) {
            $task = Task::find($data['task_id']);
            $propertyId = $task?->reference_type === 'property_bill'
                ? PropertyBill::find($task->reference_id)?->property_id
                : null;
        }

        // Keys must match the migration columns exactly.
        $photo = DB::transaction(function () use ($data, $user, $propertyId, $filePath, $originalName, $mime, $size, $gps, $syncId) {
            $photo = EvidencePhoto::create([
                'photo_type' => $data['photo_type'],
                'bill_id' => $data['bill_id'] ?? null,
                'task_id' => $data['task_id'] ?? null,
                'visit_id' => $data['visit_id'] ?? null,
                'valuation_id' => $data['valuation_id'] ?? null,
                'discovery_id' => $data['discovery_id'] ?? null,
                'property_id' => $propertyId,
                'officer_id' => $user->id,
                'file_path' => $filePath,
                'original_name' => $originalName,
                'mime' => $mime,
                'size_bytes' => $size,
                'gps_coordinate' => $gps,
                'captured_at' => $data['captured_at'] ?? now(),
                'remarks' => $data['remarks'] ?? null,
            ]);

            $this->audit->record($photo, 'evidence.photo_uploaded', $user->id, [], [
                'photo_reference' => $photo->photo_reference,
                'photo_type' => $photo->photo_type,
            ]);

            if ($syncId) {
                $this->sync->record($user->id, $syncId, 'evidence', $photo->id, [
                    'id' => $photo->id,
                    'photo_reference' => $photo->photo_reference,
                ]);
            }

            return $photo;
        });

        return response()->json([
            'data' => [
                'id' => $photo->id,
                'photo_reference' => $photo->photo_reference,
                'photo_type' => $photo->photo_type,
                'gps_coordinate' => $photo->gps_coordinate,
                'captured_at' => $photo->captured_at,
            ],
            'message' => 'Evidence photo captured.',
        ], 201);
    }

    public function show(Request $request, EvidencePhoto $photo)
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission([
            'enforcement.upload_evidence', 'payments.verify', 'payments.claim',
            'valuation.create', 'valuation.review', 'valuation.approve', 'valuation.view_history',
            'discovery.upload_photo',
        ]), 403, 'Missing permission to view evidence.');
        abort_unless($this->canViewPhoto($photo, $user), 403, 'Photo is outside your scope.');

        $photo->load('officer:id,full_name');
        $photo->makeHidden('file_path');

        return response()->json(['data' => $photo]);
    }

    public function download(Request $request, EvidencePhoto $photo)
    {
        $user = $request->user();
        // The same read-level permissions the workspace endpoint uses to decide
        // which records (and therefore which evidence) a caller may receive.
        // Record-level authorization is enforced by canViewPhoto() below.
        abort_unless($user->hasAnyPermission([
            'tasks.view_own', 'tasks.view_section', 'tasks.view_division', 'tasks.view_history',
            'tasks.assign', 'enforcement.view_assignments',
            'enforcement.record_visit', 'enforcement.upload_evidence',
            'enforcement.bill_delivery', 'enforcement.visit', 'enforcement.payment_followup',
            'bills.view', 'payments.verify', 'payments.claim',
            'valuation.create', 'valuation.prepare', 'valuation.view_history',
            'valuation.property_registration', 'valuation.review', 'valuation.approve',
            'discovery.view', 'discovery.create', 'discovery.review', 'discovery.upload_photo',
            'discovery.aarm_review', 'discovery.property_registration', 'me.respond',
        ]), 403, 'Missing permission.');
        abort_unless($this->canViewPhoto($photo, $user), 403, 'Photo is outside your scope.');

        abort_unless(
            $photo->file_path
            && str_starts_with($photo->file_path, 'evidence/')
            && ! str_contains($photo->file_path, '..')
            && Storage::disk('local')->exists($photo->file_path),
            404,
            'Photo not found.',
        );

        return Storage::disk('local')->download($photo->file_path, $photo->photo_reference.'.jpg');
    }

    /** Record-level evidence access: owner officer, their supervisor, or authorized scope. */
    private function canViewPhoto(EvidencePhoto $photo, User $user): bool
    {
        // A user with a linked bill they're authorized for may view that photo.
        $authorizedBills = $this->visibleBillIds($user);

        $hasLinkedRecord = false;
        $canViewLinkedRecord = false;

        if ($photo->bill_id) {
            $hasLinkedRecord = true;
            $canViewLinkedRecord = $canViewLinkedRecord
                || $authorizedBills === null
                || in_array((int) $photo->bill_id, array_map('intval', $authorizedBills), true);
        }

        if ($photo->task_id) {
            $hasLinkedRecord = true;
            $task = Task::find($photo->task_id);
            $canViewLinkedRecord = $canViewLinkedRecord || ($task && $this->canViewTask($task, $user));
        }

        if ($photo->visit_id) {
            $hasLinkedRecord = true;
            $canViewLinkedRecord = $canViewLinkedRecord || EnforcementVisit::query()
                ->whereKey($photo->visit_id)
                ->where('officer_id', $user->id)
                ->exists();
        }

        if ($photo->valuation_id) {
            $hasLinkedRecord = true;
            $valuation = Valuation::find($photo->valuation_id);
            $canViewLinkedRecord = $canViewLinkedRecord || ($valuation && (
                $valuation->valuation_officer_id === $user->id
                || Task::where('reference_type', 'valuation')->where('reference_id', $valuation->id)
                    ->get()->contains(fn (Task $assignedTask) => $this->canViewTask($assignedTask, $user))
            ));
        }

        if ($photo->discovery_id) {
            $hasLinkedRecord = true;
            $discovery = PropertyDiscovery::find($photo->discovery_id);
            $canViewLinkedRecord = $canViewLinkedRecord || ($discovery && (
                $discovery->discovered_by === $user->id
                || $discovery->current_owner_id === $user->id
                || Task::where('reference_type', 'property_discovery')->where('reference_id', $discovery->id)
                    ->get()->contains(fn (Task $assignedTask) => $this->canViewTask($assignedTask, $user))
            ));
        }

        if ($hasLinkedRecord) {
            return $canViewLinkedRecord || $this->isEvidenceManager($user);
        }

        // Unlinked legacy evidence remains scoped to its recording officer/team.
        if ($photo->officer_id === $user->id) {
            return true;
        }
        if ($user->scopeLevel() === 'team' && $photo->officer_id) {
            return User::where('id', $photo->officer_id)->where('supervisor_id', $user->id)->exists();
        }

        // Evidence managers (division/system) see everything.
        if ($this->isEvidenceManager($user)) {
            return true;
        }

        return false;
    }

    private function canViewTask(Task $task, User $user): bool
    {
        if (! AssignmentEligibilityService::canViewTaskType($user, $task->task_type)) {
            return false;
        }

        if ($user->isSystemAdministrator() || in_array($user->scopeLevel(), ['division', 'system'], true)) {
            return true;
        }

        if (in_array($task->task_type, [
            Task::TYPE_BILL_DELIVERY,
            Task::TYPE_PAYMENT_FOLLOWUP,
            Task::TYPE_ENFORCEMENT_VISIT,
        ], true)) {
            return app(EnforcementTaskScopeService::class)->canViewTask($task, $user);
        }

        if ($user->scopeLevel() === 'section') {
            return $task->assigned_to
                && User::where('id', $task->assigned_to)->where('section_id', $user->section_id)->where('is_active', true)->exists();
        }

        if ($user->scopeLevel() === 'team') {
            return $task->assigned_to === $user->id
                || ($task->assigned_to && User::where('id', $task->assigned_to)
                    ->where('supervisor_id', $user->id)->where('is_active', true)->exists());
        }

        return $task->assigned_to == $user->id || $task->assigned_by == $user->id;
    }

    /**
     * Every reference supplied with an upload must independently be visible to
     * the caller; an authorized task must not be used to attach a photo to an
     * unrelated restricted bill, visit, valuation, or discovery.
     */
    private function assertEvidenceReferencesInScope(array $data, User $user): void
    {
        if (isset($data['bill_id'])) {
            $visibleBills = $this->visibleBillIds($user);
            abort_unless(
                $visibleBills === null || in_array((int) $data['bill_id'], array_map('intval', $visibleBills), true),
                403,
                'Bill is outside your data scope.',
            );
        }

        if (isset($data['task_id'])) {
            $task = Task::findOrFail($data['task_id']);
            abort_unless($this->canViewTask($task, $user), 403, 'Task is outside your data scope.');
        }

        if (isset($data['visit_id'])) {
            $visit = EnforcementVisit::findOrFail($data['visit_id']);
            abort_unless(
                $visit->officer_id === $user->id || $this->isEvidenceManager($user),
                403,
                'Visit is outside your data scope.',
            );
        }

        if (isset($data['valuation_id'])) {
            $valuation = Valuation::findOrFail($data['valuation_id']);
            abort_unless(
                app(PropertyRecordAccess::class)->canViewValuation($valuation, $user),
                403,
                'Valuation is outside your data scope.',
            );
        }

        if (isset($data['discovery_id'])) {
            $discovery = PropertyDiscovery::findOrFail($data['discovery_id']);
            abort_unless(
                app(PropertyRecordAccess::class)->canViewDiscovery($discovery, $user),
                403,
                'Discovery is outside your data scope.',
            );
        }

        if (isset($data['task_id'], $data['bill_id'])) {
            $task = Task::findOrFail($data['task_id']);
            abort_unless(
                $task->reference_type === 'property_bill'
                && (int) $task->reference_id === (int) $data['bill_id'],
                422,
                'Bill reference does not match the selected task.',
            );
        }

        if (isset($data['visit_id'], $data['task_id'])) {
            $visit = EnforcementVisit::findOrFail($data['visit_id']);
            abort_unless((int) $visit->task_id === (int) $data['task_id'], 422, 'Visit reference does not match the selected task.');
        }

        if (isset($data['visit_id'], $data['bill_id'])) {
            $visit = EnforcementVisit::findOrFail($data['visit_id']);
            abort_unless((int) $visit->bill_id === (int) $data['bill_id'], 422, 'Visit reference does not match the selected bill.');
        }

        foreach ([
            'valuation_id' => 'valuation',
            'discovery_id' => 'property_discovery',
        ] as $field => $referenceType) {
            if (isset($data[$field], $data['task_id'])) {
                $task = Task::findOrFail($data['task_id']);
                abort_unless(
                    $task->reference_type === $referenceType
                    && (int) $task->reference_id === (int) $data[$field],
                    422,
                    'Task reference does not match the selected record.',
                );
            }
        }
    }

    /** Evidence managers (division/system scope) cross-check any record. */
    private function isEvidenceManager(User $user): bool
    {
        return in_array($user->scopeLevel(), ['division', 'system'], true);
    }

    /** @see BillScopeService::visibleBillIds() */
    private function visibleBillIds(User $user): ?array
    {
        return BillScopeService::visibleBillIds($user);
    }

    private function decodeDataUri(string $dataUri): array
    {
        if (str_contains($dataUri, ';base64,')) {
            [, $b64] = explode(';base64,', $dataUri, 2);
            $mime = Str::before(Str::after($dataUri, 'data:'), ';');
        } elseif (str_starts_with($dataUri, 'base64,')) {
            $b64 = Str::after($dataUri, 'base64,');
            $mime = 'image/jpeg';
        } else {
            $b64 = $dataUri;
            $mime = 'image/jpeg';
        }

        $bytes = base64_decode(trim($b64), true);
        if ($bytes === false) {
            abort(422, 'Invalid base64 image data.');
        }

        return [$mime, $bytes];
    }
}
