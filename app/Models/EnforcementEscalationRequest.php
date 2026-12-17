<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EnforcementEscalationRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'task_id',
        'requested_by',
        'status',
        'requested_action',
        'target_status',
        'reason',
        'supporting_information',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
            'execution_authorized_at' => 'datetime',
            'executed_at' => 'datetime',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function executionActivities(): HasMany
    {
        return $this->hasMany(TaskEngagement::class, 'formal_action_request_id');
    }
}
