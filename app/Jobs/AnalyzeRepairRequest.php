<?php

namespace App\Jobs;

use App\Models\LibraryTask;
use App\Models\RepairAiAttempt;
use App\Models\RepairRequest;
use App\Services\AccountNotices;
use App\Services\Estimates\DraftPricing;
use App\Services\Estimates\EstimateAiProvider;
use App\Services\Estimates\GeminiEstimateProvider;
use App\Support\EstimateLog;
use Brick\Math\BigDecimal;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AnalyzeRepairRequest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const LEASE_SECONDS = 120;

    private const RETRY_DELAYS = [60, 120, 300, 600];

    private const MAX_PERSISTENCE_FAILURES = 3;

    private const MAX_INLINE_BYTES = 12 * 1024 * 1024;

    public $tries = 0;

    public $maxExceptions = 3;

    public $backoff = [30, 120, 300];

    public $timeout = 90;

    public ?array $terminalFence = null;

    public function __construct(public int $requestId, public int $run, ?array $terminalFence = null)
    {
        $this->terminalFence = $terminalFence;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('repair-ai:'.$this->requestId.':'.$this->run))
            ->releaseAfter(30)->expireAfter(self::LEASE_SECONDS)];
    }

    public function handle(EstimateAiProvider $provider, DraftPricing $pricing): void
    {
        $started = hrtime(true);
        $attempt = null;

        try {
            if ($this->terminalFence !== null) {
                $this->finishTerminalFailure();

                return;
            }

            [$attempt, $delay] = $this->claim();
            if ($attempt === null) {
                if ($delay !== null) {
                    $this->release($delay);
                }

                return;
            }

            if ($attempt->validated_text === null && ! $this->runProvider($attempt, $provider, $pricing)) {
                return;
            }

            try {
                if ($this->persistDraft($attempt, $pricing)) {
                    EstimateLog::record('info', 'ai.draft.persisted', $this->context($attempt) + ['outcome' => 'succeeded'], $started);
                }
            } catch (Throwable $exception) {
                $this->scheduleRetry($attempt, 'persistence', ['failure_reason' => 'draft_persistence_failed'], $exception);
            }
        } catch (Throwable $exception) {
            EstimateLog::record('error', 'ai.worker.failed', $this->context($attempt) + [
                'failure_reason' => 'worker_storage_or_runtime_error', 'retry_decision' => 'queue_backoff',
            ], $started, $exception);
            // The queue keeps exception text in failed_jobs. Keep the original exception off that payload.
            throw new RuntimeException('The estimate analysis worker could not access its processing state.');
        }
    }

    private function claim(): array
    {
        return DB::transaction(function () {
            $repair = RepairRequest::lockForUpdate()->find($this->requestId);
            if (! $this->isCurrent($repair)) {
                return [null, null];
            }

            $previous = $repair->attempts()->where('run', $this->run)->latest('attempt')->first();
            $waitUntil = $previous?->waitUntil();
            if ($waitUntil?->isFuture()) {
                return [null, max(1, (int) ceil(now()->diffInSeconds($waitUntil)))];
            }

            $lease = [
                'lease_token' => (string) Str::uuid(),
                'lease_expires_at' => now()->addSeconds(self::LEASE_SECONDS),
                'retry_at' => null,
            ];
            if ($previous?->outcome === 'response_received' && $previous->validated_text !== null) {
                $previous->update($lease);

                return [$previous, null];
            }

            if ($previous?->outcome === 'running') {
                $previous->update([
                    'outcome' => 'failed', 'error' => 'The previous worker stopped before saving a response.',
                    'lease_token' => null, 'lease_expires_at' => null,
                ]);
                EstimateLog::record('warning', 'ai.worker.interrupted', $this->context($previous) + [
                    'failure_reason' => 'worker_interrupted', 'retry_decision' => 'worker_retry_policy',
                ]);
            }

            if (($previous?->attempt ?? 0) >= $this->maximumAttempts()) {
                $this->markFailed($repair);

                return [null, null];
            }

            $attempt = $repair->attempts()->create($lease + [
                'run' => $this->run, 'attempt' => ($previous?->attempt ?? 0) + 1,
                'input' => $previous?->input ?? $this->input($repair), 'outcome' => 'running',
            ]);

            return [$attempt, null];
        }, 3);
    }

    private function runProvider(RepairAiAttempt $attempt, EstimateAiProvider $provider, DraftPricing $pricing): bool
    {
        $result = [];
        try {
            $result = $provider->analyze(array_replace($attempt->input, ['context' => $this->context($attempt) + [
                'lease_deadline' => $attempt->lease_expires_at?->timestamp,
            ]]));
            if (($result['error'] ?? null) === null) {
                if (! is_string($result['text'] ?? null)) {
                    throw new RuntimeException('The provider returned no analysis text.');
                }
                $pricing->decode($result['text']);
            }
        } catch (Throwable $exception) {
            $this->scheduleRetry($attempt, 'provider', $result + ['failure_reason' => 'invalid_or_interrupted_response'], $exception);

            return false;
        }
        if (($result['error'] ?? null) !== null) {
            $this->scheduleRetry($attempt, 'provider', $result);

            return false;
        }

        // Commit the provider result independently so a pricing transaction can be retried with it.
        return DB::transaction(function () use ($attempt, $result) {
            $repair = RepairRequest::lockForUpdate()->find($this->requestId);
            if (! $this->currentClaim($repair, $attempt)) {
                return false;
            }

            $attempt->update([
                'outcome' => 'response_received', 'error' => null,
                'model' => $this->safeModel($result['model'] ?? null), 'response' => $result['raw'] ?? null,
                'validated_text' => $result['text'],
            ]);

            return true;
        }, 3);
    }

    private function persistDraft(RepairAiAttempt $attempt, DraftPricing $pricing): bool
    {
        [$analysis, $items] = $pricing->decode($attempt->validated_text);
        $citations = json_decode($attempt->validated_text, true, 32, JSON_THROW_ON_ERROR)['evidence_links'] ?? [];
        $input = $attempt->input;
        $sentFiles = collect($input['files'])->filter(fn ($file) => $file['sent'])
            ->keyBy(fn ($file) => $file['number'] ?? $file['id']);
        $numberById = $sentFiles->keys()->map(fn ($number) => (int) $number)->all();
        foreach (DraftPricing::FINDINGS as $field) {
            $numbers = is_array($citations[$field] ?? null) ? $citations[$field] : [];
            $analysis['evidence_links'][$field] = collect($numbers)->filter(fn ($number) => is_int($number))
                ->map(fn ($number) => $sentFiles->get($number)['id'] ?? null)
                ->filter()->unique()->take(20)->values()->all();
        }

        return DB::transaction(function () use ($attempt, $pricing, $analysis, $items, $input, $numberById) {
            $repair = RepairRequest::lockForUpdate()->find($this->requestId);
            if (! $this->currentClaim($repair, $attempt)) {
                return false;
            }

            $priced = $pricing->calculate($repair, $analysis, $items, array_column($input['evidence']['library'], 'task_id'), $numberById);
            $reviewVersion = $repair->nextDraftReviewVersion();
            $draft = $repair->draft()->first();
            if ($draft) {
                $reviewVersion = max($reviewVersion, $draft->review_version + 1);
                $manual = $draft->lines()->where('source', 'manual')->get();
                $selected = $manual->pluck('task_id')->filter()->flip();
                $total = BigDecimal::zero()->toScale(2);
                foreach ($manual as $line) {
                    if ($line->line_total !== null && $line->flags === []) {
                        $total = $total->plus($line->line_total);
                    }
                }
                foreach ($priced['lines'] as &$line) {
                    if (isset($selected[$line['task_id'] ?? ''])) {
                        $line['flags'][] = DraftPricing::DUPLICATE_SCOPE;
                        $line['rate'] = $line['line_total'] = $line['priced_on'] = null;
                    }
                    if (isset($line['line_total'])) {
                        $total = $total->plus($line['line_total']);
                    }
                }
                unset($line);
                $priced['draft']['total'] = (string) $total;
                $priced['draft']['over_nte'] = $repair->nte !== null && $total->isGreaterThan($repair->nte);
                $draft->lines()->where('source', 'ai')->delete();
            }
            $draft ??= $repair->draft()->make();
            $existing = $draft->exists;
            $draft->fill($priced['draft'] + ['repair_ai_attempt_id' => $attempt->id, 'review_version' => $reviewVersion])->save();
            $draft->lines()->createMany($priced['lines']);
            if ($existing) {
                app(AccountNotices::class)->draft($draft);
            }
            $attempt->update([
                'outcome' => 'succeeded', 'error' => null, 'validated_text' => null,
                'lease_token' => null, 'lease_expires_at' => null, 'retry_at' => null,
            ]);
            $repair->update(['status' => $repair->currentRelease?->decision === 'revise' ? 'revision_requested' : 'draft']);

            return true;
        }, 3);
    }

    private function scheduleRetry(RepairAiAttempt $attempt, string $stage, array $result, ?Throwable $exception = null): void
    {
        $persistence = $stage === 'persistence';
        $reason = match ($result['failure_reason'] ?? null) {
            'configuration_unavailable', 'invalid_model_configuration', 'unreadable_evidence', 'connection_failure',
            'invalid_response', 'provider_exception', 'provider_http_error', 'draft_persistence_failed', 'lease_expired' => $result['failure_reason'],
            default => 'analysis_failed',
        };
        $status = $result['http_status'] ?? null;
        $status = is_int($status) && $status >= 100 && $status < 600 ? $status : null;
        $credentialRejected = ! $persistence && $status === 401;
        if ($credentialRejected) {
            $reason = 'credential_rejected';
        }
        $configurationRequired = in_array($reason, ['configuration_unavailable', 'invalid_model_configuration'], true);
        $count = $persistence ? $attempt->persistence_failures + 1 : $attempt->attempt;
        $retry = ! $credentialRejected && ! $configurationRequired
            && $count < ($persistence ? self::MAX_PERSISTENCE_FAILURES : $this->maximumAttempts());
        $delay = self::RETRY_DELAYS[min($count - 1, count(self::RETRY_DELAYS) - 1)];
        $changed = DB::transaction(function () use ($attempt, $result, $persistence, $count, $retry, $delay, $reason, $status, $credentialRejected) {
            $repair = RepairRequest::lockForUpdate()->find($this->requestId);
            if (! $this->currentClaim($repair, $attempt)) {
                return false;
            }

            $attempt->update([
                'outcome' => $persistence ? 'response_received' : 'failed',
                'error' => $credentialRejected ? RepairAiAttempt::CREDENTIAL_REJECTED
                    : str_replace('_', ' ', ucfirst($reason)).($status === null ? '' : ' (HTTP '.$status.')'),
                'model' => $persistence ? $attempt->model : $this->safeModel($result['model'] ?? null),
                'response' => $persistence ? $attempt->response : ($result['raw'] ?? null),
                'persistence_failures' => $persistence ? $count : $attempt->persistence_failures,
                'lease_token' => null, 'lease_expires_at' => null, 'retry_at' => $retry ? now()->addSeconds($delay) : null,
            ]);
            if ($retry) {
                $repair->update(['status' => 'ai_retrying']);
            } else {
                $this->markFailed($repair);
            }

            return true;
        }, 3);
        if (! $changed) {
            return;
        }

        EstimateLog::record($retry ? 'warning' : 'error', 'ai.worker.attempt_failed', $this->context($attempt) + [
            'outcome' => 'failed', 'stage' => $stage, 'failure_reason' => $reason, 'http_status' => $status,
            'retry_decision' => match (true) {
                $credentialRejected => 'credential_required',
                $configurationRequired => 'configuration_required',
                ! $retry => 'exhausted',
                $persistence => 'reuse_response',
                default => 'retry_provider',
            },
            'retry_after_seconds' => $retry ? $delay : null,
        ], exception: $exception);

        if ($retry) {
            $this->release($delay);
        }
    }

    private function isCurrent(?RepairRequest $repair): bool
    {
        return $repair !== null && $repair->ai_run === $this->run
            && in_array($repair->status, ['ai_pending', 'ai_retrying'], true);
    }

    private function currentClaim(?RepairRequest $repair, RepairAiAttempt $attempt): bool
    {
        return $attempt->lease_token !== null && $this->isCurrent($repair)
            && $repair->attempts()->whereKey($attempt->id)->where('lease_token', $attempt->lease_token)->exists();
    }

    private function markFailed(RepairRequest $repair): void
    {
        $repair->update(['status' => 'ai_failed']);
        DB::afterCommit(function () use ($repair) {
            try {
                SendRepairRequestNotice::notifyStaff($repair, 'failed');
            } catch (Throwable $exception) {
                EstimateLog::record('error', 'estimate.email.enqueue_failed', $this->context(), exception: $exception);
            }
        });
    }

    public function failed(Throwable $exception): void
    {
        EstimateLog::record('error', 'ai.worker.exhausted', $this->context() + ['retry_decision' => 'manual_recovery'], exception: $exception);
        try {
            $this->finishTerminalFailure();
        } catch (Throwable $recoveryError) {
            EstimateLog::record('error', 'ai.worker.failure_state_unavailable', $this->context(), exception: $recoveryError);
        }
    }

    private function finishTerminalFailure(): void
    {
        $started = hrtime(true);
        DB::transaction(function () use ($started) {
            $repair = RepairRequest::lockForUpdate()->find($this->requestId);
            if (! $this->isCurrent($repair)) {
                return;
            }

            $attempt = $repair->attempts()->where('run', $this->run)->latest('attempt')->first();
            $fence = [
                'attempt_id' => $attempt?->id,
                'lease' => $attempt?->lease_token === null ? null : hash('sha256', $attempt->lease_token),
                'retry_at' => $attempt?->retry_at?->timestamp,
            ];
            if ($this->terminalFence !== null && $this->terminalFence !== $fence) {
                return;
            }
            $waitUntil = $attempt?->waitUntil();
            if ($waitUntil?->isFuture()) {
                // Let the existing worker or scheduled retry finish first. Recheck only this claim.
                self::dispatch($this->requestId, $this->run, $fence)
                    ->onConnection(config('estimate_requests.queue_connection'))->delay($waitUntil->copy()->addSecond());
                EstimateLog::record('info', 'ai.worker.terminal_check_deferred', $this->context($attempt) + [
                    'retry_decision' => 'wait_for_current_claim',
                ], $started);

                return;
            }

            if ($attempt) {
                $attempt->update([
                    'outcome' => $attempt->validated_text !== null ? 'response_received' : 'failed',
                    'error' => 'The analysis worker stopped. Retry from the estimate review.',
                    'lease_token' => null, 'lease_expires_at' => null, 'retry_at' => null,
                ]);
            }
            $this->markFailed($repair);
            EstimateLog::record('warning', 'ai.worker.terminal_state_saved', $this->context($attempt) + [
                'retry_decision' => $attempt?->validated_text !== null ? 'manual_checkpoint_recovery' : 'manual_analysis_retry',
            ], $started);
        }, 3);
    }

    private function maximumAttempts(): int
    {
        return max(1, (int) config('estimate_requests.max_attempts'));
    }

    private function context(?RepairAiAttempt $attempt = null): array
    {
        return [
            'repair_request_id' => $this->requestId, 'analysis_run' => $this->run, 'worker_attempt' => $attempt?->attempt,
            'model' => $this->safeModel($attempt?->model ?? config('estimate_requests.gemini_model')),
            'lease_state' => $attempt?->lease_expires_at === null ? 'unleased'
                : ($attempt->lease_expires_at->isFuture() ? 'active' : 'expired'),
        ];
    }

    private function safeModel(mixed $model): ?string
    {
        return is_string($model) && preg_match('/^gemini-[a-z0-9.-]{1,70}$/D', $model) ? $model : null;
    }

    private function input(RepairRequest $repair): array
    {
        $measurements = $repair->estimateMeasurements();
        $release = $repair->currentRelease;
        $files = $repair->files->values()->map(fn ($file, $index) => [
            'number' => $index + 1, 'id' => $file->id, 'kind' => $file->kind, 'trade' => $file->trade,
            'mime' => $file->mime, 'path' => $file->path,
            'bytes' => $file->bytes,
            'sent' => GeminiEstimateProvider::canAttach($file->mime) && ($file->mime !== 'text/plain' || $file->bytes <= 131072),
        ])->all();
        $remaining = self::MAX_INLINE_BYTES;
        // New follow-up evidence gets room first, and attachment numbering remains in submission order.
        foreach (array_reverse(array_keys($files)) as $index) {
            if ($files[$index]['sent'] && $files[$index]['bytes'] <= $remaining) {
                $remaining -= $files[$index]['bytes'];
            } else {
                $files[$index]['sent'] = false;
            }
        }

        return [
            'instruction' => GeminiEstimateProvider::INSTRUCTIONS,
            'files' => $files,
            'evidence' => [
                'follow_up' => $repair->events()->where('action', 'information_received')->get()->pluck('details.message')->filter()->values()->all(),
                ...($release?->decision === 'revise' ? ['revision_request' => $release->customer_comment] : []),
                'descriptions' => $repair->descriptions, 'home_sqft' => $measurements['home_sqft'],
                'stories' => $measurements['stories'], 'damaged_areas' => $measurements['dimensions'],
                'attachments' => array_map(fn ($file) => array_diff_key($file, ['path' => true, 'id' => true, 'bytes' => true]), $files),
                'library' => LibraryTask::orderBy('task_id')->get(['task_id', 'task_name', 'unit'])->all(),
            ],
        ];
    }
}
