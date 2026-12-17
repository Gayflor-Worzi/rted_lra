<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EnforcementVisit;
use App\Models\EvidencePhoto;
use App\Models\GpsLocationHistory;
use App\Models\PropertyBill;
use App\Models\PropertyDiscovery;
use App\Models\SyncTransaction;
use App\Models\Task;
use App\Models\Valuation;
use App\Services\AssignmentEligibilityService;
use App\Services\DiscoveryPresenter;
use App\Services\StatusEnumeration;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Offline-first sync ledger — lets the mobile Sync tab reconcile which of its
 * transactions the central server has already accepted (and which were replays).
 */
class SyncController extends Controller
{
    private const REQUIRED = [
        'tasks.view_own',
        'enforcement.record_visit',
        'discovery.create',
        'valuation.create',
        'payments.claim',
        'enforcement.upload_evidence',
        'bills.amend_document',
        'bills.amend_penalty_interest',
    ];

    public function transactions(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission(self::REQUIRED), 403, 'Missing permission.');

        $rows = SyncTransaction::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(min((int) $request->query('per_page', 100), 300))
            ->get()
            ->map(fn (SyncTransaction $t) => [
                'id' => $t->id,
                'local_transaction_id' => $t->local_transaction_id,
                'entity_type' => $t->entity_type,
                'entity_id' => $t->entity_id,
                'status' => $t->status,
                'synced_at' => $t->synced_at?->toISOString(),
            ]);

