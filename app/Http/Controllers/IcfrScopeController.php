<?php

namespace App\Http\Controllers;

use App\Models\FinancialStatementItem;
use App\Services\IcfrScopeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** CR-05 phase 4: which accounts are significant, decided and recorded. */
class IcfrScopeController extends Controller
{
    public function __construct(private IcfrScopeService $scoping) {}

    public function index(Request $request): Response
    {
        Gate::authorize('racm.view');

        $scope = $this->scoping->scope((int) $request->user()->tenant_id);

        return Inertia::render('Racm/Scope', [
            'accounts' => $scope['all'],
            'summary' => [
                'significant' => $scope['accounts']->count(),
                'undecided' => $scope['undecided']->count(),
                'key_controls' => $scope['key']->count(),
                'key_not_active' => $scope['key_not_active']->count(),
                'processes' => $scope['processes']->count(),
                'rows_without_account' => $scope['rows_without_account'],
            ],
            'can' => ['decide' => Gate::allows('racm.scope')],
        ]);
    }

    public function update(Request $request, FinancialStatementItem $financialStatementItem): RedirectResponse
    {
        Gate::authorize('racm.scope');

        $data = $request->validate([
            'is_significant' => ['required', 'boolean'],
            'materiality_basis' => ['required', 'string', 'max:5000'],
        ], ['materiality_basis.required' => 'Record why.']);

        $this->scoping->decide($financialStatementItem, $request->boolean('is_significant'), $data['materiality_basis'], $request->user());

        return back()->with('success', "Decision on {$financialStatementItem->name} recorded.");
    }
}
