<?php

namespace App\Submissions\Generators;

use App\Models\Control;
use App\Models\ControlException;
use App\Models\User;
use App\Services\IcfrScopeService;
use App\Services\RacmFailureService;
use App\Submissions\DeficiencyAggregator;
use App\Submissions\GeneratedPack;
use App\Submissions\SubmissionGenerator;

/**
 * FRC ICFR Management Report — Nigeria's SOX-404 equivalent (2024 guidance).
 *
 * The report is the end of a top-down chain: significant accounts →
 * processes → risks → controls → test results → deficiency evaluation and
 * aggregation → conclusion. Where the tenant keeps a risk and control matrix
 * (CR-05) the whole chain is read from it: management's recorded decision on
 * each account, and what the matrix hangs under it. Without one, this
 * generator walks the last four links from live data and leaves the first
 * two to the officer, because the platform does not then know which accounts
 * are significant to these financial statements.
 *
 * The conclusion is never computed. A material weakness disclosed means
 * management has concluded ICFR was not effective — that sentence is signed
 * by a person, so the generator states the evidence and requires the answer.
 */
class FrcIcfrGenerator extends SubmissionGenerator
{
    public function __construct(private IcfrScopeService $scoping) {}

    public function packType(): string
    {
        return 'FRC/ICFR';
    }

    public function label(): string
    {
        return 'FRC ICFR Management Report (2024 guidance)';
    }

    public function regulatorCode(): string
    {
        return 'FRC-NG';
    }

    public function frameworkCode(): string
    {
        return 'FRC-ICFR-2024';
    }

    public function obligationRef(): ?string
    {
        return 'FRC-ICFR-MGT-REPORT';
    }

    public function description(): string
    {
        return "Management's statement of responsibility for internal control over financial reporting, the "
            .'evaluation framework, the effectiveness assessment and any material weaknesses.';
    }

    public function signatories(): array
    {
        return [
            ['role' => 'Managing Director / Chief Executive Officer'],
            ['role' => 'Chief Financial Officer'],
        ];
    }

    public function generate(User $user, array $options = []): GeneratedPack
    {
        if (! $this->framework()) {
            return new GeneratedPack(
                sections: [],
                validationErrors: [$this->missingFrameworkError()],
                signatories: $this->signatories(),
            );
        }

        $entity = $this->entity($options);
        $period = $options['period_label'] ?? $this->defaultPeriodLabel();
        [, $unverified] = $this->splitByVerification($this->requirements());

        $aggregator = new DeficiencyAggregator($this->escalationThreshold($user));
        $tenantId = (int) $user->tenant_id;
        $scope = $this->scoping->hasMatrix($user) ? $this->scoping->scope($tenantId) : null;
        $areas = $scope ? $this->scoping->areas($tenantId) : null;

        [$counted, $outside] = $this->within($this->deficiencies($aggregator, $scope !== null), $areas);
        $evaluation = $aggregator->aggregate($counted);
        $evaluation['escalations'] = $this->keyed($evaluation['escalations'], $areas);

        $sections = $this->mergeExisting([
            $this->responsibilitySection($entity, $period),
            $this->frameworkSection(),
            $scope ? $this->matrixScopingSection($scope) : $this->scopingSection(),
            $this->testingSection($scope),
            $this->deficiencySection($evaluation, $aggregator, $scope ? $outside : null),
            $this->conclusionSection($evaluation),
        ], $this->typed($options['existing'] ?? []));

        $errors = [...$this->scopeErrors($scope, $outside), ...$this->conclusionErrors($sections, $evaluation)];

        if ($unverified !== []) {
            $errors[] = $this->error(
                'requirements_unverified',
                count($unverified).' ICFR requirement(s) are unverified and are excluded from the report.',
                false,
            );
        }

        return new GeneratedPack(
            sections: $sections,
            unverifiedItems: $unverified,
            validationErrors: $errors,
            signatories: $this->signatories(),
            meta: [
                'period_label' => $period,
                'entity' => $entity?->name,
                'deficiency_counts' => $evaluation['counts'],
                'escalations' => $evaluation['escalations'],
            ],
        );
    }

    /** R1: the aggregation threshold is tenant-configurable data, not a constant. */
    private function escalationThreshold(User $user): int
    {
        return max(2, (int) ($user->tenant?->settings['icfr']['significant_deficiency_escalation_threshold'] ?? 2));
    }

