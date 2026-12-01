<?php

namespace App\Services;

use App\Models\Control;
use App\Models\TestInstance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CR-05 phase 4: which in-scope controls nobody is due to test. The
 * scheduler is TestingService's; this only shows what it will and will not
 * pick up, and sets the frequency it follows. It writes no test.
 */
class IcfrTestPlanService
{
    public const GAPS = [
        'no_frequency' => 'No test frequency',
        'no_script' => 'No approved test script',
        'not_recent' => 'No recent test',
        'not_active' => 'Control not active',
        'no_owner' => 'No owner to test it',
    ];

    public const SCOPES = [
        'significant' => 'Significant accounts',
        'undecided' => 'Accounts not decided',
        'all' => 'All matrix and ICFR controls',
    ];

    private const DONE = ['Reviewed', 'Closed'];

    public function __construct(
        private ControlService $controls,
        private TestingService $testing,
    ) {}

    /** @return Collection<int, array<string, mixed>> */
    public function rows(string $scope = 'all', ?CarbonImmutable $asOf = null): Collection
    {
        $asOf ??= CarbonImmutable::now();

        $controls = Control::query()
            ->where('is_template', false)->where('status', '!=', 'Retired')
            ->where(fn ($q) => $q->where('is_icfr', true)->orWhereHas('racmLines'))
            ->when($scope !== 'all', fn ($q) => $q->whereHas('racmLines.financialStatementItem', fn ($i) => $scope === 'significant'
                ? $i->where('is_significant', true) : $i->whereNull('is_significant')))
            ->with([
                'controlFrequency:id,label',
                'owner:id,name',
                'racmLines' => fn ($q) => $q->with('financialStatementItem:id,name'),
                'testScripts' => fn ($q) => $q->whereIn('status', ['Active', 'Pending Approval'])->select(['id', 'control_id', 'status', 'title']),
            ])
            ->orderBy('control_ref')->get();

        $tested = TestInstance::query()->whereIn('control_id', $controls->modelKeys())->whereIn('status', self::DONE)
            ->orderBy('period_end')->orderBy('id')
            ->get(['id', 'control_id', 'reference', 'period_label', 'period_end', 'reviewed_at', 'status'])->keyBy('control_id');
        $open = TestInstance::query()->whereIn('control_id', $controls->modelKeys())->whereNotIn('status', self::DONE)
            ->orderBy('due_date')->get(['id', 'control_id', 'reference', 'period_label', 'due_date', 'status'])->groupBy('control_id');

        return $controls->map(function (Control $control) use ($tested, $open, $asOf) {
            $last = $tested->get($control->id);
            $next = $open->get($control->id)?->first();
            $script = $control->testScripts->firstWhere('status', 'Active');

            return [
                'id' => $control->id,
                'control_ref' => $control->control_ref,
                'title' => $control->title,
                'status' => $control->status,
                'is_key_control' => $control->is_key_control,
                'accounts' => $control->racmLines->pluck('financialStatementItem.name')->filter()->unique()->values()->all(),
                'runs' => $control->frequency_label,
                'test_frequency' => $control->test_frequency,
                'rhythm' => $control->testRhythm(),
                // Its checklist tests it, through the departmental scheduler.
                'checklist' => (bool) $control->is_control_function,
                'owner' => $control->owner?->name,
                'script' => $script?->only(['id', 'title']),
                'script_pending' => $control->testScripts->contains('status', 'Pending Approval'),
                'last' => $last ? ['id' => $last->id, 'reference' => $last->reference, 'period' => $last->period_label, 'period_end' => $last->period_end?->toDateString()] : null,
                'next' => $next ? ['id' => $next->id, 'reference' => $next->reference, 'due' => $next->due_date?->toDateString()] : null,
                'gaps' => $this->gaps($control, $script !== null, $last, $asOf),
            ];
        });
    }

    /** @return array<int, string> */
    private function gaps(Control $control, bool $hasScript, ?TestInstance $last, CarbonImmutable $asOf): array
    {
        $gaps = [
            'not_active' => $control->status !== 'Active',
            'not_recent' => ! $this->recent($control, $last, $asOf),
        ];

        if (! $control->is_control_function) {
            $gaps += [
                'no_frequency' => $control->testRhythm() === null,
                'no_script' => ! $hasScript,
                // A test is assigned to the control's owner.
                'no_owner' => $control->owner_id === null,
            ];
        }

        return array_values(array_intersect(array_keys(self::GAPS), array_keys(array_filter($gaps))));
    }

    /** Covers this period or the one before it; a year, where none is set. */
    private function recent(Control $control, ?TestInstance $last, CarbonImmutable $asOf): bool
    {
        if (! $last?->period_end) {
            return false;
        }

        $rhythm = $control->testRhythm();

        if ($rhythm === null) {
            return $last->period_end->gte($asOf->subYear()->startOfDay());
        }

        [, $start] = $this->testing->periodFor($rhythm, $asOf);
        [, $previous] = $this->testing->periodFor($rhythm, $start->subDay());

        return $last->period_end->gte($previous);
    }

    /**
     * Set how often controls are tested. Each is an ordinary amendment, so
     * an active control goes back for approval — which a batch must not do
     * to dozens at once, or to dozens of inboxes.
     *
     * @param  array<int, int>  $ids
     */
    public function plan(array $ids, string $frequency, User $actor): int
    {
        $controls = Control::query()->whereIn('id', $ids)->where('is_template', false)
            ->where(fn ($q) => $q->where('is_icfr', true)->orWhereHas('racmLines'))->get();

        if ($controls->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['control_ids' => 'Choose controls on the matrix or marked as ICFR controls.']);
        }

        foreach ($controls as $control) {
            if (! $actor->can('update', $control)) {
                throw ValidationException::withMessages(['control_ids' => "{$control->control_ref} cannot be changed by you."]);
            }

            if ($control->is_control_function) {
                throw ValidationException::withMessages(['control_ids' => "{$control->control_ref} is tested through its checklist."]);
            }
        }

        $change = $controls->filter(fn (Control $c) => $c->test_frequency !== $frequency);
        $approved = $change->whereNotIn('status', ['Draft']);

        if ($change->count() > 1 && $approved->isNotEmpty()) {
            throw ValidationException::withMessages(['control_ids' => sprintf(
                'Only drafts can be planned together. Plan one at a time, because approval may be needed again: %s.',
                $approved->pluck('control_ref')->take(10)->implode(', '),
            )]);
        }

        DB::transaction(fn () => $change->each(fn (Control $control) => $this->controls->amend(
            $control, ['test_frequency' => $frequency], $actor, "Test planned: {$frequency}",
        )));

        return $change->count();
    }
}
