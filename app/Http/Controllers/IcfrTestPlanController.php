<?php

namespace App\Http\Controllers;

use App\Models\Control;
use App\Services\IcfrTestPlanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** CR-05 phase 4: planning the tests of in-scope ICFR controls. */
class IcfrTestPlanController extends Controller
{
    public function __construct(private IcfrTestPlanService $plans) {}

    public function index(Request $request): Response
    {
        Gate::authorize('racm.view');

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', Rule::in(array_keys(IcfrTestPlanService::SCOPES))],
            'gap' => ['nullable', Rule::in(array_keys(IcfrTestPlanService::GAPS))],
        ]);

        $all = $this->plans->rows($filters['scope'] ?? 'all');
        $search = mb_strtolower($filters['search'] ?? '');
        $rows = $all
            ->when($filters['gap'] ?? null, fn ($set, $gap) => $set->filter(fn (array $r) => in_array($gap, $r['gaps'], true)))
            ->when($search !== '', fn ($set) => $set->filter(fn (array $r) => str_contains(mb_strtolower("{$r['control_ref']} {$r['title']}"), $search)))
            ->values();
        $page = max(1, $request->integer('page', 1));

        return Inertia::render('Racm/TestPlan', [
            'rows' => (new LengthAwarePaginator($rows->forPage($page, 50)->values(), $rows->count(), 50, $page, ['path' => $request->url()]))
                ->withQueryString(),
            'filters' => $filters,
            'counts' => ['total' => $all->count()] + collect(IcfrTestPlanService::GAPS)
                ->map(fn ($label, $gap) => $all->filter(fn (array $r) => in_array($gap, $r['gaps'], true))->count())->all(),
            'gaps' => IcfrTestPlanService::GAPS,
            'scopes' => IcfrTestPlanService::SCOPES,
            'frequencies' => array_values(array_diff(Control::FREQUENCIES, ['Event-driven'])),
            'can' => [
                'plan' => Gate::allows('racm.plan'),
                // As routes/web.php lets in to test scripts.
                'scripts' => $request->user()->hasAnyRole(['System Administrator', 'Control Function Head', 'Control Officer']),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('racm.plan');

        $data = $request->validate([
            'control_ids' => ['required', 'array', 'min:1', 'max:500'],
            'control_ids.*' => ['integer'],
            'test_frequency' => ['required', Rule::in(array_diff(Control::FREQUENCIES, ['Event-driven']))],
        ], ['control_ids.required' => 'Choose at least one control.']);

        $changed = $this->plans->plan(array_map('intval', $data['control_ids']), $data['test_frequency'], $request->user());

        return back()->with('success', "{$changed} control(s) planned: tested {$data['test_frequency']}.");
    }
}