    private function responsibilitySection($entity, string $period): array
    {
        return $this->section('MR1', 'Statement of management responsibility', [
            $this->field('entity_name', 'Reporting entity', $entity?->name, true, 'system'),
            $this->field('fiscal_year_end', 'Fiscal year end', $this->fiscalYearEnd($entity), true,
                $entity?->fiscal_year_end_month ? 'system' : 'input'),
            $this->field('period', 'Reporting period', $period, true, 'system'),
            $this->field('responsibility_statement', 'Statement of responsibility', null, true, 'input',
                "Management's acknowledgement of its responsibility for establishing and maintaining adequate "
                .'internal control over financial reporting.'),
        ]);
    }

    private function frameworkSection(): array
    {
        return $this->section('MR2', 'Evaluation framework', [
            $this->field('control_framework', 'Framework used for the evaluation', 'COSO Internal Control — Integrated Framework (2013)',
                true, 'system', 'Change this only if the evaluation genuinely used another recognised framework.'),
            $this->field('framework_rationale', 'Basis for the framework selection', null, false),
        ]);
    }

    /**
     * The top-down scope. Significant accounts and their processes are the
     * officer's determination; the control population that hangs off them is
     * the platform's.
     */
    private function scopingSection(): array
    {
        $keyControls = Control::query()
            ->where('is_template', false)
            ->where('status', 'Active')
            ->where('is_key_control', true)
            ->count();

        return $this->section('SCOPE', 'Top-down scoping', [
            $this->field('significant_accounts', 'Significant accounts and disclosures', [], true, 'input',
                'One row per account: account, materiality basis, relevant assertions, process.'),
            $this->field('in_scope_processes', 'In-scope processes', [], true, 'input'),
            $this->field('key_control_population', 'Key controls in the population', $keyControls, true, 'system'),
        ], [
            'row_templates' => [
                'significant_accounts' => ['Account or disclosure', 'Materiality basis', 'Assertions', 'Process'],
                'in_scope_processes' => ['Process', 'Owner', 'Key controls'],
            ],
        ]);
    }

    /** The same fields, answered from the matrix instead of by the officer. */
    private function matrixScopingSection(array $scope): array
    {
        // Null, not an empty list: a scope nobody has decided is unanswered.
        $accounts = $scope['accounts']->map(fn (array $a) => [
            $a['name'], $a['basis'], implode(', ', $a['assertions']), implode(', ', $a['processes']),
        ])->all() ?: null;
        $processes = $scope['processes']->map(fn (array $p) => [
            $p['name'], implode('; ', $p['owners']), $p['key_controls'],
        ])->all() ?: null;
        $inactive = $scope['key_not_active']->count();

        return $this->section('SCOPE', 'Top-down scoping', [
            $this->field('significant_accounts', 'Significant accounts and disclosures', $accounts, true, 'system',
                'From the risk and control matrix and the significance recorded for each account.'),
            $this->field('in_scope_processes', 'In-scope processes', $processes, true, 'system'),
            $this->field('key_control_population', 'Key controls in the population', $scope['key']->count(), true, 'system',
                'Active key controls on the matrix under a significant account.'),
            $this->field('key_controls_not_active', 'In-scope key controls not yet approved', $inactive, false, 'system',
                $inactive > 0 ? 'Outside the population until they are approved.' : null),
            $this->field('significance_decisions', 'Significance decisions', $scope['all']->map(fn (array $a) => [
                $a['name'],
                match ($a['is_significant']) {
                    true => 'Significant', false => 'Not significant', default => 'Not decided'
                },
                $a['basis'], $a['decided_by'], $a['decided_at'],
            ])->all(), false, 'system'),
        ], [
            'row_templates' => [
                'significant_accounts' => ['Account or disclosure', 'Materiality basis', 'Assertions', 'Process'],
                'in_scope_processes' => ['Process', 'Owner', 'Key controls'],
                'significance_decisions' => ['Account or disclosure', 'Decision', 'Basis', 'Decided by', 'Date'],
            ],
        ]);
    }

    /** @return object{effective: int, partial: int, ineffective: int, untested: int} */
    private function matrixRatings(array $scope): object
    {
        $count = $scope['key']->countBy(fn (Control $c) => $c->ownRating('operating')['value'] ?? 'Not Tested');

        return (object) [
            'effective' => $count['Effective'] ?? 0,
            'partial' => $count['Partially Effective'] ?? 0,
            'ineffective' => $count['Ineffective'] ?? 0,
            'untested' => $count['Not Tested'] ?? 0,
        ];
    }

