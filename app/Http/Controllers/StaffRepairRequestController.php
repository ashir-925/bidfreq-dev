<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeRepairRequest;
use App\Jobs\SendRepairRequestNotice;
use App\Http\Requests\SubmitRepairRequest;
use App\Support\ReportFailure;
use App\Models\RepairRequest;
use App\Models\LibraryTask;
use App\Models\LibraryTaskChange;
use App\Services\Estimates\DraftPricing;
use App\Services\Estimates\EstimateReview;
use App\Support\EstimateLog;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class StaffRepairRequestController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('manage', RepairRequest::class);
        $filters = $request->validate([
            'view' => ['nullable', 'in:all,queue'],
            'priority' => ['nullable', 'in:low,normal,high,urgent,high-or-urgent'],
            'filter' => ['nullable', 'in:high'],
            'status' => ['nullable', 'in:ai_pending,ai_retrying,ai_failed,draft,under_review,needs_info,declined,approved,revision_requested,customer_approved,customer_rejected,in_progress,completed,cancelled'],
            'property' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'trade' => ['nullable', \Illuminate\Validation\Rule::in(RepairRequest::TRADES)],
            'sort' => ['nullable', 'in:sla,newest,oldest,amount-high'],
        ]);

        $allEstimates = ($filters['view'] ?? null) === 'all'
            || (! isset($filters['view']) && $request->routeIs('admin.repair-requests.index'));
        unset($filters['view']);

        if (! isset($filters['priority']) && ($filters['filter'] ?? '') === 'high') {
            $filters['priority'] = 'high';
        }
        unset($filters['filter']);

        $query = RepairRequest::query()->with([
            'draft' => fn ($draft) => $draft->withExists([
                'lines as has_review_flags' => fn ($lines) => $lines->whereJsonLength('flags', '>', 0),
            ]),
            'customer', 'currentRelease',
        ]);
        if (! $allEstimates) {
            $query->whereIn('status', RepairRequest::ADMIN_ACTION_STATUSES);
        }
        if ($priority = $filters['priority'] ?? null) {
            $query->whereIn('priority', $priority === 'high-or-urgent' ? ['high', 'urgent'] : [$priority]);
        }
        if ($property = $filters['property'] ?? null) {
            $match = '%'.$property.'%';
            $query->where(fn ($q) => $q->whereLike('property_name', $match)->orWhereLike('street_address', $match)
                ->orWhereLike('zip', $match)->orWhereLike('reference', '%'.\Illuminate\Support\Str::after(strtolower($property), 'req-').'%')
                ->orWhereHas('customer', fn ($user) => $user->whereLike('first_name', $match)->orWhereLike('last_name', $match)->orWhereLike('company_name', $match)));
        }
        if ($trade = $filters['trade'] ?? null) {
            $query->forTrade($trade);
        }
        if ($date = $filters['date'] ?? null) {
            $query->whereDate('created_at', $date);
        }
        $counts = (clone $query)->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->pluck('aggregate', 'status');
        if ($status = $filters['status'] ?? null) {
            $query->where('status', $status);
        }
        $sort = $filters['sort'] ?? 'sla';
        if ($sort === 'sla') {
            $query->orderByRaw("CASE priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 ELSE 4 END");
        }
        if ($sort === 'amount-high') {
            $query->orderByDesc(\App\Models\RepairDraft::select('total')->whereColumn('repair_request_id', 'repair_requests.id'));
        }
        $direction = $sort === 'newest' ? 'desc' : 'asc';
        $query->orderBy('created_at', $direction)->orderBy('id', $direction);
        return view('admin.pages.estimates', ['requests' => $query->paginate(10)->withQueryString(), 'filters' => $filters, 'counts' => $counts, 'allEstimates' => $allEstimates]);
    }

    public function show(?RepairRequest $repair = null)
    {
        Gate::authorize('manage', RepairRequest::class);

        if (! $repair?->exists) {
            return view('admin.pages.estimates_review', ['repair' => null]);
        }

        $repair->load(['customer', 'files', 'draft.lines.task', 'currentRelease', 'attempts' => fn ($q) => $q
            ->select(['id', 'repair_request_id', 'run', 'attempt', 'model', 'outcome', 'error', 'created_at', 'lease_expires_at', 'retry_at'])->latest('id')]);
        $lines = $repair->draft?->lines ?? collect();
        $librarySnapshots = LibraryTaskChange::with('version')
            ->whereIn('task_id', $lines->pluck('task_id')->filter()->unique())
            ->whereIn('library_version_id', $lines->pluck('library_version_id')->filter()->unique())
            ->get()->keyBy(fn ($change) => $change->task_id.':'.$change->library_version_id);

        $latestAttempt = $repair->attempts->firstWhere('run', $repair->ai_run);

        return view('admin.pages.estimates_review', [
            'librarySnapshots' => $librarySnapshots,
            'libraryTasks' => in_array($repair->status, ['ai_failed', 'draft', 'under_review', 'revision_requested'], true) ? LibraryTask::orderBy('task_id')->get() : collect(),
            'repair' => $repair,
            'analysisStalled' => $repair->hasStalledAnalysis($latestAttempt),
            'aiCredentialRejected' => $latestAttempt?->hasCredentialFailure() ?? false,
            'auditEvents' => $repair->events()->with('actor')->paginate(20, ['*'], 'audit_page')->withQueryString(),
            'excludedLines' => $repair->draft?->excludedLines()->with('exclusionEvent.actor')
                ->paginate(10, ['*'], 'excluded_page')->withQueryString(),
            'dispositionMessage' => in_array($repair->status, ['needs_info', 'declined'], true)
                ? ($repair->events()->where('action', $repair->status)->first(['details'])?->details['message'] ?? '')
                : '',
        ]);
    }

    public function retry(RepairRequest $repair)
    {
        Gate::authorize('manage', RepairRequest::class);
        $input = request()->validate(['analysis_run' => ['sometimes', 'required', 'integer', 'min:1']]);
        $started = hrtime(true);
        try {
            $queued = DB::transaction(function () use ($repair, $input) {
                $current = RepairRequest::lockForUpdate()->findOrFail($repair->id);
                if (isset($input['analysis_run']) && (int) $input['analysis_run'] !== $current->ai_run) {
                    return null;
                }
                $attempt = $current->attempts()->where('run', $current->ai_run)->latest('attempt')->first();
                $stalled = $current->hasStalledAnalysis($attempt);
                $revision = $current->status === 'revision_requested' && $current->currentRelease?->decision === 'revise';
                $credentialRetry = $current->status === 'ai_retrying' && $attempt?->hasCredentialFailure()
                    && ! $attempt->lease_expires_at?->isFuture();
                if (! $stalled && ! $revision && ! $credentialRetry && ! in_array($current->status, ['ai_failed', 'under_review'], true)) {
                    return null;
                }

                if ($attempt?->validated_text !== null && ($stalled || $current->status === 'ai_failed')) {
                    $attempt->update([
                        'outcome' => 'response_received', 'persistence_failures' => 0,
                        'lease_token' => null, 'lease_expires_at' => null, 'retry_at' => null,
                    ]);
                    $current->update(['status' => 'ai_retrying', 'updated_at' => now()]);
                    AnalyzeRepairRequest::dispatch($current->id, $current->ai_run)->onConnection(config('estimate_requests.queue_connection'));

                    return ['message' => 'The saved AI response is queued for recovery.', 'run' => $current->ai_run, 'decision' => 'reuse_response'];
                }

                if ($stalled && $attempt?->outcome === 'running') {
                    $attempt->update([
                        'outcome' => 'failed', 'error' => 'The worker lease expired before a response was saved.',
                        'lease_token' => null, 'lease_expires_at' => null, 'retry_at' => null,
                    ]);
                }
                if ($draft = $current->draft) {
                    $current->events()->create([
                        'user_id' => request()->user()->id, 'action' => 'ai_requeued',
                        'details' => ['previous_draft' => $draft->load('lines')->toArray()],
                    ]);
                    $draft->increment('review_version');
                }

                $current->update(['status' => 'ai_pending', 'ai_run' => $current->ai_run + 1]);
                AnalyzeRepairRequest::dispatch($current->id, $current->ai_run)->onConnection(config('estimate_requests.queue_connection'));

                return ['message' => 'A fresh AI analysis is queued.', 'run' => $current->ai_run, 'decision' => 'fresh_analysis'];
            }, 3);
        } catch (\Throwable $exception) {
            EstimateLog::record('error', 'ai.worker.queue_failed', [
                'repair_request_id' => $repair->id, 'user_id' => request()->user()->id, 'analysis_run' => $repair->ai_run,
            ], $started, $exception);

            return back()->with('error', 'AI recovery could not be queued. Please try again.');
        }

        if ($queued !== null) {
            EstimateLog::record('info', 'ai.worker.queued', [
                'repair_request_id' => $repair->id, 'user_id' => request()->user()->id,
                'analysis_run' => $queued['run'], 'outcome' => 'queued', 'retry_decision' => $queued['decision'],
            ], $started);
        }

        return back()->with($queued ? 'status' : 'error', $queued['message'] ?? 'This request is no longer eligible for an AI retry.');
    }

    public function manual(Request $request, RepairRequest $repair, DraftPricing $pricing)
    {
        Gate::authorize('manage', RepairRequest::class);
        $input = $request->validate([
            'complaint' => ['required', 'string', 'max:5000'],
            'cause' => ['required', 'string', 'max:5000'],
            'correction' => ['required', 'string', 'max:5000'],
            'complications' => ['required', 'string', 'max:5000'],
            'lines' => ['sometimes', 'array', 'list', 'max:100'],
            'lines.*' => ['array:task_id,quantity,rate'],
            'lines.*.task_id' => ['required', 'string', 'max:32'],
            'lines.*.quantity' => ['required', 'regex:'.DraftPricing::QUANTITY_PATTERN, 'numeric', 'gt:0'],
            'lines.*.rate' => ['nullable', 'regex:'.DraftPricing::RATE_PATTERN],
        ]);

        DB::transaction(function () use ($request, $repair, $pricing, $input) {
            $repair = RepairRequest::lockForUpdate()->findOrFail($repair->id);
            abort_unless(in_array($repair->status, ['ai_failed', 'under_review'], true) && ! $repair->draft()->exists(), 409);
            $analysis = array_diff_key($input, ['lines' => true]) + ['prepared_by' => $request->user()->id];
            $result = $pricing->manual($repair, $analysis, $input['lines'] ?? []);
            $repair->draft()->create($result['draft'] + ['review_version' => $repair->nextDraftReviewVersion()])->lines()->createMany($result['lines']);
            $repair->update(['status' => 'draft']);
        });

        return back()->with('status', 'The manual draft was saved for internal review.');
    }

    public function nte(Request $request, RepairRequest $repair)
    {
        Gate::authorize('manage', RepairRequest::class);
        $amount = ['nullable', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/D'];
        $input = $request->validate(['nte' => ['present', ...$amount], 'expected_nte' => $amount]);
        $new = $input['nte'] === null ? null : (string) BigDecimal::of($input['nte'])->toScale(2);
        $changes = DB::transaction(function () use ($repair, $new, $input) {
            $repair = RepairRequest::lockForUpdate()->findOrFail($repair->id);
            $before = $repair->nte;
            if (array_key_exists('expected_nte', $input)) {
                $expected = $input['expected_nte'] === null ? null : (string) BigDecimal::of($input['expected_nte'])->toScale(2);
                if ($before !== $expected) {
                    throw ValidationException::withMessages(['nte' => 'The request NTE changed. Reload the review before updating it.']);
                }
            }
            $repair->update(['nte' => $new]);
            $draft = $repair->draft;
            if ($before !== $repair->nte) {
                $repair->events()->create([
                    'user_id' => request()->user()->id, 'action' => 'nte_updated',
                    'details' => ['before' => $before, 'after' => $repair->nte, 'latest_release_version' => $repair->currentRelease?->version],
                ]);
                if ($draft) {
                    $draft->update([
                        'over_nte' => $new !== null && BigDecimal::of($draft->total)->isGreaterThan($new),
                        'review_version' => in_array($repair->status, EstimateReview::EDITABLE, true)
                            ? $draft->review_version + 1 : $draft->review_version,
                    ]);
                }
            }

            return ['before' => $before, 'after' => $repair->nte];
        });
        if ($changes['before'] !== $changes['after']) {
            EstimateLog::record('info', 'estimate.nte.updated', [
                'repair_request_id' => $repair->id, 'user_id' => $request->user()->id, 'outcome' => 'succeeded',
            ]);
        }

        return back()->with('status', 'The Not-to-Exceed amount was updated.');
    }

    public function save(Request $request, RepairRequest $repair, EstimateReview $review)
    {
        Gate::authorize('manage', RepairRequest::class);
        $input = $this->reviewInput($request);
        $staff = $request->user();
        try {
            $saved = $review->save($repair, $staff, $input);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            EstimateLog::record('error', 'estimate.review.save_failed', [
                'repair_request_id' => $repair->id, 'user_id' => $staff->id,
            ], exception: $e);

            return $this->reviewFailure($request, 'We could not save your review. Please try again.');
        }

        $publicationFailed = false;
        foreach ($saved['publish_ids'] as $id) {
            try {
                $review->publishCustomLine($repair, $staff, $id, $saved['review_version']);
            } catch (\Throwable $e) {
                $publicationFailed = true;
                $this->logPublicationFailure($request, $repair, $id, $e);
            }
        }

        $message = $publicationFailed
            ? 'Estimate review saved. A custom item was kept in the estimate. Open the line to retry Library publishing.'
            : (count($saved['publish_ids']) > 0 ? 'Estimate review saved and custom items published to the Library.' : 'Estimate review saved.');
        return redirect()->route('admin.estimate-review', $repair)->with($publicationFailed ? 'error' : 'status', $message);
    }

    public function measurements(Request $request, RepairRequest $repair)
    {
        Gate::authorize('manage', RepairRequest::class);
        $data = Validator::make($request->all(), SubmitRepairRequest::measurementRules() + [
            'measurement_review_version' => ['required', 'integer', 'min:0'],
            'measurement_note' => ['required', 'string', 'max:1000'],
        ])->after(SubmitRepairRequest::validateDimensions(...))->validate();
        $changed = DB::transaction(function () use ($request, $repair, $data) {
            $repair = RepairRequest::lockForUpdate()->findOrFail($repair->id);
            $draft = $repair->draft()->with('lines')->first();
            if (! $draft || ! in_array($repair->status, EstimateReview::EDITABLE, true)
                || $draft->review_version !== (int) $data['measurement_review_version']) {
                throw ValidationException::withMessages(['measurement_review_version' => 'Reload the current estimate before correcting its measurements.']);
            }
            $before = $repair->estimateMeasurements();
            $after = [
                'home_sqft' => (string) BigDecimal::of($data['home_sqft'])->toScale(2),
                'stories' => (int) $data['stories'], 'dimensions' => $data['dimensions'] ?? $before['dimensions'],
            ];
            if ($before == $after) {
                return false;
            }
            $total = BigDecimal::zero()->toScale(2);
            $affected = [];
            foreach ($draft->lines as $line) {
                if ($line->quantity !== null && ! in_array($line->quantity_basis, ['counted_from_photo', 'cannot_determine'], true)) {
                    $affected[] = $line->id;
                    $line->update([
                        'line_total' => null, 'flags' => array_values(array_unique([...$line->flags, DraftPricing::MEASUREMENTS_CHANGED])),
                    ]);
                }
                if ($line->line_total !== null) {
                    $total = $total->plus($line->line_total);
                }
            }
            $draft->update([
                'review_version' => $draft->review_version + 1, 'total' => (string) $total,
                'over_nte' => $repair->nte !== null && $total->isGreaterThan($repair->nte),
            ]);
            $repair->events()->create([
                'user_id' => $request->user()->id, 'action' => 'measurements_corrected',
                'details' => ['before' => $before, 'after' => $after, 'note' => $data['measurement_note'], 'affected_lines' => $affected],
            ]);
            if ($repair->status === 'draft') {
                $repair->update(['status' => 'under_review']);
            }

            return true;
        }, 3);
        if ($changed) {
            EstimateLog::record('info', 'estimate.measurements.corrected', [
                'repair_request_id' => $repair->id, 'user_id' => $request->user()->id, 'outcome' => 'succeeded',
            ]);
        }

        return back()->with('status', $changed ? 'Measurements corrected. Verify the flagged quantities before sending.' : 'Measurements are unchanged.');
    }

    public function publish(Request $request, RepairRequest $repair, int $line, EstimateReview $review)
    {
        Gate::authorize('manage', RepairRequest::class);
        Gate::authorize('manage', LibraryTask::class);
        $data = $request->validate(['review_version' => ['required', 'integer', 'min:0']]);

        try {
            $task = $review->publishCustomLine($repair, $request->user(), $line, (int) $data['review_version']);
        } catch (ValidationException|\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logPublicationFailure($request, $repair, $line, $e);

            return $this->reviewFailure($request, 'The estimate still has the custom item. Library publishing failed. Please try again.');
        }

        $message = 'Published to the Pricing Library as '.$task->task_id.'.';
        if ($request->expectsJson()) {
            return response()->json(['task_id' => $task->task_id, 'message' => $message]);
        }

        return back()->with('status', $message);
    }

    public function restoreLine(Request $request, RepairRequest $repair, int $line, EstimateReview $review)
    {
        Gate::authorize('manage', RepairRequest::class);
        $data = $request->validate(['review_version' => ['required', 'integer', 'min:0']]);
        $review->restoreLine($repair, $request->user(), $line, (int) $data['review_version']);

        return back()->with('status', 'Item restored. Verify its unit, quantity, and rate before sending.');
    }

    public function release(Request $request, RepairRequest $repair, EstimateReview $review)
    {
        Gate::authorize('manage', RepairRequest::class);
        $expected = (int) $request->validate(['review_version' => ['required', 'integer', 'min:0']])['review_version'];
        $submitted = $request->hasAny(['review_form', 'review_lines_json', 'lines', 'complaint', 'review_note', 'evidence_links'])
            ? $this->reviewInput($request, releasing: true)
            : null;
        try {
            $release = $review->release($repair, $request->user(), $expected, $submitted);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            EstimateLog::record('error', 'estimate.review.release_failed', [
                'repair_request_id' => $repair->id, 'user_id' => $request->user()->id, 'review_version' => $expected,
            ], exception: $e);

            return $this->reviewFailure($request, 'We could not release the estimate. Please try again.');
        }

        return back()->with('status', 'Estimate version '.$release->version.' was released to the customer.');
    }

    private function reviewInput(Request $request, bool $releasing = false): array
    {
        if ($request->has('review_lines_json')) {
            $json = $request->validate(['review_lines_json' => ['required', 'string', 'max:1500000']])['review_lines_json'];
            try {
                $rows = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw ValidationException::withMessages(['lines' => 'The review lines could not be read. Reload and try again.']);
            }
            if (is_array($rows)) {
                foreach ($rows as &$row) {
                    if (is_array($row)) {
                        $row = array_map(function ($value) {
                            $value = is_string($value) ? \Illuminate\Support\Str::trim($value) : $value;

                            return $value === '' ? null : $value;
                        }, $row);
                    }
                }
                unset($row);
            }
            $request->merge(['lines' => $rows, 'review_lines_json' => null]);
        }

        return $request->validate([
            'review_version' => ['required', 'integer', 'min:0'],
            'review_form' => ['sometimes', 'in:1'],
            'review_complete' => ['required_with:review_form', 'in:1'],
            'complaint' => ['nullable', 'string', 'max:5000'],
            'cause' => ['nullable', 'string', 'max:5000'],
            'correction' => ['nullable', 'string', 'max:5000'],
            'complications' => ['nullable', 'string', 'max:5000'],
            'assumptions' => ['nullable', 'string', 'max:5000'],
            'exclusions' => ['nullable', 'string', 'max:5000'],
            'review_note' => [$releasing ? 'nullable' : 'required', 'string', 'max:2000'],
            'evidence_links' => ['nullable', 'array:complaint,cause,correction,complications'],
            'evidence_links.*' => ['array', 'list', 'max:20'],
            'evidence_links.*.*' => ['integer', 'min:1'],
            'lines' => ['sometimes', 'array', 'list', 'max:600'],
            'lines.*' => ['array:line_id,pricing_kind,task_id,description,unit,scope,quantity,rate,override_reason,confirmed,exclude,publish,exclusion_reason,exclusion_note'],
            'lines.*.line_id' => ['nullable', 'integer', 'min:1'],
            'lines.*.pricing_kind' => ['nullable', 'in:library,custom'],
            'lines.*.task_id' => ['nullable', 'string', 'max:32'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.unit' => ['nullable', 'string', 'max:100', 'not_regex:/[\x00-\x1F\x7F]/u'],
            'lines.*.scope' => ['nullable', 'string', 'max:150'],
            'lines.*.quantity' => ['nullable', 'regex:'.DraftPricing::QUANTITY_PATTERN, 'numeric', 'gt:0'],
            'lines.*.rate' => ['nullable', 'regex:'.DraftPricing::RATE_PATTERN],
            'lines.*.override_reason' => ['nullable', 'string', 'max:1000'],
            'lines.*.confirmed' => ['nullable', 'boolean'],
            'lines.*.exclude' => ['nullable', 'boolean'],
            'lines.*.exclusion_reason' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(EstimateReview::EXCLUSION_REASONS))],
            'lines.*.exclusion_note' => ['nullable', 'string', 'max:1000'],
            'lines.*.publish' => ['nullable', 'boolean'],
        ]);
    }

    private function reviewFailure(Request $request, string $message)
    {
        return $request->expectsJson()
            ? response()->json(['message' => $message], 503)
            : back()->withInput()->with('error', $message);
    }

    private function logPublicationFailure(Request $request, RepairRequest $repair, int $line, \Throwable $exception): void
    {
        EstimateLog::record($exception instanceof ValidationException ? 'warning' : 'error', 'estimate.library.publish_failed', [
            'repair_request_id' => $repair->id, 'user_id' => $request->user()->id, 'line_id' => $line,
            'outcome' => 'retained_in_estimate', 'retry_decision' => 'manual_retry',
        ], exception: $exception);
    }

    public function disposition(Request $request, RepairRequest $repair)
    {
        Gate::authorize('manage', RepairRequest::class);
        $data = $request->validate([
            'action' => ['required', 'in:needs_info,declined'],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        try {
            DB::transaction(function () use ($request, $repair, $data) {
                $current = RepairRequest::lockForUpdate()->findOrFail($repair->id);
                if (! in_array($current->status, ['draft', 'under_review', 'ai_failed', 'revision_requested'], true)) {
                    throw ValidationException::withMessages(['action' => 'This request is no longer eligible for that action.']);
                }
                $current->events()->create(['user_id' => $request->user()->id, 'action' => $data['action'],
                    'details' => ['message' => $data['message'], 'previous_status' => $current->status]]);
                $current->update(['status' => $data['action']]);
                SendRepairRequestNotice::dispatch($current->id, $data['action'], $current->user_id)
                    ->onConnection(config('estimate_requests.queue_connection'));
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            ReportFailure::log($e, 'repair.disposition', $request->user()->id);

            return back()->with('error', 'We could not update the request. Please try again.');
        }

        return back()->with('status', 'The customer was notified of the request update.');
    }
}
