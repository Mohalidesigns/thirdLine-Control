<?php

namespace Tests\Feature;

use App\Models\Control;
use App\Models\Entity;
use App\Models\FinancialStatementItem;
use App\Models\RacmImport;
use App\Models\RacmLine;
use App\Models\Risk;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FrequencyResolver;
use App\Services\RacmExportService;
use App\Services\RacmImportService;
use App\Services\RacmMatrixService;
use App\Services\RacmService;
use App\Services\RacmWorkbookReader;
use Database\Seeders\ControlFrequencySeeder;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** CR-05 phase 3: the matrix workspace and its export. */
class RacmMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $officer;

    private Entity $bank;

    /** @var array<int, string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FeatureFlagSeeder::class);
        $this->seed(ControlFrequencySeeder::class);
        app(FrequencyResolver::class)->flush();

        $this->tenant = Tenant::create(['name' => 'Test Bank', 'status' => 'active']);
        $this->officer = $this->user('Control Officer');
        $this->bank = Entity::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'reference' => 'ENT-1', 'legal_name' => 'Test Bank Plc',
            'entity_type' => 'bank', 'jurisdiction' => 'NG', 'status' => 'active',
        ]);
        $this->actingAs($this->officer);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));

        parent::tearDown();
    }

    private function user(string $role, ?Tenant $tenant = null): User
    {
        $user = User::factory()->create(['tenant_id' => ($tenant ?? $this->tenant)->id]);
        $user->assignRole($role);

        return $user;
    }

    private function control(array $with = []): Control
    {
        static $n = 0;

        return Control::create([
            'control_ref' => 'CTL-'.(900 + ++$n), 'title' => "Control {$n}", 'description' => "Does {$n}",
            'objective' => "Aim {$n}", 'owner_role' => 'Head, Treasury', 'type' => 'Preventive', 'nature' => 'Manual',
            'frequency' => 'Monthly', 'is_icfr' => true, 'test_frequency' => 'Quarterly', 'status' => 'Active', ...$with,
        ])->refresh();
    }

    private function risk(array $with = []): Risk
    {
        static $n = 0;

        return Risk::create(['code' => 'RSK-'.(900 + ++$n), 'title' => "Risk {$n}", 'status' => 'active', ...$with])->refresh();
    }

    private function line(array $control = [], array $risk = [], ?string $account = 'Cash', array $assertions = ['accuracy'], array $attributes = []): RacmLine
    {
        return app(RacmService::class)->addLine(
            $this->risk($risk), $this->control($control),
            $account ? FinancialStatementItem::resolve($account, $this->tenant->id) : null,
            $assertions, $this->officer, $attributes,
        );
    }

    /** @return array<int, int> */
    private function found(array $filters): array
    {
        return app(RacmMatrixService::class)->query($filters)->pluck('id')->all();
    }

    private function save(array $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'racm').'.xlsx';
        $book = app(RacmExportService::class)->build(collect($lines), $this->tenant);
        (new Xlsx($book))->save($path);

        return $this->files[] = $path;
    }

    // ── Reading ──────────────────────────────────────────────────────

    public function test_every_filter_and_gap_finds_its_rows(): void
    {
        $good = $this->line(risk: ['inherent_likelihood' => 2, 'inherent_impact' => 2, 'inherent_rating' => 4], attributes: ['process_ref' => 'AAA1.1']);
        $good->control->legalEntities()->sync([$this->bank->id => ['tenant_id' => $this->tenant->id]]);
        $draft = $this->line(['status' => 'Draft', 'test_frequency' => null, 'description' => null], account: null, assertions: []);
        $event = $this->line(['is_icfr' => false, 'test_frequency' => null, 'frequency' => 'Event-driven', 'description' => 'Same words']);
        $plain = $this->line(['is_icfr' => false, 'test_frequency' => null, 'description' => 'SAME  words'], account: 'Loans', assertions: ['completeness']);

        $this->assertSame([$good->id], $this->found(['search' => 'aaa1']));
        $this->assertSame([], $this->found(['search' => '%']));
        $this->assertSame([$plain->id], $this->found(['account' => $plain->financial_statement_item_id]));
        $this->assertSame([$good->id], $this->found(['entity' => $this->bank->id]));
        $this->assertSame([$plain->id], $this->found(['assertion' => 'completeness']));
        $this->assertSame([$draft->id], $this->found(['status' => 'Draft']));
        $this->assertSame([$draft->id], $this->found(['gap' => 'no_account']));
        $this->assertSame([$draft->id], $this->found(['gap' => 'no_assertions']));
        $this->assertSame([$draft->id], $this->found(['gap' => 'not_active']));
        $this->assertSame([$draft->id], $this->found(['gap' => 'incomplete']));
        $this->assertSame([$draft->id, $event->id, $plain->id], $this->found(['gap' => 'unassessed']));
        $this->assertSame([$draft->id, $event->id, $plain->id], $this->found(['gap' => 'no_entity']));
        $this->assertSame([$event->id, $plain->id], $this->found(['gap' => 'identical']));

        // The gap says what Control::testRhythm() says.
        $this->assertSame([$draft->id, $event->id], $this->found(['gap' => 'no_test_plan']));
        $this->assertNull($event->control->testRhythm());
        $this->assertNotNull($plain->control->testRhythm());
    }

    public function test_coverage_counts_rows_and_active_controls_per_assertion(): void
    {
        $this->line(assertions: ['accuracy', 'completeness']);
        $this->line(['status' => 'Draft'], assertions: ['accuracy']);
        $this->line(account: null, assertions: []);

        $coverage = collect(app(RacmMatrixService::class)->coverage())->keyBy('account');

        $this->assertSame(['rows' => 2, 'active' => 1], $coverage['Cash']['assertions']['accuracy']);
        $this->assertSame(['rows' => 1, 'active' => 1], $coverage['Cash']['assertions']['completeness']);
        $this->assertSame(0, $coverage['Cash']['assertions']['classification']['rows']);
        $this->assertSame('No account given', $coverage->keys()->last());
    }

    public function test_the_screen_renders_and_rejects_a_bad_filter(): void
    {
        $line = $this->line(attributes: ['process_ref' => 'AAA1.1']);
        $line->control->delete();

        $this->get(route('racm.index'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Racm/Index')
            ->where('lines.data.0.process_ref', 'AAA1.1')
            ->where('lines.data.0.assertions', ['accuracy'])
            ->where('lines.data.0.control.deleted', true)
            ->where('lines.data.0.control.viewable', false)
            ->where('summary.lines', 1)
            ->where('can.manage', true)
            ->where('can.import', false));

        $this->get(route('racm.index', ['gap' => 'nonsense']))->assertSessionHasErrors('gap');
    }

    // ── Writing ──────────────────────────────────────────────────────

    public function test_a_row_is_added_edited_and_removed(): void
    {
        $risk = $this->risk();
        $control = $this->control();

        $this->getJson(route('racm.options', ['kind' => 'control', 'q' => $control->control_ref]))
            ->assertOk()->assertJsonPath('0.id', $control->id);

        $this->post(route('racm.lines.store'), [
            'risk_id' => $risk->id, 'control_id' => $control->id, 'account' => ' Cash ',
            'assertions' => ['accuracy'], 'process_ref' => 'AAA1.1',
        ])->assertSessionHasNoErrors();

        $line = RacmLine::firstOrFail();
        $this->assertSame('Cash', $line->financialStatementItem->name);
        $this->assertTrue($risk->controls()->whereKey($control->id)->exists());

        $this->put(route('racm.lines.update', $line), [
            'account' => '', 'assertions' => ['completeness'], 'process_ref' => 'AAA1.1',
            'process_name' => 'Counting', 'control_number' => 'AAA_CTR1',
        ])->assertSessionHasNoErrors();

        $line->refresh();
        $this->assertNull($line->financial_statement_item_id);
        $this->assertSame(['completeness'], $line->coveredAssertions());
        $this->assertSame(['Counting', 'AAA_CTR1'], [$line->process_name, $line->control_number]);

        // Imports match on the number, so it is set once.
        $this->put(route('racm.lines.update', $line), ['assertions' => [], 'process_ref' => 'BBB1.1'])->assertSessionHasErrors('process_ref');
        $this->put(route('racm.lines.update', $line), ['assertions' => [], 'risk_id' => $this->risk()->id])->assertSessionHasErrors('risk_id');

        $this->delete(route('racm.lines.destroy', $line))->assertSessionHasNoErrors();
        $this->assertSame(0, RacmLine::count());
        $this->assertTrue($risk->controls()->whereKey($control->id)->exists());
        $this->assertDatabaseHas('audit_trails', ['action' => 'deleted', 'entity_type' => RacmLine::class]);
    }

    public function test_a_process_number_and_a_combination_are_used_once(): void
    {
        $line = $this->line(attributes: ['process_ref' => 'AAA1.1']);
        $other = $this->line(account: 'Loans');

        $post = fn (array $with) => $this->post(route('racm.lines.store'), [
            'risk_id' => $line->risk_id, 'control_id' => $line->control_id, 'account' => 'Cash', 'assertions' => [], ...$with,
        ]);

        $post(['account' => 'Other', 'process_ref' => 'aaa 1.1'])->assertSessionHasErrors('process_ref');
        $post([])->assertSessionHasErrors('racm_line');

        // A failed add leaves no account behind.
        $post(['account' => 'Brand new', 'process_ref' => 'AAA1.1'])->assertSessionHasErrors();
        $this->assertFalse(FinancialStatementItem::where('name', 'Brand new')->exists());

        $this->put(route('racm.lines.update', $other), ['assertions' => [], 'process_ref' => 'AAA1.1'])->assertSessionHasErrors('process_ref');
    }

    public function test_reading_is_broad_and_writing_is_second_line(): void
    {
        $line = $this->line();

        foreach (['Executive Viewer', 'Line Manager', 'Group Head Internal Control'] as $role) {
            $this->actingAs($this->user($role))->get(route('racm.index'))->assertOk();
            $this->delete(route('racm.lines.destroy', $line))->assertForbidden();
            $this->get(route('racm.options', ['kind' => 'risk']))->assertForbidden();
        }

        $this->actingAs($this->user('Control Owner'))->get(route('racm.index'))->assertForbidden();
        $this->actingAs($this->user('Control Function Head'))->get(route('racm.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('can.manage', true)->where('can.import', false));
    }

    public function test_another_tenant_is_out_of_reach(): void
    {
        $line = $this->line(attributes: ['process_ref' => 'AAA1.1']);
        $theirs = Tenant::create(['name' => 'Other Bank', 'status' => 'active']);
        $this->actingAs($this->user('Control Officer', $theirs));

        $this->get(route('racm.index'))->assertInertia(fn ($page) => $page->where('summary.lines', 0)->where('coverage', []));
        $this->put(route('racm.lines.update', $line), ['assertions' => []])->assertNotFound();
        $this->delete(route('racm.lines.destroy', $line))->assertNotFound();
        $this->getJson(route('racm.options', ['kind' => 'risk']))->assertOk()->assertExactJson([]);
        $this->post(route('racm.lines.store'), [
            'risk_id' => $line->risk_id, 'control_id' => $line->control_id, 'assertions' => [],
        ])->assertSessionHasErrors(['risk_id', 'control_id']);
    }

    public function test_the_control_form_sets_the_entity_scope(): void
    {
        $control = $this->control(['status' => 'Draft']);
        $payload = [
            ...$control->only(['title', 'type', 'nature', 'frequency', 'test_frequency']),
            'is_icfr' => true, 'change_reason' => 'Scope',
        ];

        $this->put(route('controls.update', $control), [...$payload, 'legal_entities' => [$this->bank->id]])->assertSessionHasNoErrors();
        $this->assertSame([$this->bank->id], $control->legalEntities()->pluck('entities.id')->all());

        // Left out of the form: left alone.
        $this->put(route('controls.update', $control), $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, $control->legalEntities()->count());

        $foreign = Entity::withoutGlobalScopes()->create([
            'tenant_id' => Tenant::create(['name' => 'X', 'status' => 'active'])->id, 'reference' => 'ENT-9',
            'legal_name' => 'X', 'entity_type' => 'bank', 'jurisdiction' => 'NG', 'status' => 'active',
        ]);
        $this->put(route('controls.update', $control), [...$payload, 'legal_entities' => [$foreign->id]])->assertSessionHasErrors('legal_entities.0');
    }

    // ── Export ───────────────────────────────────────────────────────

    public function test_the_export_is_the_clients_layout_and_reads_back(): void
    {
        $line = $this->line(
            ['nature' => 'Hybrid', 'is_fraud_control' => false, 'is_key_control' => true, 'key_spreadsheet' => 'N/A'],
            ['title' => '=HYPERLINK("http://x")'],
            assertions: ['accuracy', 'presentation_disclosure'],
            attributes: ['process_ref' => 'AAA1.1', 'control_number' => 'AAA_CTR1.1'],
        );

        $path = $this->save([$line->fresh()]);
        $row = app(RacmWorkbookReader::class)->read($path)['master'][0];

        $this->assertSame(8, $row['row_no']);
        $this->assertSame('AAA1.1', $row['process_ref']);
        $this->assertSame('=HYPERLINK("http://x")', $row['fields']['risk_name']);
        $this->assertSame(['', 'X', '', '', '', '', 'X'], array_map(fn ($a) => $row['fields'][$a], RacmWorkbookReader::assertionFields()));
        $this->assertSame('Semi-Automated', $row['fields']['method']);
        $this->assertSame('No', $row['fields']['fraud']);
        $this->assertSame('AAA_CTR1.1', $row['fields']['control_number']);
        $this->assertSame('Not Tested', $row['fields']['operating']);
        $this->assertSame('', $row['fields']['applications'], 'Nothing recorded is not the answer N/A.');

        $sheet = app(RacmExportService::class)->build(collect([$line->fresh()]), $this->tenant)->getActiveSheet();
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('E8')->getDataType());
        $this->assertSame(['FSLI', 'Control Operating Effectiveness'], [$sheet->getCell('A7')->getValue(), $sheet->getCell('Y7')->getValue()]);
        $this->assertSame($line->control->control_ref, $sheet->getCell('Z8')->getValue());
    }

    public function test_the_download_follows_the_filters_and_is_recorded(): void
    {
        $this->line(attributes: ['process_ref' => 'AAA1.1']);
        $this->line(account: 'Loans', attributes: ['process_ref' => 'BBB1.1']);

        $response = $this->get(route('racm.export', ['search' => 'BBB']))->assertOk();
        file_put_contents($this->files[] = $path = tempnam(sys_get_temp_dir(), 'racm').'.xlsx', $response->streamedContent());

        $this->assertSame(['BBB1.1'], array_column(app(RacmWorkbookReader::class)->read($path)['master'], 'process_ref'));
        $this->assertDatabaseHas('audit_trails', ['action' => 'racm-exported']);

        $this->actingAs($this->user('Line Manager'));
        if (! auth()->user()->can('export reports')) {
            $this->get(route('racm.export'))->assertForbidden();
        }
    }

    public function test_an_export_imported_again_changes_nothing(): void
    {
        $admin = $this->user('System Administrator');
        $this->actingAs($admin);
        $this->import($admin, $this->save([$this->line(
            ['frequency_raw' => 'Bi-Annually', 'frequency' => 'Semi-annual', 'nature' => 'Hybrid'],
            attributes: ['process_ref' => 'AAA1.1', 'process_name' => 'Counts', 'control_number' => 'AAA_CTR1.1'],
        )->fresh()]));

        $again = $this->import($admin, $this->save(RacmLine::all()->all()));

        $this->assertSame(1, $again->rows_unchanged);
        $this->assertSame(1, Control::count());
    }

    public function test_a_row_taken_off_the_matrix_is_asked_about_not_duplicated(): void
    {
        $admin = $this->user('System Administrator');
        $this->actingAs($admin);
        $line = $this->line(attributes: ['process_ref' => 'AAA1.1', 'process_name' => 'Counts', 'control_number' => 'AAA_CTR1.1']);
        $path = $this->save([$line->fresh()]);
        $this->import($admin, $path);
        app(RacmService::class)->removeLine($line);

        // Left alone by default, as often as it is imported.
        foreach ([1, 2] as $time) {
            $import = $this->import($admin, $path);
            $this->assertSame([0, 1], [$import->rows_added, $import->rows_review]);
            $this->assertSame([0, 1, 1], [RacmLine::count(), Control::count(), Risk::count()]);
        }

        $service = app(RacmImportService::class);
        $import = $service->dryRun(app(RacmWorkbookReader::class)->read($path), [], $admin);
        $import = $service->decide($import, $import->rows()->first(), [], 'apply', $admin);
        $service->commit($import, $admin);

        $this->assertSame([1, 1, 1], [RacmLine::count(), Control::count(), Risk::count()]);
        $this->assertSame($line->control_id, RacmLine::first()->control_id);
        Notification::assertNothingSent();
    }

    public function test_a_line_cannot_move_to_another_organisations_account(): void
    {
        $line = $this->line();
        $foreign = FinancialStatementItem::resolve('Cash', Tenant::create(['name' => 'X', 'status' => 'active'])->id);

        $this->expectException(ValidationException::class);
        app(RacmService::class)->updateLine($line, ['financial_statement_item_id' => $foreign->id]);
    }

    private function import(User $actor, string $path): RacmImport
    {
        $service = app(RacmImportService::class);

        return $service->commit($service->dryRun(app(RacmWorkbookReader::class)->read($path), [], $actor), $actor);
    }
}
