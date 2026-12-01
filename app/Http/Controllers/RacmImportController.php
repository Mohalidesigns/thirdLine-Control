<?php

namespace App\Http\Controllers;

use App\Models\Entity;
use App\Models\RacmImport;
use App\Models\RacmImportRow;
use App\Models\RacmSnapshot;
use App\Services\RacmImportService;
use App\Services\RacmSnapshotService;
use App\Services\RacmWorkbookReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** CR-05 phase 2: upload → review → commit the client's RACM workbook. */
class RacmImportController extends Controller
{
    public function __construct(
        private RacmImportService $service,
        private RacmWorkbookReader $reader,
        private RacmSnapshotService $snapshots,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('racm.import');

        return Inertia::render('Racm/Import', [
            'imports' => RacmImport::query()
                ->with('creator:id,name')
                ->latest('id')
                ->limit(20)
                ->get()
                ->map(fn (RacmImport $import) => $this->summarise($import)),
            'pending' => $request->pending
                ? $this->detail(RacmImport::query()->findOrFail($request->pending))
                : null,
            'entities' => Entity::query()->where('status', 'active')->orderBy('legal_name')
                ->get(['id', 'legal_name', 'entity_type']),
            'labels' => RacmImportService::LABELS,
        ]);
    }

    /** Upload and stage. Writes the staging tables and nothing else. */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('racm.import');

