<?php

namespace Tests\Feature;

use App\Models\Control;
use App\Models\FinancialStatementItem;
use App\Models\ItApplication;
use App\Models\RacmLine;
use App\Models\Risk;
use App\Models\RiskAppetite;
use App\Models\Tenant;
use App\Models\TestInstance;
use App\Models\User;
use App\Services\ControlService;
use App\Services\FrequencyResolver;
use App\Services\HeatmapService;
use App\Services\RacmService;
use App\Services\RiskAssessmentService;
use App\Services\TestingService;
use Carbon\CarbonImmutable;
use Database\Seeders\ControlFrequencySeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** CR-05 phase 1: what the RACM import and workspace will stand on. */
class RacmFoundationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $officer;

    private User $head;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ControlFrequencySeeder::class);

        $this->tenant = Tenant::create(['name' => 'Test Bank', 'status' => 'active']);
        $this->officer = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->officer->assignRole('Control Officer');
        $this->head = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->head->assignRole('Control Function Head');
    }

    private function control(array $attributes = []): Control
    {
        static $n = 0;

        return Control::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'control_ref' => 'CTL-'.(++$n),
            'title' => 'Control',
            'type' => 'Preventive',
            'nature' => 'Hybrid',
            'frequency' => 'Daily',
            'status' => 'Active',
            ...$attributes,
        ]);
    }

    private function risk(array $attributes = []): Risk
    {
        static $n = 0;

        return Risk::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'code' => 'RSK-'.(++$n), 'title' => 'Risk', ...$attributes,
        ])->refresh();
    }

    private function generatedLabels(Control $control): array
    {
        return TestInstance::withoutGlobalScopes()->where('control_id', $control->id)->pluck('period_label')->all();
    }

    // ── Test scheduling ──────────────────────────────────────────────

    public function test_the_test_frequency_schedules_tests_not_the_running_frequency(): void
    {
        $daily = $this->control(['test_frequency' => 'Quarterly']);
        $asNeeded = $this->control(['frequency' => 'Event-driven', 'test_frequency' => 'Annual']);
        $testing = app(TestingService::class);

        foreach (['2026-11-29', '2026-11-30', '2026-12-01'] as $date) {
            $testing->generateScheduledInstances(CarbonImmutable::parse($date));
        }

        $this->assertSame(['Q4-2026'], $this->generatedLabels($daily));
        $this->assertSame(['2026'], $this->generatedLabels($asNeeded));
    }

    public function test_controls_without_a_test_frequency_keep_their_old_schedule(): void
    {
        $daily = $this->control();
        $event = $this->control(['frequency' => 'Event-driven']);

        app(TestingService::class)->generateScheduledInstances(CarbonImmutable::parse('2026-11-30'));

        $this->assertSame(['2026-11-30'], $this->generatedLabels($daily));
        $this->assertSame([], $this->generatedLabels($event));
    }

    public function test_an_icfr_control_is_never_scheduled_by_its_running_frequency(): void
    {
        $control = $this->control(['is_icfr' => true]);
        $eventTested = $this->control(['is_icfr' => true, 'test_frequency' => 'Event-driven']);

        app(TestingService::class)->generateScheduledInstances(CarbonImmutable::parse('2026-11-30'));

        $this->assertSame([], $this->generatedLabels($control));
        $this->assertSame([], $this->generatedLabels($eventTested));
    }

    public function test_an_icfr_control_cannot_be_submitted_or_approved_without_a_test_plan(): void
    {
        $service = app(ControlService::class);
        $draft = $this->control(['is_icfr' => true, 'status' => 'Draft', 'created_by' => $this->officer->id]);
        $pending = $this->control(['is_icfr' => true, 'status' => 'Pending Approval', 'created_by' => $this->officer->id]);

        foreach ([fn () => $service->submitForApproval($draft), fn () => $service->approve($pending, $this->head)] as $attempt) {
            try {
                $attempt();
                $this->fail('An unplanned ICFR control was let through.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('test_frequency', $e->errors());
            }
        }

        $this->assertSame('Draft', $draft->refresh()->status);
        $this->assertSame('Pending Approval', $pending->refresh()->status);
    }

    // ── Control fields ───────────────────────────────────────────────

    public function test_the_control_form_stores_icfr_fields_and_merges_application_spellings(): void
    {
        $payload = [
            'title' => 'Three-way match', 'type' => 'Preventive', 'nature' => 'Hybrid', 'frequency' => 'Daily',
            'is_icfr' => true, 'is_fraud_control' => null, 'key_spreadsheet' => 'N/A',
            'owner_role' => 'Head, Financial Reporting',
            'it_applications' => ['Alphadesk', ' ALPHADESK ', 'SAP', 'N/A'],
        ];

        $this->actingAs($this->officer)->post(route('controls.store'), $payload)
            ->assertSessionHasErrors('test_frequency');

        $this->post(route('controls.store'), [...$payload, 'test_frequency' => 'Quarterly'])
            ->assertSessionHasNoErrors();

        $control = Control::firstOrFail();
        $this->assertTrue($control->is_icfr);
        $this->assertNull($control->is_fraud_control, 'An unanswered question is not a No.');
        $this->assertSame(['Alphadesk', 'SAP'], $control->itApplications()->orderBy('name')->pluck('name')->all());
        $this->assertSame(2, ItApplication::count());
        $this->assertSame(['Alphadesk', 'SAP'], $control->versions()->first()->payload['it_applications']);

        // Leaving the list out keeps it; the ICFR rule still applies.
        $edit = [...collect($payload)->except(['it_applications', 'is_icfr'])->all(), 'change_reason' => 'Wording'];
        $this->put(route('controls.update', $control), $edit)->assertSessionHasErrors('test_frequency');
        $this->put(route('controls.update', $control), [...$edit, 'test_frequency' => 'Annual'])->assertSessionHasNoErrors();
        $this->assertSame(2, $control->itApplications()->count());

        $this->put(route('controls.update', $control), [...$edit, 'test_frequency' => 'Annual', 'it_applications' => []]);
        $this->assertSame(0, $control->itApplications()->count());

        $this->get(route('controls.edit', $control))->assertOk();
        $this->get(route('controls.show', $control))->assertOk();
    }

    // ── Frequencies ──────────────────────────────────────────────────

    public function test_every_frequency_in_the_racm_workbook_resolves(): void
    {
        $resolver = app(FrequencyResolver::class);

        $expected = [
            'As needed' => 'as_needed', 'As Needed' => 'as_needed', 'Daily' => 'daily', 'Monthly' => 'monthly',
            'Annually' => 'annual', 'Bi-Annually' => 'semiannual', 'Every 2 days' => 'every_2_days',
            'Every 2 years' => 'biennial', 'Biennial' => 'biennial', 'Every 3 years' => 'triennial',
            'As needed, Quarterly' => 'quarterly', 'As needed, monthly' => 'monthly',
        ];

        foreach ($expected as $raw => $code) {
            $this->assertSame($code, $resolver->resolve($raw)?->code, $raw);
        }
    }

    public function test_multi_period_cycles_are_stable_and_do_not_overlap(): void
    {
        $resolver = app(FrequencyResolver::class);
        $label = fn (string $cycle, string $date) => $resolver->boundaries($cycle, CarbonImmutable::parse($date))[0];

        $this->assertSame('2026-2027', $label('biennial', '2026-01-01'));
        $this->assertSame('2026-2027', $label('biennial', '2027-12-31'));
        $this->assertSame('2028-2029', $label('biennial', '2028-01-01'));
        $this->assertSame('2025-2027', $label('triennial', '2026-11-30'));

        // Consecutive days pair up, including across a year end.
        $cursor = CarbonImmutable::parse('2026-12-25');
        $counts = [];
        for ($i = 0; $i < 16; $i++) {
            [$l, $start, $end] = $resolver->boundaries('every_2_days', $cursor->addDays($i));
            $counts[$l] = ($counts[$l] ?? 0) + 1;
            $this->assertTrue($cursor->addDays($i)->betweenIncluded($start, $end));
        }
        $this->assertLessThanOrEqual(2, max($counts));
        $this->assertContains(count($counts), [8, 9]);
    }

    // ── Unassessed risks ─────────────────────────────────────────────

    public function test_an_unscored_risk_has_no_position_anywhere(): void
    {
        RiskAppetite::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'statement' => 'Low', 'appetite_level' => 'Averse',
            'tolerance_upper' => 1, 'status' => 'Active',
        ]);
        $risk = $this->risk();
        $risk->controls()->attach($this->control()->id);
        $risk = app(RiskAssessmentService::class)->recomputeResidual($risk)->refresh();

        $this->assertNull($risk->inherent_rating);
        $this->assertNull($risk->residual_rating);
        $this->assertNull($risk->current_rating_band);
        $this->assertNull($risk->currentScore());
        $this->assertFalse((bool) $risk->appetite_breached);
        $this->assertSame(0, app(HeatmapService::class)->build($this->tenant->id, 'residual')['plotted']);
        $this->assertSame(1, Risk::withoutGlobalScopes()->unassessed()->count());
    }

    public function test_a_risk_may_be_registered_unscored_but_never_half_scored_or_unscored_later(): void
    {
        $this->actingAs($this->head);

        $this->post(route('risks.store'), ['title' => 'Half', 'inherent_likelihood' => 3])
            ->assertSessionHasErrors('inherent_impact');
        $this->post(route('risks.store'), ['title' => 'Unscored', 'inherent_likelihood' => null, 'inherent_impact' => null])
            ->assertSessionHasNoErrors();

        $risk = Risk::where('title', 'Unscored')->firstOrFail();
        $this->assertNull($risk->inherent_rating);
        $this->get(route('risks.show', $risk))->assertOk();
        $this->get(route('risks.index', ['band' => 'Unassessed']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('risks.total', 1)->where('stats.unassessed', 1));

        $this->put(route('risks.update', $risk), ['title' => 'Unscored', 'inherent_likelihood' => 4, 'inherent_impact' => 5])
            ->assertSessionHasNoErrors();
        $this->assertSame(20, $risk->refresh()->inherent_rating);
        $this->assertEquals(20, $risk->residual_rating);

        $this->put(route('risks.update', $risk), ['title' => 'Unscored', 'inherent_likelihood' => null, 'inherent_impact' => null])
            ->assertSessionHasErrors(['inherent_likelihood', 'inherent_impact']);
    }

    public function test_a_sub_series_sharing_the_prefix_does_not_reset_risk_numbering(): void
    {
        $this->risk(['code' => 'RSK-041']);
        $this->risk(['code' => 'RSK-TP-001']);

        $this->actingAs($this->head)
            ->post(route('risks.store'), ['title' => 'Next in line'])
            ->assertSessionHasNoErrors();

        $this->assertSame('RSK-042', Risk::where('title', 'Next in line')->value('code'));
    }

    // ── Matrix lines ─────────────────────────────────────────────────

    public function test_a_line_maps_the_risk_and_survives_detaching(): void
    {
        $this->actingAs($this->head);
        $racm = app(RacmService::class);
        [$risk, $control] = [$this->risk(), $this->control()];
        $assets = FinancialStatementItem::resolve('Derivative assets', $this->tenant->id);
        $liabilities = FinancialStatementItem::resolve('Derivative Liabilities', $this->tenant->id);
        $this->assertTrue($assets->is(FinancialStatementItem::resolve(' Derivative  Assets', $this->tenant->id)));

        $line = $racm->addLine($risk, $control, $assets, ['accuracy', 'completeness'], $this->head, ['process_ref' => 'QAB1.1']);
        $racm->addLine($risk, $control, $liabilities, ['accuracy'], $this->head, ['process_ref' => 'QAC1.1']);

        $this->assertSame(['completeness', 'accuracy'], $line->refresh()->coveredAssertions());
        $this->assertSame(1, $risk->controls()->count());
        $this->assertSame(2, RacmLine::count());

        $this->delete(route('risks.controls.detach', [$risk, $control]))->assertSessionHas('error');
        $this->assertSame(1, $risk->controls()->count());
    }

    public function test_lines_reject_duplicates_unknown_assertions_and_other_tenants(): void
    {
        $racm = app(RacmService::class);
        [$risk, $control] = [$this->risk(), $this->control()];
        $racm->addLine($risk, $control, null, [], $this->head);

        $other = Tenant::create(['name' => 'Other Bank', 'status' => 'active']);
        $foreign = FinancialStatementItem::resolve('Cash', $other->id);

        foreach ([
            fn () => $racm->addLine($risk, $control, null, [], $this->head),
            fn () => $racm->addLine($risk, $this->control(), null, ['cut_off'], $this->head),
            fn () => $racm->addLine($risk, $this->control(), $foreign, [], $this->head),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An invalid matrix line was accepted.');
            } catch (ValidationException) {
                $this->assertSame(1, RacmLine::withoutGlobalScopes()->count());
            }
        }
    }
}
