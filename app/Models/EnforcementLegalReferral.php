<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnforcementLegalReferral extends Model
{
    protected $fillable = [
        'task_id',
        'bill_id',
        'escalation_request_id',
        'referred_by',
        'referral_date',
        'destination',
        'case_reference',
        'supporting_documents',
        'handover_status',
        'handover_date',
        'recipient_department',
        'recipient_name',
        'acknowledged_at',
        'acknowledgement_reference',
        'outcome_status',
        'outcome_received_date',
        'outcome_source',
        'outcome_recorded_by',
        'outcome_notes',
        'outcome_documents',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'referral_date' => 'date',
            'handover_date' => 'date',
            'acknowledged_at' => 'datetime',
            'outcome_received_date' => 'date',
            'supporting_documents' => 'array',
            'outcome_documents' => 'array',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(PropertyBill::class, 'bill_id');
    }

    public function escalationRequest(): BelongsTo
    {
        return $this->belongsTo(EnforcementEscalationRequest::class, 'escalation_request_id');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by');
    }
}
