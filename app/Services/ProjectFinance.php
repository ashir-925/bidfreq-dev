<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectInvoice;
use App\Models\ProjectPayment;
use Brick\Math\BigDecimal;

class ProjectFinance
{
    public function dashboardBilling(?int $customerId = null): array
    {
        $issued = ProjectInvoice::query()->where('status', 'sent')
            ->when($customerId !== null, fn ($query) => $query->whereHas('project', fn ($project) => $project->where('user_id', $customerId)))
            ->with(['payments' => fn ($query) => $query->whereIn('status', ['completed', 'refunded'])
                ->select('id', 'project_invoice_id', 'provider', 'provider_id', 'status', 'amount')]);
        $outstanding = self::money();
        $openInvoices = 0;
        (clone $issued)->select('id', 'total')->chunkById(200, function ($invoices) use (&$outstanding, &$openInvoices) {
            foreach ($invoices as $invoice) {
                $balance = $invoice->balance();
                if ($balance->isPositive()) {
                    $openInvoices++;
                    $outstanding = $outstanding->plus($balance);
                }
            }
        });
        $recent = $issued->with('project:id,reference,address')->latest('id')
            ->limit(5)->get(['id', 'project_id', 'total', 'due_date']);

        return ['count' => $openInvoices, 'outstanding' => (string) $outstanding, 'recent' => $recent];
    }

    public static function money(string|int $value = 0): BigDecimal
    {
        return BigDecimal::of($value)->toScale(2);
    }

    public static function netPaid(iterable $payments): BigDecimal
    {
        $verified = $refunds = self::money();
        foreach ($payments as $payment) {
            if ($payment->status === 'completed' && $payment->provider !== 'manual' && filled($payment->provider_id)) {
                $verified = $verified->plus($payment->amount);
            } elseif ($payment->status === 'refunded') {
                $refunds = $refunds->plus($payment->amount);
            }
        }

        // Legacy external records may have refunds against money this portal cannot verify.
        return BigDecimal::max(self::money(), $verified->minus($refunds));
    }

    public function snapshot(Project $project, ?int $editingInvoice = null, bool $includePayments = true): array
    {
        $project->loadMissing('release');
        $orders = ($project->relationLoaded('changeOrders')
            ? $project->changeOrders->where('status', 'approved')
            : $project->changeOrders()->where('status', 'approved')->get(['id', 'title', 'total']))->keyBy('id');
        $approved = ['estimate' => self::money($project->release->snapshot['total'])];
        foreach ($orders as $order) {
            $approved['order:'.$order->id] = self::money($order->total);
        }

        $issued = $reserved = array_fill_keys(array_keys($approved), self::money());
        $issuedTotal = self::money();
        $invoices = $project->invoices()->reorder()->whereIn('status', ['draft', 'sent'])->get(['id', 'status', 'total', 'lines']);
        foreach ($invoices as $invoice) {
            if ($invoice->id === $editingInvoice) {
                continue;
            }
            if ($invoice->status === 'sent') {
                $issuedTotal = $issuedTotal->plus($invoice->total);
            }
            foreach ($invoice->lines as $line) {
                $key = self::sourceKey($line);
                if (isset($approved[$key])) {
                    $reserved[$key] = $reserved[$key]->plus($line['amount']);
                    if ($invoice->status === 'sent') {
                        $issued[$key] = $issued[$key]->plus($line['amount']);
                    }
                }
            }
        }

        $issuedIds = $includePayments ? $invoices->where('status', 'sent')->pluck('id') : collect();
        $paid = self::money();
        if ($issuedIds->isNotEmpty()) {
            $paymentGroups = ProjectPayment::whereIntegerInRaw('project_invoice_id', $issuedIds)
                ->whereIn('status', ['completed', 'refunded'])
                ->get(['project_invoice_id', 'provider', 'provider_id', 'status', 'amount'])->groupBy('project_invoice_id');
            foreach ($paymentGroups as $payments) {
                $paid = $paid->plus(self::netPaid($payments));
            }
        }
        $value = array_reduce($approved, fn (BigDecimal $total, BigDecimal $amount) => $total->plus($amount), self::money());
        $sources = [];
        foreach ($approved as $key => $amount) {
            $sources[$key] = [
                'title' => $key === 'estimate' ? 'Accepted estimate' : $orders->get(substr($key, strlen('order:')))->title,
                'approved' => (string) $amount,
                'issued' => (string) $issued[$key],
                'uninvoiced' => (string) $amount->minus($issued[$key]),
                'available' => (string) $amount->minus($reserved[$key]),
            ];
        }

        return [
            'figures' => [
                'Approved Project Value' => (string) $value,
                'Total Invoiced' => (string) $issuedTotal,
                'Total Paid' => (string) $paid,
                'Outstanding on Issued Invoices' => (string) $issuedTotal->minus($paid),
                'Approved Work Not Yet Invoiced' => (string) $value->minus($issuedTotal),
                'Remaining Project Balance' => (string) $value->minus($paid),
            ],
            'sources' => $sources,
        ];
    }

    public static function sourceKey(array $line): string
    {
        return $line['source'] === 'order' ? 'order:'.$line['order_id'] : 'estimate';
    }

    public function invoiceAvailable(array $sources, ProjectInvoice $invoice): array
    {
        foreach ($invoice->lines as $line) {
            $key = self::sourceKey($line);
            if (isset($sources[$key])) {
                $sources[$key]['available'] = (string) self::money($sources[$key]['available'])->plus($line['amount']);
            }
        }

        return $sources;
    }
}
