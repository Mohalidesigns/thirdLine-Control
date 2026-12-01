<?php

namespace Tests\Feature;

use App\Models\Control;
use App\Models\Entity;
use App\Models\FeatureFlag;
use App\Models\FinancialStatementItem;
use App\Models\FrequencyAlias;
use App\Models\ItApplication;
use App\Models\RacmImport;
use App\Models\RacmImportRow;
use App\Models\RacmLine;
use App\Models\Risk;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ControlService;
use App\Services\FeatureService;
use App\Services\FrequencyResolver;
use App\Services\RacmImportService;
use App\Services\RacmWorkbookReader;
use Database\Seeders\ControlFrequencySeeder;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * CR-05 phase 2. Every workbook here is invented and built by the test; the
 * client's own file never enters the repository.
 */
class RacmImportTest extends TestCase
{
    use RefreshDatabase;

    private const MASTER = [
        'FSLI', 'Process Number', 'Process Name', 'Process/Control Owner', 'Risk Name', 'Risk Description',
        'Control Objective', 'Completeness', 'Accuracy', 'Classification', 'Existence & Occurrence',
        'Rights and Obligations', 'Valuation or Allocation', 'Presentation & Disclosure', 'Control #',
        'Control Description', 'Control Frequency', 'Control Significance', 'Control Type', 'Control Method',
        'IT Dependencies (names of application)', 'Fraud Control?', 'Key Spreadsheet?', 'Control Design Gap',
        'Control Operating Effectiveness',
    ];

    private Tenant $tenant;

    private User $admin;

    private Entity $bank;

    private Entity $holdco;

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
        $this->admin = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin->assignRole('System Administrator');
        $this->bank = $this->entity($this->tenant, 'Test Bank Plc');
        $this->holdco = $this->entity($this->tenant, 'Test Holdings Plc', 'holding');

