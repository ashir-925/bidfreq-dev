<?php

namespace App\Services\Estimates;

use App\Models\LibraryTask;
use App\Models\LibraryTaskChange;
use App\Models\RepairDraft;
use App\Models\RepairDraftLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReviewPricing
{
    /** @return array{lines: list<RepairDraftLine>, removed: list<array{line: RepairDraftLine, reason: string, note: ?string}>, publish: list<RepairDraftLine>, total: string} */
    public function prepare(RepairDraft $draft, array $rows, User $staff): array
    {
        $existing = $draft->lines->keyBy('id');
        $taskIds = collect($rows)->map(fn (array $row) => array_key_exists('task_id', $row)
            ? $row['task_id'] : $existing->get($row['line_id'] ?? '')?->task_id)->filter()->unique();
        $tasks = LibraryTask::whereIn('task_id', $taskIds)->get()->keyBy('task_id');
        $older = $existing->filter(fn (RepairDraftLine $line) => $line->rate !== null && $line->library_version_id !== null
            && $tasks->has($line->task_id) && $tasks->get($line->task_id)->library_version_id !== $line->library_version_id);
        $history = $older->isEmpty() ? collect() : LibraryTaskChange::whereIn('task_id', $older->pluck('task_id')->unique())
            ->whereIn('library_version_id', $older->pluck('library_version_id')->unique())
            ->get(['task_id', 'library_version_id', 'after'])->keyBy(fn (LibraryTaskChange $change) => $change->task_id.':'.$change->library_version_id);
        $lines = $removed = $publish = $used = [];

        foreach ($rows as $index => $row) {
            $id = $row['line_id'] ?? null;
            $original = $id === null ? null : $existing->get($id);
            if ($id !== null && (! $original || isset($used[$id]))) {
                $this->invalid("lines.$index.line_id", 'This draft line is invalid or repeated. Reload the estimate.');
            }
            if ($original) {
                $used[$id] = true;
            }
            if (! empty($row['exclude'])) {
                if (! $original) {
                    $this->invalid("lines.$index.exclude", 'Remove unsaved items instead of excluding them.');
                }
                $reason = $row['exclusion_reason'] ?? null;
                $note = $row['exclusion_note'] ?? null;
                if (! isset(EstimateReview::EXCLUSION_REASONS[$reason ?? ''])) {
                    $this->invalid("lines.$index.exclusion_reason", 'Choose why you are excluding this item.');
                }
                if ($reason === 'other' && blank($note)) {
                    $this->invalid("lines.$index.exclusion_note", 'Explain why you are excluding this item.');
                }
                $removed[] = ['line' => $original, 'reason' => $reason, 'note' => $note];
                continue;
            }

            $custom = ($row['pricing_kind'] ?? $original?->pricing_kind) === 'custom';
            $line = $original ? clone $original : new RepairDraftLine;
            $row += ['task_id' => $line->task_id, 'quantity' => $line->quantity, 'scope' => $line->scope];
            if ($custom) {
                $this->priceCustom($line, $row, $index, $staff);
                if (! empty($row['publish']) && $line->published_task_id === null) {
                    $line->publish_requested = true;
                    $publish[] = $line;
                }
            } else {
                if ($original?->published_task_id !== null) {
                    $this->invalid("lines.$index.pricing_kind", 'Exclude the published custom line and add a Library line if you need to replace its pricing source.');
                }
                $snapshot = $history->get($line->task_id.':'.$line->library_version_id);
                $this->priceLibrary($line, $row, $index, $tasks->get($row['task_id'] ?? ''), $snapshot?->after['bidfreq_standard_rate'] ?? null);
            }

            $line->scope = $row['scope'] ?? null;
            $lines[] = $line;
        }

        if (count($used) !== $existing->count()) {
            $this->invalid('lines', 'Review or explicitly exclude each existing line.');
        }

        $total = BigDecimal::zero()->toScale(2);
        $groups = collect($lines)->filter(fn (RepairDraftLine $line) => $line->task_id !== null || $line->pricing_kind === 'custom')
            ->groupBy(fn (RepairDraftLine $line) => json_encode([
                $line->pricing_kind, $line->task_id ?? Str::lower(Str::squish($line->name)),
                $line->pricing_kind === 'custom' ? Str::lower(Str::squish($line->unit)) : null,
                Str::lower(Str::squish($line->scope ?? '')),
            ], JSON_THROW_ON_ERROR));
        foreach ($groups as $group) {
            if ($group->count() > 1) {
                foreach ($group as $line) {
                    $line->flags = array_values(array_unique([...$line->flags, DraftPricing::DUPLICATE_SCOPE]));
                    $line->line_total = null;
                }
            }
        }
        foreach ($lines as $line) {
            if ($line->line_total !== null) {
                $total = $total->plus($line->line_total);
            }
        }

        return ['lines' => $lines, 'removed' => $removed, 'publish' => $publish, 'total' => (string) $total];
    }

    private function priceCustom(RepairDraftLine $line, array $row, int $index, User $staff): void
    {
        $wasCustom = $line->pricing_kind === 'custom';
        $row += ['description' => $line->name, 'unit' => $wasCustom ? $line->unit : null, 'rate' => $wasCustom ? $line->rate : null];
        $description = $row['description'];
        $unit = $row['unit'];
        if (blank($description)) {
            $this->invalid("lines.$index.description", 'Enter a description for this custom repair.');
        }
        if (blank($unit) || ! preg_match('/\p{L}/u', $unit)) {
            $this->invalid("lines.$index.unit", 'Enter a unit such as each, hour, or sq ft.');
        }

        $quantity = $row['quantity'] ?? null;
        $rate = $row['rate'] ?? null;
        $quantityChanged = $quantity !== null && ($line->quantity === null || ! BigDecimal::of($quantity)->isEqualTo($line->quantity));
        $flags = $this->quantityWarnings($line->flags ?? [], $quantity, $quantityChanged, ! empty($row['confirmed']));
        $quantityVerified = $quantity !== null && $flags === [];
        if ($quantity === null) {
            $flags[] = DraftPricing::QUANTITY_MISSING;
        }
        if ($rate === null) {
            $flags[] = 'Custom line: Admin rate required';
        }
        $line->fill([
            'pricing_kind' => 'custom', 'task_id' => null, 'library_version_id' => null,
            'name' => $description, 'unit' => $unit, 'quantity' => $quantity, 'rate' => $rate,
            'source' => 'manual', 'quantity_basis' => $quantityVerified ? 'admin_verified' : null,
            'original_rate' => null, 'override_reason' => null, 'flags' => $flags,
            'evidence' => $line->evidence ?? [], 'created_by' => $wasCustom ? $line->created_by : $staff->id,
        ]);
        $this->priceTotal($line);
    }

    private function priceLibrary(RepairDraftLine $line, array $row, int $index, ?LibraryTask $task, ?string $historicalRate): void
    {
        $quantity = $row['quantity'] ?? null;
        if ($task === null && filled($row['task_id'] ?? null)) {
            $this->invalid("lines.$index.task_id", 'Choose a task that exists in the Pricing Library.');
        }

        $sameTask = $task !== null && $line->task_id === $task->task_id;
        $oldFlags = $line->flags ?? [];
        $oldRate = $line->rate;
        $hasSnapshot = $sameTask && $oldRate !== null && $line->library_version_id !== null;
        $fixed = $hasSnapshot && $historicalRate !== null
            ? ! str_starts_with($historicalRate, 'Quote by scope')
            : $task?->pricing_mode === 'fixed';
        $original = $fixed ? ($hasSnapshot ? ($line->original_rate ?? $oldRate) : $task->bidfreq_standard_rate) : null;
        $rate = $task === null ? null : ($row['rate'] ?? ($fixed ? $original : ($sameTask && ! array_key_exists('rate', $row) ? $oldRate : null)));
        $override = $original !== null && $rate !== null && ! BigDecimal::of($rate)->isEqualTo($original);
        $reason = $row['override_reason'] ?? ($sameTask ? $line->override_reason : null);
        if ($override && blank($reason)) {
            $this->invalid("lines.$index.override_reason", 'Enter a written reason for the rate override.');
        }

        $line->fill([
            'pricing_kind' => 'library', 'task_id' => $task?->task_id,
            'library_version_id' => $hasSnapshot ? $line->library_version_id : $task?->library_version_id,
            'name' => $task === null || $hasSnapshot ? ($line->name ?: 'Unmatched work') : $task->task_name,
            'unit' => $hasSnapshot ? $line->unit : $task?->unit,
            'quantity' => $quantity, 'rate' => $rate, 'original_rate' => $override ? $original : null,
            'override_reason' => $override ? $reason : null,
            'created_by' => null, 'publish_requested' => false,
            'evidence' => $sameTask || $task === null ? ($line->evidence ?? []) : [],
        ]);

        $quantityChanged = $line->isDirty('quantity');
        $verifiedUnit = $sameTask && ! $quantityChanged
            && ($line->quantity_basis === 'admin_verified' || ($hasSnapshot && $line->line_total !== null && $oldFlags === []));
        if ($task !== null && in_array($task->task_id, LibraryTask::AMBIGUOUS, true) && ! $verifiedUnit) {
            $oldFlags[] = DraftPricing::CONFIRM_UNIT;
        }
        $confirmed = ! empty($row['confirmed']);
        $flags = $this->quantityWarnings($oldFlags, $quantity, $quantityChanged, $confirmed);
        $quantityVerified = $flags === [];
        if ($quantity === null && ($task !== null || in_array(DraftPricing::QUANTITY_MISSING, $oldFlags, true))) {
            $flags[] = DraftPricing::QUANTITY_MISSING;
        }
        if ($task === null) {
            $flags[] = in_array('Unmatched work', $oldFlags, true) ? 'Unmatched work' : 'Unmatched Library task';
        } else {
            if ($rate === null) {
                $flags[] = 'Quote by scope: Admin rate required';
            }
        }
        if ($task !== null && $quantity !== null && $quantityVerified && ($quantityChanged || ! $sameTask || $confirmed)) {
            $line->quantity_basis = 'admin_verified';
        } elseif ($quantity === null && $quantityChanged) {
            $line->quantity_basis = null;
        }
        if ($line->isDirty(['task_id', 'quantity', 'rate', 'override_reason', 'quantity_basis']) || ! $line->exists) {
            $line->source = 'manual';
        }
        $line->flags = $flags;
        $this->priceTotal($line);
    }

    private function quantityWarnings(array $flags, ?string $quantity, bool $quantityChanged, bool $confirmed): array
    {
        $warnings = array_intersect($flags, [
            DraftPricing::CONFIRM_UNIT, 'Unit does not match the Library', DraftPricing::MEASUREMENTS_CHANGED,
            'Invalid quantity basis', 'Evidence is missing or invalid', EstimateReview::RESTORED_LINE,
        ]);
        if ($quantity !== null && $confirmed) {
            return [];
        }
        if ($quantity !== null && $quantityChanged) {
            $warnings = array_intersect($warnings, [DraftPricing::CONFIRM_UNIT, 'Unit does not match the Library']);
        }

        return array_values(array_unique($warnings));
    }

    private function priceTotal(RepairDraftLine $line): void
    {
        $line->line_total = $line->flags === []
            ? (string) DraftPricing::lineTotal($line->quantity, $line->rate)
            : null;
        if ($line->line_total !== null && ($line->isDirty(['line_total', 'quantity', 'rate', 'task_id', 'unit']) || ! $line->priced_on)) {
            $line->priced_on = today()->toDateString();
        }
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