        return response()->json([
            'data' => [
                'counts' => [
                    'visit' => SyncTransaction::where('user_id', $user->id)->where('entity_type', 'visit')->count(),
                    'discovery' => SyncTransaction::where('user_id', $user->id)->where('entity_type', 'discovery')->count(),
                    'valuation' => SyncTransaction::where('user_id', $user->id)->where('entity_type', 'valuation')->count(),
                    'receipt' => SyncTransaction::where('user_id', $user->id)->where('entity_type', 'receipt')->count(),
                    'action' => SyncTransaction::where('user_id', $user->id)->where('entity_type', 'action')->count(),
                    'engagement' => SyncTransaction::where('user_id', $user->id)->where('entity_type', 'engagement')->count(),
                    'bill_amendment' => SyncTransaction::where('user_id', $user->id)->where('entity_type', 'bill_amendment')->count(),
                ],
                'transactions' => $rows,
            ],
        ]);
    }

    public function workspace(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasAnyPermission([
            'tasks.view_own', 'discovery.view', 'discovery.create', 'valuation.view_history',
            'valuation.create', 'valuation.review', 'enforcement.record_visit', 'bills.view',
            'notifications.view', 'gps.capture', 'gps.certify',
        ]), 403, 'Missing permission for workspace synchronization.');

        $cursor = trim((string) $request->query('cursor', ''));
        $snapshotCursor = trim((string) $request->query('snapshot', ''));
        try {
            $since = $cursor !== '' ? Carbon::parse($cursor) : null;
            $snapshot = $snapshotCursor !== '' ? Carbon::parse($snapshotCursor) : now();
        } catch (\Throwable) {
            abort(422, 'Invalid workspace synchronization cursor.');
        }

        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min((int) $request->query('per_page', 100), 500));
        $offset = ($page - 1) * $perPage;
        $hasMore = [];
        $finishPage = function ($rows, string $key) use (&$hasMore, $perPage) {
            $hasMore[$key] = $rows->count() > $perPage;

            return $rows->take($perPage)->values();
        };
        $applyWindow = function ($query) use ($since, $snapshot) {
            $query->where('updated_at', '<=', $snapshot);
            if ($since) {
                $query->where('updated_at', '>=', $since);
            }
        };

        $canViewTasks = $user->hasAnyPermission([
            'tasks.view_own', 'tasks.assign', 'enforcement.view_assignments',
            'enforcement.bill_delivery', 'enforcement.visit', 'enforcement.payment_followup',
            'payments.verify', 'valuation.view_history', 'valuation.prepare', 'valuation.create',
            'valuation.review', 'valuation.approve', 'valuation.property_registration',
            'discovery.view', 'discovery.create', 'discovery.review', 'discovery.aarm_review',
            'discovery.property_registration', 'me.respond',
        ]);
        $canViewDiscoveries = $user->hasAnyPermission([
            'discovery.view', 'discovery.create', 'discovery.review',
            'discovery.aarm_review', 'discovery.property_registration',
        ]);
        $canViewValuations = $user->hasAnyPermission([
            'valuation.view_history', 'valuation.create', 'valuation.prepare',
            'valuation.review', 'valuation.approve', 'valuation.property_registration',
        ]);
        $canViewVisits = $user->hasAnyPermission(['enforcement.record_visit', 'enforcement.view_assignments']);
        $canViewBills = $user->hasAnyPermission([
            'bills.view', 'bills.amend_document', 'payments.verify',
            'enforcement.record_visit', 'enforcement.view_assignments',
        ]);
        $viewableTypes = AssignmentEligibilityService::viewableTypes($user);
        $taskScope = function ($query) use ($user, $viewableTypes, $canViewTasks) {
            if (! $canViewTasks) {
                $query->whereRaw('1 = 0');

                return;
            }
            $query->where(function ($q) use ($user) {
                $q->where('assigned_to', $user->id);
                if ($user->isSystemAdministrator()) {
                    $q->orWhereNull('assigned_to');
                }
            });
            if ($viewableTypes !== null) {
                $query->whereIn('task_type', $viewableTypes);
            }
        };
        $activeTaskIds = Task::query()->where($taskScope)->orderBy('id')->pluck('id')->all();
        $tasks = Task::query()->with(['assignedTo:id,full_name', 'assignedBy:id,full_name', 'history', 'engagements.officer:id,full_name'])
            ->where($taskScope)
            ->where($applyWindow)
            ->orderBy('updated_at')->orderBy('id')
            ->offset($offset)->limit($perPage + 1)->get();
        $tasks = $finishPage($tasks, 'tasks');

        $taskIds = array_values(array_unique(array_merge($activeTaskIds, $tasks->pluck('id')->all())));
        $propertyBillIds = Task::query()->whereIn('id', $taskIds)->where('reference_type', 'property_bill')
            ->pluck('reference_id')->filter()->unique()->all();
        $changedTaskIds = $tasks->pluck('id')->all();
        $assignedDiscoveryIds = Task::query()->whereIn('id', $taskIds)
            ->where('reference_type', 'property_discovery')->pluck('reference_id')->filter()->unique()->all();
        $changedDiscoveryIds = $tasks->where('reference_type', 'property_discovery')
            ->pluck('reference_id')->filter()->unique()->all();
        $assignedValuationIds = Task::query()->whereIn('id', $taskIds)
            ->where('reference_type', 'valuation')->pluck('reference_id')->filter()->unique()->all();
        $changedValuationIds = $tasks->where('reference_type', 'valuation')
            ->pluck('reference_id')->filter()->unique()->all();

        $taskPresenter = app(TaskController::class);
        $taskRecords = $tasks->map(function (Task $task) use ($taskPresenter) {
            $bill = $task->reference_type === 'property_bill'
                ? PropertyBill::with(['accountStaff:id,full_name', 'enforcementOfficer:id,full_name'])->find($task->reference_id)
                : null;
            $task->setRelation('bill', $bill);
            $task->setRelation('billEvidence', EvidencePhoto::query()
                ->where('task_id', $task->id)
                ->when($task->reference_type === 'property_bill', fn ($query) => $query->orWhere('bill_id', $task->reference_id))
                ->orderByDesc('captured_at')->orderByDesc('id')->get());
            $record = $taskPresenter->present($task);
            $record['property_bill'] = $record['bill'];
            $record['property_address'] = $record['bill']['property_address'] ?? null;
            $record['tin'] = $record['bill']['tin'] ?? null;
            $record['workspace_authorized'] = true;

            return $record;
        });

        $discoveries = PropertyDiscovery::query()
            ->with([
                'discoverer:id,full_name',
                'classifiedBy:id,full_name',
                'currentOwner:id,full_name',
                'aarmReviewedBy:id,full_name',
                'referredByUser:id,full_name',
                'acDecidedBy:id,full_name',
                'photos.officer:id,full_name',
                'evidence',
                'propertyRef:id,source_reference',
            ])
            ->where(function ($q) use ($user, $assignedDiscoveryIds, $canViewDiscoveries) {
                if (! $canViewDiscoveries) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->where('discovered_by', $user->id)
                    ->orWhere('current_owner_id', $user->id);
                $q->orWhereIn('id', $assignedDiscoveryIds);
            })
            ->where(function ($changes) use ($applyWindow, $changedDiscoveryIds) {
                $changes->where($applyWindow);
                if ($changedDiscoveryIds) {
                    $changes->orWhereIn('id', $changedDiscoveryIds);
                }
            })
            ->orderBy('updated_at')->orderBy('id')
            ->offset($offset)->limit($perPage + 1)->get();
        $discoveries = $finishPage($discoveries, 'discoveries');
        $discoveryPresenter = app(DiscoveryPresenter::class);
        $discoveryRecords = $discoveries->map(function (PropertyDiscovery $discovery) use ($discoveryPresenter, $assignedDiscoveryIds) {
            $record = $discoveryPresenter->present($discovery);
            $record['evidence'] = collect($record['evidence'] ?? [])->map(function (array $evidence) use ($discovery) {
                $model = $discovery->evidence->firstWhere('id', $evidence['id'] ?? null);
                $path = $model?->file_path;
                $available = (bool) ($path && Storage::disk('local')->exists($path));
                $evidence['source_type'] = 'property_discovery_evidence';
                $evidence['discovery_id'] = $discovery->id;
                $evidence['parent_record_type'] = 'discovery';
                $evidence['parent_record_id'] = $discovery->id;
                $evidence['download_url'] = $evidence['url'] ?? $evidence['download_url'] ?? null;
                $evidence['sha256'] = $available ? hash_file('sha256', Storage::disk('local')->path($path)) : null;
                $evidence['file_available'] = $available;
                if ($available) {
                    $evidence['size_bytes'] = $model->size_bytes ?: Storage::disk('local')->size($path);
                    $evidence['mime_type'] = $model->mime_type ?: Storage::disk('local')->mimeType($path);
                }

                return $evidence;
            })->all();
            if (in_array($discovery->id, $assignedDiscoveryIds)) {
                $record['workspace_authorized'] = true;
            }

            return $record;
        });

        $valuations = Valuation::query()
            ->with([
                'valuationOfficer:id,full_name',
                'descriptions',
                'discovery',
                'evidencePhotos',
                'reviews',
                'propertyRef:id,source_reference',
            ])
            ->where(function ($q) use ($user, $assignedValuationIds, $canViewValuations) {
                if (! $canViewValuations) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->where('valuation_officer_id', $user->id);
                $q->orWhereIn('id', $assignedValuationIds);
            })
            ->where(function ($changes) use ($applyWindow, $changedValuationIds) {
                $changes->where($applyWindow);
                if ($changedValuationIds) {
                    $changes->orWhereIn('id', $changedValuationIds);
                }
            })
            ->orderBy('updated_at')->orderBy('id')
            ->offset($offset)->limit($perPage + 1)->get();
        $valuations = $finishPage($valuations, 'valuations');
        $valuationPresenter = app(ValuationsController::class);
        $valuationRecords = $valuations->map(function (Valuation $valuation) use ($valuationPresenter, $assignedValuationIds) {
            $record = $valuationPresenter->present($valuation);
            if (in_array($valuation->id, $assignedValuationIds)) {
                $record['workspace_authorized'] = true;
            }

            return $record;
        });

        $visits = EnforcementVisit::query()->with('photos')->where('officer_id', $user->id)
            ->when(! $canViewVisits, fn ($query) => $query->whereRaw('1 = 0'))
            ->where($applyWindow)
            ->orderBy('updated_at')->orderBy('id')
            ->offset($offset)->limit($perPage + 1)->get();
        $visits = $finishPage($visits, 'visits');
        $visitRecords = $visits->map(function (EnforcementVisit $visit) {
            $record = $visit->toArray();
            unset($record['visit_photo'], $record['photos']);
            $record['evidence_photos'] = $visit->photos->map(fn (EvidencePhoto $photo) => [
                'id' => $photo->id,
                'source_type' => 'evidence_photo',
                'parent_record_type' => 'visit',
                'parent_record_id' => $visit->id,
                'parent_record_type' => $photo->task_id ? 'task'
                    : ($photo->visit_id ? 'visit'
                        : ($photo->valuation_id ? 'valuation'
                            : ($photo->discovery_id ? 'discovery' : ($photo->bill_id ? 'bill' : null)))),
                'parent_record_id' => $photo->task_id ?: $photo->visit_id ?: $photo->valuation_id
                    ?: $photo->discovery_id ?: $photo->bill_id,
                'photo_reference' => $photo->photo_reference,
                'photo_type' => $photo->photo_type,
                'mime' => $photo->mime ?: ($photo->file_path && Storage::disk('local')->exists($photo->file_path)
                    ? Storage::disk('local')->mimeType($photo->file_path) : null),
                'size_bytes' => $photo->size_bytes ?: ($photo->file_path && Storage::disk('local')->exists($photo->file_path)
                    ? Storage::disk('local')->size($photo->file_path) : null),
                'original_name' => $photo->original_name,
                'caption' => $photo->remarks,
                'captured_at' => $photo->captured_at?->toISOString(),
                'uploaded_at' => $photo->uploaded_at?->toISOString(),
                'updated_at' => $photo->updated_at?->toISOString(),
                'download_url' => '/api/v1/evidence/photos/'.$photo->id.'/download',
            ])->values();

            return $record;
        });

        $bills = PropertyBill::query()
            ->with(['accountStaff:id,full_name', 'enforcementOfficer:id,full_name', 'propertyRef:id,source_reference'])
            ->where(function ($q) use ($user, $propertyBillIds, $canViewBills) {
                if (! $canViewBills) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->where('account_staff_id', $user->id)
                    ->orWhere('assigned_enforcement_officer_id', $user->id)
                    ->orWhereIn('id', $propertyBillIds);
            })
            ->where(function ($changes) use ($applyWindow, $propertyBillIds) {
                $changes->where($applyWindow);
                if ($propertyBillIds) {
                    $changes->orWhereIn('id', $propertyBillIds);
                }
            })
            ->orderBy('updated_at')->orderBy('id')
            ->offset($offset)->limit($perPage + 1)->get();
        $bills = $finishPage($bills, 'bills');
        $billPresenter = app(BillRegisterController::class);
        $billRecords = $bills->map(fn (PropertyBill $bill) => $billPresenter->present($bill));

        $gps = $user->hasAnyPermission(['gps.capture', 'gps.certify'])
            ? GpsLocationHistory::query()->where(function ($q) use ($user) {
                $q->where('captured_by', $user->id)->orWhere('certified_by', $user->id);
            })->where($applyWindow)
                ->orderBy('updated_at')->orderBy('id')
                ->offset($offset)->limit($perPage + 1)->get()
            : collect();
        $gps = $finishPage($gps, 'gps');

        // Payment notices and claims remain online-only and must not be cached.
        $notices = collect();
        if ($user->canPermission('notifications.view')) {
            $notices = $user->notifications()
                ->whereRaw('LOWER(type) NOT LIKE ?', ['%payment%'])
                ->where($applyWindow)
                ->orderBy('updated_at')->orderBy('id')
                ->offset($offset)->limit($perPage + 1)
                ->get();
        }
        $notices = $finishPage($notices, 'notices');

        $authorizedDiscoveryIds = $canViewDiscoveries
            ? PropertyDiscovery::query()->where(function ($query) use ($user, $assignedDiscoveryIds) {
                $query->where('discovered_by', $user->id)->orWhere('current_owner_id', $user->id);
                if ($assignedDiscoveryIds) {
                    $query->orWhereIn('id', $assignedDiscoveryIds);
                }
            })->orderBy('id')->pluck('id')->all()
            : [];
        $authorizedValuationIds = $canViewValuations
            ? Valuation::query()->where(function ($query) use ($user, $assignedValuationIds) {
                $query->where('valuation_officer_id', $user->id);
                if ($assignedValuationIds) {
                    $query->orWhereIn('id', $assignedValuationIds);
                }
            })->orderBy('id')->pluck('id')->all()
            : [];
        $authorizedVisitIds = $canViewVisits
            ? EnforcementVisit::query()->where('officer_id', $user->id)->orderBy('id')->pluck('id')->all()
            : [];
        $authorizedBillIds = $canViewBills
            ? PropertyBill::query()->where(function ($query) use ($user, $propertyBillIds) {
                $query->where('account_staff_id', $user->id)
                    ->orWhere('assigned_enforcement_officer_id', $user->id);
                if ($propertyBillIds) {
                    $query->orWhereIn('id', $propertyBillIds);
                }
            })->orderBy('id')->pluck('id')->all()
            : [];
        $authorizedGpsIds = $user->hasAnyPermission(['gps.capture', 'gps.certify'])
            ? GpsLocationHistory::query()->where(function ($query) use ($user) {
                $query->where('captured_by', $user->id)->orWhere('certified_by', $user->id);
            })->orderBy('id')->pluck('id')->all()
            : [];
        $authorizedNoticeIds = $user->canPermission('notifications.view')
            ? $user->notifications()->whereRaw('LOWER(type) NOT LIKE ?', ['%payment%'])->orderBy('id')->pluck('id')->all()
            : [];
        $authorizedEvidenceIds = EvidencePhoto::query()->where(function ($query) use (
            $canViewTasks,
            $activeTaskIds,
            $authorizedDiscoveryIds,
            $authorizedValuationIds,
            $authorizedVisitIds,
            $authorizedBillIds,
        ) {
            $query->whereRaw('1 = 0');
            if ($canViewTasks && $activeTaskIds) {
                $query->orWhereIn('task_id', $activeTaskIds);
            }
            if ($authorizedDiscoveryIds) {
                $query->orWhereIn('discovery_id', $authorizedDiscoveryIds);
            }
            if ($authorizedValuationIds) {
                $query->orWhereIn('valuation_id', $authorizedValuationIds);
            }
            if ($authorizedVisitIds) {
                $query->orWhereIn('visit_id', $authorizedVisitIds);
            }
            if ($authorizedBillIds) {
                $query->orWhereIn('bill_id', $authorizedBillIds);
            }
        })->orderBy('id')->pluck('id')->all();
        $authorizedIds = [
            'tasks' => $activeTaskIds,
            'discoveries' => $authorizedDiscoveryIds,
            'valuations' => $authorizedValuationIds,
            'visits' => $authorizedVisitIds,
            'bills' => $authorizedBillIds,
            'gps' => $authorizedGpsIds,
            'notices' => $authorizedNoticeIds,
            'evidence' => $authorizedEvidenceIds,
        ];

        $evidenceIds = EvidencePhoto::query()->whereIn('id', $authorizedEvidenceIds)
            ->where(function ($changes) use ($applyWindow, $changedTaskIds, $changedDiscoveryIds, $changedValuationIds, $visits, $bills) {
                $changes->where($applyWindow);
                if ($changedTaskIds) {
                    $changes->orWhereIn('task_id', $changedTaskIds);
                }
                if ($changedDiscoveryIds) {
                    $changes->orWhereIn('discovery_id', $changedDiscoveryIds);
                }
                if ($changedValuationIds) {
                    $changes->orWhereIn('valuation_id', $changedValuationIds);
                }
                if ($visits->isNotEmpty()) {
                    $changes->orWhereIn('visit_id', $visits->pluck('id'));
                }
                if ($bills->isNotEmpty()) {
                    $changes->orWhereIn('bill_id', $bills->pluck('id'));
                }
            })
            ->orderBy('updated_at')->orderBy('id')
            ->offset($offset)->limit($perPage + 1)->get();
        $evidenceIds = $finishPage($evidenceIds, 'evidence');

        $cursorValue = $snapshot->toIso8601String();

        return response()->json([
            'data' => [
                'mode' => $since ? 'incremental' : 'initial',
                'cursor' => $cursorValue,
                'page' => $page,
                'page_size' => $perPage,
                'authorized_ids' => $page === 1 ? $authorizedIds : null,
                'authorization_hash' => hash('sha256', json_encode($authorizedIds)),
                'has_more' => $hasMore,
                'tasks' => $taskRecords,
                'active_task_ids' => $activeTaskIds,
                'discoveries' => $discoveryRecords,
                'valuations' => $valuationRecords,
                'visits' => $visitRecords,
                'bills' => $billRecords,
                'gps' => $gps,
                'notices' => $notices,
                'evidence' => $evidenceIds->map(fn (EvidencePhoto $photo) => [
                    'id' => $photo->id,
                    'source_type' => 'evidence_photo',
                    'photo_reference' => $photo->photo_reference,
                    'photo_type' => $photo->photo_type,
                    'bill_id' => $photo->bill_id,
                    'task_id' => $photo->task_id,
                    'visit_id' => $photo->visit_id,
                    'valuation_id' => $photo->valuation_id,
                    'discovery_id' => $photo->discovery_id,
                    'property_id' => $photo->property_id,
                    'original_name' => $photo->original_name,
                    'mime' => $photo->mime,
                    'size_bytes' => $photo->size_bytes,
                    'original_name' => $photo->original_name,
                    'caption' => $photo->remarks,
                    'captured_at' => $photo->captured_at?->toISOString(),
                    'uploaded_at' => $photo->uploaded_at?->toISOString(),
                    'updated_at' => $photo->updated_at?->toISOString(),
                    'download_url' => '/evidence/photos/'.$photo->id.'/download',
                    'sha256' => $photo->file_path && Storage::disk('local')->exists($photo->file_path)
                        ? hash_file('sha256', Storage::disk('local')->path($photo->file_path))
                        : null,
                    'file_available' => (bool) ($photo->file_path && Storage::disk('local')->exists($photo->file_path)),
                ]),
                'lookups' => [
                    'statuses' => StatusEnumeration::all(),
                ],
                'counts' => [
                    'tasks' => $tasks->count(),
                    'discoveries' => $discoveries->count(),
                    'valuations' => $valuations->count(),
                    'visits' => $visits->count(),
                    'bills' => $bills->count(),
                    'gps' => $gps->count(),
                    'notices' => $notices->count(),
                    'evidence' => $evidenceIds->count(),
                ],
            ],
        ]);
    }
}
