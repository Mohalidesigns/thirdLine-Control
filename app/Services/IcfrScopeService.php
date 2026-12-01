<?php

namespace App\Services;

use App\Models\Control;
use App\Models\FinancialStatementItem;
use App\Models\RacmLine;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * CR-05 phase 4: the top of the ICFR chain — which accounts are
 * significant, and what hangs off them on the matrix. An account nobody has
 * decided on is never assumed either way.
 */
class IcfrScopeService
{
    public const NO_ACCOUNT = 'Matrix rows with no account';

    public const OFF_MATRIX = 'ICFR controls not on the matrix';

    public const UNDECIDED = '%s (significance not decided)';

    public function __construct(private FeatureService $features) {}

    /** Without a matrix the report still asks the officer, as it always has. */
    public function hasMatrix(User $user): bool
    {
        return $this->features->enabled('racm', $user)
            && RacmLine::withoutGlobalScopes()->where('tenant_id', $user->tenant_id)->exists();
    }

    /** Management's decision on one account, with its reason. */
    public function decide(FinancialStatementItem $item, bool $significant, string $basis, User $actor): FinancialStatementItem
    {
        if (trim($basis) === '') {
            throw ValidationException::withMessages(['materiality_basis' => 'Record why.']);
        }

        $before = $item->only(['is_significant', 'materiality_basis', 'significance_set_by']);
        $item->update([
            'is_significant' => $significant,
            'materiality_basis' => trim($basis),
            'significance_set_by' => $actor->id,
            'significance_set_at' => now(),
        ]);
        $item->auditAction('icfr-significance-decided', $before, $item->only(['is_significant', 'materiality_basis', 'significance_set_by']));

        return $item;
    }

    /**
     * Every account on the matrix, and any judged significant without a row.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function accounts(int $tenantId): Collection
    {
        $lines = $this->lines($tenantId)->groupBy('financial_statement_item_id');

        return FinancialStatementItem::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->with('significanceSetter:id,name')
            ->orderBy('sort_order')->orderBy('name')->get()
            ->filter(fn (FinancialStatementItem $item) => $lines->has($item->id) || ($item->is_active && $item->is_significant))
            ->map(function (FinancialStatementItem $item) use ($lines) {
                $own = $lines->get($item->id, collect());
                $key = $this->live($own->pluck('control'))->where('is_key_control', true);

                return [
                    'id' => $item->id,
                    'name' => $item->name,
                    'statement' => $item->statement,
                    'is_significant' => $item->is_significant,
                    'basis' => $item->materiality_basis,
                    'decided_by' => $item->significanceSetter?->name,
                    'decided_at' => $item->significance_set_at?->toDateString(),
                    'rows' => $own->count(),
                    'assertions' => $this->assertions($own),
                    'processes' => $this->processNames($own),
                    'key_controls' => $key->count(),
                    'key_controls_active' => $key->where('status', 'Active')->count(),
                ];
            })->values();
    }

    /**
     * What the matrix says the evaluation covers.
     *
     * @return array{accounts: Collection, all: Collection, undecided: Collection, processes: Collection, key: Collection, key_not_active: Collection, rows_without_account: int}
     */
    public function scope(int $tenantId): array
    {
        $accounts = $this->accounts($tenantId);
        $significant = $accounts->where('is_significant', true)->values();
        $lines = $this->lines($tenantId);
        $inScope = $lines->whereIn('financial_statement_item_id', $significant->pluck('id'));
        $key = $this->live($inScope->pluck('control'))->where('is_key_control', true)->values();

        return [
            'accounts' => $significant,
            'all' => $accounts,
            'undecided' => $accounts->whereNull('is_significant')->values(),
            'processes' => $inScope->groupBy(fn (RacmLine $l) => RacmWorkbookReader::fold($l->process_name))
                ->map(fn (Collection $set) => [
                    'name' => $set->first()->process_name ?: 'Process not named',
                    'owners' => $set->map(fn (RacmLine $l) => $l->control?->owner_role ?: $l->control?->owner?->name)->filter()->unique()->values()->all(),
                    'key_controls' => $this->live($set->pluck('control'))->where('is_key_control', true)->where('status', 'Active')->count(),
                ])->sortBy('name')->values(),
            'key' => $key->where('status', 'Active')->values(),
            'key_not_active' => $key->where('status', '!=', 'Active')->values(),
            'rows_without_account' => $lines->whereNull('financial_statement_item_id')->count(),
        ];
    }

    /**
     * Where each control's failures are reported. Not listed = outside the
     * scope: not on the matrix, or only under accounts judged not significant.
     *
     * @return array<int, array<int|string, string>> control id => area key => label
     */
    public function areas(int $tenantId): array
    {
        $areas = [];
        $listed = [];

        foreach ($this->lines($tenantId) as $line) {
            $listed[$line->control_id] = true;
            $item = $line->financialStatementItem;

            if (! $item) {
                $areas[$line->control_id]['no_account'] = self::NO_ACCOUNT;
            } elseif ($item->is_significant !== false) {
                $areas[$line->control_id]["account_{$item->id}"] = $item->is_significant
                    ? $item->name : sprintf(self::UNDECIDED, $item->name);
            }
        }

        Control::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('is_icfr', true)
            ->where('is_template', false)->pluck('id')
            ->reject(fn (int $id) => isset($listed[$id]))
            ->each(function (int $id) use (&$areas) {
                $areas[$id]['off_matrix'] = self::OFF_MATRIX;
            });

        return $areas;
    }

    /** @return Collection<int, RacmLine> */
    private function lines(int $tenantId): Collection
    {
        return RacmLine::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->with([
                'financialStatementItem' => fn ($q) => $q->withoutGlobalScope('tenant'),
                'control' => fn ($q) => $q->withoutGlobalScope('tenant'),
                'control.owner:id,name',
                'control.effectivenessRatings' => fn ($q) => $q->withoutGlobalScope('tenant'),
            ])
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /** Distinct controls that still exist and are not retired. */
    private function live(Collection $controls): Collection
    {
        return $controls->filter(fn (?Control $c) => $c && ! $c->is_template && $c->status !== 'Retired')->unique('id')->values();
    }

    /** @return array<int, string> labels, in the matrix's order */
    private function assertions(Collection $lines): array
    {
        $covered = $lines->flatMap(fn (RacmLine $l) => $l->coveredAssertions())->unique();

        return array_values(array_filter(RacmLine::ASSERTIONS, fn (string $column) => $covered->contains($column), ARRAY_FILTER_USE_KEY));
    }

    /** @return array<int, string> */
    private function processNames(Collection $lines): array
    {
        return $lines->pluck('process_name')->filter()->unique(fn (string $name) => RacmWorkbookReader::fold($name))->values()->all();
    }
}