    private function testingSection(?array $scope): array
    {
        $ratings = $scope ? $this->matrixRatings($scope) : Control::query()
            ->where('is_template', false)
            ->where('status', 'Active')
            ->where('is_key_control', true)
            ->selectRaw("
                count(*) as total,
                sum(case when operating_effectiveness = 'Effective' then 1 else 0 end) as effective,
                sum(case when operating_effectiveness = 'Partially Effective' then 1 else 0 end) as partial,
                sum(case when operating_effectiveness = 'Ineffective' then 1 else 0 end) as ineffective,
                sum(case when operating_effectiveness is null or operating_effectiveness = 'Not Tested' then 1 else 0 end) as untested
            ")
            ->first();

        $untested = (int) ($ratings->untested ?? 0);

        return $this->section('TEST', 'Testing results', [
            $this->field('tested_effective', 'Key controls rated effective', (int) ($ratings->effective ?? 0), true, 'system'),
            $this->field('tested_partial', 'Key controls rated partially effective', (int) ($ratings->partial ?? 0), true, 'system'),
            $this->field('tested_ineffective', 'Key controls rated ineffective', (int) ($ratings->ineffective ?? 0), true, 'system'),
            $this->field('tested_untested', 'Key controls not tested', $untested, true, 'system',
                $untested > 0 ? 'An untested key control is a scope limitation, not a pass.' : null),
            $this->field('testing_narrative', 'Commentary on the testing approach', null, true, 'input'),
        ]);
    }

    /** @param  array<int, array<string, mixed>>|null  $outside  null without a matrix */
    private function deficiencySection(array $evaluation, DeficiencyAggregator $aggregator, ?array $outside): array
    {
        $rows = array_map(fn (array $deficiency) => [
            $deficiency['reference'],
            implode(', ', $deficiency['areas'] ?? [$deficiency['area']]),
            $deficiency['description'],
            DeficiencyAggregator::LABELS[$deficiency['tier']],
            implode('; ', array_filter([
                ($deficiency['client_stated'] ?? false) ? 'Stated by the client, not tested here' : null,
                ($deficiency['escalated'] ?? false) ? 'Escalated by aggregation' : null,
            ])),
        ], $evaluation['deficiencies']);

        $fields = [
            $this->field('deficiency_rows', 'Deficiency register', $rows, true, 'system'),
            $this->field('deficiency_control', 'Control deficiencies',
                $evaluation['counts'][DeficiencyAggregator::CONTROL_DEFICIENCY], true, 'system'),
            $this->field('deficiency_significant', 'Significant deficiencies',
                $evaluation['counts'][DeficiencyAggregator::SIGNIFICANT_DEFICIENCY], true, 'system'),
            $this->field('deficiency_material', 'Material weaknesses',
                $evaluation['counts'][DeficiencyAggregator::MATERIAL_WEAKNESS], true, 'system'),
        ];

        if ($outside !== null) {
            $fields[] = $this->field('deficiencies_outside_scope', 'Open failures outside the scope (not counted)',
                array_map(fn (array $d) => [$d['reference'], $d['control_ref'], $d['description'], $d['severity']], $outside),
                false, 'system', 'On controls that are not on the matrix, or only under accounts judged not significant.');
        }

        foreach ($evaluation['escalations'] as $escalation) {
            $fields[] = $this->field(
                $escalation['review_key'],
                'Management review of aggregated deficiencies in '.$escalation['area'],
                null,
                true,
                'input',
                $escalation['reason'],
            );
        }

        return $this->section('DEF', 'Deficiency evaluation and aggregation', $fields, [
            'aggregation_threshold' => $aggregator->threshold(),
            'escalations' => $evaluation['escalations'],
            'row_templates' => [
                'deficiency_rows' => ['Reference', $outside === null ? 'Area' : 'Account', 'Deficiency', 'Classification', 'Note'],
                'deficiencies_outside_scope' => ['Reference', 'Control', 'Deficiency', 'Severity'],
            ],
        ]);
    }

    private function conclusionSection(array $evaluation): array
    {
        $material = $evaluation['counts'][DeficiencyAggregator::MATERIAL_WEAKNESS];

        return $this->section('MR3', 'Assessment and conclusion', [
            $this->field('assessment_as_at', 'Effectiveness assessed as at'),
            $this->field('conclusion', 'Management conclusion on ICFR effectiveness', null, true, 'input',
                $material > 0
                    ? "{$material} material weakness(es) are on the register. Internal control over financial "
                      .'reporting cannot be concluded effective while a material weakness exists.'
                    : 'No material weakness is on the register for the period.',
                ['Effective', 'Not effective']),
            $this->field('material_weakness_disclosure', 'Disclosure of material weaknesses',
                null, $material > 0, 'input',
                $material > 0 ? 'Describe each material weakness and the remediation plan.' : null),
            $this->field('auditor_attestation', 'External auditor attestation report issued', null, true, 'input',
                "Management's statement that the external auditor has issued an attestation report on ICFR.",
                ['Yes', 'No']),
            $this->field('auditor_name', 'External auditor'),
        ]);
    }

    /**
     * Live control failures, classified. Open exceptions are the primary
     * source because they are the failures someone has already accepted are
     * real; an ineffective rating with no exception behind it is added so a
     * silently failing control is not omitted.
     *
     * @return array<int, array<string, mixed>>
     */
    private function deficiencies(DeficiencyAggregator $aggregator, bool $fromMatrix): array
    {
        $exceptions = ControlException::query()
            ->open()
            ->whereNotNull('control_id')
            ->with(['control:id,control_ref,title,is_key_control,process_id', 'control.process:id,name'])
            ->orderByDesc('date_raised')
            // On the matrix the scope decides what counts, not a row limit.
            ->when(! $fromMatrix, fn ($q) => $q->limit(500))
            ->get(['id', 'reference', 'title', 'severity', 'control_id', 'source_type', 'external_ref']);

        $deficiencies = [];
        $seenControls = [];

        foreach ($exceptions as $exception) {
            $control = $exception->control;

            if (! $control) {
                continue;
            }

            $seenControls[$control->id] = true;

            $deficiencies[] = [
                'reference' => $exception->reference,
                'control_id' => $control->id,
                'area' => $control->process?->name ?? 'Unassigned process',
                'control_ref' => $control->control_ref,
                'description' => $exception->title,
                'client_stated' => $exception->source_type === 'RACM'
                    && str_starts_with((string) $exception->external_ref, 'racm:stated:'),
                'severity' => $exception->severity,
                'tier' => $aggregator->classify($exception->severity, (bool) $control->is_key_control),
            ];
        }

        if ($fromMatrix) {
            return [...$deficiencies, ...$this->silentFailures($aggregator, $seenControls)];
        }

        $failing = Control::query()
            ->where('is_template', false)
            ->where('status', 'Active')
            ->whereIn('operating_effectiveness', ['Ineffective', 'Partially Effective'])
            ->with('process:id,name')
            ->limit(500)
            ->get(['id', 'control_ref', 'title', 'is_key_control', 'operating_effectiveness', 'process_id']);

        foreach ($failing as $control) {
            if (isset($seenControls[$control->id])) {
                continue;
            }

            $severity = $control->operating_effectiveness === 'Ineffective' ? 'High' : 'Medium';

            $deficiencies[] = [
                'reference' => $control->control_ref,
                'area' => $control->process?->name ?? 'Unassigned process',
                'control_ref' => $control->control_ref,
                'description' => $control->title.' — rated '.strtolower($control->operating_effectiveness),
                'severity' => $severity,
                'tier' => $aggregator->classify($severity, (bool) $control->is_key_control),
            ];
        }

        return $deficiencies;
    }

    /**
     * Failing ratings with no exception behind them, read the way the
     * matrix reads them: the later of test and assessment, design included.
     *
     * @param  array<int, bool>  $seenControls
     */
    private function silentFailures(DeficiencyAggregator $aggregator, array $seenControls): array
    {
        $failures = [];

        $controls = Control::query()->where('is_template', false)->where('status', 'Active')
            ->where(fn ($q) => $q->where('is_icfr', true)->orWhereHas('racmLines'))
            ->whereNotIn('id', array_keys($seenControls))
            ->with('effectivenessRatings')->get();

        foreach ($controls as $control) {
            $failed = collect(['design', 'operating'])
                ->map(fn (string $d) => ($control->ownRating($d)['value'] ?? null) ? [$d, $control->ownRating($d)['value']] : null)
                ->filter(fn (?array $r) => $r && in_array($r[1], RacmFailureService::FAILING, true));

            if ($failed->isEmpty()) {
                continue;
            }

            $severity = $failed->every(fn (array $r) => $r[1] === 'Partially Effective') ? 'Medium' : 'High';

            $failures[] = [
                'reference' => $control->control_ref,
                'control_id' => $control->id,
                'control_ref' => $control->control_ref,
                'description' => $control->title.' — '.$failed->map(fn (array $r) => "{$r[0]} rated ".strtolower($r[1]))->implode(', '),
                'severity' => $severity,
                'tier' => $aggregator->classify($severity, (bool) $control->is_key_control),
            ];
        }

        return $failures;
    }

    /**
     * Group by account, and set aside what the matrix does not bring in.
     *
     * @param  array<int, array<int|string, string>>|null  $areas  IcfrScopeService::areas()
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function within(array $deficiencies, ?array $areas): array
    {
        if ($areas === null) {
            return [$deficiencies, []];
        }

        $counted = [];
        $outside = [];

        foreach ($deficiencies as $deficiency) {
            $own = $areas[$deficiency['control_id']] ?? [];

            if ($own === []) {
                $outside[] = $deficiency;
            } else {
                $counted[] = [...$deficiency, 'areas' => array_values($own)];
            }
        }

        return [$counted, $outside];
    }

    /**
     * By account, a review belongs to that account whatever else fails
     * later; a position in a list would hand it to another.
     */
    private function keyed(array $escalations, ?array $areas): array
    {
        $keys = collect($areas ?? [])->reduce(fn (array $all, array $own) => $all + array_flip($own), []);

        return array_map(fn (array $escalation, int $index) => [
            ...$escalation,
            'review_key' => 'aggregation_review_'.($areas === null ? $index : $keys[$escalation['area']]),
        ], $escalations, array_keys($escalations));
    }

    /**
     * Only what a person typed is carried forward. A list the platform once
     * filled in must not come back as an officer's answer.
     */
    private function typed(array $existing): array
    {
        $existing['sections'] = array_map(fn (array $section) => [
            ...$section,
            'fields' => array_values(array_filter($section['fields'] ?? [], fn (array $f) => ($f['source'] ?? 'input') !== 'system')),
        ], $existing['sections'] ?? []);

        return $existing;
    }

    /** @return array<int, array<string, mixed>> */
    private function scopeErrors(?array $scope, array $outside): array
    {
        if ($scope === null) {
            return [];
        }

        $errors = [];
        $undecided = $scope['undecided'];

        if ($undecided->isNotEmpty()) {
            $errors[] = $this->error('significance_undecided', sprintf(
                'Nobody has decided whether %d account(s) on the matrix are significant: %s.',
                $undecided->count(), $undecided->pluck('name')->take(10)->implode(', ').($undecided->count() > 10 ? ' and others' : ''),
            ));
        } elseif ($scope['accounts']->isEmpty()) {
            $errors[] = $this->error('no_significant_accounts', 'No account on the matrix is judged significant, so the report covers nothing.');
        }

        $bare = $scope['accounts']->where('key_controls_active', 0);

        if ($bare->isNotEmpty()) {
            $errors[] = $this->error('significant_account_without_key_control',
                'No active key control answers for: '.$bare->pluck('name')->implode(', ').'.', false);
        }

        if ($scope['key_not_active']->isNotEmpty()) {
            $errors[] = $this->error('key_controls_not_active', sprintf(
                '%d in-scope key control(s) are not approved and are left out of the population.', $scope['key_not_active']->count(),
            ), false);
        }

        if ($scope['rows_without_account'] > 0) {
            $errors[] = $this->error('rows_without_account',
                "{$scope['rows_without_account']} matrix row(s) name no account, so their controls are not in the population.", false);
        }

        if ($outside !== []) {
            $errors[] = $this->error('deficiencies_outside_scope', sprintf(
                '%d open failure(s) are on controls outside the scope and are listed but not counted.', count($outside),
            ), false);
        }

        return $errors;
    }

    /** @return array<int, array<string, mixed>> */
    private function conclusionErrors(array $sections, array $evaluation): array
    {
        $fields = collect($sections)->firstWhere('key', 'MR3')['fields'] ?? [];
        $value = fn (string $key) => collect($fields)->firstWhere('key', $key)['value'] ?? null;

        $errors = [];
        $material = $evaluation['counts'][DeficiencyAggregator::MATERIAL_WEAKNESS];
        $conclusion = (string) $value('conclusion');

        if ($material > 0 && $conclusion === 'Effective') {
            $errors[] = $this->error(
                'conclusion_contradicts_evidence',
                "The report concludes ICFR is effective while {$material} material weakness(es) stand on the "
                .'register. Remediate and re-test, or change the conclusion.',
            );
        }

        foreach ($evaluation['escalations'] as $escalation) {
            $review = collect($sections)->firstWhere('key', 'DEF')['fields'] ?? [];
            $answered = collect($review)->firstWhere('key', $escalation['review_key'])['value'] ?? null;

            if ($answered === null || trim((string) $answered) === '') {
                $errors[] = $this->error(
                    'aggregation_review_outstanding',
                    "Aggregated deficiencies in {$escalation['area']} have not been reviewed by management. "
                    .'The aggregation rule flags them; only a person concludes on them.',
                );
            }
        }

        return $errors;
    }

    private function fiscalYearEnd($entity): ?string
    {
        if (! $entity?->fiscal_year_end_month) {
            return null;
        }

        return sprintf('%02d-%02d', $entity->fiscal_year_end_month, $entity->fiscal_year_end_day ?? 31);
    }
}
