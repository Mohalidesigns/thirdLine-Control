<?php

namespace App\Services;

use App\Models\RacmLine;
use App\Models\RacmSnapshot;
use App\Models\RacmSnapshotLine;
use App\Services\RacmWorkbookReader as Reader;
use Illuminate\Support\Collection;

/** CR-05 phase 4: what changed between two auditor batches, or since one. */
class RacmSnapshotComparer
{
    /** One side is the client's statement and the other our conclusion. */
    private const RATINGS = ['design', 'operating'];

    public function __construct(
        private RacmImportService $imports,
        private RacmExportService $exporter,
        private RacmMatrixService $matrix,
    ) {}

    public function withLive(RacmSnapshot $snapshot): array
    {
        $tenantId = (int) $snapshot->tenant_id;
        $stated = $this->exporter->stated($tenantId);

        $live = $this->matrix->query()->get()->map(fn (RacmLine $line) => [
            'key' => Reader::key($line->process_ref) ?: "line-{$line->id}",
            'ref' => $line->process_ref,
            'line_id' => $line->id,
            'fields' => $this->exporter->fields($line, $stated->get(Reader::key($line->process_ref))),
        ]);

        return $this->compare($this->entries($snapshot), $live, $snapshot->source === 'matrix', $tenantId);
    }

    public function between(RacmSnapshot $a, RacmSnapshot $b): array
    {
        return $this->compare($this->entries($a), $this->entries($b), $a->source === $b->source, (int) $a->tenant_id);
    }

    private function entries(RacmSnapshot $snapshot): Collection
    {
        return $snapshot->lines()->get()->map(fn (RacmSnapshotLine $line) => [
            'key' => $line->process_key ?: ($line->racm_line_id ? "line-{$line->racm_line_id}" : null),
            'ref' => $line->process_ref,
            'line_id' => $line->racm_line_id,
            'fields' => $line->fields,
        ]);
    }

    /**
     * From A to B.
     *
     * @return array{added: array<int, array<string, mixed>>, removed: array<int, array<string, mixed>>, changed: array<int, array<string, mixed>>, unchanged: int, unmatched: int, ratings_compared: bool}
     */
    private function compare(Collection $a, Collection $b, bool $ratings, int $tenantId): array
    {
        $from = $this->keyed($a);
        $to = $this->keyed($b);
        $changed = [];

        foreach ($from as $key => $entry) {
            $fields = isset($to[$key]) ? $this->differences($entry['fields'], $to[$key]['fields'], $ratings, $tenantId) : [];

            if ($fields !== []) {
                $changed[] = ['ref' => $entry['ref'], 'fields' => $fields];
            }
        }

        $matched = count(array_intersect_key($from, $to));
        $brief = fn (array $entry) => [
            'ref' => $entry['ref'], 'account' => $entry['fields']['fsli'] ?? null,
            'risk' => $entry['fields']['risk_name'] ?? null, 'control' => $entry['fields']['control_number'] ?? null,
        ];

        return [
            'added' => array_values(array_map($brief, array_diff_key($to, $from))),
            'removed' => array_values(array_map($brief, array_diff_key($from, $to))),
            'changed' => $changed,
            'unchanged' => $matched - count($changed),
            'unmatched' => $a->whereNull('key')->count() + $b->whereNull('key')->count(),
            'ratings_compared' => $ratings,
        ];
    }

    /** A process number used twice keeps both its rows, in order. */
    private function keyed(Collection $entries): array
    {
        $seen = [];
        $keyed = [];

        foreach ($entries->whereNotNull('key') as $entry) {
            $n = $seen[$entry['key']] = ($seen[$entry['key']] ?? 0) + 1;
            $keyed[$n === 1 ? $entry['key'] : "{$entry['key']}#{$n}"] = $entry;
        }

        return $keyed;
    }

    private function differences(array $a, array $b, bool $ratings, int $tenantId): array
    {
        $differences = [];
        $labels = [...RacmImportService::LABELS, ...RacmLine::ASSERTIONS];

        foreach (Reader::fieldNames() as $field) {
            // A tab without the column says nothing about it.
            if (! array_key_exists($field, $a) || ! array_key_exists($field, $b)
                || $field === 'process_ref' || (! $ratings && in_array($field, self::RATINGS, true))) {
                continue;
            }

            [$x, $y] = [(string) $a[$field], (string) $b[$field]];

            if (! $this->imports->sameAnswer($field, $x, $y, $tenantId)) {
                $differences[] = ['field' => $field, 'label' => $labels[$field] ?? $field, 'from' => $x, 'to' => $y];
            }
        }

        return $differences;
    }
}