        $hasEntities = Entity::query()->where('status', 'active')->exists();

        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xlsm,xls', 'max:20480'],
            'entity_ids' => [Rule::requiredIf($hasEntities), 'array'],
            'entity_ids.*' => ['integer'],
            'include_comments' => ['boolean'],
        ], ['entity_ids.required' => 'Choose the legal entities this matrix covers.']);

        $path = $data['file']->getRealPath();

        $import = $this->service->dryRun($this->reader->read($path), [
            'source_name' => $request->file('file')->getClientOriginalName(),
            'source_hash' => hash_file('sha256', $path),
            'entity_ids' => array_map('intval', $data['entity_ids'] ?? []),
            'include_comments' => $request->boolean('include_comments'),
        ], $request->user());

        return redirect()
            ->route('racm.import.index', ['pending' => $import->id])
            ->with('success', sprintf('%s: %d row(s) staged. Nothing is written until you commit.', $import->reference, $import->rows_total));
    }

    /** One row's conflict choices and whether its change is applied. */
    public function decide(Request $request, RacmImport $racmImport, RacmImportRow $row): RedirectResponse
    {
        Gate::authorize('racm.import');

        $data = $request->validate([
            'choices' => ['nullable', 'array'],
            'choices.*' => [Rule::in(['master', 'other', 'not_tested'])],
            'action' => ['nullable', Rule::in(['apply', 'keep'])],
        ]);

        $this->service->decide($racmImport, $row, $data['choices'] ?? [], $data['action'] ?? null, $request->user());

        return redirect()->route('racm.import.index', ['pending' => $racmImport->id]);
    }

    /** Which entities one account's new controls cover. */
    public function scope(Request $request, RacmImport $racmImport): RedirectResponse
    {
        Gate::authorize('racm.import');

        $data = $request->validate([
            // Empty for the rows that name no account.
            'account' => ['present', 'nullable', 'string', 'max:255'],
            'entity_ids' => ['required', 'array', 'min:1'],
            'entity_ids.*' => ['integer'],
        ], ['entity_ids.required' => 'Choose at least one legal entity.']);

        $this->service->scopeAccount($racmImport, (string) $data['account'], array_map('intval', $data['entity_ids']), $request->user());

        return redirect()->route('racm.import.index', ['pending' => $racmImport->id]);
    }

    /** Who an auditor tab went to, and when, while it can still be said. */
    public function describeTab(Request $request, RacmImport $racmImport): RedirectResponse
    {
        Gate::authorize('racm.import');

        $data = $request->validate([
            'sheet' => ['required', 'string', 'max:60'],
            'auditor' => ['nullable', 'string', 'max:255'],
            'sent_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        $this->snapshots->describeTab($racmImport, $data['sheet'], $data['auditor'] ?? null, $data['sent_on'] ?? null);

        return redirect()->route('racm.import.index', ['pending' => $racmImport->id]);
    }

    /** Work it out again, e.g. after adding a frequency alias. */
    public function recheck(RacmImport $racmImport): RedirectResponse
    {
        Gate::authorize('racm.import');

        $this->service->replan($racmImport);

        return redirect()
            ->route('racm.import.index', ['pending' => $racmImport->id])
            ->with('success', "{$racmImport->reference} checked again.");
    }

    public function commit(Request $request, RacmImport $racmImport): RedirectResponse
    {
        Gate::authorize('racm.import');

        $committed = $this->service->commit($racmImport, $request->user());

        return redirect()
            ->route('racm.import.index', ['pending' => $committed->id])
            ->with('success', sprintf(
                '%s committed: %d control(s) added as drafts, %d changed, %d risk(s) added.',
                $committed->reference, $committed->controls_added, $committed->controls_changed, $committed->risks_added,
            ));
    }

    public function discard(RacmImport $racmImport): RedirectResponse
    {
        Gate::authorize('racm.import');

        $this->service->discard($racmImport);

        return redirect()
            ->route('racm.import.index')
            ->with('success', "{$racmImport->reference} discarded. Nothing was written to the library.");
    }

    private function summarise(RacmImport $import): array
    {
        return [
            ...$import->only([
                'id', 'reference', 'source_name', 'source_company', 'status', 'include_comments',
                'rows_total', 'rows_blocked', 'rows_added', 'rows_changed', 'rows_review', 'rows_unchanged',
                'rows_incomplete', 'rows_conflicting', 'controls_total', 'controls_added', 'controls_changed', 'risks_added',
            ]),
            'created_by' => $import->creator?->name,
            'created_at' => $import->created_at?->toDateTimeString(),
            'committed_at' => $import->committed_at?->toDateTimeString(),
            'is_committable' => $import->isCommittable(),
        ];
    }

    private function detail(RacmImport $import): array
    {
        return [
            ...$this->summarise($import),
            'committed_by' => $import->committer?->name,
            'sheets' => $import->sheets ?? [],
            // Before a commit, the auditor tabs it would keep; after, those it kept.
            'auditor_tabs' => $import->status === 'Committed'
                ? RacmSnapshot::query()->where('racm_import_id', $import->id)->orderBy('id')->get()
                    ->map(fn (RacmSnapshot $s) => ['sheet' => $s->sheet, 'rows' => $s->lines_count, 'auditor' => $s->auditor, 'sent_on' => $s->sent_on?->toDateString(), 'id' => $s->id, 'reference' => $s->reference])
                : $this->snapshots->tabs($import)
                    ->map(fn (array $tab) => ['sheet' => $tab['sheet'], 'rows' => $tab['rows']->count(), 'auditor' => $tab['auditor'], 'sent_on' => $tab['sent_on'], 'held' => $tab['held']]),
            'diff' => $import->diff_report ?? [],
            'warnings' => $import->warnings ?? [],
            'error' => $import->error,
            'entities' => Entity::query()->whereIn('id', $import->entity_ids ?? [])->orderBy('legal_name')->pluck('legal_name'),
            'entity_options' => Entity::query()->whereIn('id', $import->entity_ids ?? [])->orderBy('legal_name')->get(['id', 'legal_name']),
            // Cast so an empty map is {} and not [].
            'account_entities' => (object) ($import->account_entities ?? []),
            'rows' => $import->rows()->get()->map(fn (RacmImportRow $row) => [
                ...$row->only([
                    'id', 'sheet', 'row_no', 'process_ref', 'warnings', 'missing', 'blockers',
                    'conflicts', 'changes', 'outcome', 'action', 'can_apply', 'control_id',
                ]),
                'fsli' => $row->parsed['fsli'] ?? null,
                'control_number' => $row->parsed['control_number'] ?? null,
                'risk_name' => $row->parsed['risk_name'] ?? null,
            ]),
        ];
    }
}
