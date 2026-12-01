<?php

namespace App\Services;

use App\Models\Control;
use App\Models\RacmLine;
use App\Models\Risk;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** CR-05 phase 3: reading the matrix. The screen and the export share it. */
class RacmMatrixService
{
    public const FILTERS = ['search', 'account', 'entity', 'assertion', 'status', 'gap'];

    public const GAPS = [
        'no_account' => 'No account',
        'no_assertions' => 'No assertion ticked',
        'no_test_plan' => 'No test frequency',
        'not_active' => 'Control not active',
        'unassessed' => 'Risk not assessed',
        'incomplete' => 'Control incomplete',
        'no_entity' => 'No legal entity',
        'identical' => 'Identical control wording',
        'rated_failing' => 'Rated failing here',
        'stated_failing' => 'Failing, as the client states',
    ];

    public function validated(array $filters): array
    {
        return Validator::make($filters, [
            'search' => ['nullable', 'string', 'max:100'],
            'account' => ['nullable', 'integer'],
            'entity' => ['nullable', 'integer'],
            'assertion' => ['nullable', Rule::in(array_keys(RacmLine::ASSERTIONS))],
            'status' => ['nullable', Rule::in(Control::STATUSES)],
            'gap' => ['nullable', Rule::in(array_keys(self::GAPS))],
        ])->validate();
    }

    /** Filters are already validated: see validated(). */
    public function query(array $filters = []): Builder
    {
        $like = '%'.addcslashes((string) ($filters['search'] ?? ''), '%_\\').'%';

        return RacmLine::query()
            ->with([
                'financialStatementItem:id,name',
                'risk' => fn ($q) => $q->withTrashed(),
                'control' => fn ($q) => $q->withTrashed(),
                'control.itApplications:id,name',
                'control.legalEntities:id,legal_name',
                'control.controlFrequency:id,label',
                'control.owner:id,name',
                'control.effectivenessRatings',
            ])
            ->when($filters['search'] ?? null, fn ($q) => $q->where(fn ($w) => $w
                ->where('process_ref', 'like', $like)
                ->orWhere('process_name', 'like', $like)
                ->orWhere('control_number', 'like', $like)
                ->orWhereHas('risk', fn ($r) => $r->where(fn ($x) => $x->where('title', 'like', $like)->orWhere('code', 'like', $like)))
                ->orWhereHas('control', fn ($c) => $c->where(fn ($x) => $x->where('title', 'like', $like)
                    ->orWhere('control_ref', 'like', $like)->orWhere('description', 'like', $like)))))
            ->when($filters['account'] ?? null, fn ($q, $id) => $q->where('financial_statement_item_id', $id))
            ->when($filters['entity'] ?? null, fn ($q, $id) => $q->whereHas('control.legalEntities', fn ($e) => $e->where('entities.id', $id)))
            ->when($filters['assertion'] ?? null, fn ($q, $column) => $q->where($column, true))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->whereHas('control', fn ($c) => $c->where('status', $status)))
            ->when($filters['gap'] ?? null, fn ($q, $gap) => $this->gap($q, $gap))
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    private function gap(Builder $query, string $gap): Builder
    {
        return match ($gap) {
            'no_account' => $query->whereNull('financial_statement_item_id'),
            'no_assertions' => $query->where(function ($q) {
                foreach (array_keys(RacmLine::ASSERTIONS) as $column) {
                    $q->where($column, false);
                }
            }),
            // Mirrors Control::testRhythm().
            'no_test_plan' => $query->whereHas('control', fn ($c) => $c->where(fn ($w) => $w
                ->where('test_frequency', 'Event-driven')
                ->orWhere(fn ($x) => $x->where(fn ($t) => $t->whereNull('test_frequency')->orWhere('test_frequency', ''))
                    ->where(fn ($y) => $y->where('is_icfr', true)->orWhere('frequency', 'Event-driven'))))),
            'not_active' => $query->whereDoesntHave('control', fn ($c) => $c->where('status', 'Active')),
            'unassessed' => $query->whereHas('risk', fn ($r) => $r->whereNull('inherent_rating')->whereNull('residual_rating')),
            'incomplete' => $query->whereHas('control', fn ($c) => $c->where(fn ($w) => $w
                ->whereNull('description')->orWhere('description', '')
                ->orWhereNull('objective')->orWhere('objective', '')
                ->orWhere(fn ($o) => $o->whereNull('owner_id')->where(fn ($x) => $x->whereNull('owner_role')->orWhere('owner_role', ''))))),
            'no_entity' => $query->whereHas('control', fn ($c) => $c->whereDoesntHave('legalEntities')),
            'identical' => $query->whereIn('control_id', $this->identicallyWorded()),
            'rated_failing' => $query->whereIn('control_id', $this->ratedFailing()),
            'stated_failing' => $query->whereIn('id', $this->statedFailing()),
            default => $query,
        };
    }

