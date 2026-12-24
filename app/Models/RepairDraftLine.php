<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RepairDraftLine extends Model
{
    public function exclusionEvent()
    {
        return $this->belongsTo(RepairEstimateEvent::class);
    }

    protected $fillable = [
        'task_id', 'library_version_id', 'name', 'unit', 'scope', 'quantity', 'rate', 'line_total', 'source', 'quantity_basis',
        'priced_on', 'evidence', 'flags', 'original_rate', 'override_reason', 'pricing_kind', 'created_by', 'publish_requested',
    ];

    protected $casts = [
        'evidence' => 'array', 'flags' => 'array', 'quantity' => 'decimal:6', 'rate' => 'decimal:6', 'line_total' => 'decimal:2',
        'original_rate' => 'decimal:6', 'publish_requested' => 'boolean',
    ];

    public function task()
    {
        return $this->belongsTo(LibraryTask::class, 'task_id');
    }
}
