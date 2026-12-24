<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProjectPayment extends Model
{
    protected $guarded = [];
    protected $casts = ['amount' => 'decimal:2', 'received_on' => 'date', 'next_check_at' => 'datetime'];

    public const OPEN_STATUSES = ['pending', 'failed'];

    public function invoice()
    {
        return $this->belongsTo(ProjectInvoice::class, 'project_invoice_id');
    }
}
