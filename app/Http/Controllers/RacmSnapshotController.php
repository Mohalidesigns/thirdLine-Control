<?php

namespace App\Http\Controllers;

use App\Models\RacmSnapshot;
use App\Models\RacmSnapshotLine;
use App\Services\RacmExportService;
use App\Services\RacmMatrixService;
use App\Services\RacmSnapshotComparer;
use App\Services\RacmSnapshotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CR-05 phase 4: what the auditor was given, and what has changed since. */
class RacmSnapshotController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('racm.view');

        return Inertia::render('Racm/Snapshots', [
            'snapshots' => RacmSnapshot::query()->with('creator:id,name', 'import:id,reference', 'annotations.creator:id,name')->latest('id')->paginate(25)
                ->through(fn (RacmSnapshot $s) => $this->summarise($s)),
        ]);
    }

    /** Freeze the matrix, or the part of it the screen is filtered to. */
    public function store(Request $request, RacmMatrixService $matrix, RacmSnapshotService $service): RedirectResponse
    {
        Gate::authorize('racm.manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'auditor' => ['required', 'string', 'max:255'],
            'sent_on' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $filters = $matrix->validated((array) $request->input('filters', []));

        $snapshot = $service->take($matrix->query($filters)->get(), [...$data, 'filters' => $filters], $request->user());

        return redirect()->route('racm.snapshots.show', $snapshot)
            ->with('success', "{$snapshot->reference}: {$snapshot->lines_count} row(s) frozen.");
    }

    public function show(Request $request, RacmSnapshot $racmSnapshot, RacmSnapshotComparer $comparer): Response
    {
        Gate::authorize('racm.view');

        $with = $request->validate(['with' => ['nullable', 'regex:/^(live|\d+)$/']])['with'] ?? null;
        $other = $with && $with !== 'live' ? RacmSnapshot::query()->whereKeyNot($racmSnapshot->id)->findOrFail((int) $with) : null;

        return Inertia::render('Racm/Snapshot', [
            'snapshot' => $this->summarise($racmSnapshot->load('creator:id,name', 'import:id,reference')),
            'lines' => $racmSnapshot->lines()->paginate(50)->withQueryString()
                ->through(fn (RacmSnapshotLine $line) => $line->only(['id', 'sequence', 'row_no', 'process_ref', 'fields'])),
            'others' => RacmSnapshot::query()->whereKeyNot($racmSnapshot->id)->latest('id')->get(['id', 'reference', 'name']),
            'with' => $with,
            'comparison' => match (true) {
                $with === 'live' => ['label' => 'the matrix today', ...$comparer->withLive($racmSnapshot)],
                $other !== null => ['label' => "{$other->reference} {$other->name}", ...$comparer->between($racmSnapshot, $other)],
                default => null,
            },
            'annotations' => $racmSnapshot->annotations()->with('creator:id,name')->get()->map(fn ($n) => [
                'id' => $n->id, 'auditor' => $n->auditor, 'sent_on' => $n->sent_on?->toDateString(), 'note' => $n->note,
                'by' => $n->creator?->name, 'at' => $n->created_at?->toDateTimeString(),
            ]),
            'can' => ['export' => $request->user()->can('export reports'), 'note' => Gate::allows('racm.manage')],
        ]);
    }

    public function note(Request $request, RacmSnapshot $racmSnapshot, RacmSnapshotService $service): RedirectResponse
    {
        Gate::authorize('racm.manage');

        $data = $request->validate([
            'auditor' => ['nullable', 'string', 'max:255'],
            'sent_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $service->annotate($racmSnapshot, $data['auditor'] ?? null, $data['sent_on'] ?? null, $data['note'] ?? null, $request->user());

        return back()->with('success', "Note added to {$racmSnapshot->reference}.");
    }

    public function export(Request $request, RacmSnapshot $racmSnapshot, RacmExportService $exporter): StreamedResponse
    {
        Gate::authorize('racm.view');

        $racmSnapshot->auditAction('racm-snapshot-exported', null, ['rows' => $racmSnapshot->lines_count]);

        return $exporter->streamSnapshot($racmSnapshot, $request->user()->tenant);
    }

    private function summarise(RacmSnapshot $snapshot): array
    {
        $snapshot->loadMissing('annotations.creator:id,name');

        return [
            ...$snapshot->only(['id', 'reference', 'name', 'source', 'sheet', 'notes', 'lines_count']),
            ...$snapshot->delivery(),
            'filtered' => ! empty($snapshot->filters),
            'import' => $snapshot->import?->reference,
            'created_by' => $snapshot->creator?->name,
            'created_at' => $snapshot->created_at?->toDateTimeString(),
        ];
    }
}
