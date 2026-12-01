<?php

namespace App\Services;

use App\Models\Control;
use App\Models\FinancialStatementItem;
use App\Models\RacmLine;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** CR-05: the single writer of RACM lines. */
class RacmService
{
    public function __construct(private RiskAssessmentService $assessments) {}

    /**
     * Create a matrix line and the risk↔control mapping it implies.
     *
     * @param  array<int, string>  $assertions  RacmLine::ASSERTIONS keys
     * @param  array<string, mixed>  $attributes  process_ref, process_name, control_number, source_ref, sort_order
     */
    public function addLine(
        Risk $risk, Control $control, ?FinancialStatementItem $item,
        array $assertions, User $user, array $attributes = [],
    ): RacmLine {
        $this->assertOneTenant($risk, $control, $item, $user);
        $this->assertKnown($assertions);

        $this->assertProcessFree($attributes['process_ref'] ?? null, (int) $risk->tenant_id);

        // NULL accounts never collide in a unique index, so check in code.
        $exists = RacmLine::withoutGlobalScopes()
            ->where('risk_id', $risk->id)
            ->where('control_id', $control->id)
            ->where('financial_statement_item_id', $item?->id)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'racm_line' => "{$control->control_ref} is already on the matrix for {$risk->code} under this account.",
            ]);
        }

        return DB::transaction(function () use ($risk, $control, $item, $assertions, $user, $attributes) {
            $line = RacmLine::create([
                ...array_intersect_key($attributes, array_flip(['process_ref', 'process_name', 'control_number', 'source_ref', 'sort_order'])),
                ...$this->flags($assertions),
                'tenant_id' => $risk->tenant_id,
                'risk_id' => $risk->id,
                'control_id' => $control->id,
                'financial_statement_item_id' => $item?->id,
                'created_by' => $user->id,
            ]);

            // Only when missing: an existing mapping keeps its weight and
            // the name of whoever made it.
            if (! $risk->controls()->withoutGlobalScopes()->whereKey($control->id)->exists()) {
                $risk->controls()->attach($control->id, [
                    'contribution_weight' => 1,
                    'mapped_by' => $user->id,
                    'mapped_at' => now(),
                ]);
                $this->assessments->recomputeResidual($risk);
            }

            return $line;
        });
    }

    /** @param array<int, string> $assertions */
    public function setAssertions(RacmLine $line, array $assertions): RacmLine
    {
        $this->assertKnown($assertions);
        $line->update($this->flags($assertions));

        return $line;
    }

    /**
     * Change what a line says about itself, never which risk or control it
     * joins. A process number is set once: imports match on it.
     *
     * @param  array<string, mixed>  $attributes  process_ref, process_name, control_number, financial_statement_item_id
     */
    public function updateLine(RacmLine $line, array $attributes): RacmLine
    {
        $changes = array_intersect_key($attributes, array_flip([
            'process_ref', 'process_name', 'control_number', 'financial_statement_item_id',
        ]));

        if (array_key_exists('process_ref', $changes)) {
            if ($line->process_ref !== null && $changes['process_ref'] !== $line->process_ref) {
                throw ValidationException::withMessages([
                    'process_ref' => "{$line->process_ref} cannot be renumbered: imports match on it. Remove the row and add it again.",
                ]);
            }

            if ($line->process_ref === null) {
                $this->assertProcessFree($changes['process_ref'], (int) $line->tenant_id);
            }
        }

        if (array_key_exists('financial_statement_item_id', $changes)) {
            $item = $changes['financial_statement_item_id'] === null ? null
                : FinancialStatementItem::withoutGlobalScopes()->findOrFail($changes['financial_statement_item_id']);

            if ($item && (int) $item->tenant_id !== (int) $line->tenant_id) {
                throw ValidationException::withMessages(['racm_line' => 'The account must belong to the same organisation.']);
            }

            $taken = RacmLine::withoutGlobalScopes()
                ->where('risk_id', $line->risk_id)
                ->where('control_id', $line->control_id)
                ->where('financial_statement_item_id', $item?->id)
                ->whereKeyNot($line->id)
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages([
                    'account' => 'That risk and control are already on the matrix under this account.',
                ]);
            }
        }

        $line->update($changes);

        return $line;
    }

    /**
     * Take a row off the matrix. The risk and control stay, and so does
     * their mapping: it may be older than the row, and removing it would
     * move the risk's residual score.
     */
    public function removeLine(RacmLine $line): void
    {
        $line->delete();
    }

    private function assertProcessFree(?string $processRef, int $tenantId): void
    {
        $key = RacmWorkbookReader::key($processRef);

        if ($key === '') {
            return;
        }

        $taken = RacmLine::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNotNull('process_ref')
            ->pluck('process_ref')->contains(fn (string $ref) => RacmWorkbookReader::key($ref) === $key);

        if ($taken) {
            throw ValidationException::withMessages(['process_ref' => "{$processRef} is already on the matrix."]);
        }
    }

    /**
     * @param  array<int, string>  $assertions
     * @return array<string, bool>
     */
    private function flags(array $assertions): array
    {
        return collect(RacmLine::ASSERTIONS)
            ->map(fn (string $label, string $column) => in_array($column, $assertions, true))
            ->all();
    }

    private function assertKnown(array $assertions): void
    {
        $unknown = array_diff($assertions, array_keys(RacmLine::ASSERTIONS));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'assertions' => 'Unknown assertion: '.implode(', ', $unknown).'.',
            ]);
        }
    }

    private function assertOneTenant(Risk $risk, Control $control, ?FinancialStatementItem $item, User $user): void
    {
        $tenants = collect([$risk->tenant_id, $control->tenant_id, $user->tenant_id, $item?->tenant_id])
            ->filter()->map(fn ($id) => (int) $id)->unique();

        if ($tenants->count() !== 1) {
            throw ValidationException::withMessages([
                'racm_line' => 'The risk, control and account must belong to the same organisation.',
            ]);
        }
    }
}
