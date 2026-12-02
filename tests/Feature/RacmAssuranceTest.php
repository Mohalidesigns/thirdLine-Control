<?php

namespace Tests\Feature;

use App\Models\AuditTrail;
use App\Models\Control;
use App\Models\ControlException;
use App\Models\EffectivenessRating;
use App\Models\Entity;
use App\Models\FeatureFlag;
use App\Models\FinancialStatementItem;
use App\Models\Framework;
use App\Models\RacmImport;
use App\Models\RacmImportTabRow;
use App\Models\RacmLine;
use App\Models\RacmSnapshot;
use App\Models\Risk;
use App\Models\Tenant;
use App\Models\TestInstance;
use App\Models\TestScript;
use App\Models\User;
use App\Notifications\ExceptionRaisedNotification;
use App\Services\FeatureService;
use App\Services\FrequencyResolver;
use App\Services\IcfrTestPlanService;
use App\Services\RacmExportService;
use App\Services\RacmFailureService;
use App\Services\RacmImportService;
use App\Services\RacmMatrixService;
use App\Services\RacmService;
use App\Services\RacmSnapshotComparer;
use App\Services\RacmWorkbookReader;
use App\Services\SubmissionPackService;
use App\Services\TestingService;
use App\Submissions\DeficiencyAggregator;
use Database\Seeders\ControlFrequencySeeder;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * CR-05 phase 4: snapshots, exceptions, test planning and ICFR scope. Every
 * workbook is invented and built here.
 */
class RacmAssuranceTest extends TestCase
{
    use RefreshDatabase;

    private const HEADINGS = [
        'FSLI', 'Process Number', 'Process Name', 'Process/Control Owner', 'Risk Name', 'Risk Description',
        'Control Objective', 'Completeness', 'Accuracy', 'Classification', 'Existence & Occurrence',
        'Rights and Obligations', 'Valuation or Allocation', 'Presentation & Disclosure', 'Control #',
        'Control Description', 'Control Frequency', 'Control Significance', 'Control Type', 'Control Method',
        'IT Dependencies (names of application)', 'Fraud Control?', 'Key Spreadsheet?', 'Control Design Gap',
        'Control Operating Effectiveness',
    ];

    private Tenant $tenant;

    private User $officer;

    private User $head;

