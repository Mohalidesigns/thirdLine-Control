<?php

namespace App\Services;

use App\Models\Control;
use App\Models\ControlFrequency;
use App\Models\Entity;
use App\Models\FinancialStatementItem;
use App\Models\ItApplication;
use App\Models\RacmImport;
use App\Models\RacmImportRow;
use App\Models\RacmLine;
use App\Models\Risk;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RacmWorkbookReader as Reader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * CR-05 phase 2: the client's RACM workbook becomes risks, controls and
 * matrix lines, through a dry run somebody reviews first.
 *
 *  - THE PROCESS NUMBER IS THE KEY. Two tabs give one control number to
 *    different controls, so a control number never identifies anything.
 *  - NOTHING IS GUESSED. An unknown frequency, type or method blocks the
 *    commit. A blank stays blank.
 *  - NOTHING LOOKS TESTED. The client's effectiveness answers are kept as
 *    what the client stated, on the staged row and in the control's notes,
 *    and never as a rating: ratings here come from tests done here.
 *  - A REVISION NEVER OVERWRITES SILENTLY. Each row is compared with the
 *    library and with what the last committed workbook said, so a local
 *    edit is told apart from a client change. Only an untouched draft is
 *    amended without being asked for.
 */
class RacmImportService
{
    private const TYPES = [
        'preventive' => 'Preventive', 'preventative' => 'Preventive',
        'detective' => 'Detective', 'corrective' => 'Corrective',
    ];

    /** Keys have spaces, hyphens and "and" variants removed. */
    private const METHODS = [
        'manual' => 'Manual',
        'automated' => 'Automated', 'automatic' => 'Automated',
        'semiautomated' => 'Hybrid', 'semiautomatic' => 'Hybrid', 'hybrid' => 'Hybrid',
        'automated&manual' => 'Hybrid', 'automatedandmanual' => 'Hybrid',
        'manual&automated' => 'Hybrid', 'manualandautomated' => 'Hybrid',
        'itdependentmanual' => 'IT-Dependent Manual',
    ];

    private const OPERATING = [
        'effective' => 'Effective', 'partially effective' => 'Partially Effective',
        'ineffective' => 'Ineffective',
    ];

    private const NOT_TESTED = ['', 'review ongoing', 'not tested'];

    /** The export's word for a rating this platform has not given. */
    private const OUR_BLANKS = ['not tested', 'not assessed'];

    private const DESIGN = ['adequate' => 'Adequate', 'inadequate' => 'Inadequate'];

    /** Workbook field => its column heading, for what the operator reads. */
    public const LABELS = [
        'fsli' => 'FSLI', 'process_name' => 'Process name', 'owner' => 'Owner',
        'risk_name' => 'Risk name', 'risk_description' => 'Risk description',
        'objective' => 'Control objective', 'assertions' => 'Assertions',
        'control_number' => 'Control #', 'description' => 'Control description',
        'frequency' => 'Frequency', 'significance' => 'Significance', 'type' => 'Type',
        'method' => 'Method', 'applications' => 'IT dependencies', 'fraud' => 'Fraud control',
        'spreadsheet' => 'Key spreadsheet', 'design' => 'Design', 'operating' => 'Operating effectiveness',
    ];

    /** Field => which record a change to it lands on. */
    private const SCOPES = [
        'objective' => 'control', 'description' => 'control', 'owner' => 'control',
        'frequency' => 'control', 'significance' => 'control', 'type' => 'control',
        'method' => 'control', 'applications' => 'control', 'fraud' => 'control',
        'spreadsheet' => 'control',
        'risk_name' => 'risk', 'risk_description' => 'risk',
        'fsli' => 'line', 'process_name' => 'line', 'control_number' => 'line', 'assertions' => 'line',
        'design' => 'stated', 'operating' => 'stated',
    ];

    /** Blank in the workbook = incomplete. Results are not asked of the client here. */
    private const EXPECTED = [
        'fsli', 'process_name', 'owner', 'risk_description', 'objective', 'assertions',
        'control_number', 'description', 'applications', 'fraud', 'spreadsheet',
    ];

    public function __construct(
        private FrequencyResolver $frequencies,
        private ControlService $controls,
        private RacmService $racm,
        private RacmSnapshotService $snapshots,
    ) {}

    // ── The run ──────────────────────────────────────────────────────