    /** The later of test and assessment decides, which SQL cannot say shortly. */
    private function ratedFailing(): Collection
    {
        return Control::query()->whereHas('racmLines')->with('effectivenessRatings')->get()
            ->filter(fn (Control $c) => collect(['design', 'operating'])->contains(
                fn (string $d) => in_array($c->ownRating($d)['value'] ?? null, RacmFailureService::FAILING, true)))
            ->pluck('id');
    }

    private function statedFailing(): Collection
    {
        $keys = app(RacmFailureService::class)->statedFailing((int) auth()->user()?->tenant_id);

        return RacmLine::query()->whereNotNull('process_ref')->get(['id', 'process_ref'])
            ->filter(fn (RacmLine $l) => $keys->contains(RacmWorkbookReader::key($l->process_ref)))->pluck('id');
    }

    /** Different controls on the matrix described in the same words. */
    private function identicallyWorded(): Collection
    {
        return Control::query()->whereHas('racmLines')->whereNotNull('description')->get(['id', 'description'])
            ->groupBy(fn (Control $c) => RacmWorkbookReader::fold($c->description))
            ->filter(fn (Collection $set, string $text) => $text !== '' && $set->count() > 1)
            ->flatten()->pluck('id');
    }

    /**
     * Accounts down, assertions across: how many matrix rows answer each
     * one, and how many of those rest on an approved control.
     *
     * @return array<int, array<string, mixed>>
     */
    public function coverage(): array
    {
        $lines = RacmLine::query()->with(['financialStatementItem:id,name,sort_order', 'control:id,status'])->get();

        return $lines->groupBy(fn (RacmLine $l) => $l->financial_statement_item_id ?? 0)
            ->map(function (Collection $set) {
                $item = $set->first()->financialStatementItem;

                return [
                    'id' => $item?->id,
                    'account' => $item?->name ?? 'No account given',
                    'sort_order' => $item?->sort_order ?? PHP_INT_MAX,
                    'rows' => $set->count(),
                    'assertions' => collect(RacmLine::ASSERTIONS)->map(fn ($label, $column) => [
                        'rows' => $set->filter(fn ($l) => $l->{$column})->count(),
                        'active' => $set->filter(fn ($l) => $l->{$column} && $l->control?->status === 'Active')->count(),
                    ])->all(),
                ];
            })
            ->sortBy([['sort_order', 'asc'], ['account', 'asc']])
            ->values()->all();
    }

    public function summary(): array
    {
        return [
            'lines' => RacmLine::count(),
            'accounts' => RacmLine::whereNotNull('financial_statement_item_id')->distinct()->count('financial_statement_item_id'),
            'controls' => Control::whereHas('racmLines')->count(),
            'active_controls' => Control::whereHas('racmLines')->where('status', 'Active')->count(),
            'risks' => Risk::whereHas('racmLines')->count(),
            'unassessed_risks' => Risk::whereHas('racmLines')->unassessed()->count(),
            'no_test_plan' => $this->gap(RacmLine::query(), 'no_test_plan')->distinct()->count('control_id'),
        ];
    }
}