        $this->actingAs($this->admin);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));

        parent::tearDown();
    }

    private function entity(Tenant $tenant, string $name, string $type = 'bank'): Entity
    {
        return Entity::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id, 'reference' => 'ENT-'.uniqid(), 'legal_name' => $name,
            'entity_type' => $type, 'jurisdiction' => 'NG', 'status' => 'active',
        ]);
    }

    /** @return array<string, string|null> a complete row, by master heading */
    private function row(string $process, string $control, array $with = []): array
    {
        return [...array_combine(self::MASTER, [
            'Cash', $process, 'Cash counts', 'Head, Treasury', "Risk of {$process}", "Something goes wrong in {$process}",
            "To prevent {$process}", 'X', null, 'x', null, null, null, "X\n", $control, "What {$control} does",
            'Monthly', 'Key', 'Preventive', 'Manual', 'CoreApp', 'No', 'N/A', 'Adequate', 'Review Ongoing',
        ]), ...$with];
    }

    /**
     * @param  array<int, array<string, string|null>>  $master
     * @param  array<int, array<string, string|null>>|null  $other  null = the master's own rows
     */
    private function workbook(array $master, ?array $other = null, ?callable $adjust = null): string
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Consolidated - Sent');
        $this->fill($book->getActiveSheet(), array_values(array_diff(self::MASTER, [
            'FSLI', 'Completeness', 'Accuracy', 'Classification', 'Existence & Occurrence',
            'Rights and Obligations', 'Valuation or Allocation', 'Presentation & Disclosure',
        ])), array_map(fn ($r) => [...$r, 'Control Description' => null], $other ?? $master));

        $sheet = $book->createSheet()->setTitle('Consolidated');
        $sheet->setCellValue('A2', 'Company')->setCellValue('E2', 'Test Bank & Holdco');
        $this->fill($sheet, self::MASTER, $master);
        $sheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        if ($adjust) {
            $adjust($book);
        }

        $path = tempnam(sys_get_temp_dir(), 'racm').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $this->files[] = $path;
    }

    private function fill(Worksheet $sheet, array $headings, array $rows): void
    {
        foreach ([$headings, ...array_map(fn ($r) => array_map(fn ($h) => $r[$h] ?? null, $headings), $rows)] as $i => $values) {
            foreach ($values as $column => $value) {
                if ($value !== null) {
                    $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($column + 1).($i + 7), $value, 's');
                }
            }
        }
    }

    private function dryRun(string $path, array $options = []): RacmImport
    {
        return app(RacmImportService::class)->dryRun(
            app(RacmWorkbookReader::class)->read($path),
            ['source_name' => 'racm.xlsx', 'entity_ids' => [$this->bank->id, $this->holdco->id], ...$options],
            $this->admin,
        );
    }

    private function commit(RacmImport $import): RacmImport
    {
        return app(RacmImportService::class)->commit($import, $this->admin);
    }

    private function staged(RacmImport $import, string $process): RacmImportRow
    {
        return $import->rows()->where('process_ref', $process)->firstOrFail();
    }

    private function controlFor(string $process): Control
    {
        return RacmLine::where('process_ref', $process)->firstOrFail()->control;
    }

    // ── Reading ──────────────────────────────────────────────────────

    public function test_merged_cells_fill_only_inside_their_merge(): void
    {
        $path = $this->workbook([
            $this->row('AAA1.1', 'AAA_CTR1.1', ['Control Description' => 'Shared words']),
            $this->row('AAA1.2', 'AAA_CTR1.2', ['Control Description' => null]),
            $this->row('AAA1.3', 'AAA_CTR1.3', ['Control Description' => null, 'Process/Control Owner' => null]),
        ], adjust: fn (Spreadsheet $book) => $book->getSheetByName('Consolidated')->mergeCells('P8:P9'));

        $import = $this->dryRun($path);

        $this->assertSame('Shared words', $this->staged($import, 'AAA1.2')->parsed['description']);
        $this->assertNull($this->staged($import, 'AAA1.3')->parsed['description']);
        $this->assertNull($this->staged($import, 'AAA1.3')->parsed['owner']);
        $this->assertSame(['owner', 'description'], $this->staged($import, 'AAA1.3')->missing);
    }

    public function test_hidden_rows_and_moved_columns_are_read(): void
    {
        $path = $this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1'), $this->row('AAA1.2', 'AAA_CTR1.2')], adjust: function (Spreadsheet $book) {
            $sheet = $book->getSheetByName('Consolidated');
            $sheet->getRowDimension(9)->setVisible(false);
            $sheet->insertNewColumnBefore('C');
        });

        $import = $this->dryRun($path);

        $this->assertSame(2, $import->rows_total);
        $this->assertSame(0, $import->rows_conflicting);
        $this->assertSame('Cash counts', $this->staged($import, 'AAA1.2')->parsed['process_name']);
        $this->assertSame('Test Bank & Holdco', $import->source_company);
    }

    public function test_a_file_that_is_not_the_matrix_is_refused(): void
    {
        $book = new Spreadsheet;
        $path = tempnam(sys_get_temp_dir(), 'racm').'.xlsx';
        (new Xlsx($book))->save($this->files[] = $path);

        $this->expectException(ValidationException::class);
        $this->dryRun($path);
    }

    // ── Cleaning ─────────────────────────────────────────────────────

    public function test_the_clients_spellings_are_understood(): void
    {
        $methods = ['Semi-Automated', 'Semi Automated', 'Semi - Automated', 'Semi-automated', 'Automated & Manual', ' Manual', 'Automated'];
        $rows = [];

        foreach ($methods as $i => $method) {
            $rows[] = $this->row("AAA1.{$i}", "AAA_CTR1.{$i}", [
                'Control Method' => $method,
                'IT Dependencies (names of application)' => $i === 0 ? "ALPHADESK\n" : "Alphadesk,\nCoreBank,\n",
                'Key Spreadsheet?' => 'no', 'Control Type' => 'Preventive ', 'Control Frequency' => 'Bi-Annually',
            ]);
        }

        $import = $this->commit($this->dryRun($this->workbook($rows)));

        $this->assertSame(
            ['Hybrid', 'Hybrid', 'Hybrid', 'Hybrid', 'Hybrid', 'Manual', 'Automated'],
            Control::orderBy('id')->pluck('nature')->all(),
        );
        $this->assertSame(['Alphadesk', 'CoreBank'], ItApplication::orderBy('name')->pluck('name')->all());
        $this->assertSame(['Semi-annual'], Control::distinct()->pluck('frequency')->all());
        $this->assertSame(['No'], Control::distinct()->pluck('key_spreadsheet')->all());
        $this->assertSame(7, $import->controls_added);
        // Both capitalisations of X, and a trailing line break, are ticks.
        $this->assertSame(['completeness', 'classification', 'presentation_disclosure'], RacmLine::first()->coveredAssertions());
    }

    public function test_na_is_no_application_and_a_blank_is_not_an_answer(): void
    {
        $import = $this->dryRun($this->workbook([
            $this->row('AAA1.1', 'AAA_CTR1.1', ['IT Dependencies (names of application)' => 'N/A']),
            $this->row('AAA1.2', 'AAA_CTR1.2', ['IT Dependencies (names of application)' => null, 'Fraud Control?' => null, 'Key Spreadsheet?' => null]),
            $this->row('AAA1.3', 'AAA_CTR1.3', ['IT Dependencies (names of application)' => "APPA\nAPPB"]),
        ]));

        $this->assertSame([], $this->staged($import, 'AAA1.1')->parsed['applications']);
        $this->assertSame([], $this->staged($import, 'AAA1.1')->missing);
        $this->assertSame(['applications', 'fraud', 'spreadsheet'], $this->staged($import, 'AAA1.2')->missing);
        $this->assertSame(['APPA APPB'], $this->staged($import, 'AAA1.3')->parsed['applications']);
        $this->assertStringContainsString('one application', implode(' ', $this->staged($import, 'AAA1.3')->warnings));

        $this->commit($import);
        $this->assertNull($this->controlFor('AAA1.2')->is_fraud_control);
        $this->assertNull($this->controlFor('AAA1.2')->key_spreadsheet);
        $this->assertFalse($this->controlFor('AAA1.1')->is_fraud_control);
    }

    // ── Blocking ─────────────────────────────────────────────────────

    public function test_anything_unrecognised_blocks_the_commit(): void
    {
        $import = $this->dryRun($this->workbook([
            $this->row('AAA1.1', 'AAA_CTR1.1', ['Control Frequency' => 'Whenever']),
            $this->row('AAA1.2', 'AAA_CTR1.2', ['Control Type' => 'Directive']),
            $this->row('AAA1.3', 'AAA_CTR1.3', ['Control Method' => 'Robotic']),
            $this->row('AAA1.4', 'AAA_CTR1.4', ['Control Significance' => 'Sort of']),
            $this->row('AAA1.5', 'AAA_CTR1.5', ['Control Frequency' => null]),
            $this->row('AAA1.6', 'AAA_CTR1.6', ['Risk Name' => null]),
            $this->row('AAA1.7', 'AAA_CTR1.7'),
            $this->row('aaa 1.7', 'AAA_CTR1.8'),
            $this->row('', 'AAA_CTR1.9'),
            $this->row('AAA1.8', 'AAA_CTR1.10'),
        ]));

        $this->assertSame(1, $import->rows_added);
        // The row with no process number is in both tabs and belongs to neither.
        $this->assertSame(10, $import->rows_blocked);

        try {
            $this->commit($import);
            $this->fail('A blocked import was committed.');
        } catch (ValidationException) {
            $this->assertSame(0, Control::count() + Risk::count() + RacmLine::count() + FinancialStatementItem::count());
            $this->assertSame('Dry Run', $import->fresh()->status);
        }
    }

    public function test_a_duplicate_in_the_second_tab_blocks_its_row(): void
    {
        $row = $this->row('AAA1.1', 'AAA_CTR1.1');
        $import = $this->dryRun($this->workbook([$row], [$row, $row]));

        $this->assertSame(1, $import->rows_blocked);
    }

    public function test_adding_the_missing_alias_unblocks_on_a_recheck(): void
    {
        $import = $this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1', ['Control Frequency' => 'Each month end'])]));
        $this->assertSame(1, $import->rows_blocked);

        FrequencyAlias::create([
            'tenant_id' => $this->tenant->id, 'raw' => 'Each month end', 'normalised' => 'each month end',
            'control_frequency_id' => app(FrequencyResolver::class)->byCode('monthly')->id,
        ]);

        $import = app(RacmImportService::class)->replan($import);
        $this->assertSame(0, $import->rows_blocked);

        $this->commit($import);
        $this->assertSame('Each month end', $this->controlFor('AAA1.1')->frequency_raw);
    }

    // ── Conflicts ────────────────────────────────────────────────────

    public function test_the_master_wins_and_a_disputed_result_is_not_tested(): void
    {
        $master = [
            $this->row('AAA1.1', 'AAA_CTR1.1', ['Control Operating Effectiveness' => 'Effective', 'Control Frequency' => 'Annually']),
            $this->row('AAA1.2', 'AAA_CTR1.2', ['Control Operating Effectiveness' => null]),
            $this->row('AAA1.3', 'AAA_CTR1.3', ['Control Operating Effectiveness' => 'See "AAA_CTR1.1"', 'Control Method' => 'Semi-Automated']),
        ];
        $other = [
            [...$master[0], 'Control Operating Effectiveness' => 'Review ongoing', 'Control Frequency' => 'Biennial'],
            [...$master[1], 'Control Operating Effectiveness' => 'Effective'],
            [...$master[2], 'Control Method' => 'Semi Automated', 'Process Name' => 'CASH  COUNTS '],
        ];

        $import = $this->dryRun($this->workbook($master, $other));
        $first = $this->staged($import, 'AAA1.1');

        // Blank against a value, spelling and casing are not conflicts.
        $this->assertSame(1, $import->rows_conflicting);
        $this->assertSame(['frequency', 'operating'], array_column($first->conflicts, 'field'));
        $this->assertSame(['master', 'not_tested'], array_column($first->conflicts, 'choice'));
        $this->assertSame(['default', 'default'], array_column($first->conflicts, 'by'));

        $this->commit($import);
        $control = $this->controlFor('AAA1.1');

        $this->assertSame('Annually', $control->frequency_raw);
        $this->assertSame('Not Tested', $control->operating_effectiveness);
        $this->assertStringContainsString('"Effective" in Consolidated; "Review ongoing" in Consolidated - Sent', $control->notes);
        $this->assertStringContainsString('"Effective"', $this->controlFor('AAA1.2')->notes);
        $this->assertStringContainsString('See "AAA_CTR1.1"', $this->controlFor('AAA1.3')->notes);
    }

    public function test_the_operators_choice_is_used_and_recorded(): void
    {
        $master = [$this->row('AAA1.1', 'AAA_CTR1.1', ['Process/Control Owner' => 'Head, Operations'])];
        $path = $this->workbook($master, [[...$master[0], 'Process/Control Owner' => 'Head, Market Risk']]);

        $import = $this->dryRun($path);
        $import = app(RacmImportService::class)->decide(
            $import, $this->staged($import, 'AAA1.1'), ['owner' => 'other'], null, $this->admin,
        );

        $recorded = $this->staged($import, 'AAA1.1')->choices['owner'];
        $this->assertSame(['other', 'operator', $this->admin->id], [$recorded['choice'], $recorded['by'], $recorded['user_id']]);

        $this->commit($import);
        $this->assertSame('Head, Market Risk', $this->controlFor('AAA1.1')->owner_role);

        // The same disagreement next time keeps the answer already given.
        $again = $this->dryRun($path);
        $this->assertSame(1, $again->rows_unchanged);
        $this->assertSame('carried', $this->staged($again, 'AAA1.1')->conflicts[0]['by']);

        $this->expectException(ValidationException::class);
        app(RacmImportService::class)->decide($again, $this->staged($again, 'AAA1.1'), ['owner' => 'not_tested'], null, $this->admin);
    }

    public function test_one_control_number_on_two_controls_never_joins_them(): void
    {
        // The second tab numbers these differently, as the client's does.
        $same = ['Control Description' => 'Securities are reviewed'];
        $master = [
            $this->row('QAA1.2', 'QAA_CTR1.2', $same),
            $this->row('QAA1.3', 'QAA_CTR1.3', $same),
            $this->row('QAA1.4', 'QAA_CTR1.4'),
        ];
        $other = [
            $master[0],
            [...$master[1], 'Control #' => 'QAA_CTR1.2'],
            [...$master[2], 'Control #' => 'QAA_CTR1.3'],
        ];
        $path = $this->workbook($master, $other);

        // Master: three numbers, three controls, two of them flagged.
        $import = $this->dryRun($path);
        $this->assertSame(3, $import->controls_total);
        $this->assertSame(2, $import->rows_conflicting);
        $this->assertStringContainsString('Same control description', implode(' ', $this->staged($import, 'QAA1.3')->warnings));

        // The second tab's numbering: one number and one wording, one control.
        $service = app(RacmImportService::class);
        $service->decide($import, $this->staged($import, 'QAA1.3'), ['control_number' => 'other'], null, $this->admin);
        $import = $service->decide($import->fresh(), $this->staged($import, 'QAA1.4'), ['control_number' => 'other'], null, $this->admin);
        $this->assertSame(2, $import->controls_total);

        $this->commit($import);
        $this->assertSame(2, Control::count());
        $this->assertSame(3, RacmLine::count());
        $this->assertSame($this->controlFor('QAA1.2')->id, $this->controlFor('QAA1.3')->id);
        $this->assertSame('QAA_CTR1.3', RacmLine::where('process_ref', 'QAA1.4')->value('control_number'));
        $this->assertNotSame($this->controlFor('QAA1.3')->id, $this->controlFor('QAA1.4')->id);

        // A shared number with different wording stays two controls.
        $apart = $this->dryRun($this->workbook([$this->row('ZZZ1.1', 'ZZZ_CTR1.1'), $this->row('ZZZ1.2', 'ZZZ_CTR1.1', ['Control Description' => 'Other'])]));
        $this->assertSame(2, $apart->controls_added);
    }

    public function test_identical_wording_under_different_numbers_is_flagged_not_merged(): void
    {
        $same = ['Control Description' => 'Deals are valued', 'Risk Name' => 'Wrong value', 'Risk Description' => 'Wrong value'];
        $import = $this->dryRun($this->workbook([
            $this->row('QAC1.1', 'QAC_CTR1.1', [...$same, 'FSLI' => 'Derivative liabilities']),
            $this->row('QAB1.1', 'QAB_CTR1.1', [...$same, 'FSLI' => 'Derivative assets ']),
            $this->row('QAB1.1b', 'QAB_CTR1.1b', [...$same, 'FSLI' => 'Derivative Assets', 'Control Description' => 'Another']),
            $this->row('QAE1.1', 'QAE_CTRL 1.1'),
            $this->row('QAD1.10', 'QAD_CTR1.9'),
        ]));

        $this->assertStringContainsString('QAB_CTR1.1', implode(' ', $this->staged($import, 'QAC1.1')->warnings));
        $this->assertSame(5, $import->controls_added);
        // One risk per account: the two asset rows share theirs.
        $this->assertSame(4, $import->risks_added);

        $this->commit($import);
        $this->assertSame(5, Control::count());
        $this->assertSame(4, Risk::count());
        $this->assertSame(3, FinancialStatementItem::count());
        $this->assertSame('QAD_CTR1.9', RacmLine::where('process_ref', 'QAD1.10')->value('control_number'));
    }

    // ── Commit ───────────────────────────────────────────────────────

    public function test_a_dry_run_writes_nothing_to_the_library(): void
    {
        $import = $this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')]));

        $this->assertSame(1, $import->rows_added);
        $this->assertSame(0, Control::count() + Risk::count() + RacmLine::count() + FinancialStatementItem::count() + ItApplication::count());
        $this->assertSame([['Cash', 1, 1, 0]], array_map(fn ($d) => [$d['fsli'], $d['rows'], $d['added'], $d['blocked']], $import->diff_report));
    }

    public function test_a_commit_creates_drafts_that_look_untested(): void
    {
        $this->commit($this->dryRun($this->workbook([
            $this->row('AAA1.1', 'AAA_CTR1.1', [
                'Control Operating Effectiveness' => 'Effective', 'Control Design Gap' => 'Inadequate', 'Control Frequency' => 'As needed, Quarterly',
            ]),
        ])));

        $line = RacmLine::where('process_ref', 'AAA1.1')->firstOrFail();
        $control = $line->control;

        $this->assertSame('Draft', $control->status);
        $this->assertSame('Not Assessed', $control->design_effectiveness);
        $this->assertSame('Not Tested', $control->operating_effectiveness);
        $this->assertNull($control->overall_rating);
        $this->assertNull($control->last_assessed_at);
        $this->assertNull($control->test_frequency);
        $this->assertSame(0, $control->assessments()->count());
        $this->assertStringContainsString('Client-stated, not tested here: design "Inadequate"; operating effectiveness "Effective"', $control->notes);

        $this->assertTrue($control->is_icfr);
        $this->assertTrue($control->is_key_control);
        $this->assertSame('Quarterly', $control->frequency);
        $this->assertSame('As needed, Quarterly', $control->frequency_raw);
        $this->assertSame('Consolidated!8', $control->source_ref);
        $this->assertSame(['Test Bank Plc', 'Test Holdings Plc'], $control->legalEntities()->orderBy('legal_name')->pluck('legal_name')->all());
        $this->assertSame(['Test Bank Plc', 'Test Holdings Plc'], $control->versions()->first()->payload['legal_entities']);

        $this->assertNull($line->risk->inherent_rating);
        $this->assertNull($line->risk->current_rating_band);
        $this->assertSame('Cash counts', $line->process_name);
        $this->assertSame('AAA_CTR1.1', $line->control_number);
        $this->assertTrue($line->risk->controls()->whereKey($control->id)->exists());
        Notification::assertNothingSent();

        // Still needs a test frequency before anybody can submit it.
        $this->expectException(ValidationException::class);
        app(ControlService::class)->submitForApproval($control);
    }

    public function test_rows_only_in_the_second_tab_come_in_incomplete(): void
    {
        $extra = $this->row('QAF1.4', 'QAF_CTR1.4', ['Control Objective' => null, 'Fraud Control?' => null, 'IT Dependencies (names of application)' => null]);
        $master = [$this->row('AAA1.1', 'AAA_CTR1.1')];
        $import = $this->dryRun($this->workbook($master, [...$master, $extra]));

        $this->assertSame(
            ['fsli', 'objective', 'assertions', 'description', 'applications', 'fraud'],
            $this->staged($import, 'QAF1.4')->missing,
        );
        $this->assertSame('No account given', $import->diff_report[1]['fsli']);

        $this->commit($import);
        $line = RacmLine::where('process_ref', 'QAF1.4')->firstOrFail();
        $this->assertNull($line->financial_statement_item_id);
        $this->assertSame([], $line->coveredAssertions());
        $this->assertNull($line->control->description);
        $this->assertSame('QAF_CTR1.4: Cash counts', $line->control->title);
    }

    public function test_comments_stay_out_unless_asked_for(): void
    {
        $path = $this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')], adjust: fn (Spreadsheet $book) => $book
            ->getSheetByName('Consolidated')->getComment('P8')->getText()
            ->createText("[Threaded comment]\n\nYour version of Excel allows this.\n\nComment:\n    @Someone, Named please check"));

        $without = $this->dryRun($path);
        $this->assertSame([], $this->staged($without, 'AAA1.1')->comments);
        $this->assertStringNotContainsString('Someone', json_encode($without->load('rows')->toArray()));

        $this->commit($this->dryRun($path, ['include_comments' => true]));
        $this->assertStringContainsString('Workbook comment (P8): @Someone, Named please check', $this->controlFor('AAA1.1')->notes);
        $this->assertStringNotContainsString('Threaded', $this->controlFor('AAA1.1')->notes);
    }

    public function test_auditor_batches_are_compared_and_never_imported(): void
    {
        $import = $this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')], adjust: function (Spreadsheet $book) {
            $this->fill($book->createSheet()->setTitle('Sent to auditors 3'), self::MASTER, [
                $this->row('AAA1.1', 'AAA_CTR1.1', ['Control Description' => 'An older wording']),
                $this->row('OLD1.1', 'OLD_CTR1.1'),
            ]);
        }));

        $this->assertSame(1, $import->rows_total);
        $this->assertSame(['description'], $this->staged($import, 'AAA1.1')->differences[0]['fields']);
        $this->assertSame(0, $import->rows_conflicting);
    }

    // ── Re-import ────────────────────────────────────────────────────

    public function test_the_same_workbook_again_changes_nothing(): void
    {
        $path = $this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1'), $this->row('AAA1.2', 'AAA_CTR1.2')]);
        $this->commit($this->dryRun($path, ['source_hash' => 'abc']));
        $before = [Control::max('updated_at'), Control::count(), Risk::count(), RacmLine::count()];

        $again = $this->dryRun($path, ['source_hash' => 'abc']);
        $this->assertSame(2, $again->rows_unchanged);
        $this->assertStringContainsString('RACM-0001', $again->warnings[0]['title']);

        $this->commit($again);
        $this->assertSame($before, [Control::max('updated_at'), Control::count(), Risk::count(), RacmLine::count()]);
        $this->assertSame(1, $this->controlFor('AAA1.1')->current_version);
    }

    public function test_an_untouched_draft_follows_the_workbook(): void
    {
        $this->commit($this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1'), $this->row('AAA1.2', 'AAA_CTR1.2')])));

        $import = $this->dryRun($this->workbook([
            $this->row('AAA1.1', 'AAA_CTR1.1', [
                'Control Frequency' => 'Daily', 'Control Objective' => 'A better aim', 'Risk Description' => 'A clearer risk',
                'Accuracy' => 'X', 'FSLI' => 'Investments', 'IT Dependencies (names of application)' => 'CoreApp, Ledger',
                'Fraud Control?' => null, 'Control Operating Effectiveness' => 'Effective',
            ]),
            $this->row('AAA1.3', 'AAA_CTR1.3'),
        ]));

        $row = $this->staged($import, 'AAA1.1');
        $this->assertSame('changed', $row->outcome);
        $this->assertEqualsCanonicalizing(
            ['objective', 'frequency', 'applications', 'risk_description', 'fsli', 'assertions', 'operating'],
            array_column($row->changes, 'field'),
        );
        $this->assertStringContainsString('not in this workbook', implode(' ', array_column($import->warnings, 'title')));

        $this->commit($import);
        $line = RacmLine::where('process_ref', 'AAA1.1')->firstOrFail();

        $this->assertSame('Daily', $line->control->frequency);
        $this->assertSame('AAA_CTR1.1: A better aim', $line->control->title);
        $this->assertSame(2, $line->control->current_version);
        $this->assertSame('Draft', $line->control->status);
        $this->assertSame('Not Tested', $line->control->operating_effectiveness);
        $this->assertFalse($line->control->is_fraud_control, 'A blank never erases an answer.');
        $this->assertSame(['CoreApp', 'Ledger'], $line->control->itApplications()->orderBy('name')->pluck('name')->all());
        $this->assertSame('A clearer risk', $line->risk->description);
        $this->assertSame('Investments', $line->financialStatementItem->name);
        $this->assertContains('accuracy', $line->coveredAssertions());
        // Left out of the new workbook, left alone here.
        $this->assertTrue(RacmLine::where('process_ref', 'AAA1.2')->exists());
        Notification::assertNothingSent();
    }

    public function test_an_approved_control_is_reported_and_not_overwritten(): void
    {
        $this->commit($this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')])));
        $control = $this->controlFor('AAA1.1');
        $control->forceFill(['status' => 'Active', 'test_frequency' => 'Quarterly', 'approved_at' => now()])->save();
        $head = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $head->assignRole('Control Function Head');

        $path = $this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1', ['Control Description' => 'Rewritten'])]);
        $import = $this->dryRun($path);

        $this->assertSame(['review', 'keep'], [$this->staged($import, 'AAA1.1')->outcome, $this->staged($import, 'AAA1.1')->action]);
        $this->commit($import);
        $this->assertSame('What AAA_CTR1.1 does', $control->fresh()->description);
        $this->assertSame('Active', $control->fresh()->status);

        // Nobody decided to keep ours, so it is still outstanding next time.
        $import = $this->dryRun($path);
        $this->assertSame('review', $this->staged($import, 'AAA1.1')->outcome);

        // Asked for: back through approval, and nobody is emailed.
        $import = app(RacmImportService::class)->decide($import, $this->staged($import, 'AAA1.1'), [], 'apply', $this->admin);
        $this->commit($import);
        $this->assertSame(['Rewritten', 'Pending Approval'], [$control->fresh()->description, $control->fresh()->status]);
        Notification::assertNothingSent();

        // In front of the checker now, so not even on request.
        $import = $this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1', ['Control Description' => 'Again'])]));
        $this->assertFalse($this->staged($import, 'AAA1.1')->can_apply);
        $this->expectException(ValidationException::class);
        app(RacmImportService::class)->decide($import, $this->staged($import, 'AAA1.1'), [], 'apply', $this->admin);
    }

    public function test_a_local_edit_is_never_taken_for_a_client_change(): void
    {
        $path = $this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')]);
        $this->commit($this->dryRun($path));
        app(ControlService::class)->amend($this->controlFor('AAA1.1'), ['description' => 'Ours'], $this->admin, 'Edited');

        // Workbook unchanged: ours stands.
        $import = $this->dryRun($path);
        $this->assertSame('unchanged', $this->staged($import, 'AAA1.1')->outcome);
        $this->assertStringContainsString('Control description', implode(' ', $this->staged($import, 'AAA1.1')->warnings));

        // Both changed: a person decides.
        $import = $this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1', ['Control Description' => 'Theirs'])]));
        $this->assertSame(['review', 'keep'], [$this->staged($import, 'AAA1.1')->outcome, $this->staged($import, 'AAA1.1')->action]);
        $this->commit($import);
        $this->assertSame('Ours', $this->controlFor('AAA1.1')->description);
    }

    public function test_an_assessed_risk_is_not_reworded_or_given_a_control(): void
    {
        $this->commit($this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')])));
        $risk = RacmLine::first()->risk;
        $risk->forceFill(['inherent_likelihood' => 4, 'inherent_impact' => 4, 'inherent_rating' => 16])->save();

        $import = $this->dryRun($this->workbook([
            $this->row('AAA1.1', 'AAA_CTR1.1'),
            $this->row('AAA1.2', 'AAA_CTR1.2', ['Risk Name' => 'Risk of AAA1.1', 'Risk Description' => 'Something goes wrong in AAA1.1']),
        ]));
        $this->assertSame(1, $import->risks_added);
        $this->commit($import);
        $this->assertSame(1, $risk->controls()->count());

        $import = $this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1', ['Risk Description' => 'Reworded'])]));
        $this->assertSame('review', $this->staged($import, 'AAA1.1')->outcome);
    }

    public function test_a_commit_refuses_a_stale_review(): void
    {
        $this->commit($this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')])));
        $import = $this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1', ['Control Description' => 'Theirs'])]));
        $this->controlFor('AAA1.1')->forceFill(['status' => 'Active'])->save();

        try {
            $this->commit($import);
            $this->fail('Committed against a library that had moved on.');
        } catch (ValidationException) {
            $this->assertSame('What AAA_CTR1.1 does', $this->controlFor('AAA1.1')->description);
            $this->assertSame('review', $this->staged($import->fresh(), 'AAA1.1')->outcome);
            $this->assertSame('Dry Run', $import->fresh()->status);
        }
    }

    public function test_an_import_is_committed_once(): void
    {
        $import = $this->commit($this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')])));

        $this->expectException(ValidationException::class);
        $this->commit($import);
    }

    // ── Tenancy, permissions, screen ─────────────────────────────────

    public function test_another_tenant_is_never_matched_or_reached(): void
    {
        $path = $this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')]);
        $ours = $this->commit($this->dryRun($path));

        $theirs = Tenant::create(['name' => 'Other Bank', 'status' => 'active']);
        $stranger = User::factory()->create(['tenant_id' => $theirs->id]);
        $stranger->assignRole('System Administrator');
        $this->actingAs($stranger);

        $entity = $this->entity($theirs, 'Other Bank Plc');
        $import = app(RacmImportService::class)->dryRun(
            app(RacmWorkbookReader::class)->read($path), ['entity_ids' => [$entity->id]], $stranger,
        );
        $this->assertSame(1, $import->rows_added);
        app(RacmImportService::class)->commit($import, $stranger);
        $this->assertSame(1, Control::count());
        $this->assertSame(2, Control::withoutGlobalScopes()->count());

        $this->get(route('racm.import.index', ['pending' => $ours->id]))->assertNotFound();
        $this->post(route('racm.import.commit', $ours->id))->assertNotFound();
        $this->delete(route('racm.import.discard', $ours->id))->assertNotFound();
        $row = $ours->rows()->first();
        $this->patch(route('racm.import.decide', [$import->id, $row->id]), ['action' => 'keep'])->assertNotFound();

        $this->post(route('racm.import.store'), [
            'file' => new UploadedFile($path, 'racm.xlsx', null, null, true), 'entity_ids' => [$this->bank->id],
        ])->assertSessionHasErrors('entity_ids');
    }

    public function test_importing_is_the_administrators_act_alone(): void
    {
        foreach (['Control Officer', 'Control Function Head', 'Executive Viewer'] as $role) {
            $user = User::factory()->create(['tenant_id' => $this->tenant->id]);
            $user->assignRole($role);
            $this->actingAs($user)->get(route('racm.import.index'))->assertForbidden();
            $this->actingAs($user)->post(route('racm.import.store'))->assertForbidden();
        }

        $this->actingAs($this->admin)->get(route('racm.import.index'))->assertOk();
        FeatureFlag::query()->where('key', 'racm')->update(['is_enabled' => false]);
        app(FeatureService::class)->flush();
        $this->actingAs($this->admin)->get(route('racm.import.index'))->assertNotFound();
    }

    public function test_upload_review_and_commit_through_the_screen(): void
    {
        $master = [$this->row('AAA1.1', 'AAA_CTR1.1', ['Process Name' => 'One'])];
        $path = $this->workbook($master, [[...$master[0], 'Process Name' => 'Two']]);
        $file = fn () => new UploadedFile($path, 'racm.xlsx', null, null, true);

        $this->post(route('racm.import.store'), ['file' => $file()])->assertSessionHasErrors('entity_ids');
        $this->post(route('racm.import.store'), ['file' => $file(), 'entity_ids' => [$this->bank->id]])->assertSessionHasNoErrors();

        $import = RacmImport::firstOrFail();
        $this->get(route('racm.import.index', ['pending' => $import->id]))->assertInertia(fn ($page) => $page
            ->component('Racm/Import')
            ->where('pending.rows_added', 1)
            ->where('pending.entities', ['Test Bank Plc'])
            ->where('pending.rows.0.conflicts.0.field', 'process_name')
            ->where('pending.is_committable', true));

        $this->patch(route('racm.import.decide', [$import->id, $import->rows()->first()->id]), ['choices' => ['process_name' => 'other']])
            ->assertSessionHasNoErrors();
        $this->post(route('racm.import.recheck', $import->id))->assertSessionHasNoErrors();
        $this->post(route('racm.import.commit', $import->id))->assertSessionHasNoErrors();

        $this->assertSame('Two', RacmLine::firstOrFail()->process_name);
        $this->assertSame('Committed', $import->fresh()->status);

        // A committed import cannot be discarded afterwards.
        $this->delete(route('racm.import.discard', $import->id))->assertSessionHasErrors('import');
        $this->assertSame('Committed', $import->fresh()->status);

        $this->post(route('racm.import.store'), ['file' => $file(), 'entity_ids' => [$this->bank->id]]);
        $second = RacmImport::latest('id')->firstOrFail();
        $this->delete(route('racm.import.discard', $second->id))->assertSessionHasNoErrors();
        $this->assertSame('Discarded', $second->fresh()->status);
    }

    // ── Accounts limited to some entities ────────────────────────────

    private function scope(RacmImport $import, string $account, array $entities): RacmImport
    {
        return app(RacmImportService::class)->scopeAccount($import, $account, array_map(fn ($e) => $e->id, $entities), $this->admin);
    }

    private function entitiesOf(string $process): array
    {
        return $this->controlFor($process)->legalEntities()->orderBy('legal_name')->pluck('legal_name')->all();
    }

    public function test_an_account_can_be_limited_to_some_entities(): void
    {
        $pension = $this->entity($this->tenant, 'Test Pensions Ltd', 'bank');
        $shared = ['Control Description' => 'One shared control'];
        $import = $this->dryRun($this->workbook([
            $this->row('AAA1.1', 'AAA_CTR1.1'),
            // Nothing is read into the name itself.
            $this->row('BBB1.1', 'BBB_CTR1.1', ['FSLI' => 'Other assets (Group and Bank)']),
            $this->row('BBB1.2', 'BBB_CTR1.2', ['FSLI' => 'Other Assets (Group and  Bank) ']),
            $this->row('CCC1.1', 'CCC_CTR1.1', ['FSLI' => 'Cash', ...$shared]),
            $this->row('CCC1.2', 'CCC_CTR1.1', ['FSLI' => 'Other assets (Group and Bank)', ...$shared]),
            $this->row('DDD1.1', 'DDD_CTR1.1', ['FSLI' => null]),
        ]), ['entity_ids' => [$this->bank->id, $this->holdco->id, $pension->id]]);

        $this->assertSame([], $import->account_entities);
        $import = $this->scope($import, 'OTHER ASSETS (Group and Bank)', [$this->holdco, $this->bank]);
        $import = $this->scope($import, '', [$pension]);

        $this->commit($import);

        $all = ['Test Bank Plc', 'Test Holdings Plc', 'Test Pensions Ltd'];
        $this->assertSame($all, $this->entitiesOf('AAA1.1'));
        $this->assertSame(['Test Bank Plc', 'Test Holdings Plc'], $this->entitiesOf('BBB1.1'));
        $this->assertSame(['Test Bank Plc', 'Test Holdings Plc'], $this->entitiesOf('BBB1.2'));
        $this->assertSame(['Test Bank Plc', 'Test Holdings Plc'], $this->controlFor('BBB1.1')->versions()->first()->payload['legal_entities']);
        // One control on two accounts covers what either account does.
        $this->assertTrue($this->controlFor('CCC1.1')->is($this->controlFor('CCC1.2')));
        $this->assertSame($all, $this->entitiesOf('CCC1.1'));
        $this->assertSame(['Test Pensions Ltd'], $this->entitiesOf('DDD1.1'));
        $this->assertDatabaseHas('audit_trails', ['action' => 'racm-import-scoped']);
        Notification::assertNothingSent();
    }

    public function test_choosing_every_entity_lifts_the_limit(): void
    {
        $import = $this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')]));
        $import = $this->scope($import, 'Cash', [$this->bank]);
        $this->assertSame(['cash' => [$this->bank->id]], $import->account_entities);

        $this->assertSame([], $this->scope($import, 'Cash', [$this->holdco, $this->bank])->account_entities);
    }

    public function test_a_limit_must_name_this_imports_accounts_and_entities(): void
    {
        $pension = $this->entity($this->tenant, 'Test Pensions Ltd', 'bank');
        $theirs = $this->entity(Tenant::create(['name' => 'Other', 'status' => 'active']), 'Other Bank Plc');
        $import = $this->dryRun($this->workbook([$this->row('AAA1.1', 'AAA_CTR1.1')]));
        $send = fn (array $data) => $this->patch(route('racm.import.scope', $import->id), $data);

        $send(['account' => 'Cash', 'entity_ids' => [$pension->id]])->assertSessionHasErrors('entity_ids');
        $send(['account' => 'Cash', 'entity_ids' => [$theirs->id]])->assertSessionHasErrors('entity_ids');
        $send(['account' => 'Cash', 'entity_ids' => []])->assertSessionHasErrors('entity_ids');
        $send(['account' => 'Loans', 'entity_ids' => [$this->bank->id]])->assertSessionHasErrors('account');
        $send(['account' => 'Cash', 'entity_ids' => [$this->bank->id]])->assertSessionHasNoErrors();

        $this->get(route('racm.import.index', ['pending' => $import->id]))->assertInertia(fn ($page) => $page
            ->where('pending.diff.0.key', 'cash')
            ->where('pending.account_entities.cash', [$this->bank->id])
            ->has('pending.entity_options', 2));

        $viewer = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->actingAs($viewer)->patch(route('racm.import.scope', $import->id), ['account' => 'Cash', 'entity_ids' => [$this->bank->id]])
            ->assertForbidden();

        $this->actingAs($this->admin);
        $this->commit($import->fresh());
        $this->assertSame(['Test Bank Plc'], $this->entitiesOf('AAA1.1'));
        $send(['account' => 'Cash', 'entity_ids' => [$this->holdco->id]])->assertSessionHasErrors('import');
    }

    public function test_a_revision_keeps_the_limit_and_never_rescopes_a_control(): void
    {
        $row = $this->row('AAA1.1', 'AAA_CTR1.1');
        $this->commit($this->scope($this->dryRun($this->workbook([$row])), 'Cash', [$this->bank]));

        $path = $this->workbook([$row, $this->row('AAA1.2', 'AAA_CTR1.2')]);
        $second = $this->dryRun($path);
        $this->assertSame(['cash' => [$this->bank->id]], $second->account_entities);

        // Widened for new controls only.
        $this->commit($this->scope($second, 'Cash', [$this->bank, $this->holdco]));
        $this->assertSame(['Test Bank Plc'], $this->entitiesOf('AAA1.1'));
        $this->assertSame(['Test Bank Plc', 'Test Holdings Plc'], $this->entitiesOf('AAA1.2'));
    }

    public function test_a_limit_that_cannot_be_kept_is_reported(): void
    {
        $row = $this->row('AAA1.1', 'AAA_CTR1.1');
        $this->commit($this->scope($this->dryRun($this->workbook([$row])), 'Cash', [$this->bank]));

        $second = $this->dryRun($this->workbook([$row]), ['entity_ids' => [$this->holdco->id]]);

        $this->assertSame([], $second->account_entities);
        $this->assertStringContainsString('the limit is not kept', json_encode($second->warnings));
    }
}
