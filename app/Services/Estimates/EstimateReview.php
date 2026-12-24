<?php

namespace App\Services\Estimates;

use App\Jobs\SendRepairRequestNotice;
use App\Models\LibraryTask;
use App\Models\Project;
use App\Models\RepairDraft;
use App\Models\RepairDraftLine;
use App\Models\RepairEstimateRelease;
use App\Models\RepairRequest;
use App\Models\User;
use App\Services\Library\PricingLibrary;
use App\Support\EstimateLog;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EstimateReview
{
    public function __construct(private ReviewPricing $pricing, private PricingLibrary $library) {}

    public const EDITABLE = ['draft', 'under_review', 'revision_requested', 'ai_failed'];
    public const RESTORED_LINE = 'Restored line: Verify the unit and quantity';
    public const EXCLUSION_REASONS = [
        'duplicate' => 'Duplicate work',
        'outside_scope' => 'Outside the current scope',
        'customer_declined' => 'Customer declined this work',
        'included_elsewhere' => 'Already included in another estimate line',
        'insufficient_evidence' => 'Insufficient evidence',
        'incorrect_ai' => 'Incorrect AI suggestion',
        'other' => 'Other',
    ];

    public function save(RepairRequest $repair, User $staff, array $input): array
    {
        Gate::forUser($staff)->authorize('manage', RepairRequest::class);
        $started = hrtime(true);
        $saved = DB::transaction(function () use ($repair, $staff, $input) {
            $repair = RepairRequest::lockForUpdate()->findOrFail($repair->id);
            $draft = $this->editableDraft($repair, (int) $input['review_version']);
            $before = ['analysis' => $draft->analysis, 'total' => $draft->total, 'lines' => $draft->lines->toArray()];
            $priced = $this->pricing->prepare($draft, $input['lines'] ?? [], $staff);
            $analysis = $this->analysis($repair, $draft, $input);

            $draft->update([
                'analysis' => $analysis, 'total' => $priced['total'],
                'over_nte' => $repair->nte !== null && BigDecimal::of($priced['total'])->isGreaterThan($repair->nte),
                'review_version' => $draft->review_version + 1,
            ]);
            $customIds = [];
            foreach ($priced['lines'] as $line) {
                $becameCustom = $line->pricing_kind === 'custom' && (! $line->exists || $line->getOriginal('pricing_kind') !== 'custom');
                if (! $line->exists || $line->isDirty()) {
                    $draft->lines()->save($line);
                }
                if ($becameCustom) {
                    $customIds[] = $line->id;
                    $repair->events()->create(['user_id' => $staff->id, 'action' => 'custom_line_created', 'details' => [
                        'line_id' => $line->id, 'line' => $line->toArray(),
                    ]]);
                }
            }
            foreach ($priced['removed'] as ['line' => $line, 'reason' => $reason, 'note' => $note]) {
                $event = $repair->events()->create(['user_id' => $staff->id, 'action' => 'line_excluded', 'details' => [
                    'line_id' => $line->id, 'reason' => $reason, 'note' => $note, 'line' => $line->toArray(),
                ]]);
                $line->forceFill(['exclusion_event_id' => $event->id, 'publish_requested' => false])->save();
            }
            $repair->events()->create(['user_id' => $staff->id, 'action' => 'edited', 'details' => [
                'note' => $input['review_note'], 'before' => $before,
                'after' => ['analysis' => $analysis, 'total' => $priced['total'], 'lines' => collect($priced['lines'])->toArray()],
                'excluded_line_ids' => collect($priced['removed'])->pluck('line.id')->all(),
                'review_version' => $draft->review_version,
            ]]);

            return [
                'review_version' => $draft->review_version,
                'publish_ids' => collect($priced['publish'])->pluck('id')->all(),
                'custom_ids' => $customIds,
                'line_count' => count($priced['lines']),
                'unresolved_count' => collect($priced['lines'])->whereNull('line_total')->count(),
            ];
        }, 3);

        EstimateLog::record('info', 'estimate.review.saved', [
            'repair_request_id' => $repair->id, 'user_id' => $staff->id, 'review_version' => $saved['review_version'],
            'outcome' => 'succeeded', 'priced_line_count' => $saved['line_count'] - $saved['unresolved_count'],
            'unresolved_count' => $saved['unresolved_count'], 'custom_line_ids' => $saved['custom_ids'],
        ], $started);

        return $saved;
    }

    public function restoreLine(RepairRequest $repair, User $staff, int $lineId, int $expected): void
    {
        Gate::forUser($staff)->authorize('manage', RepairRequest::class);

        DB::transaction(function () use ($repair, $staff, $lineId, $expected) {
            $repair = RepairRequest::lockForUpdate()->findOrFail($repair->id);
            $draft = $this->editableDraft($repair, $expected);
            $line = $draft->excludedLines()->whereKey($lineId)->firstOrFail();
            $repair->events()->create(['user_id' => $staff->id, 'action' => 'line_restored', 'details' => [
                'line_id' => $line->id, 'exclusion_event_id' => $line->exclusion_event_id, 'line' => $line->toArray(),
            ]]);
            $line->forceFill([
                'exclusion_event_id' => null, 'publish_requested' => false, 'line_total' => null,
                'quantity_basis' => null, 'flags' => array_values(array_unique([...$line->flags, self::RESTORED_LINE])),
            ])->save();
            $draft->increment('review_version');
        }, 3);
    }

    public function publishCustomLine(RepairRequest $repair, User $staff, int $lineId, int $expected): LibraryTask
    {
        Gate::forUser($staff)->authorize('manage', RepairRequest::class);
        Gate::forUser($staff)->authorize('manage', LibraryTask::class);
        $started = hrtime(true);
        [$task, $created] = DB::transaction(function () use ($repair, $staff, $lineId, $expected) {
            $repair = RepairRequest::lockForUpdate()->findOrFail($repair->id);
            $draft = $repair->draft()->firstOrFail();
            $line = $draft->lines()->whereKey($lineId)->firstOrFail();
            if ($line->pricing_kind !== 'custom') {
                $this->invalid('publish', 'Only an Admin custom line can be published here.');
            }
            if ($line->published_task_id !== null) {
                return [LibraryTask::findOrFail($line->published_task_id), false];
            }
            if ($draft->review_version !== $expected) {
                $this->invalid('publish', 'The saved review has changed. Reload it before publishing.');
            }
            if ($line->line_total === null || $line->flags !== []) {
                $this->invalid('publish', 'Resolve this custom line and save it before publishing.');
            }

            $task = $this->library->publishEstimateTask($line, $staff);
            $line->forceFill([
                'published_task_id' => $task->task_id, 'published_by' => $staff->id, 'publish_requested' => false,
            ])->save();
            $repair->events()->create(['user_id' => $staff->id, 'action' => 'custom_line_published', 'details' => [
                'line_id' => $line->id, 'task_id' => $task->task_id, 'library_version_id' => $task->library_version_id,
            ]]);

            return [$task, true];
        }, 3);
        EstimateLog::record('info', 'estimate.library.published', [
            'repair_request_id' => $repair->id, 'user_id' => $staff->id, 'line_id' => $lineId,
            'task_id' => $task->task_id, 'outcome' => $created ? 'created' : 'already_published',
        ], $started);

        return $task;
    }

    public function release(RepairRequest $repair, User $staff, int $expected, ?array $submitted = null): RepairEstimateRelease
    {
        Gate::forUser($staff)->authorize('manage', RepairRequest::class);
        $started = hrtime(true);
        $release = DB::transaction(function () use ($repair, $staff, $expected, $submitted) {
            $repair = RepairRequest::lockForUpdate()->findOrFail($repair->id);
            $draft = $this->editableDraft($repair, $expected);
            if ($submitted !== null) {
                $this->ensureSaved($repair, $draft, $staff, $submitted);
            }
            $this->assertReleaseable($draft);

            $prior = $repair->releases()->max('version') ?? 0;
            if ($prior && $draft->review_version <= ($repair->currentRelease?->snapshot['review_version'] ?? 0)) {
                $this->invalid('approval', 'Save the revised estimate before releasing a new version.');
            }

            $snapshot = [
                'number' => $repair->number(), 'review_version' => $draft->review_version,
                'address' => "{$repair->street_address}, {$repair->city}, {$repair->state} {$repair->zip}",
                'total' => $draft->total,
                'nte' => $repair->nte,
                'over_nte' => $repair->nte === null ? null : BigDecimal::of($draft->total)->isGreaterThan($repair->nte),
                'analysis' => Arr::only($draft->analysis, [...DraftPricing::FINDINGS, 'assumptions', 'exclusions']),
                'lines' => $draft->lines->map(fn (RepairDraftLine $line) => $line->only([
                    'name', 'unit', 'scope', 'quantity', 'rate', 'line_total', 'task_id', 'library_version_id',
                    'priced_on', 'source', 'original_rate', 'override_reason', 'pricing_kind',
                ]))->all(),
            ];
            $release = $repair->releases()->create([
                'approved_by' => $staff->id, 'version' => $prior + 1, 'snapshot' => $snapshot,
            ]);
            $repair->update(['status' => 'approved']);
            $repair->events()->create(['user_id' => $staff->id, 'action' => 'released', 'details' => [
                'version' => $release->version, 'review_version' => $draft->review_version,
            ]]);
            SendRepairRequestNotice::dispatch($repair->id, $prior ? 'revised' : 'ready', $repair->user_id, $release->id)
                ->onConnection(config('estimate_requests.queue_connection'));

            return $release;
        }, 3);

        EstimateLog::record('info', 'estimate.review.released', [
            'repair_request_id' => $repair->id, 'user_id' => $staff->id, 'review_version' => $expected,
            'release_version' => $release->version, 'outcome' => 'succeeded',
        ], $started);

        return $release;
    }

    public function decide(RepairRequest $repair, User $customer, array $input): void
    {
        $started = hrtime(true);
        $decision = DB::transaction(function () use ($repair, $customer, $input) {
            $repair = RepairRequest::lockForUpdate()->findOrFail($repair->id);
            abort_unless($repair->user_id === $customer->id, 403);
            $release = $repair->currentRelease;
            if ($repair->status !== 'approved' || ! $release || $release->id !== (int) $input['release_id'] || $release->decided_at !== null) {
                $this->invalid('decision', 'This estimate version is no longer available for a decision.');
            }
            $status = match ($input['decision']) {
                'approve' => 'customer_approved',
                'reject' => 'customer_rejected',
                'revise' => 'revision_requested',
            };
            $release->update([
                'decided_by' => $customer->id, 'decision' => $input['decision'], 'decided_at' => now(),
                'customer_comment' => $input['comment'] ?? null,
            ]);
            $repair->update(['status' => $status]);
            $project = null;
            if ($status === 'customer_approved') {
                $project = Project::create([
                    'reference' => (string) Str::uuid(), 'user_id' => $repair->user_id,
                    'repair_request_id' => $repair->id, 'repair_estimate_release_id' => $release->id,
                    'address' => $release->snapshot['address'], 'status' => 'scheduled',
                ]);
                $project->events()->create([
                    'user_id' => $customer->id, 'action' => 'project_created',
                    'details' => ['after' => ['status' => 'scheduled', 'release_id' => $release->id]],
                ]);
            }
            $repair->events()->create([
                'user_id' => $customer->id, 'action' => $status,
                'details' => ['version' => $release->version, 'signature' => $input['decision'] === 'approve' ? $input['signature'] : null],
            ]);

            return ['status' => $status, 'release_version' => $release->version, 'project_id' => $project?->id];
        }, 3);

        EstimateLog::record('info', 'estimate.customer.decision', [
            'repair_request_id' => $repair->id, 'user_id' => $customer->id, 'outcome' => 'succeeded',
        ] + $decision, $started);
    }

    private function editableDraft(RepairRequest $repair, int $expected): RepairDraft
    {
        $draft = $repair->draft()->with('lines')->first();
        if (! $draft || ! in_array($repair->status, self::EDITABLE, true) || $draft->review_version !== $expected) {
            $this->invalid('review_version', 'This review has changed or is no longer editable. Reload before continuing.');
        }

        return $draft;
    }

    private function analysis(RepairRequest $repair, RepairDraft $draft, array $input): array
    {
        $analysis = array_replace($draft->analysis, Arr::only($input, DraftPricing::FINDINGS));
        foreach (['assumptions', 'exclusions'] as $field) {
            $analysis[$field] = array_key_exists($field, $input) ? $this->notes($input[$field]) : ($analysis[$field] ?? []);
        }

        $links = $input['evidence_links'] ?? (isset($input['review_form']) ? [] : ($analysis['evidence_links'] ?? []));
        $allIds = collect($links)->flatten()->map(fn ($id) => (int) $id)->unique()->all();
        $owned = $allIds === [] ? [] : $repair->files()->whereIn('id', $allIds)->pluck('id')->flip()->all();
        foreach ($links as $field => $ids) {
            foreach ($ids as $index => $id) {
                if (! isset($owned[$id])) {
                    $this->invalid("evidence_links.$field.$index", 'Choose evidence submitted for this request.');
                }
            }
        }
        $analysis['evidence_links'] = array_map(fn ($ids) => array_values(array_unique(array_map('intval', $ids))), $links);

        return $analysis;
    }

    private function orderedLinks(array $links): array
    {
        foreach (DraftPricing::FINDINGS as $field) {
            $links[$field] = array_values(array_unique(array_map('intval', $links[$field] ?? [])));
            sort($links[$field], SORT_NUMERIC);
        }

        return $links;
    }

    private function ensureSaved(RepairRequest $repair, RepairDraft $draft, User $staff, array $input): void
    {
        $priced = $this->pricing->prepare($draft, $input['lines'] ?? [], $staff);
        $analysis = $this->analysis($repair, $draft, $input);
        $analysis['evidence_links'] = $this->orderedLinks($analysis['evidence_links']);
        $previous = $draft->analysis;
        $previous['evidence_links'] = $this->orderedLinks($previous['evidence_links'] ?? []);
        if (filled($input['review_note'] ?? null) || $priced['removed'] !== [] || $priced['publish'] !== []
            || $analysis != $previous + ['assumptions' => [], 'exclusions' => []]
            || collect($priced['lines'])->contains(fn (RepairDraftLine $line) => ! $line->exists || $line->isDirty())) {
            $this->invalid('approval', 'Save your current review changes before verifying and sending the estimate.');
        }
    }

    private function assertReleaseable(RepairDraft $draft): void
    {
        foreach (DraftPricing::FINDINGS as $finding) {
            if (blank($draft->analysis[$finding] ?? null)) {
                $this->invalid('approval', 'Complete all four assessment findings before release.');
            }
        }

        $total = BigDecimal::zero()->toScale(2);
        foreach ($draft->lines as $line) {
            $custom = $line->pricing_kind === 'custom';
            $missingSource = $custom ? ($line->task_id !== null || $line->created_by === null)
                : ($line->task_id === null || $line->library_version_id === null);
            if ($missingSource || $line->line_total === null || $line->flags !== [] || blank($line->unit)
                || $line->quantity === null || ! BigDecimal::of($line->quantity)->isPositive()
                || $line->rate === null || BigDecimal::of($line->rate)->isNegative()
                || ! DraftPricing::lineTotal($line->quantity, $line->rate)->isEqualTo($line->line_total)) {
                $this->invalid('approval', 'Resolve or explicitly exclude all flagged and unpriced lines before release.');
            }
            $total = $total->plus($line->line_total);
        }
        if ($draft->lines->isEmpty() || ! $total->isEqualTo($draft->total)) {
            $this->invalid('approval', 'Save at least one valid priced line and a reconciled total before release.');
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function notes(?string $text): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $text ?? '')), fn ($line) => $line !== ''));
    }
}
