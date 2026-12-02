<?php

namespace App\Services;

use App\Models\RacmImport;
use App\Models\RacmImportTabRow;
use App\Models\RacmLine;
use App\Models\RacmSnapshot;
use App\Models\RacmSnapshotNote;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RacmWorkbookReader as Reader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * CR-05 phase 4: the single writer of auditor snapshots. A snapshot is taken
 * from the live matrix, or kept from a workbook's "Sent to auditor" tab when
 * its import is committed. Nothing changes one afterwards.
 */
class RacmSnapshotService
{
    public function __construct(private RacmExportService $exporter) {}

    /**
     * Freeze matrix lines as they read now.
     *
     * @param  Collection<int, RacmLine>  $lines  as RacmMatrixService::query() loads them
     * @param  array{name: string, auditor: string, sent_on: string, notes?: ?string, filters?: array<string, mixed>}  $data
     */
    public function take(Collection $lines, array $data, User $actor): RacmSnapshot
    {
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['name' => 'There are no matrix rows to freeze.']);
        }

        $tenantId = (int) $actor->tenant_id;
        $stated = $this->exporter->stated($tenantId);

        $rows = $lines->values()->map(fn (RacmLine $line) => [
            'process_ref' => $line->process_ref,
            'process_key' => Reader::key($line->process_ref) ?: null,
            'racm_line_id' => $line->id,
            'control_id' => $line->control_id,
            'fields' => $this->exporter->fields($line, $stated->get(Reader::key($line->process_ref))),
        ]);

        return DB::transaction(function () use ($rows, $data, $tenantId, $actor) {
            $snapshot = $this->write($tenantId, [
                'name' => $data['name'],
                'source' => 'matrix',
                'filters' => array_filter($data['filters'] ?? []) ?: null,
                'content_hash' => $this->hash('matrix', $rows),
                'auditor' => $data['auditor'],
                'sent_on' => $data['sent_on'],
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ], $rows);

            $snapshot->auditAction('racm-snapshot-taken', null, ['rows' => $rows->count(), 'auditor' => $snapshot->auditor]);

            return $snapshot;
        });
    }

    // ── Workbook tabs ────────────────────────────────────────────────

    /**
     * Hold a dry run's auditor tabs until it is committed. Cell comments
     * are left behind: they name staff.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $tabs  RacmWorkbookReader::read()['snapshots']
     */
    public function stageTabs(RacmImport $import, array $tabs): void
    {
        foreach ($tabs as $sheet => $rows) {
            foreach (array_values($rows) as $i => $row) {
                RacmImportTabRow::create([
                    'racm_import_id' => $import->id,
                    'sheet' => Str::limit($sheet, 60, ''),
                    'sequence' => $i + 1,
                    'row_no' => $row['row_no'],
                    'process_ref' => Str::limit($row['process_ref'], 250, ''),
                    'process_key' => Str::limit($row['process_key'], 250, '') ?: null,
                    'fields' => $row['fields'],
                ]);
            }
        }
    }

    /**
     * Keep the staged tabs as snapshots. A tab this organisation already
     * holds, word for word, is not kept twice.
     *
     * @return Collection<int, RacmSnapshot>
     */
    public function keepTabs(RacmImport $import, User $actor): Collection
    {
        $kept = $this->tabs($import)->reject(fn (array $tab) => $tab['held'] !== null)->map(fn (array $tab) => $this->write((int) $import->tenant_id, [
            'name' => $tab['sheet'],
            'source' => 'workbook',
            'racm_import_id' => $import->id,
            'sheet' => $tab['sheet'],
            'content_hash' => $tab['hash'],
            'auditor' => $tab['auditor'],
            'sent_on' => $tab['sent_on'],
            'notes' => "Kept from {$import->source_name} ({$import->reference}).",
            'created_by' => $actor->id,
        ], $tab['rows']->map(fn (RacmImportTabRow $row) => $row->only(['process_ref', 'process_key', 'row_no', 'fields']))));

        $this->dropTabs($import);

        return $kept->values();
    }

    /**
     * Record who a staged tab was sent to, and when. Only before the commit:
     * the snapshot it becomes cannot be changed.
     */
    public function describeTab(RacmImport $import, string $sheet, ?string $auditor, ?string $sentOn): RacmImport
    {
        return DB::transaction(function () use ($import, $sheet, $auditor, $sentOn) {
            $import = RacmImport::withoutGlobalScopes()->lockForUpdate()->findOrFail($import->id);

            if ($import->status !== 'Dry Run') {
                throw ValidationException::withMessages([
                    'import' => "{$import->reference} is {$import->status}. Start a new import.",
                ]);
            }

            $tab = $this->tabs($import)->firstWhere('sheet', $sheet);

            if ($tab === null || $tab['held'] !== null) {
                throw ValidationException::withMessages(['sheet' => $tab === null
                    ? 'That tab is not in this workbook.' : "That tab is already held as {$tab['held']}."]);
            }

            $details = $import->tab_details ?? [];
            $before = $details[$sheet] ?? null;
            $details[$sheet] = ['auditor' => $auditor, 'sent_on' => $sentOn];
            $import->forceFill(['tab_details' => $details])->save();
            $import->auditAction('racm-import-tab-described', ['sheet' => $sheet, ...($before ?? [])], ['sheet' => $sheet, ...$details[$sheet]]);

            return $import;
        });
    }

    /**
     * Who a kept snapshot went to, and when, said after the fact. Added
     * beside it, never written into it.
     */
    public function annotate(RacmSnapshot $snapshot, ?string $auditor, ?string $sentOn, ?string $note, User $actor): RacmSnapshotNote
    {
        if ($auditor === null && $sentOn === null && $note === null) {
            throw ValidationException::withMessages(['auditor' => 'Record the auditor, the date sent, or a note.']);
        }

        $added = RacmSnapshotNote::create([
            'tenant_id' => $snapshot->tenant_id,
            'racm_snapshot_id' => $snapshot->id,
            'auditor' => $auditor,
            'sent_on' => $sentOn,
            'note' => $note,
            'created_by' => $actor->id,
        ]);

        $snapshot->auditAction('racm-snapshot-noted', null, ['note_id' => $added->id, 'auditor' => $auditor, 'sent_on' => $sentOn]);

        return $added;
    }

    public function dropTabs(RacmImport $import): void
    {
        $import->tabRows()->reorder()->delete();
    }

    /**
     * The staged tabs, and which snapshot already holds each one.
     *
     * @return Collection<int, array{sheet: string, hash: string, held: ?string, auditor: ?string, sent_on: ?string, rows: Collection<int, RacmImportTabRow>}>
     */
    public function tabs(RacmImport $import): Collection
    {
        return $import->tabRows()->get()->groupBy('sheet')->map(function (Collection $rows, string $sheet) use ($import) {
            $hash = $this->hash('workbook', $rows->map->only(['fields']), $sheet);

            return [
                'sheet' => $sheet,
                'hash' => $hash,
                'held' => RacmSnapshot::withoutGlobalScopes()->where('tenant_id', $import->tenant_id)
                    ->where('source', 'workbook')->where('content_hash', $hash)->value('reference'),
                'auditor' => $import->tab_details[$sheet]['auditor'] ?? null,
                'sent_on' => $import->tab_details[$sheet]['sent_on'] ?? null,
                'rows' => $rows->values(),
            ];
        })->values();
    }

    /** @param Collection<int, array<string, mixed>> $rows */
    private function write(int $tenantId, array $attributes, Collection $rows): RacmSnapshot
    {
        // One numbering sequence per organisation, also without a login.
        Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();

        $snapshot = RacmSnapshot::withoutGlobalScopes()->create([
            ...$attributes,
            'tenant_id' => $tenantId,
            'reference' => $this->nextReference($tenantId),
            'lines_count' => $rows->count(),
        ]);

        $rows->values()->each(fn (array $row, int $i) => $snapshot->lines()->create(['sequence' => $i + 1, ...$row]));

        return $snapshot;
    }

    /** In column order, so a database that reorders JSON keys changes nothing. */
    private function hash(string $source, Collection $rows, string $sheet = ''): string
    {
        $content = $rows->map(fn (array $row) => array_map(
            fn (string $field) => array_key_exists($field, $row['fields']) ? (string) $row['fields'][$field] : null,
            Reader::fieldNames(),
        ))->values()->all();

        return hash('sha256', json_encode([$source, Reader::fold($sheet), $content], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function nextReference(int $tenantId): string
    {
        $last = RacmSnapshot::withoutGlobalScopes()->where('tenant_id', $tenantId)->orderByDesc('id')->value('reference');

        return 'RSN-'.str_pad((string) ($last ? ((int) substr($last, 4)) + 1 : 1), 4, '0', STR_PAD_LEFT);
    }
}
