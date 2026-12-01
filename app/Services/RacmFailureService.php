<?php

namespace App\Services;

use App\Models\ControlException;
use App\Models\RacmImportRow;
use App\Models\RacmLine;
use App\Services\RacmWorkbookReader as Reader;
use Illuminate\Support\Collection;

/**
 * CR-05 phase 4: what a matrix row says has failed, and whether somebody
 * has raised it. Two origins that are never mixed: what this platform
 * concluded, and what the client stated about itself.
 */
class RacmFailureService
{
    public const FAILING = ['Inadequate', 'Ineffective', 'Partially Effective'];

    /**
     * @param  Collection<int, RacmLine>  $lines  with `control.effectivenessRatings`
     * @return array<int, array<int, array<string, mixed>>> line id => failures
     */
    public function forLines(Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return [];
        }

        $tenantId = (int) $lines->first()->tenant_id;
        $statements = $this->statements($tenantId, $lines->pluck('process_ref')->filter()->map(fn ($ref) => Reader::key($ref))->unique()->values());
        $found = [];

        foreach ($lines as $line) {
            $found[$line->id] = [
                ...$this->own($line),
                ...$this->stated($statements->get(Reader::key($line->process_ref), collect())),
            ];
        }

        $refs = collect($found)->flatten(1)->pluck('external_ref')->unique()->values();
        $raised = ControlException::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereIn('external_ref', $refs)
            ->get(['id', 'reference', 'status', 'external_ref'])->keyBy('external_ref');

        return array_map(fn (array $failures) => array_map(fn (array $failure) => [
            ...$failure,
            'exception' => $raised->get($failure['external_ref'])?->only(['id', 'reference', 'status']),
        ], $failures), $found);
    }

    /** @return array<string, mixed>|null */
    public function find(RacmLine $line, string $key): ?array
    {
        $line->loadMissing(['control' => fn ($q) => $q->withTrashed()], 'control.effectivenessRatings');

        return collect($this->forLines(collect([$line]))[$line->id])->firstWhere('key', $key);
    }

    /** @return Collection<int, string> process keys whose last committed statement is a failure */
    public function statedFailing(int $tenantId): Collection
    {
        return $this->statements($tenantId)
            ->filter(fn (Collection $rows) => $this->stated($rows) !== [])
            ->keys();
    }

    private function own(RacmLine $line): array
    {
        $control = $line->control;

        if (! $control || $control->trashed()) {
            return [];
        }

        $failures = [];

        foreach (['design', 'operating'] as $dimension) {
            $rating = $control->ownRating($dimension);

            if ($rating && in_array($rating['value'], self::FAILING, true)) {
                $failures[] = [
                    'key' => "own-{$dimension}",
                    'origin' => 'own',
                    'kind' => $rating['kind'],
                    'dimension' => $dimension,
                    'value' => $rating['value'],
                    'note' => null,
                    'date' => $rating['at'],
                    // The same control on another row is the same failure;
                    // a later rating is a new one.
                    'external_ref' => "racm:own:{$control->id}:{$dimension}:{$rating['key']}",
                ];
            }
        }

        return $failures;
    }

    /** @param Collection<int, RacmImportRow> $rows one process, newest first */
    private function stated(Collection $rows): array
    {
        $failures = [];

        foreach (['design', 'operating'] as $dimension) {
            $value = $rows->first()?->parsed[$dimension] ?? null;

            if (! in_array($value, self::FAILING, true)) {
                continue;
            }

            // Said again in a later workbook, it is the same statement.
            $first = $rows->takeWhile(fn (RacmImportRow $row) => ($row->parsed[$dimension] ?? null) === $value)->last();

            $failures[] = [
                'key' => "stated-{$dimension}",
                'origin' => 'stated',
                'kind' => 'stated',
                'dimension' => $dimension,
                'value' => $value,
                'note' => $dimension === 'operating' ? ($rows->first()->parsed['operating_note'] ?? null) : null,
                'date' => $first->import?->committed_at?->toDateTimeString(),
                'import' => $first->import?->reference,
                'external_ref' => "racm:stated:{$first->id}:{$dimension}",
            ];
        }

        return $failures;
    }

    /** @return Collection<string, Collection<int, RacmImportRow>> process key => committed rows, newest first */
    private function statements(int $tenantId, ?Collection $keys = null): Collection
    {
        return RacmImportRow::query()
            ->whereHas('import', fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $tenantId)->where('status', 'Committed'))
            ->when($keys !== null, fn ($q) => $q->whereIn('process_key', $keys))
            ->with(['import' => fn ($q) => $q->withoutGlobalScopes()->select(['id', 'reference', 'committed_at'])])
            ->orderByDesc('id')
            ->get(['id', 'racm_import_id', 'process_key', 'parsed'])
            ->groupBy('process_key');
    }
}