    /**
     * Stage a workbook. Writes the two staging tables and nothing else.
     *
     * @param  array<string, mixed>  $workbook  RacmWorkbookReader::read()
     * @param  array{source_name?: string, source_hash?: ?string, entity_ids?: array<int, int>, include_comments?: bool}  $options
     */
    public function dryRun(array $workbook, array $options, User $actor): RacmImport
    {
        $tenantId = (int) $actor->tenant_id;
        $entityIds = $this->ownEntities($options['entity_ids'] ?? [], $tenantId);

        return DB::transaction(function () use ($workbook, $options, $actor, $tenantId, $entityIds) {
            $this->lockTenant($tenantId);
            $includeComments = (bool) ($options['include_comments'] ?? false);

            $import = RacmImport::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'reference' => $this->nextReference($tenantId),
                'source_name' => Str::limit($options['source_name'] ?? 'RACM workbook', 250, ''),
                'source_hash' => $options['source_hash'] ?? null,
                'source_company' => $workbook['company'],
                'status' => 'Dry Run',
                'entity_ids' => $entityIds,
                'account_entities' => $this->carriedScopes($tenantId, $entityIds)['kept'],
                'include_comments' => $includeComments,
                'sheets' => $workbook['sheets'],
                'created_by' => $actor->id,
            ]);

            $this->stage($import, $workbook, $includeComments);
            $this->snapshots->stageTabs($import, $workbook['snapshots']);

            return $this->replan($import);
        });
    }

    /** Work the plan out again and store it: after a choice, or a new alias. */
    public function replan(RacmImport $import): RacmImport
    {
        $this->assertOpen($import);
        $this->frequencies->flush();

        return DB::transaction(function () use ($import) {
            $plan = $this->plan($import);

            foreach ($plan['rows'] as $entry) {
                $entry['row']->fill($this->storable($entry))->save();
            }

            $import->forceFill($plan['summary'])->save();

            return $import->fresh();
        });
    }

    /**
     * Record the operator's decisions on one row.
     *
     * @param  array<string, string>  $choices  field => master|other|not_tested
     */
    public function decide(RacmImport $import, RacmImportRow $row, array $choices, ?string $action, User $actor): RacmImport
    {
        $this->assertOpen($import);

        if ((int) $row->racm_import_id !== (int) $import->id) {
            abort(404);
        }

        $conflicts = collect($row->conflicts ?? [])->keyBy('field');
        $recorded = $row->choices ?? [];

        foreach ($choices as $field => $choice) {
            $conflict = $conflicts->get($field);

            if (! $conflict || ! in_array($choice, $conflict['options'], true)) {
                throw ValidationException::withMessages([
                    'choices' => sprintf('"%s" is not a choice for %s on %s.', $choice, self::LABELS[$field] ?? $field, $row->process_ref),
                ]);
            }

            $recorded[$field] = [
                'choice' => $choice, 'by' => 'operator', 'user_id' => $actor->id, 'at' => now()->toIso8601String(),
            ];
        }

        if ($action !== null) {
            if ($action === 'apply' && ! $row->can_apply) {
                throw ValidationException::withMessages([
                    'action' => "{$row->process_ref} cannot be changed by an import. Change it in the library instead.",
                ]);
            }

            $recorded['_action'] = ['choice' => $action, 'by' => 'operator', 'user_id' => $actor->id, 'at' => now()->toIso8601String()];
        }

        $row->forceFill(['choices' => $recorded])->save();
        $import->auditAction('racm-import-decided', null, [
            'process' => $row->process_ref, 'choices' => $choices, 'action' => $action,
        ]);

        return $this->replan($import);
    }

    /**
     * Limit one account's new controls to some of the import's entities.
     * Chosen by a person: an account's name is never read for this.
     *
     * @param  array<int, int>  $entityIds
     */
    public function scopeAccount(RacmImport $import, string $account, array $entityIds, User $actor): RacmImport
    {
        return DB::transaction(function () use ($import, $account, $entityIds, $actor) {
            $import = RacmImport::withoutGlobalScopes()->lockForUpdate()->findOrFail($import->id);
            $this->assertOpen($import);

            $key = Reader::fold($account);
            $all = $import->entity_ids ?? [];
            $known = $import->rows()->get()->contains(fn ($row) => Reader::fold($row->parsed['fsli'] ?? null) === $key);

            if (! $known) {
                throw ValidationException::withMessages(['account' => 'That account is not in this workbook.']);
            }

            if ($entityIds === [] || array_diff($entityIds, $all) !== []) {
                throw ValidationException::withMessages(['entity_ids' => 'Choose from the legal entities this import covers.']);
            }

            $chosen = array_values(array_intersect($all, $entityIds));
            $scopes = $import->account_entities ?? [];
            $before = $scopes[$key] ?? $all;
            unset($scopes[$key]);

            if (count($chosen) < count($all)) {
                $scopes[$key] = $chosen;
            }

            $import->forceFill(['account_entities' => $scopes])->save();
            $import->auditAction('racm-import-scoped', ['account' => $key, 'entity_ids' => $before], [
                'account' => $key, 'entity_ids' => $chosen, 'user_id' => $actor->id,
            ]);

            return $this->replan($import);
        });
    }

    public function commit(RacmImport $import, User $actor): RacmImport
    {
        $this->assertOpen($import);

        // Somebody may have edited the library since the dry run. What was
        // reviewed is what gets written, or nothing is.
        $this->frequencies->flush();
        $stale = false;

        try {
            $committed = DB::transaction(function () use ($import, $actor, &$stale) {
                $this->lockTenant((int) $import->tenant_id);
                $import = RacmImport::withoutGlobalScopes()->lockForUpdate()->findOrFail($import->id);
                $this->assertOpen($import);

                $plan = $this->plan($import);

                if ($this->differsFromReviewed($plan)) {
                    $stale = true;

                    return null;
                }

                if (! $import->isCommittable()) {
                    throw ValidationException::withMessages([
                        'import' => sprintf('%d row(s) block this import. Correct the workbook, or add the missing frequency alias and re-check.', $import->rows_blocked),
                    ]);
                }

                $written = $this->apply($import, $plan, $actor);
                $kept = $this->snapshots->keepTabs($import, $actor);

                $import->forceFill([
                    ...$written,
                    'status' => 'Committed',
                    'error' => null,
                    'committed_by' => $actor->id,
                    'committed_at' => now(),
                ])->save();

                $import->auditAction('racm-imported', null, [
                    'reference' => $import->reference,
                    ...$written,
                    'rows_total' => $import->rows_total,
                    'auditor_tabs_kept' => $kept->pluck('reference')->all(),
                    'conflicts_left_at_default' => collect($plan['rows'])
                        ->flatMap(fn ($e) => $e['conflicts'])->where('by', 'default')->count(),
                ]);

                return $import->fresh();
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $import->forceFill(['status' => 'Failed', 'error' => Str::limit($e->getMessage(), 2000)])->save();

            throw $e;
        }

        if ($stale) {
            $this->replan($import);

            throw ValidationException::withMessages([
                'import' => 'The library has changed since this dry run. The report below has been refreshed; review it and commit again.',
            ]);
        }

        return $committed;
    }

    public function discard(RacmImport $import): RacmImport
    {
        if (! in_array($import->status, ['Dry Run', 'Failed'], true)) {
            throw ValidationException::withMessages([
                'import' => "{$import->reference} is {$import->status} and cannot be discarded.",
            ]);
        }

        $import->forceFill(['status' => 'Discarded'])->save();
        $this->snapshots->dropTabs($import);
        $import->auditAction('racm-import-discarded');

        return $import;
    }

    // ── Staging ──────────────────────────────────────────────────────

    private function stage(RacmImport $import, array $workbook, bool $includeComments): void
    {
        $others = collect($workbook['other'])->filter(fn ($r) => $r['process_key'] !== '');
        $otherByKey = $others->groupBy('process_key');
        $masterKeys = collect($workbook['master'])->pluck('process_key')->flip();

        $rows = collect($workbook['master'])->map(fn (array $row) => [
            'row' => $row,
            'master' => $row['fields'],
            // Two supplement rows with one process number are not comparable;
            // the duplicate check blocks them.
            'other' => $otherByKey->get($row['process_key'])?->first()['fields'] ?? null,
            'duplicate' => ($otherByKey->get($row['process_key'])?->count() ?? 0) > 1 ? Reader::OTHER : null,
        ]);

        foreach ($workbook['other'] as $row) {
            if ($row['process_key'] === '' || ! $masterKeys->has($row['process_key'])) {
                $rows->push(['row' => $row, 'master' => null, 'other' => $row['fields'], 'duplicate' => null]);
            }
        }

        $sequence = 0;

        foreach ($rows as $entry) {
            $row = $entry['row'];

            // A note or a total, not a matrix row.
            if ($row['process_key'] === '' && $row['fields']['control_number'] === '' && ($row['fields']['risk_name'] ?? '') === '') {
                continue;
            }

            $import->rows()->create([
                'sequence' => ++$sequence,
                'sheet' => Str::limit($row['sheet'], 60, ''),
                'row_no' => $row['row_no'],
                'process_ref' => Str::limit($row['process_ref'], 250, ''),
                'process_key' => Str::limit($row['process_key'], 250, ''),
                'master' => $entry['master'],
                'other' => $entry['other'],
                'differences' => $entry['master'] === null ? [] : $this->snapshotDifferences($row, $workbook['snapshots']),
                // Staff are named in these: not kept at all unless asked for.
                'comments' => $includeComments ? $row['comments'] : [],
                'choices' => $entry['duplicate'] ? ['_duplicate' => $entry['duplicate']] : [],
            ]);
        }
    }

    /** Where an auditor batch said something else. Reported, never imported. */
    private function snapshotDifferences(array $row, array $snapshots): array
    {
        $differences = [];

        foreach ($snapshots as $name => $rows) {
            $match = collect($rows)->firstWhere('process_key', $row['process_key']);

            if (! $match || $row['process_key'] === '') {
                continue;
            }

            $fields = [];

            foreach ($row['fields'] as $field => $value) {
                if (isset($match['fields'][$field]) && Reader::fold($match['fields'][$field]) !== Reader::fold($value)) {
                    $fields[] = $field;
                }
            }

            if ($fields !== []) {
                $differences[] = ['sheet' => $name, 'row_no' => $match['row_no'], 'fields' => $fields];
            }
        }

        return $differences;
    }

    // ── Planning ─────────────────────────────────────────────────────

    /** Everything the commit would do, worked out without doing any of it. */
    private function plan(RacmImport $import): array
    {
        $tenantId = (int) $import->tenant_id;
        $rows = $import->rows()->get();
        $baselines = $this->baselines($import);
        $lines = $this->existingLines($tenantId);

        $linesPerRisk = RacmLine::withoutGlobalScopes()->where('tenant_id', $tenantId)->pluck('risk_id')->countBy();
        $entries = [];

        foreach ($rows as $row) {
            $key = $row->process_key;
            $entries[] = [
                'row' => $row,
                'baseline' => $key === '' ? null : $baselines->get($key),
                'line' => $line = $key === '' ? null : $lines->get($key),
                'risk_lines' => $line ? ($linesPerRisk[$line->risk_id] ?? 0) : 0,
                ...$this->interpret($row, $baselines->get($key), $tenantId),
            ];
        }

        $this->flagRemoved($entries, $tenantId);
        $this->flagDuplicates($entries);
        $this->groupNewControls($entries);
        $this->groupNewRisks($entries, $tenantId);
        $this->flagIdenticalWording($entries);

        foreach ($entries as &$entry) {
            $entry = [...$entry, ...$this->outcome($entry)];
        }
        unset($entry);

        $this->flagDisagreements($entries);

        return ['rows' => $entries, 'summary' => $this->summarise($import, $entries, $baselines, $lines)];
    }

    /**
     * Clean one row, settle its conflicts and list what is wrong with it.
     *
     * @return array{parsed: array<string, mixed>, conflicts: array<int, array<string, mixed>>, warnings: array<int, string>, missing: array<int, string>, blockers: array<int, string>}
     */
    private function interpret(RacmImportRow $row, ?RacmImportRow $baseline, int $tenantId): array
    {
        $master = $row->master;
        $other = $row->other;
        $warnings = [];
        $blockers = [];
        $conflicts = [];
        $values = [];

        foreach (array_keys(self::LABELS) as $field) {
            if ($field === 'assertions') {
                continue;
            }

            $a = $master[$field] ?? '';
            $b = $other[$field] ?? '';
            $values[$field] = $a !== '' ? $a : $b;

            $saysNothing = $field === 'operating' && in_array(Reader::fold($b), self::NOT_TESTED, true);

            if ($a === '' && $b !== '' && $master !== null && ! $saysNothing) {
                $warnings[] = sprintf('%s is blank in "%s" and taken from "%s".', self::LABELS[$field], Reader::MASTER, Reader::OTHER);
            }

            // A blank against a value is an answer arriving, not a conflict.
            if ($a === '' || $b === '' || $this->sameAnswer($field, $a, $b, $tenantId)) {
                continue;
            }

            $conflict = $this->settle($row, $baseline, $field, $a, $b);
            $conflicts[] = $conflict;
            $values[$field] = match ($conflict['choice']) {
                'other' => $b,
                'not_tested' => '',
                default => $a,
            };
        }

        $parsed = [
            'process_name' => $values['process_name'] ?: null,
            'fsli' => $this->accountName($values['fsli']),
            'owner' => $this->ownerName($values['owner']),
            'risk_name' => Reader::line($values['risk_name']) ?: null,
            'risk_description' => $values['risk_description'] ?: null,
            'objective' => $values['objective'] ?: null,
            'control_number' => $values['control_number'] ?: null,
            'description' => $values['description'] ?: null,
        ];

        if ($row->process_key === '') {
            $blockers[] = 'This row has no process number, which is what rows are matched on.';
        } elseif (mb_strlen($row->process_ref) > 40) {
            $blockers[] = 'The process number is longer than 40 characters.';
        }

        if ($duplicate = $row->choices['_duplicate'] ?? null) {
            $blockers[] = sprintf('%s appears more than once in "%s".', $row->process_ref, $duplicate);
        }

        foreach (['risk_name' => 255, 'process_name' => 255, 'fsli' => 190, 'owner' => 255, 'control_number' => 60] as $field => $max) {
            if (mb_strlen((string) $parsed[$field]) > $max) {
                $blockers[] = sprintf('%s is longer than %d characters.', self::LABELS[$field], $max);
            }
        }

        if ($parsed['risk_name'] === null) {
            $blockers[] = 'This row names no risk.';
        }

        // ── Answers that must be recognised ──────────────────────────
        $frequency = $this->frequencies->resolve($values['frequency'], $tenantId);

        if (! $frequency) {
            $blockers[] = $values['frequency'] === ''
                ? 'Frequency is blank.'
                : sprintf('"%s" is not a frequency this system knows.', $values['frequency']);
        }

        $parsed['frequency_id'] = $frequency?->id;
        $parsed['frequency_code'] = $frequency?->code;
        $parsed['frequency_raw'] = $values['frequency'] ?: null;

        $parsed['type'] = self::TYPES[Reader::fold($values['type'])] ?? null;
        $parsed['method'] = self::METHODS[$this->methodKey($values['method'])] ?? null;

        foreach (['type', 'method'] as $field) {
            if ($parsed[$field] === null) {
                $blockers[] = $values[$field] === ''
                    ? self::LABELS[$field].' is blank.'
                    : sprintf('"%s" is not a control %s this system knows.', $values[$field], $field);
            }
        }

        $parsed['significance'] = match (preg_replace('/[^a-z]/', '', Reader::fold($values['significance']))) {
            'key' => true,
            'nonkey', 'notkey' => false,
            default => null,
        };

        if ($parsed['significance'] === null && $values['significance'] !== '') {
            $blockers[] = sprintf('"%s" is not a significance this system knows.', $values['significance']);
        }

        // ── Answers that may be blank ────────────────────────────────
        $parsed['fraud'] = match (Reader::fold($values['fraud'])) {
            'yes', 'y' => true, 'no', 'n' => false, default => null,
        };
        $parsed['spreadsheet'] = match (Reader::fold($values['spreadsheet'])) {
            'yes', 'y' => 'Yes', 'no', 'n' => 'No', 'n/a', 'na' => 'N/A', default => null,
        };

        foreach (['fraud', 'spreadsheet'] as $field) {
            if ($parsed[$field] === null && $values[$field] !== '') {
                $warnings[] = sprintf('%s says "%s", which is neither yes nor no. Left unanswered.', self::LABELS[$field], $values[$field]);
            }
        }

        $parsed['applications'] = $this->applications($values['applications']);

        foreach ($parsed['applications'] ?? [] as $name) {
            if (mb_strlen($name) > 120) {
                $blockers[] = 'An IT application name is longer than 120 characters.';
            }
        }

        if (preg_match('/[^,;\s]\s*\n\s*\S/u', $values['applications'])) {
            $warnings[] = sprintf('IT dependencies: "%s" has a line break and no comma, so it is read as one application.', Reader::line($values['applications']));
        }

        $parsed['assertions'] = $this->assertions($master ?? $other ?? [], $warnings);

        // ── What the client stated, kept as a statement ──────────────
        $parsed['design'] = self::DESIGN[Reader::fold($values['design'])] ?? null;

        $parsed['design_raw'] = $values['design'] ?: null;

        if ($parsed['design'] === null && $values['design'] !== '' && ! in_array(Reader::fold($values['design']), self::OUR_BLANKS, true)) {
            $warnings[] = sprintf('Design says "%s", which is not recognised. Kept as written.', $values['design']);
        }

        $operating = Reader::fold($values['operating']);
        $parsed['operating'] = self::OPERATING[$operating] ?? null;
        $parsed['operating_raw'] = $values['operating'] ?: null;

        if ($parsed['operating'] === null && ! in_array($operating, self::NOT_TESTED, true)) {
            $warnings[] = sprintf('Operating effectiveness says "%s", which is not a result. Not Tested.', $values['operating']);
        }

        if ($conflict = collect($conflicts)->firstWhere('field', 'operating')) {
            $parsed['operating_note'] = sprintf(
                '"%s" in %s; "%s" in %s', $conflict['master'], Reader::MASTER, $conflict['other'], Reader::OTHER,
            );
        }

        $missing = array_values(array_filter(
            self::EXPECTED,
            fn (string $field) => $parsed[$field] === null || ($field === 'assertions' && $parsed[$field] === []),
        ));

        if ($values['significance'] === '') {
            $missing[] = 'significance';
        }

        if ($master === null) {
            $warnings[] = sprintf('Only in "%s", so it carries no account or assertions.', Reader::OTHER);
        }

        return compact('parsed', 'conflicts', 'warnings', 'missing', 'blockers');
    }

    /** The decision on one conflict: chosen, carried from the last import, or the default. */
    private function settle(RacmImportRow $row, ?RacmImportRow $baseline, string $field, string $a, string $b): array
    {
        $default = $field === 'operating' ? 'not_tested' : 'master';
        $options = $field === 'operating' ? ['not_tested', 'master', 'other'] : ['master', 'other'];

        $made = $row->choices[$field] ?? null;
        $by = $made ? 'operator' : 'default';
        $choice = $made['choice'] ?? $default;

        if (! $made) {
            // The same disagreement, already settled in an earlier import.
            $earlier = collect($baseline->conflicts ?? [])->firstWhere('field', $field);

            if ($earlier && $earlier['by'] !== 'default' && $earlier['master'] === $a && $earlier['other'] === $b) {
                [$choice, $by] = [$earlier['choice'], 'carried'];
            }
        }

        return [
            'field' => $field, 'label' => self::LABELS[$field], 'master' => $a, 'other' => $b,
            'options' => $options, 'default' => $default, 'choice' => $choice, 'by' => $by,
        ];
    }

    /** Whether two spellings of a field say the same thing. Snapshots compare with it too. */
    public function sameAnswer(string $field, string $a, string $b, int $tenantId): bool
    {
        if (Reader::fold($a) === Reader::fold($b)) {
            return true;
        }

        $same = fn ($x, $y) => $x !== null && $x === $y;

        return match ($field) {
            'frequency' => $same($this->frequencies->resolve($a, $tenantId)?->id, $this->frequencies->resolve($b, $tenantId)?->id),
            'type' => $same(self::TYPES[Reader::fold($a)] ?? null, self::TYPES[Reader::fold($b)] ?? null),
            'method' => $same(self::METHODS[$this->methodKey($a)] ?? null, self::METHODS[$this->methodKey($b)] ?? null),
            'applications' => $this->foldList($this->applications($a)) === $this->foldList($this->applications($b)),
            'owner' => Reader::fold($this->ownerName($a)) === Reader::fold($this->ownerName($b)),
            'operating' => in_array(Reader::fold($a), self::NOT_TESTED, true) && in_array(Reader::fold($b), self::NOT_TESTED, true),
            default => false,
        };
    }

    /**
     * A process the last import put on the matrix and somebody has since
     * taken off. Bringing it back reuses its risk and control: treating it
     * as new would create both twice.
     */
    private function flagRemoved(array &$entries, int $tenantId): void
    {
        foreach ($entries as $i => $entry) {
            $baseline = $entry['line'] ? null : $entry['baseline'];
            $control = $this->existingControl($baseline?->control_id, $tenantId);
            $risk = $this->existingRisk($baseline?->risk_id, $tenantId);

            $entries[$i]['restores'] = $control && $risk ? ['control' => $control, 'risk' => $risk] : null;
        }
    }

    private function flagDuplicates(array &$entries): void
    {
        $seen = collect($entries)->filter(fn ($e) => $e['row']->process_key !== '')->groupBy(fn ($e) => $e['row']->process_key);

        foreach ($entries as &$entry) {
            $twins = $seen->get($entry['row']->process_key, collect());

            if ($twins->count() > 1) {
                $entry['blockers'][] = sprintf(
                    'Process number %s is on %d rows (%s).', $entry['row']->process_ref, $twins->count(),
                    $twins->map(fn ($e) => $e['row']->sheet.' row '.$e['row']->row_no)->implode(', '),
                );
            }
        }
    }

    /**
     * Rows that name one control number AND describe one control with the
     * same words are one control on several rows. A shared number alone, or
     * shared words alone, never joins two rows.
     */
    private function groupNewControls(array &$entries): void
    {
        $byNumber = [];

        foreach ($entries as $i => $entry) {
            $p = $entry['parsed'];
            $entries[$i]['control_group'] = "row-{$i}";

            if ($p['control_number'] === null) {
                continue;
            }

            $byNumber[Reader::key($p['control_number'])][] = $i;

            if ($p['description'] !== null) {
                $entries[$i]['control_group'] = md5(json_encode([
                    Reader::key($p['control_number']), Reader::fold($p['description']),
                    $p['type'], $p['method'], $p['frequency_id'], Reader::fold($p['owner']),
                ]));
            }
        }

        foreach ($byNumber as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }

            foreach ($indexes as $i) {
                $mates = array_filter($indexes, fn ($j) => $j !== $i);
                $names = implode(', ', array_map(fn ($j) => $entries[$j]['row']->process_ref, $mates));
                $joined = array_filter($mates, fn ($j) => $entries[$j]['control_group'] === $entries[$i]['control_group']);

                $entries[$i]['warnings'][] = count($joined) === count($mates)
                    ? "One control shared with {$names}: same control number and wording."
                    : "Control number {$entries[$i]['parsed']['control_number']} is also used by {$names}, for a different control. Kept separate.";
            }
        }

        // A row already on the matrix keeps its control; a new row sharing
        // it joins that one.
        $existing = [];

        foreach ($entries as $entry) {
            if ($entry['line']) {
                $existing[$entry['control_group']][$entry['line']->control_id] = true;
            }
        }

        foreach ($entries as $i => $entry) {
            $ids = array_keys($existing[$entry['control_group']] ?? []);
            $entries[$i]['joins_control'] = $entry['restores'] ? $entry['restores']['control']->id : (! $entry['line'] && count($ids) === 1 ? $ids[0] : null);
        }
    }

    /** The same risk under the same account is one risk with several controls. */
    private function groupNewRisks(array &$entries, int $tenantId): void
    {
        $taken = [];
        $existing = [];

        foreach ($entries as $i => $entry) {
            $p = $entry['parsed'];
            $entries[$i]['risk_group'] = md5(json_encode([
                Reader::fold($p['fsli']), Reader::fold($p['risk_name']), Reader::fold($p['risk_description']),
            ]));

            if ($entry['line']) {
                $existing[$entries[$i]['risk_group']][$entry['line']->risk_id] = $entry['line']->risk;
                $taken[$entries[$i]['risk_group'].'|'.$entry['control_group']] = true;
            }
        }

        foreach ($entries as $i => $entry) {
            if ($entry['line']) {
                continue;
            }

            if ($entry['restores']) {
                $entries[$i]['joins_risk'] = $entry['restores']['risk']->id;

                continue;
            }

            $pair = $entry['risk_group'].'|'.$entry['control_group'];

            // One control twice on one risk and account would be one line.
            if (isset($taken[$pair])) {
                $entries[$i]['risk_group'] .= "-{$i}";
                $pair = $entries[$i]['risk_group'].'|'.$entry['control_group'];
            }

            $taken[$pair] = true;
            $candidates = $existing[$entries[$i]['risk_group']] ?? [];
            $risk = count($candidates) === 1 ? reset($candidates) : null;

            // Mapping a control to a scored risk moves its residual position
            // and can raise a breach alert. An import never does that.
            $entries[$i]['joins_risk'] = $risk && $this->isUnscored($risk) ? $risk->id : null;

            if ($risk && $entries[$i]['joins_risk'] === null) {
                $entries[$i]['warnings'][] = "{$risk->code} has the same wording but is already scored, so this row gets a risk of its own.";
            }
        }
    }

    /** Flagged for a person to decide. Never merged. */
    private function flagIdenticalWording(array &$entries): void
    {
        $groups = [];

        foreach ($entries as $i => $entry) {
            if ($entry['parsed']['description'] !== null) {
                $groups[md5(Reader::fold($entry['parsed']['description']))][] = $i;
            }
        }

        foreach ($groups as $indexes) {
            if (collect($indexes)->map(fn ($i) => $entries[$i]['control_group'])->unique()->count() < 2) {
                continue;
            }

            foreach ($indexes as $i) {
                $names = collect($indexes)->reject(fn ($j) => $j === $i)
                    ->map(fn ($j) => $entries[$j]['parsed']['control_number'] ?? $entries[$j]['row']->process_ref)->implode(', ');
                $entries[$i]['warnings'][] = "Same control description as {$names}. Kept separate; review whether they are one control.";
                $entries[$i]['identical'] = true;
            }
        }
    }

    /** @return array{outcome: string, action: string, can_apply: bool, changes: array<int, array<string, mixed>>} */
    private function outcome(array $entry): array
    {
        if ($entry['blockers'] !== []) {
            return ['outcome' => 'blocked', 'action' => 'keep', 'can_apply' => false, 'changes' => [], 'warnings' => $entry['warnings']];
        }

        $line = $entry['line'];

        if (! $line && $entry['restores']) {
            ['risk' => $risk, 'control' => $control] = $entry['restores'];
            // Putting it back must not move a score: see groupNewRisks().
            $safe = $this->isUnscored($risk) || $risk->controls()->withoutGlobalScopes()->whereKey($control->id)->exists();

            return [
                'outcome' => 'review',
                'action' => $safe ? ($entry['row']->choices['_action']['choice'] ?? 'keep') : 'keep',
                'can_apply' => $safe,
                'changes' => [],
                'warnings' => [
                    ...$entry['warnings'],
                    "Taken off the matrix here. Applying this puts it back with {$control->control_ref} and {$risk->code}, worded as they are here.",
                    ...($safe ? [] : ["{$risk->code} is scored and no longer mapped to {$control->control_ref}. Add the row on the matrix instead."]),
                ],
            ];
        }

        if (! $line) {
            return ['outcome' => 'added', 'action' => 'apply', 'can_apply' => true, 'changes' => [], 'warnings' => $entry['warnings']];
        }

        if (! $line->control || ! $line->risk) {
            return [
                'outcome' => 'review', 'action' => 'keep', 'can_apply' => false, 'changes' => [],
                'warnings' => [...$entry['warnings'], 'Its risk or control has been deleted here. Nothing will be written.'],
            ];
        }

        [$changes, $drift] = $this->changes($entry);
        $warnings = $entry['warnings'];

        if ($drift !== []) {
            $warnings[] = 'Differs from the workbook here, and left as it is: '.implode(', ', $drift).'.';
        }

        if ($changes === []) {
            return ['outcome' => 'unchanged', 'action' => 'apply', 'can_apply' => true, 'changes' => [], 'warnings' => $warnings];
        }

        $scopes = collect($changes)->pluck('scope')->unique();
        $status = $line->control->status;
        $reasons = [];
        $canApply = true;

        if ($scopes->contains('control') && $status !== 'Draft') {
            $canApply = $status === 'Active';
            $reasons[] = $canApply
                ? "{$line->control->control_ref} is approved. Applying this sends it back for approval."
                : "{$line->control->control_ref} is {$status} and cannot be changed by an import.";
        }

        if ($scopes->contains('control') && $status === 'Draft' && $line->control->return_reason) {
            $reasons[] = "{$line->control->control_ref} was returned for correction and somebody may be working on it.";
        }

        if ($scopes->contains('risk')) {
            if (! $this->isUnscored($line->risk)) {
                $reasons[] = "{$line->risk->code} has been assessed on its present wording.";
            }

            if ($entry['risk_lines'] > 1) {
                $reasons[] = "{$line->risk->code} is on {$entry['risk_lines']} matrix rows; changing it changes them all.";
            }
        }

        $local = collect($changes)->where('local_edit', true)->pluck('label');

        if ($local->isNotEmpty()) {
            $reasons[] = 'Differs from the last import here as well: '.$local->implode(', ').'.';
        }

        $outcome = $reasons === [] ? 'changed' : 'review';
        $action = $entry['row']->choices['_action']['choice'] ?? ($outcome === 'changed' ? 'apply' : 'keep');

        return [
            'outcome' => $outcome,
            'action' => $canApply ? $action : 'keep',
            'can_apply' => $canApply,
            'changes' => $changes,
            'warnings' => [...$warnings, ...$reasons],
        ];
    }

    /**
     * What the workbook now says that the library does not. A value the
     * workbook has not changed since the last import is a local edit and
     * stays; a blank never erases.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>}
     */
    private function changes(array $entry): array
    {
        $now = $this->libraryValues($entry['line'], $entry['baseline']);
        $base = $entry['baseline']?->parsed;
        $changes = [];
        $drift = [];

        foreach (self::SCOPES as $field => $scope) {
            $key = $field === 'frequency' ? 'frequency_id' : $field;
            $new = $entry['parsed'][$key] ?? null;

            // A blank never erases. A statement the client withdrew is reported.
            if (($new === null && $scope !== 'stated') || $this->sameValue($field, $new, $now[$field])) {
                continue;
            }

            if ($scope === 'stated' && in_array(Reader::fold($entry['parsed']["{$field}_raw"] ?? null), self::OUR_BLANKS, true)) {
                continue;
            }

            $known = $base !== null && array_key_exists($key, $base);
            $sinceLast = ! $known || ! $this->sameValue($field, $new, $base[$key]);

            if (! $sinceLast) {
                // Rows sharing a record differ by a capital letter; that is not drift.
                if (! is_string($new) || Reader::fold($new) !== Reader::fold($now[$field])) {
                    $drift[] = self::LABELS[$field];
                }

                continue;
            }

            $changes[] = [
                'field' => $field,
                'label' => self::LABELS[$field],
                'scope' => $scope,
                'from' => $this->display($field, $now[$field]),
                'to' => $this->display($field, $field === 'frequency' ? $entry['parsed']['frequency_raw'] : $new),
                'local_edit' => $scope !== 'stated' && (! $known || ! $this->sameValue($field, $base[$key], $now[$field])),
            ];
        }

        return [$changes, $drift];
    }

    private function libraryValues(RacmLine $line, ?RacmImportRow $baseline): array
    {
        $control = $line->control;

        return [
            'objective' => $control->objective,
            'description' => $control->description,
            'owner' => $control->owner_role,
            'frequency' => $control->resolvedFrequency()?->id,
            'significance' => (bool) $control->is_key_control,
            'type' => $control->type,
            'method' => $control->nature,
            'applications' => $control->itApplications->pluck('name')->all(),
            'fraud' => $control->is_fraud_control,
            'spreadsheet' => $control->key_spreadsheet,
            'risk_name' => $line->risk->title,
            'risk_description' => $line->risk->description,
            'fsli' => $line->financialStatementItem?->name,
            'process_name' => $line->process_name,
            'control_number' => $line->control_number,
            'assertions' => $line->coveredAssertions(),
            // Statements live only on staged rows.
            'design' => $baseline->parsed['design'] ?? null,
            'operating' => $baseline->parsed['operating'] ?? null,
        ];
    }

    private function sameValue(string $field, mixed $a, mixed $b): bool
    {
        return match ($field) {
            'applications' => $this->foldList($a) === $this->foldList($b),
            'fsli' => FinancialStatementItem::normalise($a) === FinancialStatementItem::normalise($b),
            'assertions' => collect($a)->sort()->values()->all() === collect($b)->sort()->values()->all(),
            'frequency' => (int) $a === (int) $b,
            default => is_string($a) || is_string($b)
                ? trim((string) $a) === trim((string) $b)
                : $a === $b,
        };
    }

    private function display(string $field, mixed $value): string
    {
        return match (true) {
            $value === null || $value === [] => '—',
            $field === 'frequency' && is_int($value) => ControlFrequency::find($value)?->label ?? (string) $value,
            $field === 'assertions' => implode(', ', array_map(fn ($a) => RacmLine::ASSERTIONS[$a] ?? $a, $value)),
            is_array($value) => implode(', ', $value),
            is_bool($value) => $value ? 'Yes' : 'No',
            default => (string) $value,
        };
    }

    /** Two rows that would change one record two ways: neither is applied. */
    private function flagDisagreements(array &$entries): void
    {
        $wanted = [];

        foreach ($entries as $i => $entry) {
            foreach ($entry['changes'] as $change) {
                if (in_array($change['scope'], ['control', 'risk'], true)) {
                    $record = $change['scope'].'-'.($change['scope'] === 'control' ? $entry['line']->control_id : $entry['line']->risk_id);
                    $wanted["{$record}|{$change['field']}"][$change['to']][] = $i;
                }
            }
        }

        foreach ($wanted as $values) {
            if (count($values) < 2) {
                continue;
            }

            foreach (array_merge(...array_values($values)) as $i) {
                $entries[$i]['outcome'] = 'review';
                $entries[$i]['action'] = 'keep';
                $entries[$i]['can_apply'] = false;
                $entries[$i]['warnings'][] = 'Rows sharing this record disagree about it. Nothing will be written.';
            }
        }
    }

    private function storable(array $entry): array
    {
        return [
            'parsed' => $entry['parsed'],
            'conflicts' => $entry['conflicts'],
            'warnings' => array_values(array_unique($entry['warnings'])),
            'missing' => $entry['missing'],
            'blockers' => $entry['blockers'],
            'changes' => $entry['changes'],
            'outcome' => $entry['outcome'],
            'action' => $entry['action'],
            'can_apply' => $entry['can_apply'],
            'risk_id' => $entry['line']?->risk_id,
            'control_id' => $entry['line']?->control_id,
            'racm_line_id' => $entry['line']?->id,
        ];
    }

    private function differsFromReviewed(array $plan): bool
    {
        foreach ($plan['rows'] as $entry) {
            $row = $entry['row'];

            foreach (['parsed', 'conflicts', 'changes', 'blockers', 'outcome', 'action'] as $key) {
                if ($this->canonical($row->{$key}) !== $this->canonical($entry[$key])) {
                    return true;
                }
            }

            if ((int) $row->racm_line_id !== (int) $entry['line']?->id) {
                return true;
            }
        }

        return false;
    }

    /** JSON columns may come back with their keys in another order. */
    private function canonical(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort) {
            if (! is_array($v)) {
                return $v;
            }

            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map($sort, $v);
        };

        return json_encode($sort($value));
    }

    // ── Applying ─────────────────────────────────────────────────────

    /** @return array{controls_added: int, controls_changed: int, risks_added: int} */
    private function apply(RacmImport $import, array $plan, User $actor): array
    {
        $tenantId = (int) $import->tenant_id;
        $controls = [];
        $risks = [];
        $amended = [];
        $scopes = $this->controlScopes($import, $plan['rows']);
        $accounts = $this->spellings($plan['rows'], fn ($e) => [$e['parsed']['fsli']]);
        $applications = $this->spellings($plan['rows'], fn ($e) => $e['parsed']['applications'] ?? []);

        foreach ($plan['rows'] as $position => $entry) {
            $row = $entry['row'];
            $p = $entry['parsed'];
            $item = $p['fsli'] === null ? null : FinancialStatementItem::resolve(
                $accounts[Reader::fold($p['fsli'])], $tenantId, ['sort_order' => $position + 1],
            );

            if ($entry['restores'] && ! $entry['line']) {
                if ($entry['action'] === 'apply') {
                    $this->addLine($entry, $entry['restores']['risk'], $entry['restores']['control'], $item, $actor);
                } else {
                    // Still the record of which risk and control it was.
                    $row->forceFill([
                        'risk_id' => $entry['restores']['risk']->id, 'control_id' => $entry['restores']['control']->id,
                    ])->save();
                }

                continue;
            }

            if ($entry['outcome'] === 'added') {
                $control = $controls[$entry['control_group']]
                    ??= $this->existingControl($entry['joins_control'], $tenantId)
                    ?? $this->createControl($import, $entry, $applications, $scopes[$entry['control_group']], $actor);
                $risk = $risks[$entry['risk_group']]
                    ??= $this->existingRisk($entry['joins_risk'], $tenantId)
                    ?? $this->createRisk($entry, $tenantId);

                $this->addLine($entry, $risk, $control, $item, $actor);

                continue;
            }

            if ($entry['action'] === 'apply' && $entry['changes'] !== []) {
                $this->applyChanges($import, $entry, $item, $applications, $actor, $amended);
            }
        }

        $created = fn (array $made) => count(array_filter($made, fn ($record) => $record->wasRecentlyCreated));

        return [
            'controls_added' => $created($controls),
            'controls_changed' => count($amended),
            'risks_added' => $created($risks),
        ];
    }

    private function addLine(array $entry, Risk $risk, Control $control, ?FinancialStatementItem $item, User $actor): void
    {
        $row = $entry['row'];
        $p = $entry['parsed'];

        $line = $this->racm->addLine($risk, $control, $item, $p['assertions'] ?? [], $actor, [
            'process_ref' => $row->process_ref,
            'process_name' => $p['process_name'],
            'control_number' => $p['control_number'],
            'source_ref' => "{$row->sheet}!{$row->row_no}",
            'sort_order' => $row->sequence,
        ]);

        $row->forceFill([
            'risk_id' => $risk->id, 'control_id' => $control->id, 'racm_line_id' => $line->id,
        ])->save();
    }

    /**
     * The entities each new control covers. A control on rows under several
     * accounts covers every entity that any of those accounts does.
     *
     * @return array<string, array<int, int>> control group => entity ids
     */
    private function controlScopes(RacmImport $import, array $entries): array
    {
        $all = $import->entity_ids ?? [];
        $limits = $import->account_entities ?? [];

        return collect($entries)->where('outcome', 'added')->groupBy('control_group')
            ->map(function (Collection $set) use ($all, $limits) {
                $covered = $set->flatMap(fn ($e) => $limits[Reader::fold($e['parsed']['fsli'])] ?? $all)->all();

                return array_values(array_intersect($all, $covered));
            })->all();
    }

    private function createControl(RacmImport $import, array $entry, array $spellings, array $entityIds, User $actor): Control
    {
        $p = $entry['parsed'];

        return $this->controls->create([
            'tenant_id' => $import->tenant_id,
            'title' => $this->controlTitle($p),
            'description' => $p['description'],
            'objective' => $p['objective'],
            ...$this->controlAttributes($p),
            'is_key_control' => (bool) $p['significance'],
            'is_icfr' => true,
            'is_fraud_control' => $p['fraud'],
            'key_spreadsheet' => $p['spreadsheet'],
            'owner_role' => $p['owner'],
            'source_ref' => Str::limit("{$entry['row']->sheet}!{$entry['row']->row_no}", 40, ''),
            'notes' => $this->notes($import, $entry),
            'it_applications' => $this->spelled($p['applications'] ?? [], $spellings),
            'legal_entities' => $entityIds,
        ], $actor);
    }

    private function controlAttributes(array $p): array
    {
        $frequency = ControlFrequency::findOrFail($p['frequency_id']);

        return [
            'type' => $p['type'],
            'nature' => $p['method'],
            'frequency' => $frequency->legacy_frequency,
            'frequency_id' => $frequency->id,
            'frequency_raw' => $p['frequency_raw'],
        ];
    }

    private function createRisk(array $entry, int $tenantId): Risk
    {
        // No scores: a risk nobody has assessed has none.
        return Risk::create([
            'tenant_id' => $tenantId,
            'code' => Risk::nextReference('RSK', false, 'code'),
            'title' => $entry['parsed']['risk_name'],
            'description' => $entry['parsed']['risk_description'],
            'status' => 'active',
        ]);
    }

    private function applyChanges(RacmImport $import, array $entry, ?FinancialStatementItem $item, array $spellings, User $actor, array &$amended): void
    {
        $p = $entry['parsed'];
        $line = $entry['line'];
        $fields = collect($entry['changes'])->groupBy('scope')->map(fn ($c) => $c->pluck('field')->all());

        if ($changed = $fields->get('line')) {
            if (in_array('assertions', $changed, true)) {
                $this->racm->setAssertions($line, $p['assertions']);
            }

            $update = array_intersect_key($p, array_flip(array_intersect($changed, ['process_name', 'control_number'])));

            if (in_array('fsli', $changed, true)) {
                $update['financial_statement_item_id'] = $item->id;
            }

            if ($update !== []) {
                $this->racm->updateLine($line, $update);
            }
        }

        if ($changed = $fields->get('risk')) {
            $risk = Risk::withoutGlobalScopes()->findOrFail($line->risk_id);
            $update = [];

            if (in_array('risk_name', $changed, true)) {
                $update['title'] = $p['risk_name'];
            }

            if (in_array('risk_description', $changed, true)) {
                $update['description'] = $p['risk_description'];
                $update['description_rich'] = null;
            }

            $risk->update($update);
        }

        if ($changed = $fields->get('control')) {
            $control = Control::withoutGlobalScopes()->findOrFail($line->control_id);

            // Another row sharing this control has already made the change.
            if (isset($amended[$control->id]) && array_diff($changed, $amended[$control->id]) === []) {
                return;
            }

            $this->controls->amend(
                $control, $this->amendment($entry, $changed, $spellings), $actor,
                "Revised in the client's RACM ({$import->reference})", notify: false,
            );
            $amended[$control->id] = array_unique([...($amended[$control->id] ?? []), ...$changed]);
        }
    }

    private function amendment(array $entry, array $changed, array $spellings): array
    {
        $p = $entry['parsed'];
        $data = [];

        foreach ($changed as $field) {
            $data += match ($field) {
                'objective' => ['objective' => $p['objective'], 'objective_rich' => null],
                'description' => ['description' => $p['description'], 'description_rich' => null],
                'owner' => ['owner_role' => $p['owner']],
                'type' => ['type' => $p['type']],
                'method' => ['nature' => $p['method']],
                'frequency' => array_intersect_key($this->controlAttributes($p), array_flip(['frequency', 'frequency_id', 'frequency_raw'])),
                'significance' => ['is_key_control' => $p['significance']],
                'fraud' => ['is_fraud_control' => $p['fraud']],
                'spreadsheet' => ['key_spreadsheet' => $p['spreadsheet']],
                'applications' => ['it_applications' => $this->spelled($p['applications'], $spellings)],
                default => [],
            };
        }

        // The title was made from the objective; follow it unless renamed.
        $base = $entry['baseline']?->parsed;

        if (isset($data['objective']) && $base && $entry['line']->control->title === $this->controlTitle($base)) {
            $data['title'] = $this->controlTitle($p);
        }

        return $data;
    }

    /** The matrix gives controls no title. Number first, then what it is for. */
    private function controlTitle(array $p): string
    {
        $about = Reader::line($p['objective'] ?? $p['process_name'] ?? $p['risk_name']);

        return Str::limit(trim(($p['control_number'] ? "{$p['control_number']}: " : '').$about), 250);
    }

    private function notes(RacmImport $import, array $entry): string
    {
        $p = $entry['parsed'];
        $row = $entry['row'];

        $operating = match (true) {
            isset($p['operating_note']) => 'the workbook disagrees with itself ('.$p['operating_note'].')'
                .($p['operating'] ? ", {$p['operating']} chosen at import" : ', treated as Not Tested'),
            $p['operating_raw'] !== null => "\"{$p['operating_raw']}\"",
            default => 'not stated',
        };

        $notes = [
            "Imported from the client's RACM ({$import->reference}, {$row->sheet} row {$row->row_no}).",
            'Client-stated, not tested here: design '.($p['design'] ? "\"{$p['design']}\"" : 'not stated')."; operating effectiveness {$operating}.",
        ];

        if ($entry['missing'] !== []) {
            $notes[] = 'Blank in the workbook: '.implode(', ', array_map(fn ($f) => self::LABELS[$f], $entry['missing'])).'.';
        }

        foreach ($row->comments ?? [] as $comment) {
            $notes[] = "Workbook comment ({$comment['cell']}): {$comment['text']}";
        }

        return implode("\n", $notes);
    }

    // ── Summary ──────────────────────────────────────────────────────

    private function summarise(RacmImport $import, array $entries, Collection $baselines, Collection $lines): array
    {
        $all = collect($entries);
        $spelling = $this->spellings($entries, fn ($e) => [$e['parsed']['fsli']]);
        $count = fn (Collection $set, string $outcome) => $set->where('outcome', $outcome)->count();

        $diff = $all->groupBy(fn ($e) => $e['parsed']['fsli'] === null ? '' : $spelling[Reader::fold($e['parsed']['fsli'])])
            ->map(fn (Collection $set, string $name) => [
                'key' => Reader::fold($name),
                'fsli' => $name === '' ? 'No account given' : $name,
                'rows' => $set->count(),
                'added' => $count($set, 'added'),
                'changed' => $count($set, 'changed'),
                'review' => $count($set, 'review'),
                'unchanged' => $count($set, 'unchanged'),
                'incomplete' => $set->filter(fn ($e) => $e['missing'] !== [])->count(),
                'conflicting' => $set->filter(fn ($e) => $e['conflicts'] !== [])->count(),
                'blocked' => $count($set, 'blocked'),
            ])->values()->all();

        $new = $all->where('outcome', 'added');

        return [
            'rows_total' => $all->count(),
            'rows_blocked' => $count($all, 'blocked'),
            'rows_added' => $count($all, 'added'),
            'rows_changed' => $count($all, 'changed'),
            'rows_review' => $count($all, 'review'),
            'rows_unchanged' => $count($all, 'unchanged'),
            'rows_incomplete' => $all->filter(fn ($e) => $e['missing'] !== [])->count(),
            'rows_conflicting' => $all->filter(fn ($e) => $e['conflicts'] !== [])->count(),
            'controls_total' => $all->pluck('control_group')->unique()->count(),
            'controls_added' => $new->whereNull('joins_control')->pluck('control_group')->unique()->count(),
            'controls_changed' => $all->where('action', 'apply')
                ->filter(fn ($e) => collect($e['changes'])->contains('scope', 'control'))
                ->pluck('line.control_id')->unique()->count(),
            'risks_added' => $new->whereNull('joins_risk')->pluck('risk_group')->unique()->count(),
            'diff_report' => $diff,
            'warnings' => $this->workbookWarnings($import, $all, $lines),
        ];
    }

    /** @return array<int, array{title: string, detail: array<int, string>}> */
    private function workbookWarnings(RacmImport $import, Collection $entries, Collection $lines): array
    {
        $warnings = [];
        $add = function (string $title, $detail = []) use (&$warnings) {
            $warnings[] = ['title' => $title, 'detail' => collect($detail)->values()->take(60)->all()];
        };

        $committed = $import->source_hash === null ? null : RacmImport::withoutGlobalScopes()
            ->where('tenant_id', $import->tenant_id)->where('source_hash', $import->source_hash)
            ->where('status', 'Committed')->whereKeyNot($import->id)->value('reference');

        if ($committed) {
            $add("This exact file was committed as {$committed}.");
        }

        $carried = $this->carriedScopes((int) $import->tenant_id, $import->entity_ids ?? []);
        $inWorkbook = $entries->map(fn ($e) => Reader::fold($e['parsed']['fsli']));
        $dropped = collect($carried['dropped'])->filter(fn ($key) => $inWorkbook->contains($key));

        if ($dropped->isNotEmpty()) {
            $add('Some accounts were limited to entities that are not in this import, so the limit is not kept. Check their entities.', $dropped);
        }

        $identical = $entries->filter(fn ($e) => $e['identical'] ?? false)
            ->groupBy(fn ($e) => md5(Reader::fold($e['parsed']['description'])));

        if ($identical->isNotEmpty()) {
            $add(
                sprintf('%d group(s) of controls share identical wording. Each stays its own control; review whether any are one.', $identical->count()),
                $identical->map(fn ($g) => $g->map(fn ($e) => $e['parsed']['control_number'] ?? $e['row']->process_ref)->unique()->implode(', ')),
            );
        }

        $only = $entries->filter(fn ($e) => $e['row']->master === null);

        if ($only->isNotEmpty()) {
            $add(sprintf('%d row(s) are only in "%s".', $only->count(), Reader::OTHER), $only->map(fn ($e) => $e['row']->process_ref));
        }

        $unshared = $entries->filter(fn ($e) => $e['row']->master !== null && $e['row']->other === null);

        if ($unshared->isNotEmpty() && $unshared->count() < $entries->count()) {
            $add(sprintf('%d row(s) are only in "%s".', $unshared->count(), Reader::MASTER), $unshared->map(fn ($e) => $e['row']->process_ref));
        }

        $owners = $entries->pluck('parsed.owner')->filter()->unique()
            ->groupBy(fn (string $name) => preg_replace('/[^a-z]/', '', preg_replace('/\b(of|and|the)\b/', '', mb_strtolower($name))))
            ->filter(fn (Collection $names) => $names->count() > 1);

        if ($owners->isNotEmpty()) {
            $add('Some owners are spelled more than one way. Each is kept as written.', $owners->map(fn ($names) => $names->implode(' / ')));
        }

        $accounts = $entries->map(fn ($e) => Reader::line($e['row']->master['fsli'] ?? ''))->filter()->unique()
            ->groupBy(fn ($name) => Reader::fold($name))->filter(fn ($names) => $names->count() > 1);

        if ($accounts->isNotEmpty()) {
            $add('Some accounts are spelled more than one way and are read as one.', $accounts->map(fn ($names) => $names->implode(' / ')));
        }

        $differences = $entries->flatMap(fn ($e) => collect($e['row']->differences)->map(fn ($d) => [...$d, 'ref' => $e['row']->process_ref]));

        if ($differences->isNotEmpty()) {
            $add('Auditor batches differ from the master. They are kept as snapshots and not imported; the master is used.', $differences->groupBy('sheet')->map(
                fn ($set, $sheet) => sprintf('%s: %d row(s) — %s', $sheet, $set->count(), $set->flatMap(fn ($d) => $d['fields'])->countBy()
                    ->map(fn ($n, $field) => (self::LABELS[$field] ?? RacmLine::ASSERTIONS[$field] ?? $field)." {$n}")->implode(', ')),
            ));
        }

        $gone = $lines->keys()->diff($entries->map(fn ($e) => $e['row']->process_key));

        if ($gone->isNotEmpty()) {
            $add(
                sprintf('%d process number(s) on the matrix are not in this workbook. Nothing is removed.', $gone->count()),
                $gone->map(fn ($key) => $lines->get($key)->process_ref),
            );
        }

        $comments = collect($import->sheets)->where('role', 'master')->sum('comments');

        if ($comments > 0 && ! $import->include_comments) {
            $add("{$comments} cell comment(s) were not read. They may name staff.");
        }

        return $warnings;
    }

    // ── Cleaning ─────────────────────────────────────────────────────

    /** @return array<int, string>|null null = not answered; [] = answered "none" */
    private function applications(string $raw): ?array
    {
        if (Reader::line($raw) === '') {
            return null;
        }

        return collect(preg_split('/[,;]/', $raw))
            ->map(fn ($name) => Reader::line($name))
            ->reject(fn ($name) => in_array(ItApplication::normalise($name), ItApplication::NONE, true))
            ->unique(fn ($name) => ItApplication::normalise($name))
            ->values()->all();
    }

    /** @return array<int, string>|null null when the tab has no assertion columns */
    private function assertions(array $fields, array &$warnings): ?array
    {
        $columns = array_intersect(Reader::assertionFields(), array_keys($fields));

        if ($columns === []) {
            return null;
        }

        $covered = [];

        foreach ($columns as $column) {
            $mark = Reader::fold($fields[$column]);

            if ($mark === 'x') {
                $covered[] = $column;
            } elseif ($mark !== '') {
                $warnings[] = sprintf('%s says "%s" instead of X. Not counted.', RacmLine::ASSERTIONS[$column], $fields[$column]);
            }
        }

        return $covered;
    }

    private function accountName(string $raw): ?string
    {
        return Reader::line($raw) ?: null;
    }

    /** Two owners on two lines stay two owners; a trailing comma is noise. */
    private function ownerName(string $raw): ?string
    {
        $parts = array_filter(array_map(
            fn (string $part) => trim(Reader::line($part), ' ,;.'),
            preg_split('/\n+/', $raw),
        ));

        return $parts === [] ? null : implode('; ', $parts);
    }

    private function methodKey(string $raw): string
    {
        return preg_replace('/[\s\-–]+/u', '', Reader::fold($raw));
    }

    private function foldList(?array $names): array
    {
        return collect($names ?? [])->map(fn ($name) => Reader::fold($name))->unique()->sort()->values()->all();
    }

    /**
     * The commonest spelling of each name, so "ALPHADESK" once does not name
     * the application "Alphadesk" thirty times over.
     *
     * @return array<string, string> folded => spelling
     */
    private function spellings(array $entries, callable $names): array
    {
        return collect($entries)->flatMap($names)->filter()
            ->groupBy(fn (string $name) => Reader::fold($name))
            ->map(fn (Collection $set) => $set->countBy()->sortDesc()->keys()->first())
            ->all();
    }

    private function spelled(array $names, array $spellings): array
    {
        return array_map(fn (string $name) => $spellings[Reader::fold($name)] ?? $name, $names);
    }

    // ── Lookups ──────────────────────────────────────────────────────

    /**
     * The last committed row for each process number: what the workbook last
     * said. A change left unapplied without anybody deciding so is still
     * outstanding, so for those fields the earlier value stands.
     */
    private function baselines(RacmImport $import): Collection
    {
        $rows = RacmImportRow::query()
            ->whereHas('import', fn ($q) => $q->withoutGlobalScopes()
                ->where('tenant_id', $import->tenant_id)->where('status', 'Committed'))
            ->where('racm_import_id', '!=', $import->id)
            ->orderBy('id')
            ->get();
        $latest = [];

        foreach ($rows as $row) {
            $before = $latest[$row->process_key]->parsed ?? [];

            if ($row->action === 'keep' && ! isset($row->choices['_action'])) {
                $parsed = $row->parsed;

                foreach ($row->changes ?? [] as $change) {
                    $key = $change['field'] === 'frequency' ? 'frequency_id' : $change['field'];

                    if ($change['scope'] !== 'stated') {
                        unset($parsed[$key]);
                        $parsed += array_intersect_key($before, [$key => true]);
                    }
                }

                // In memory only: the stored row stays as it was reviewed.
                $row->parsed = $parsed;
            }

            $latest[$row->process_key] = $row;
        }

        return collect($latest);
    }

    private function existingLines(int $tenantId): Collection
    {
        $lines = RacmLine::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('process_ref')
            ->with([
                'control' => fn ($q) => $q->withoutGlobalScope('tenant'),
                'control.itApplications' => fn ($q) => $q->withoutGlobalScope('tenant'),
                'control.controlFrequency',
                'risk' => fn ($q) => $q->withoutGlobalScope('tenant'),
                'financialStatementItem' => fn ($q) => $q->withoutGlobalScope('tenant'),
            ])
            ->get();

        return $lines->keyBy(fn (RacmLine $line) => Reader::key($line->process_ref));
    }

    private function existingControl(?int $id, int $tenantId): ?Control
    {
        return $id === null ? null : Control::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->find($id);
    }

    private function existingRisk(?int $id, int $tenantId): ?Risk
    {
        return $id === null ? null : Risk::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->find($id);
    }

    private function isUnscored(Risk $risk): bool
    {
        return $risk->inherent_rating === null && $risk->residual_rating === null;
    }

    /** @return array<int, int> */
    private function ownEntities(array $ids, int $tenantId): array
    {
        $owned = Entity::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('status', 'active')
            ->whereIn('id', $ids)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (count($owned) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['entity_ids' => 'Choose legal entities of this organisation only.']);
        }

        return $owned;
    }

    /**
     * The account limits of the last committed import, as far as they can
     * still be honoured with the entities chosen this time.
     *
     * @param  array<int, int>  $entityIds
     * @return array{kept: array<string, array<int, int>>, dropped: array<int, string>}
     */
    private function carriedScopes(int $tenantId, array $entityIds): array
    {
        $last = RacmImport::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->where('status', 'Committed')->orderByDesc('committed_at')->orderByDesc('id')->first();
        $kept = [];
        $dropped = [];

        foreach ($last?->account_entities ?? [] as $key => $ids) {
            $still = array_values(array_intersect($entityIds, $ids));

            if ($still === []) {
                $dropped[] = (string) $key;
            } elseif (count($still) < count($entityIds)) {
                $kept[$key] = $still;
            }
        }

        return compact('kept', 'dropped');
    }

    private function assertOpen(RacmImport $import): void
    {
        if ($import->status !== 'Dry Run') {
            throw ValidationException::withMessages([
                'import' => "{$import->reference} is {$import->status}. Start a new import.",
            ]);
        }
    }

    /** Two imports for one organisation cannot interleave. */
    private function lockTenant(int $tenantId): void
    {
        Tenant::query()->whereKey($tenantId)->lockForUpdate()->first();
    }

    private function nextReference(int $tenantId): string
    {
        $last = RacmImport::withoutGlobalScopes()->where('tenant_id', $tenantId)->orderByDesc('id')->value('reference');

        return 'RACM-'.str_pad((string) ($last ? ((int) substr($last, 5)) + 1 : 1), 4, '0', STR_PAD_LEFT);
    }
}