    private User $admin;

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
        $this->head = $this->user('Control Function Head');
        $this->admin = $this->user('System Administrator');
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
            'control_ref' => 'CTL-'.(700 + ++$n), 'title' => "Control {$n}", 'description' => "Does {$n}",
            'objective' => "Aim {$n}", 'owner_role' => 'Head, Treasury', 'type' => 'Preventive', 'nature' => 'Manual',
            'frequency' => 'Monthly', 'is_icfr' => true, 'is_key_control' => true, 'test_frequency' => 'Quarterly',
            'status' => 'Active', ...$with,
        ])->refresh();
    }

    private function line(array|Control $control = [], ?string $account = 'Cash', array $assertions = ['accuracy'], array $attributes = []): RacmLine
    {
        static $n = 0;

        return app(RacmService::class)->addLine(
            Risk::create(['code' => 'RSK-'.(700 + ++$n), 'title' => "Risk {$n}", 'status' => 'active']),
            $control instanceof Control ? $control : $this->control($control),
            $account ? FinancialStatementItem::resolve($account, $this->tenant->id) : null,
            $assertions, $this->officer, $attributes,
        );
    }

    private function row(string $process, array $with = []): array
    {
        return [...array_combine(self::HEADINGS, [
            'Cash', $process, 'Cash counts', 'Head, Treasury', "Risk of {$process}", "Something goes wrong in {$process}",
            "To prevent {$process}", 'X', null, 'x', null, null, null, null, "C-{$process}", "What {$process} does",
            'Monthly', 'Key', 'Preventive', 'Manual', 'CoreApp', 'No', 'N/A', 'Adequate', 'Review Ongoing',
        ]), ...$with];
    }

    /** @param array<string, array<int, array<string, ?string>>> $tabs */
    private function workbook(array $master, array $tabs = []): string
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Consolidated');
        $this->fill($book->getActiveSheet(), $master);

        foreach ($tabs as $title => $rows) {
            $this->fill($book->createSheet()->setTitle($title), $rows);
        }

        return $this->save($book);
    }

    private function save(Spreadsheet $book): string
    {
        $path = tempnam(sys_get_temp_dir(), 'racm').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $this->files[] = $path;
    }

    private function fill(Worksheet $sheet, array $rows): void
    {
        foreach ([self::HEADINGS, ...array_map(fn ($r) => array_map(fn ($h) => $r[$h] ?? null, self::HEADINGS), $rows)] as $i => $values) {
            foreach ($values as $column => $value) {
                if ($value !== null) {
                    $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($column + 1).($i + 7), $value, 's');
                }
            }
        }
    }

    private function dryRun(string $path): RacmImport
    {
        return app(RacmImportService::class)->dryRun(app(RacmWorkbookReader::class)->read($path), [
            'source_name' => 'matrix.xlsx', 'source_hash' => hash_file('sha256', $path), 'entity_ids' => [$this->bank->id],
        ], $this->admin);
    }

    private function import(array $master, array $tabs = []): RacmImport
    {
        return app(RacmImportService::class)->commit($this->dryRun($this->workbook($master, $tabs)), $this->admin);
    }

    private function snapshot(array $with = []): RacmSnapshot
    {
        $this->post(route('racm.snapshots.store'), [
            'name' => 'Batch one', 'auditor' => 'Audit LLP', 'sent_on' => now()->toDateString(), ...$with,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return RacmSnapshot::latest('id')->first();
    }

    private function raise(RacmLine $line, string $failure, array $with = [])
    {
        return $this->post(route('racm.lines.raise', $line), [
            'failure' => $failure, 'title' => 'Reconciliation fails', 'description' => 'Reviewed with the owner.',
            'severity' => 'High', 'target_closure_date' => now()->addDays(14)->toDateString(), ...$with,
        ]);
    }

    private function failures(RacmLine $line): array
    {
        return app(RacmFailureService::class)->forLines(app(RacmMatrixService::class)->query()->whereKey($line->id)->get())[$line->id];
    }

    private function decide(string $account, bool $significant): FinancialStatementItem
    {
        $item = FinancialStatementItem::resolve($account, $this->tenant->id);
        $this->actingAs($this->head)->put(route('icfr.scope.update', $item), [
            'is_significant' => $significant, 'materiality_basis' => "Basis for {$account}",
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->officer);

        return $item->refresh();
    }

    private function report(?User $user = null): array
    {
        Framework::firstOrCreate(['code' => 'FRC-ICFR-2024'], [
            'name' => 'FRC ICFR', 'version' => '1.0.0', 'jurisdiction' => 'NG', 'verification_status' => 'unverified',
        ]);
        $pack = app(SubmissionPackService::class)->generate('FRC/ICFR', $user ?? $this->officer);

        return [
            'pack' => $pack,
            'fields' => collect($pack->content['sections'])->flatMap(fn ($s) => $s['fields'])->keyBy('key'),
            'errors' => collect($pack->validation_errors)->keyBy('code'),
            'meta' => $pack->content['meta'],
        ];
    }

    private function exception(Control $control, string $severity = 'High', array $with = []): ControlException
    {
        static $n = 0;

        return ControlException::create([
            'reference' => 'EXC-T-'.++$n, 'source_type' => 'Manual', 'control_id' => $control->id, 'title' => "Failure {$n}",
            'severity' => $severity, 'status' => 'Open', 'date_raised' => now(), ...$with,
        ]);
    }

    // ── Auditor snapshots ────────────────────────────────────────────

    public function test_a_snapshot_keeps_what_the_matrix_said_when_it_changes(): void
    {
        $line = $this->line(['description' => 'As sent'], attributes: ['process_ref' => 'ZZ1', 'control_number' => 'C-1']);
        $snapshot = $this->snapshot(['notes' => 'First batch']);

        $line->control->update(['description' => 'Changed since']);
        $this->line(attributes: ['process_ref' => 'ZZ2']);

        $this->assertSame('RSN-0001', $snapshot->reference);
        $this->assertSame(['Audit LLP', 1, 'matrix', $this->officer->id], [$snapshot->auditor, $snapshot->lines_count, $snapshot->source, $snapshot->created_by]);
        $this->assertSame('As sent', $snapshot->lines()->first()->fields['description']);
        $this->assertTrue(AuditTrail::where('action', 'racm-snapshot-taken')->where('entity_id', $snapshot->id)->exists());

        $this->get(route('racm.snapshots.show', ['racmSnapshot' => $snapshot, 'with' => 'live']))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Racm/Snapshot')
            ->where('comparison.changed.0.ref', 'ZZ1')
            ->where('comparison.changed.0.fields.0.to', 'Changed since')
            ->where('comparison.added.0.ref', 'ZZ2')
            ->count('comparison.removed', 0));
        $this->get(route('racm.snapshots.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Racm/Snapshots')->count('snapshots.data', 1));
    }

    public function test_a_snapshot_can_be_part_of_the_matrix(): void
    {
        $this->line(account: 'Cash', attributes: ['process_ref' => 'ZZ1']);
        $this->line(account: 'Loans', attributes: ['process_ref' => 'ZZ2']);

        $snapshot = $this->snapshot(['filters' => ['account' => FinancialStatementItem::where('name', 'Loans')->value('id')]]);

        $this->assertSame(['ZZ2'], $snapshot->lines()->pluck('process_ref')->all());
        $this->assertNotEmpty($snapshot->filters);
        $this->post(route('racm.snapshots.store'), ['name' => 'Bad', 'auditor' => 'A', 'sent_on' => now()->toDateString(), 'filters' => ['gap' => 'nonsense']])
            ->assertSessionHasErrors();
    }

    public function test_a_snapshot_and_its_lines_cannot_be_changed_or_deleted(): void
    {
        $this->line();
        $snapshot = $this->snapshot();
        $refused = 0;

        foreach ([
            fn () => $snapshot->update(['name' => 'Other']),
            fn () => $snapshot->delete(),
            fn () => $snapshot->lines()->first()->update(['process_ref' => 'X']),
            fn () => $snapshot->lines()->first()->delete(),
        ] as $attempt) {
            try {
                $attempt();
            } catch (\LogicException) {
                $refused++;
            }
        }

        $this->assertSame(4, $refused);
        $this->assertSame('Batch one', $snapshot->fresh()->name);

        // It outlives the row it came from.
        app(RacmService::class)->removeLine(RacmLine::first());
        $this->assertSame(1, $snapshot->lines()->count());
    }

    public function test_an_empty_or_undated_or_future_snapshot_is_refused(): void
    {
        $this->post(route('racm.snapshots.store'), ['name' => 'A', 'auditor' => 'B', 'sent_on' => now()->toDateString()])->assertSessionHasErrors('name');
        $this->line();
        $this->post(route('racm.snapshots.store'), ['name' => 'A', 'auditor' => '', 'sent_on' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors(['auditor', 'sent_on']);
        $this->assertSame(0, RacmSnapshot::count());
    }

    public function test_snapshots_need_their_permissions_and_stay_in_their_tenant(): void
    {
        $this->line();
        $snapshot = $this->snapshot();

        $this->actingAs($this->user('Executive Viewer'))->get(route('racm.snapshots.show', $snapshot))->assertOk();
        $this->post(route('racm.snapshots.store'), [])->assertForbidden();
        $this->actingAs($this->user('Control Owner'))->get(route('racm.snapshots.index'))->assertForbidden();

        $other = Tenant::create(['name' => 'Other Bank', 'status' => 'active']);
        $this->actingAs($this->user('Control Officer', $other));
        $this->get(route('racm.snapshots.show', $snapshot))->assertNotFound();
        $this->get(route('racm.snapshots.export', $snapshot))->assertNotFound();
        $this->get(route('racm.snapshots.index'))->assertInertia(fn ($page) => $page->count('snapshots.data', 0));

        $this->actingAs($this->officer);
        FeatureFlag::where('key', 'racm')->update(['is_enabled' => false]);
        app(FeatureService::class)->flush();
        $this->get(route('racm.snapshots.index'))->assertNotFound();
    }

    public function test_auditor_tabs_are_kept_when_the_import_is_committed_and_only_once(): void
    {
        $master = [$this->row('ZZ1'), $this->row('ZZ2')];
        $tabs = ['Sent to auditor 1' => [$this->row('ZZ1', ['Control Description' => 'Older words'])], 'Sent to auditor 2' => $master];
        $path = $this->workbook($master, $tabs);

        $import = $this->dryRun($path);
        $this->assertSame([0, 3], [RacmSnapshot::count(), RacmImportTabRow::count()]);

        app(RacmImportService::class)->commit($import, $this->admin);
        $this->assertSame(['Sent to auditor 1' => 1, 'Sent to auditor 2' => 2], RacmSnapshot::orderBy('id')->pluck('lines_count', 'name')->all());
        $this->assertSame('Older words', RacmSnapshot::where('reference', 'RSN-0001')->sole()->lines()->first()->fields['description']);
        $this->assertSame(0, RacmImportTabRow::count());

        $again = $this->dryRun($path);
        $this->actingAs($this->admin)->get(route('racm.import.index', ['pending' => $again->id]))
            ->assertInertia(fn ($page) => $page->where('pending.auditor_tabs.0.held', 'RSN-0001'));
        app(RacmImportService::class)->commit($again, $this->admin);
        $this->assertSame(2, RacmSnapshot::count());

        // A tab that says something else is another batch.
        $this->import($master, ['Sent to auditor 1' => [$this->row('ZZ1', ['Control Description' => 'Newer words'])]]);
        $this->assertSame(3, RacmSnapshot::count());
        Notification::assertNothingSent();
    }

    public function test_the_auditor_and_date_of_a_tab_are_recorded_before_the_commit_only(): void
    {
        $import = $this->dryRun($this->workbook([$this->row('ZZ1')], [
            'Sent to auditor 1' => [$this->row('ZZ1')], 'Sent to auditor 2' => [$this->row('ZZ1', ['Control Description' => 'Other'])],
        ]));
        $describe = fn (array $with = [], ?RacmImport $on = null) => $this->patch(route('racm.import.tabs', $on ?? $import), [
            'sheet' => 'Sent to auditor 1', 'auditor' => 'Audit LLP', 'sent_on' => '2026-10-01', ...$with,
        ]);

        $describe()->assertForbidden();
        $this->actingAs($this->admin);
        $describe(['sent_on' => now()->addDay()->toDateString()])->assertSessionHasErrors('sent_on');
        $describe(['sheet' => 'Consolidated'])->assertSessionHasErrors('sheet');
        $describe()->assertSessionHasNoErrors();
        $this->assertTrue(AuditTrail::where('action', 'racm-import-tab-described')->exists());

        app(RacmImportService::class)->commit($import->fresh(), $this->admin);

        $kept = RacmSnapshot::orderBy('id')->get();
        $this->assertSame(['Audit LLP', '2026-10-01'], [$kept[0]->auditor, $kept[0]->sent_on->toDateString()]);
        $this->assertSame([null, null], [$kept[1]->auditor, $kept[1]->sent_on]);
        $describe()->assertSessionHasErrors('import');

        // A tab already held keeps what was recorded with it.
        $again = $this->dryRun($this->workbook([$this->row('ZZ1')], ['Sent to auditor 1' => [$this->row('ZZ1')]]));
        $describe(['auditor' => 'Other LLP'], $again)->assertSessionHasErrors('sheet');

        $this->actingAs($this->user('System Administrator', Tenant::create(['name' => 'Other Bank', 'status' => 'active'])));
        $describe([], $again)->assertNotFound();
    }

    public function test_a_kept_snapshot_gets_its_auditor_from_a_note_beside_it(): void
    {
        $this->import([$this->row('ZZ1')], ['Sent to auditor' => [$this->row('ZZ1')]]);
        $snapshot = RacmSnapshot::sole();
        $note = fn (array $with = []) => $this->post(route('racm.snapshots.note', $snapshot), ['auditor' => 'Audit LLP', 'sent_on' => '2026-10-01', ...$with]);

        $this->actingAs($this->user('Executive Viewer'));
        $note()->assertForbidden();
        $this->actingAs($this->officer);
        $note(['auditor' => '', 'sent_on' => ''])->assertSessionHasErrors('auditor');
        $note(['sent_on' => now()->addDay()->toDateString()])->assertSessionHasErrors('sent_on');
        $note()->assertSessionHasNoErrors();
        $note(['auditor' => 'Corrected LLP', 'note' => 'Name corrected'])->assertSessionHasNoErrors();

        $snapshot->refresh();
        $this->assertSame([null, null], [$snapshot->auditor, $snapshot->sent_on]);
        $this->assertSame(['Corrected LLP', '2026-10-01', true], array_slice(array_values($snapshot->delivery()), 0, 3));
        $this->assertSame(2, AuditTrail::where('action', 'racm-snapshot-noted')->where('entity_id', $snapshot->id)->count());

        $refused = 0;
        foreach ([fn () => $snapshot->annotations()->first()->update(['auditor' => 'X']), fn () => $snapshot->annotations()->first()->delete()] as $attempt) {
            try {
                $attempt();
            } catch (\LogicException) {
                $refused++;
            }
        }
        $this->assertSame(2, $refused);

        $this->get(route('racm.snapshots.index'))->assertInertia(fn ($page) => $page
            ->where('snapshots.data.0.auditor', 'Corrected LLP')->where('snapshots.data.0.recorded_later', true));
        $this->get(route('racm.snapshots.show', $snapshot))->assertInertia(fn ($page) => $page->count('annotations', 2));
        $sheet = app(RacmExportService::class)->buildSnapshot($snapshot->fresh(), $this->tenant)->getActiveSheet();
        $this->assertStringContainsString('to Corrected LLP (recorded', $sheet->getCell('E4')->getValue());

        $this->actingAs($this->user('Control Officer', Tenant::create(['name' => 'Other Bank', 'status' => 'active'])));
        $note()->assertNotFound();
    }

    public function test_a_discarded_import_keeps_no_tab_and_comments_are_never_kept(): void
    {
        $path = $this->workbook([$this->row('ZZ1')], ['Sent to auditor' => [$this->row('ZZ1')]]);
        $import = $this->dryRun($path);

        $this->assertArrayNotHasKey('comments', RacmImportTabRow::first()->getAttributes());
        app(RacmImportService::class)->discard($import);
        $this->assertSame([0, 0], [RacmImportTabRow::count(), RacmSnapshot::count()]);
    }

    public function test_a_tab_compares_with_the_matrix_without_mixing_statements_and_ratings(): void
    {
        $this->import([$this->row('ZZ1', ['Control Method' => 'Automated & Manual', 'Control Type' => 'Preventative', 'Control Operating Effectiveness' => 'Effective'])], [
            'Sent to auditor' => [
                $this->row('ZZ1', ['Control Method' => 'Automated & Manual', 'Control Type' => 'Preventative', 'Control Operating Effectiveness' => 'Ineffective']),
                $this->row('ZZ9'),
            ],
        ]);
        $snapshot = RacmSnapshot::first();
        $result = app(RacmSnapshotComparer::class)->withLive($snapshot);

        $this->assertSame([0, 1, 1, false], [count($result['changed']), count($result['removed']), $result['unchanged'], $result['ratings_compared']]);

        $this->import([$this->row('ZZ1')], ['Sent to auditor again' => [$this->row('ZZ1', ['Control Operating Effectiveness' => 'Effective', 'Accuracy' => 'x'])]]);
        $result = app(RacmSnapshotComparer::class)->between($snapshot, RacmSnapshot::latest('id')->first());

        $this->assertTrue($result['ratings_compared']);
        $this->assertEqualsCanonicalizing(['accuracy', 'method', 'operating'], array_column($result['changed'][0]['fields'], 'field'));
    }

    public function test_a_process_number_used_twice_in_a_tab_keeps_both_rows(): void
    {
        $this->import([$this->row('ZZ1')], ['Sent to auditor' => [$this->row('ZZ1'), $this->row('ZZ1', ['Control Description' => 'Second'])]]);

        $result = app(RacmSnapshotComparer::class)->withLive(RacmSnapshot::first());
        $this->assertSame([2, 1, 1], [RacmSnapshot::first()->lines_count, $result['unchanged'], count($result['removed'])]);
    }

    public function test_a_snapshot_exports_in_the_clients_layout_and_reads_back(): void
    {
        $this->import([$this->row('ZZ1', ['Risk Name' => '=1+1'])], ['Sent to auditor' => [$this->row('ZZ1', ['Risk Name' => '=1+1'])]]);
        $snapshot = RacmSnapshot::first();

        $path = $this->save(app(RacmExportService::class)->buildSnapshot($snapshot, $this->tenant));
        $read = app(RacmWorkbookReader::class)->read($path)['master'];

        $this->assertCount(1, $read);
        $this->assertSame('=1+1', $read[0]['fields']['risk_name']);
        $this->assertEquals($snapshot->lines()->first()->fields, $read[0]['fields']);
        $this->get(route('racm.snapshots.export', $snapshot))->assertOk()->assertDownload();
        $this->assertTrue(AuditTrail::where('action', 'racm-snapshot-exported')->exists());
    }

    // ── Exceptions ───────────────────────────────────────────────────

    public function test_an_import_raises_nothing_by_itself(): void
    {
        $this->import([$this->row('ZZ1', ['Control Operating Effectiveness' => 'Ineffective', 'Control Design Gap' => 'Inadequate'])]);

        $this->assertSame(0, ControlException::count());
    }

    public function test_a_client_stated_failure_is_raised_as_stated_and_rates_nothing(): void
    {
        $this->import([$this->row('ZZ1', ['Control Operating Effectiveness' => 'Ineffective'])]);
        $line = RacmLine::first();
        $before = $line->control->only(['design_effectiveness', 'operating_effectiveness', 'overall_rating', 'status']);

        $this->assertSame(['stated-operating'], array_column($this->failures($line), 'key'));
        $this->raise($line, 'stated-operating')->assertSessionHasNoErrors();

        $exception = ControlException::sole();
        $this->assertSame(['RACM', 'High', $line->control_id, $line->risk_id, $this->officer->id], [
            $exception->source_type, $exception->severity, $exception->control_id, $exception->risk_id, $exception->raised_by,
        ]);
        $this->assertStringStartsWith('Client-stated: ', $exception->title);
        $this->assertStringContainsString('Not tested here', $exception->description);
        $this->assertSame($before, $line->control->fresh()->only(array_keys($before)));
        $this->assertSame($exception->id, $this->failures($line)[0]['exception']['id']);
    }

    public function test_the_same_statement_is_raised_once_however_often_it_is_imported(): void
    {
        $rows = [$this->row('ZZ1', ['Control Operating Effectiveness' => 'Ineffective'])];
        $this->import($rows);
        $this->raise(RacmLine::first(), 'stated-operating');
        $this->raise(RacmLine::first(), 'stated-operating')->assertSessionHas('warning');
        $this->import([...$rows, $this->row('ZZ2')]);
        $this->raise(RacmLine::first(), 'stated-operating')->assertSessionHas('warning');
        $this->assertSame(1, ControlException::count());

        // Withdrawn, then failing again: something new to look at.
        $this->import([$this->row('ZZ1', ['Control Operating Effectiveness' => 'Effective'])]);
        $this->assertSame([], $this->failures(RacmLine::first()));
        $this->raise(RacmLine::first(), 'stated-operating')->assertSessionHasErrors('failure');
        $this->import($rows);
        $this->raise(RacmLine::first(), 'stated-operating')->assertSessionHas('success');
        $this->assertSame(2, ControlException::count());
    }

    public function test_our_own_rating_is_raised_once_across_rows_and_again_when_rated_again(): void
    {
        $control = $this->control(['operating_effectiveness' => 'Partially Effective', 'last_assessed_at' => now()->subMonth()]);
        $one = $this->line($control, 'Cash');
        $two = $this->line($control, 'Loans');

        $this->raise($one, 'own-operating', ['severity' => 'Medium'])->assertSessionHas('success');
        $this->raise($two, 'own-operating')->assertSessionHas('warning');
        $this->assertStringContainsString('Assessed here', ControlException::sole()->description);
        $this->assertStringNotContainsString('Client-stated', ControlException::sole()->title);

        $control->update(['operating_effectiveness' => 'Ineffective', 'last_assessed_at' => now()]);
        $this->raise($two, 'own-operating')->assertSessionHas('success');
        $this->assertSame(2, ControlException::count());
    }

    public function test_the_later_of_test_and_assessment_is_our_rating(): void
    {
        $control = $this->control(['operating_effectiveness' => 'Effective', 'last_assessed_at' => now()->subMonth()]);
        $line = $this->line($control);
        $test = TestInstance::create([
            'control_id' => $control->id, 'reference' => 'TST-1', 'period_label' => 'Q1', 'period_start' => now()->subMonths(3),
            'period_end' => now(), 'due_date' => now(), 'status' => 'Reviewed',
        ]);
        $rating = EffectivenessRating::create([
            'test_instance_id' => $test->id, 'control_id' => $control->id, 'period_label' => 'Q1', 'design_effectiveness' => 'Effective',
            'operating_effectiveness' => 'Ineffective', 'overall_rating' => 'Ineffective', 'status' => 'Pending Approval', 'rated_by' => $this->officer->id,
        ]);
        $this->assertSame([], $this->failures($line));

        $rating->update(['status' => 'Published', 'approved_at' => now()]);
        $this->assertSame(['tested'], array_column($this->failures($line), 'kind'));
        $this->assertCount(1, app(RacmMatrixService::class)->query(['gap' => 'rated_failing'])->get());

        $control->update(['operating_effectiveness' => 'Effective', 'last_assessed_at' => now()->addMinute()]);
        $this->assertSame([], $this->failures($line));
    }

    public function test_a_disputed_result_is_not_a_failure(): void
    {
        $import = $this->import([$this->row('ZZ1', ['Control Operating Effectiveness' => 'Review Ongoing'])]);
        $row = $import->rows()->first();
        $row->forceFill(['parsed' => [...$row->parsed, 'operating' => null, 'operating_note' => '"Ineffective" in A; "Effective" in B']])->save();

        $this->assertSame([], $this->failures(RacmLine::first()));
        $this->assertCount(0, app(RacmMatrixService::class)->query(['gap' => 'stated_failing'])->get());
    }

    public function test_only_the_second_line_raises_and_only_in_its_own_tenant(): void
    {
        $line = $this->line(['operating_effectiveness' => 'Ineffective']);

        foreach (['Executive Viewer', 'System Administrator', 'Control Owner'] as $role) {
            $this->actingAs($this->user($role));
            $this->raise($line, 'own-operating')->assertForbidden();
        }

        $this->actingAs($this->user('Control Officer', Tenant::create(['name' => 'Other Bank', 'status' => 'active'])));
        $this->raise($line, 'own-operating')->assertNotFound();

        $this->actingAs($this->officer);
        $this->raise($line, 'own-design')->assertSessionHasErrors('failure');
        $this->raise($line, 'own-operating', ['description' => ''])->assertSessionHasErrors('description');
        $this->assertSame(0, ControlException::count());

        $owner = $this->user('Control Owner');
        $this->raise($line, 'own-operating', ['owner_id' => $owner->id])->assertSessionHas('success');
        Notification::assertSentTo($owner, ExceptionRaisedNotification::class);
    }

    public function test_the_matrix_shows_failures_and_filters_on_them(): void
    {
        $this->import([$this->row('ZZ1', ['Control Design Gap' => 'Inadequate']), $this->row('ZZ2')]);

        $this->get(route('racm.index', ['gap' => 'stated_failing']))->assertOk()->assertInertia(fn ($page) => $page
            ->count('lines.data', 1)
            ->where('lines.data.0.process_ref', 'ZZ1')
            ->where('lines.data.0.failures.0.kind', 'stated')
            ->missing('lines.data.0.failures.0.external_ref')
            ->where('can.raise', true));
    }

    // ── Test planning ────────────────────────────────────────────────

    private function plan(array $ids, string $frequency = 'Quarterly')
    {
        return $this->post(route('icfr.test-plan.store'), ['control_ids' => $ids, 'test_frequency' => $frequency]);
    }

    public function test_the_plan_shows_what_stops_a_control_being_tested(): void
    {
        $bare = $this->line(['status' => 'Draft', 'test_frequency' => null])->control;
        $ready = $this->line(['owner_id' => $this->officer->id])->control;
        TestScript::create(['control_id' => $ready->id, 'version_no' => 1, 'title' => 'Script', 'status' => 'Active', 'created_by' => $this->officer->id]);
        $this->control(['is_icfr' => false]);
        $this->control(['status' => 'Retired']);

        $rows = app(IcfrTestPlanService::class)->rows()->keyBy('id');

        $this->assertEqualsCanonicalizing([$bare->id, $ready->id], $rows->keys()->all());
        $this->assertSame(['no_frequency', 'no_script', 'not_recent', 'not_active', 'no_owner'], $rows[$bare->id]['gaps']);
        $this->assertSame(['not_recent'], $rows[$ready->id]['gaps']);

        $this->get(route('icfr.test-plan.index', ['gap' => 'no_frequency']))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Racm/TestPlan')->count('rows.data', 1)->where('counts.not_recent', 2)->where('counts.total', 2));
    }

    public function test_a_recent_test_is_this_period_or_the_last_and_must_be_reviewed(): void
    {
        $control = $this->line()->control;
        $this->travelTo('2026-11-15');
        $test = TestInstance::create([
            'control_id' => $control->id, 'reference' => 'TST-1', 'period_label' => 'Q3 2026', 'period_start' => '2026-07-01',
            'period_end' => '2026-09-30', 'due_date' => '2026-10-05', 'status' => 'Submitted',
        ]);
        $recent = fn () => ! in_array('not_recent', app(IcfrTestPlanService::class)->rows()->first()['gaps'], true);

        $this->assertFalse($recent());
        $test->update(['status' => 'Reviewed']);
        $this->assertTrue($recent());
        $this->travelTo('2027-02-15');
        $this->assertFalse($recent());
    }

    public function test_planning_sets_the_frequency_the_existing_scheduler_follows_and_writes_no_test(): void
    {
        $drafts = [$this->line(['status' => 'Draft', 'test_frequency' => null])->control, $this->line(['status' => 'Draft', 'test_frequency' => null])->control];

        $this->plan([$drafts[0]->id, $drafts[1]->id])->assertSessionHasNoErrors();

        $this->assertSame(['Quarterly', 2, 'Draft'], array_values($drafts[0]->fresh()->only(['test_frequency', 'current_version', 'status'])));
        $this->assertSame(0, TestInstance::count());
        $this->assertSame(0, app(TestingService::class)->generateScheduledInstances());
        Notification::assertNothingSent();

        $drafts[0]->fresh()->update(['status' => 'Active']);
        $this->assertSame(1, app(TestingService::class)->generateScheduledInstances());
        $this->assertSame('Scheduled', TestInstance::sole()->status);
    }

    public function test_an_active_control_is_planned_alone_and_goes_back_for_approval(): void
    {
        $active = $this->line()->control;
        $draft = $this->line(['status' => 'Draft', 'test_frequency' => null])->control;

        $this->plan([$active->id, $draft->id], 'Annual')->assertSessionHasErrors('control_ids');
        $this->assertNull($draft->fresh()->test_frequency);

        $this->plan([$active->id], 'Quarterly')->assertSessionHasNoErrors();
        $this->assertSame(['Active', 1], [$active->fresh()->status, $active->fresh()->current_version ?? 1]);
        $this->plan([$active->id], 'Annual')->assertSessionHasNoErrors();
        $this->assertSame('Pending Approval', $active->fresh()->status);
    }

    public function test_planning_is_refused_without_permission_or_for_anything_out_of_reach(): void
    {
        $control = $this->line(['status' => 'Draft', 'test_frequency' => null])->control;
        $checklist = $this->line(['status' => 'Draft', 'is_control_function' => true])->control;

        $this->plan([$control->id], 'Event-driven')->assertSessionHasErrors('test_frequency');
        $this->plan([$checklist->id], 'Annual')->assertSessionHasErrors('control_ids');
        $this->plan([$this->control(['is_icfr' => false])->id])->assertSessionHasErrors('control_ids');

        $this->actingAs($this->user('Executive Viewer'))->get(route('icfr.test-plan.index'))->assertOk();
        $this->plan([$control->id])->assertForbidden();

        $this->actingAs($this->user('Control Officer', Tenant::create(['name' => 'Other Bank', 'status' => 'active'])));
        $this->plan([$control->id])->assertSessionHasErrors('control_ids');
        $this->assertNull($control->fresh()->test_frequency);
    }

    // ── ICFR scope and the FRC report ────────────────────────────────

    public function test_significance_is_the_heads_to_decide_with_a_reason_and_is_recorded(): void
    {
        $this->line();
        $item = FinancialStatementItem::first();

        foreach ([$this->officer, $this->admin, $this->user('Executive Viewer')] as $user) {
            $this->actingAs($user)->put(route('icfr.scope.update', $item), ['is_significant' => true, 'materiality_basis' => 'Large'])->assertForbidden();
        }

        $this->actingAs($this->head);
        $this->put(route('icfr.scope.update', $item), ['is_significant' => true, 'materiality_basis' => ' '])->assertSessionHasErrors('materiality_basis');
        $this->put(route('icfr.scope.update', $item), ['is_significant' => true, 'materiality_basis' => 'Above materiality'])->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertSame([true, 'Above materiality', $this->head->id], [$item->is_significant, $item->materiality_basis, $item->significance_set_by]);
        $this->assertNotNull($item->significance_set_at);
        $this->assertTrue(AuditTrail::where('action', 'icfr-significance-decided')->where('entity_id', $item->id)->exists());
        $this->get(route('icfr.scope.index'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Racm/Scope')->where('accounts.0.decided_by', $this->head->name)->where('summary.significant', 1));

        $this->actingAs($this->user('Control Function Head', Tenant::create(['name' => 'Other Bank', 'status' => 'active'])));
        $this->put(route('icfr.scope.update', $item), ['is_significant' => false, 'materiality_basis' => 'No'])->assertNotFound();
    }

    public function test_without_a_matrix_the_report_still_asks_the_officer(): void
    {
        $control = $this->control(['is_icfr' => false]);
        $this->exception($control);
        $report = $this->report();

        $this->assertSame(['input', []], [$report['fields']['significant_accounts']['source'], $report['fields']['significant_accounts']['value']]);
        $this->assertSame(1, $report['fields']['key_control_population']['value']);
        $this->assertSame('Unassigned process', $report['fields']['deficiency_rows']['value'][0][1]);
        $this->assertFalse($report['fields']->has('significance_decisions'));
        $this->assertFalse($report['errors']->has('significance_undecided'));

        $pack = app(SubmissionPackService::class)->update($report['pack'], $this->officer, ['significant_accounts' => [['Typed', 'Basis', 'All', 'Close']]]);
        $this->assertSame('Typed', collect($pack->content['sections'])->flatMap(fn ($s) => $s['fields'])->keyBy('key')['significant_accounts']['value'][0][0]);
    }

    public function test_with_the_matrix_switched_off_the_report_asks_again(): void
    {
        $this->line();
        FeatureFlag::where('key', 'racm')->update(['is_enabled' => false]);
        app(FeatureService::class)->flush();

        $this->assertSame('input', $this->report()['fields']['significant_accounts']['source']);
    }

    public function test_the_report_takes_its_scope_from_the_matrix(): void
    {
        $this->line(['operating_effectiveness' => 'Effective'], 'Cash', ['accuracy', 'completeness'], ['process_name' => 'Cash counts']);
        $this->line(['status' => 'Draft'], 'Cash', ['classification'], ['process_name' => 'Cash counts']);
        $this->line(['is_key_control' => false], 'Cash', [], ['process_name' => 'Vault']);
        $this->line([], 'Petty', ['accuracy'], ['process_name' => 'Petty']);
        $this->control(['is_icfr' => false]);
        $this->decide('Cash', true);
        $this->decide('Petty', false);

        ['fields' => $fields, 'errors' => $errors] = $this->report();

        $this->assertSame('system', $fields['significant_accounts']['source']);
        $this->assertSame([['Cash', 'Basis for Cash', 'Completeness, Accuracy, Classification', 'Cash counts, Vault']], $fields['significant_accounts']['value']);
        $this->assertSame([['Cash counts', 'Head, Treasury', 1], ['Vault', 'Head, Treasury', 0]], $fields['in_scope_processes']['value']);
        $this->assertSame([1, 1], [$fields['key_control_population']['value'], $fields['key_controls_not_active']['value']]);
        $this->assertSame([1, 0], [$fields['tested_effective']['value'], $fields['tested_untested']['value']]);
        $this->assertSame(['Cash', 'Significant', 'Basis for Cash', $this->head->name], array_slice($fields['significance_decisions']['value'][0], 0, 4));
        $this->assertFalse($errors->has('significance_undecided'));
        $this->assertFalse($errors['key_controls_not_active']['blocking']);
    }

    public function test_an_undecided_account_blocks_the_report_and_counts_as_unanswered(): void
    {
        $this->line([], 'Cash');
        $before = $this->report();

        $this->assertNull($before['fields']['significant_accounts']['value']);
        $this->assertTrue($before['errors']['significance_undecided']['blocking']);

        $this->decide('Cash', false);
        $this->assertTrue($this->report()['errors']['no_significant_accounts']['blocking']);
        $this->decide('Cash', true);
        $after = $this->report();
        $this->assertFalse($after['errors']->has('significance_undecided'));
        $this->assertGreaterThan($before['pack']->completeness_score, $after['pack']->completeness_score);
    }

    public function test_deficiencies_are_grouped_by_account_and_counted_once(): void
    {
        $shared = $this->control();
        $this->line($shared, 'Cash');
        $this->line($shared, 'Loans');
        $cash = $this->line([], 'Cash')->control;
        $this->decide('Cash', true);
        $this->decide('Loans', true);
        $this->exception($shared);
        $this->exception($cash);

        ['fields' => $fields, 'meta' => $meta, 'pack' => $pack] = $this->report();

        $this->assertCount(2, $fields['deficiency_rows']['value']);
        $this->assertSame(2, $meta['deficiency_counts'][DeficiencyAggregator::MATERIAL_WEAKNESS]);
        // Two on Cash meet the threshold; one on Loans does not.
        $this->assertSame(['Cash'], array_column($meta['escalations'], 'area'));

        $key = 'aggregation_review_account_'.FinancialStatementItem::where('name', 'Cash')->value('id');
        $this->assertTrue($fields->has($key));
        $pack = app(SubmissionPackService::class)->update($pack, $this->officer, [$key => 'Reviewed: Cash only']);
        $this->assertNotContains('aggregation_review_outstanding', array_column($pack->validation_errors, 'code'));

        // A second account failing must not inherit the first one's review.
        $loans = $this->line([], 'Loans')->control;
        $this->exception($loans);
        $pack = app(SubmissionPackService::class)->regenerate($pack, $this->officer);
        $fields = collect($pack->content['sections'])->flatMap(fn ($s) => $s['fields'])->keyBy('key');
        $this->assertSame('Reviewed: Cash only', $fields[$key]['value']);
        $this->assertNull($fields['aggregation_review_account_'.FinancialStatementItem::where('name', 'Loans')->value('id')]['value']);
        $this->assertContains('aggregation_review_outstanding', array_column($pack->validation_errors, 'code'));
    }

    public function test_failures_outside_the_scope_are_listed_and_not_counted(): void
    {
        $this->line([], 'Cash');
        $this->decide('Cash', true);
        $this->decide('Petty', false);
        $this->exception($this->line([], 'Petty')->control, 'Critical');
        $this->exception($this->control(['is_icfr' => false]), 'Critical');
        $this->exception($this->control(), 'Low');
        $this->exception($this->line([], null)->control, 'Low');

        ['fields' => $fields, 'errors' => $errors, 'meta' => $meta] = $this->report();

        $this->assertSame(0, $meta['deficiency_counts'][DeficiencyAggregator::MATERIAL_WEAKNESS]);
        $this->assertCount(2, $fields['deficiencies_outside_scope']['value']);
        $this->assertEqualsCanonicalizing(
            ['ICFR controls not on the matrix', 'Matrix rows with no account'], array_column($fields['deficiency_rows']['value'], 1),
        );
        $this->assertFalse($errors['deficiencies_outside_scope']['blocking']);
        $this->assertFalse($errors['rows_without_account']['blocking']);
    }

    public function test_the_report_marks_a_client_stated_failure_and_never_counts_it_as_tested(): void
    {
        $this->import([$this->row('ZZ1', ['Control Operating Effectiveness' => 'Ineffective'])]);
        $this->actingAs($this->officer);
        $this->raise(RacmLine::first(), 'stated-operating');
        RacmLine::first()->control->update(['status' => 'Active', 'test_frequency' => 'Annual']);
        $this->decide('Cash', true);

        ['fields' => $fields] = $this->report();

        $this->assertSame('Stated by the client, not tested here', $fields['deficiency_rows']['value'][0][4]);
        $this->assertSame([0, 1], [$fields['tested_ineffective']['value'], $fields['tested_untested']['value']]);
    }

    public function test_a_failing_rating_with_no_exception_is_still_a_deficiency(): void
    {
        $this->line(['design_effectiveness' => 'Inadequate'], 'Cash');
        $this->decide('Cash', true);

        $rows = $this->report()['fields']['deficiency_rows']['value'];
        $this->assertCount(1, $rows);
        $this->assertSame('Cash', $rows[0][1]);
        $this->assertStringContainsString('design rated inadequate', $rows[0][2]);
    }

    public function test_another_tenants_matrix_does_not_scope_this_report(): void
    {
        $this->line([], 'Cash');
        $other = $this->user('Control Officer', Tenant::create(['name' => 'Other Bank', 'status' => 'active']));
        $this->actingAs($other);

        $this->assertSame('input', $this->report($other)['fields']['significant_accounts']['source']);
    }
}
