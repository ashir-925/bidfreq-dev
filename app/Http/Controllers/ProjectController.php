<?php

namespace App\Http\Controllers;

use App\Models\Estimator;
use App\Models\LibraryTask;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\RepairRequest;
use App\Services\ProjectFinance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    public function index(Request $request)
    {
        $staff = $request->routeIs('admin.*');
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Project::STATUSES)],
            'sort' => ['nullable', 'in:newest,oldest,address'],
        ]);
        $query = Project::with($staff ? ['customer', 'estimator'] : []);
        if ($staff) {
            Gate::authorize('manage', Project::class);
        } else {
            $query->where('user_id', $request->user()->id);
        }
        if ($search = $filters['search'] ?? null) {
            $match = '%'.$search.'%';
            $query->where(function ($query) use ($match, $staff) {
                $query->whereLike('address', $match)->orWhereLike('reference', $match);
                if ($staff) {
                    $query->orWhereHas('customer', fn ($users) => $users->whereLike('email', $match)->orWhereLike('company_name', $match)->orWhereLike('first_name', $match)->orWhereLike('last_name', $match));
                }
            });
        }
        $counts = (clone $query)->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->pluck('aggregate', 'status');
        if ($status = $filters['status'] ?? null) {
            $query->where('status', $status);
        }

        match ($filters['sort'] ?? 'newest') {
            'address' => $query->orderBy('address')->orderBy('id'),
            'oldest' => $query->orderBy('id'),
            default => $query->orderByDesc('id'),
        };

        return view($staff ? 'admin.pages.projects' : 'front.pages.projects', [
            'projects' => $query->paginate(15)->withQueryString(), 'filters' => $filters, 'counts' => $counts, 'staff' => $staff,
        ]);
    }

    public function show(Request $request, ProjectFinance $finance, ?Project $project = null)
    {
        $staff = $request->routeIs('admin.*');
        if (! $project?->exists) {
            return view('front.pages.project_detail', ['project' => null]);
        }
        Gate::authorize('view', $project);
        $project->load(['release', 'repairRequest']);
        if ($staff) {
            $project->load(['customer', 'estimator:id,name,active']);
        }
        $invoiceId = $request->integer('invoice');
        [$orders, $financial, $invoices] = DB::transaction(function () use ($project, $staff, $finance, $invoiceId, $request) {
            $orders = $project->changeOrders()->when(! $staff, fn ($query) => $query->where('status', 'approved'))->get();
            $project->setRelation('changeOrders', $orders);
            $financial = $finance->snapshot($project);
            $invoiceQuery = $project->invoices()->when(! $staff, fn ($query) => $query->where('status', 'sent'));
            $invoicePage = null;
            if ($invoiceId > 0 && (clone $invoiceQuery)->whereKey($invoiceId)->exists()) {
                $invoicePage = intdiv((clone $invoiceQuery)->where('id', '>', $invoiceId)->count(), 10) + 1;
            }
            $invoices = $invoiceQuery->with('payments')->paginate(10, ['*'], 'invoice_page', $invoicePage)
                ->appends(array_diff_key($request->query(), ['invoice' => true]))->fragment('project-billing');

            return [$orders, $financial, $invoices];
        });
        $reports = $project->reports()->with('files')->paginate(10)->withQueryString()->fragment('project-progress');

        return view($staff ? 'admin.pages.project_detail' : 'front.pages.project_detail', [
            'project' => $project, 'staff' => $staff, 'orders' => $orders,
            'invoices' => $invoices, 'financial' => $financial,
            'editAllocations' => $staff ? $invoices->getCollection()->where('status', 'draft')
                ->mapWithKeys(fn ($invoice) => [$invoice->id => $finance->invoiceAvailable($financial['sources'], $invoice)]) : collect(),
            'reports' => $reports,
            'reportOptions' => $staff ? $project->reports()->get(['id', 'report_date']) : collect(),
            'documents' => $project->files()->whereNull('project_daily_report_id')->get(),
            'events' => $staff ? $project->events()->paginate(15, ['*'], 'events_page')->withQueryString()->fragment('project-history') : collect(),
            'activity' => $staff ? null : $this->customerActivity($project),
            'estimators' => $staff ? Estimator::where('active', true)->orderBy('name')->get() : collect(),
            'tasks' => $staff ? LibraryTask::orderBy('task_name')->get(['task_id', 'task_name', 'unit', 'bidfreq_standard_rate']) : collect(),
        ]);
    }

    private function customerActivity(Project $project)
    {
        $events = [
            'project_created' => 'Project created',
            'daily_report_added' => 'Daily progress posted',
            'document_added' => 'Project document uploaded',
            'walkthrough_updated' => 'Walkthrough updated',
            'change_order_updated' => 'Change Order approved',
            'invoice_saved' => 'Invoice issued',
            'invoice_created' => 'Invoice issued',
            'invoice_issued' => 'Invoice issued',
            'invoice_cancelled' => 'Invoice cancelled',
            'card_payment_verified' => 'Card payment verified',
            'refund_recorded' => 'Historical refund recorded',
            'project_updated' => 'Project status updated',
        ];
        return $project->events()->where(function ($query) {
            $query->whereIn('action', ['project_created', 'daily_report_added', 'document_added', 'walkthrough_updated', 'refund_recorded'])
                ->orWhere(fn ($events) => $events->where('action', 'change_order_updated')->where('details->after', 'approved'))
                ->orWhere(fn ($events) => $events->whereIn('action', ['invoice_saved', 'invoice_created', 'invoice_issued'])->where('details->after->status', 'sent'))
                ->orWhere(fn ($events) => $events->where('action', 'invoice_cancelled')->where('details->before->status', 'sent'))
                ->orWhere(fn ($events) => $events->where('action', 'card_payment_verified')->where('details->after', 'completed'))
                ->orWhere(fn ($events) => $events->where('action', 'project_updated')
                    ->whereIn('details->after->status', Project::STATUSES)->whereColumn('details->before->status', '!=', 'details->after->status'));
        })->paginate(8, ['id', 'action', 'created_at', 'details'], 'activity_page')->withQueryString()->fragment('project-activity')
            ->through(fn ($event) => [
                'title' => $event->action === 'project_updated' ? 'Project '.str_replace('_', ' ', $event->details['after']['status']) : $events[$event->action],
                'date' => $event->created_at,
            ]);
    }

    public function file(Project $project, ProjectFile $file, Request $request)
    {
        Gate::authorize('view', $project);
        abort_unless((int) $file->project_id === $project->id, 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($file->path), 404);
        $headers = ['Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        if ($request->boolean('preview') && in_array($file->mime, RepairRequest::PHOTO_MIMES, true)) {
            return $disk->response($file->path, null, $headers);
        }

        return $disk->download($file->path, $file->name, $headers);
    }
}



