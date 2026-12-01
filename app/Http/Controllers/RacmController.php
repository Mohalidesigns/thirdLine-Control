<?php

namespace App\Http\Controllers;

use App\Http\Requests\RacmLineRequest;
use App\Models\Control;
use App\Models\Entity;
use App\Models\FinancialStatementItem;
use App\Models\RacmLine;
use App\Models\Risk;
use App\Services\RacmExportService;
use App\Services\RacmMatrixService;
use App\Services\RacmService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CR-05 phase 3: the risk and control matrix workspace. */
class RacmController extends Controller
{
    public function __construct(
        private RacmMatrixService $matrix,
        private RacmService $racm,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('racm.view');

        $filters = $this->filters($request);

        return Inertia::render('Racm/Index', [
            'lines' => $this->matrix->query($filters)->paginate(25)->withQueryString()
                ->through(fn (RacmLine $line) => $this->row($line)),
            'filters' => $filters,
            'coverage' => $this->matrix->coverage(),
            'summary' => $this->matrix->summary(),
            'assertions' => RacmLine::ASSERTIONS,
            'gaps' => RacmMatrixService::GAPS,
            'statuses' => Control::STATUSES,
            'accounts' => FinancialStatementItem::query()->active()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'entities' => Entity::query()->where('status', 'active')->orderBy('legal_name')->get(['id', 'legal_name']),
            'can' => [
                'manage' => Gate::allows('racm.manage'),
                'add' => Gate::allows('racm.add'),
                'import' => Gate::allows('racm.import'),
                'export' => $request->user()->can('export reports'),
                'risks' => $request->user()->can('view risks'),
            ],
        ]);
    }

    /** Risks or controls to put on a new line. */
    public function options(Request $request): JsonResponse
    {
        Gate::authorize('racm.add');

        $data = $request->validate([
            'kind' => ['required', Rule::in(['risk', 'control'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $like = '%'.addcslashes($data['q'] ?? '', '%_\\').'%';
        [$query, $ref] = $data['kind'] === 'risk'
            ? [Risk::query()->active(), 'code']
            : [Control::query()->where('is_template', false)->where('status', '!=', 'Retired'), 'control_ref'];

        return response()->json($query
            ->where(fn ($w) => $w->where('title', 'like', $like)->orWhere($ref, 'like', $like))
            ->orderBy($ref)->limit(20)->get(['id', $ref, 'title'])
            ->map(fn ($record) => ['id' => $record->id, 'ref' => $record->{$ref}, 'title' => $record->title]));
    }

    public function store(RacmLineRequest $request): RedirectResponse
    {
        Gate::authorize('racm.add');

        $data = $request->validated();
        $user = $request->user();

        $line = DB::transaction(fn () => $this->racm->addLine(
            Risk::findOrFail($data['risk_id']),
            Control::findOrFail($data['control_id']),
            $this->account($data['account'] ?? null, (int) $user->tenant_id),
            $data['assertions'],
            $user,
            [
                'process_ref' => $data['process_ref'] ?? null,
                'process_name' => $data['process_name'] ?? null,
                'control_number' => $data['control_number'] ?? null,
                'sort_order' => ((int) RacmLine::max('sort_order')) + 1,
            ],
        ));

        return back()->with('success', sprintf('%s added to the matrix.', $line->process_ref ?? 'Row'));
    }

    public function update(RacmLineRequest $request, RacmLine $racmLine): RedirectResponse
    {
        Gate::authorize('racm.manage');

        $data = $request->validated();

        DB::transaction(function () use ($data, $racmLine) {
            $attributes = array_intersect_key($data, array_flip(['process_ref', 'process_name', 'control_number']));

            if (array_key_exists('account', $data)) {
                $attributes['financial_statement_item_id'] = $this->account($data['account'], (int) $racmLine->tenant_id)?->id;
            }

            $this->racm->updateLine($racmLine, $attributes);
            $this->racm->setAssertions($racmLine, $data['assertions']);
        });

        return back()->with('success', 'Matrix row saved.');
    }

    public function destroy(RacmLine $racmLine): RedirectResponse
    {
        Gate::authorize('racm.manage');

        $this->racm->removeLine($racmLine);

        return back()->with('success', 'Row removed from the matrix. Its risk and control are unchanged.');
    }

    public function export(Request $request, RacmExportService $exporter): StreamedResponse
    {
        Gate::authorize('racm.view');

        $filters = $this->filters($request);
        $lines = $this->matrix->query($filters)->get();
        $tenant = $request->user()->tenant;

        $tenant->auditAction('racm-exported', null, ['rows' => $lines->count(), 'filters' => array_filter($filters)]);

        return $exporter->stream($lines, $tenant);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'account' => ['nullable', 'integer'],
            'entity' => ['nullable', 'integer'],
            'assertion' => ['nullable', Rule::in(array_keys(RacmLine::ASSERTIONS))],
            'status' => ['nullable', Rule::in(Control::STATUSES)],
            'gap' => ['nullable', Rule::in(array_keys(RacmMatrixService::GAPS))],
        ]);
    }

    private function account(?string $name, int $tenantId): ?FinancialStatementItem
    {
        return FinancialStatementItem::normalise($name) === '' ? null : FinancialStatementItem::resolve($name, $tenantId, [
            'sort_order' => ((int) FinancialStatementItem::max('sort_order')) + 1,
        ]);
    }

    private function row(RacmLine $line): array
    {
        $control = $line->control;

        return [
            'id' => $line->id,
            'process_ref' => $line->process_ref,
            'process_name' => $line->process_name,
            'control_number' => $line->control_number,
            'account' => $line->financialStatementItem?->name,
            'assertions' => $line->coveredAssertions(),
            'risk' => $line->risk ? [
                ...$line->risk->only(['id', 'code', 'title', 'description']),
                'band' => $line->risk->current_rating_band,
                'assessed' => $line->risk->currentScore() !== null,
                'deleted' => $line->risk->trashed(),
            ] : null,
            'control' => $control ? [
                ...$control->only([
                    'id', 'control_ref', 'title', 'description', 'objective', 'type', 'nature', 'status',
                    'is_key_control', 'is_fraud_control', 'key_spreadsheet', 'test_frequency',
                    'design_effectiveness', 'operating_effectiveness',
                ]),
                'frequency' => $control->frequency_label,
                'planned' => $control->testRhythm() !== null,
                'owner' => $control->owner_role ?: $control->owner?->name,
                'applications' => $control->itApplications->pluck('name'),
                'entities' => $control->legalEntities->pluck('legal_name'),
                'deleted' => $control->trashed(),
                'viewable' => ! $control->trashed() && Gate::allows('view', $control),
            ] : null,
        ];
    }
}
