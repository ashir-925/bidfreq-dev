<?php

namespace App\Models;

use App\Services\ProjectFinance;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

class ProjectInvoice extends Model
{
    protected $guarded = [];
    protected $casts = ['lines' => 'array', 'due_date' => 'date', 'total' => 'decimal:2', 'issued_at' => 'datetime', 'revision' => 'integer'];

    public function project() { return $this->belongsTo(Project::class); }
    public function payments() { return $this->hasMany(ProjectPayment::class)->latest('id'); }

    public function netPaid(): BigDecimal
    {
        return ProjectFinance::netPaid($this->payments);
    }

    public function balance(?BigDecimal $netPaid = null): BigDecimal
    {
        return ProjectFinance::money($this->total)->minus($netPaid ?? $this->netPaid());
    }

    public function paymentStatus(?BigDecimal $netPaid = null): string
    {
        $netPaid ??= $this->netPaid();

        return match (true) {
            $netPaid->isZero() => 'Unpaid',
            $this->balance($netPaid)->isPositive() => 'Partially paid',
            default => 'Paid',
        };
    }

    public function overdue(?BigDecimal $netPaid = null): bool
    {
        return $this->status === 'sent' && $this->due_date->lt(today()) && $this->balance($netPaid)->isPositive();
    }
}
