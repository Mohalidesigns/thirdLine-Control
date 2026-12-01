<?php

namespace Tests\Feature;

use App\Models\AiConfiguration;
use App\Models\AiInteraction;
use App\Models\AiKnowledgeChunk;
use App\Models\Control;
use App\Models\ControlException;
use App\Models\Risk;
use App\Models\Tenant;
use App\Models\TestInstance;
use App\Models\User;
use App\Services\Ai\AiService;
use App\Services\Ai\AtlasLookup;
use App\Services\Ai\Exceptions\CapabilityDisabledException;
use App\Services\Ai\KnowledgeIndexer;
use App\Services\Ai\RetrievalService;
use Database\Seeders\AiPromptSeeder;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Atlas: answered from the registers, or from records it can point to. */
class AtlasTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $officer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(FeatureFlagSeeder::class);
        $this->seed(AiPromptSeeder::class);
        $this->tenant = Tenant::create(['name' => 'Test Bank', 'status' => 'active', 'data_residency' => 'NG']);
        $this->officer = $this->user('Control Officer');
        $this->actingAs($this->officer);
        AiConfiguration::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'capability_key' => 'atlas.chat', 'is_enabled' => true]);
        $this->travelTo('2026-11-15');
    }

    private function user(string $role, ?Tenant $tenant = null): User
    {
        $user = User::factory()->create(['tenant_id' => ($tenant ?? $this->tenant)->id]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function control(string $ref, array $with = []): Control
    {
        $control = Control::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'control_ref' => $ref, 'title' => "Control {$ref}", 'type' => 'Preventive', 'nature' => 'Manual',
            'frequency' => 'Daily', 'status' => 'Active', 'is_key_control' => true, ...$with,
        ]);
        app(KnowledgeIndexer::class)->index($control);

        return $control;
    }

    private function model(array $reply): void
    {
        Http::fake(['localhost:11434/*' => Http::response([
            'message' => ['role' => 'assistant', 'content' => json_encode(['confidence' => 0.9, 'insufficient_context' => false, 'citations' => [], 'references' => [], ...$reply])],
            'done' => true, 'prompt_eval_count' => 10, 'eval_count' => 5,
        ])]);
    }

    private function ask(string $question): array
    {
        $response = $this->post(route('ai.atlas'), ['capability' => 'atlas.chat', 'question' => $question], ['Accept' => 'application/json'])->assertOk();

        return json_decode($response->streamedContent(), true);
    }

    public function test_the_example_question_is_answered_from_the_register_without_the_model(): void
    {
        Http::fake();
        $tested = $this->control('CTL-001');
        $this->control('CTL-002');
        $this->control('CTL-003', ['is_key_control' => false]);
        $this->control('CTL-004', ['status' => 'Draft']);
        TestInstance::create([
            'tenant_id' => $this->tenant->id, 'control_id' => $tested->id, 'reference' => 'TST-1', 'period_label' => 'Q4', 'period_start' => '2026-10-01',
            'period_end' => '2026-12-31', 'due_date' => '2027-01-05', 'status' => 'Submitted', 'submitted_at' => '2026-10-20',
        ]);

        $reply = $this->ask('Which key controls have no test this quarter?');

        $this->assertStringStartsWith('1 active key control(s) with no test submitted since 1 October 2026', $reply['answer']);
        $this->assertSame(['CTL-002'], array_column($reply['citations'], 'reference'));
        $this->assertSame('register-lookup', AiInteraction::withoutGlobalScopes()->sole()->model);
        Http::assertNothingSent();
    }

    public function test_the_register_is_read_only_for_a_question_it_fully_understands(): void
    {
        $this->control('CTL-001');
        $lookup = app(AtlasLookup::class);

        foreach ([
            'How many controls do we have?', 'List active key controls', 'Which controls have no owner?', 'Show overdue exceptions',
            'What open high severity exceptions are there?', 'Which risks have not been assessed?', 'How many open incidents?',
            'Which controls are ineffective?', 'Which controls haven’t been tested this year?',
        ] as $question) {
            $this->assertNotNull($lookup->answer($this->officer, $question), $question);
        }

        foreach ([
            'Which overdue exceptions concern trade?', 'How do we test the vault control?',
            'Which controls were tested this quarter?', 'Which risks have no controls?', 'What is a risk appetite?',
        ] as $question) {
            $this->assertNull($lookup->answer($this->officer, $question), $question);
        }
    }

    public function test_a_lookup_shows_only_what_the_person_may_open(): void
    {
        $owner = $this->user('Control Owner');
        $this->control('CTL-001');
        $this->control('CTL-002', ['owner_id' => $owner->id]);
        Risk::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'code' => 'RSK-001', 'title' => 'Risk', 'status' => 'active']);
        $lookup = app(AtlasLookup::class);

        $this->assertSame(['CTL-002'], array_column($lookup->answer($owner, 'List key controls')['citations'], 'reference'));
        $this->assertNull($lookup->answer($owner, 'How many risks do we have?'));

        $stranger = $this->user('Control Officer', Tenant::create(['name' => 'Other Bank', 'status' => 'active', 'data_residency' => 'NG']));
        $this->assertSame([], $lookup->answer($stranger, 'List key controls')['citations']);
    }

    public function test_a_lookup_passes_the_same_gates(): void
    {
        AiConfiguration::withoutGlobalScopes()->update(['is_enabled' => false]);
        $this->control('CTL-001');

        $this->postJson(route('ai.atlas'), ['capability' => 'atlas.chat', 'question' => 'How many controls do we have?'])->assertUnprocessable();

        // And again behind the request, for anything else that calls it.
        try {
            app(AiService::class)->run('atlas.chat', $this->officer, ['question' => 'How many controls do we have?']);
            $this->fail('The lookup ran while Atlas was off.');
        } catch (CapabilityDisabledException) {
            $this->assertSame(0, AiInteraction::withoutGlobalScopes()->where('status', 'Completed')->count());
        }
    }

    public function test_an_overdue_exception_is_counted(): void
    {
        ControlException::create([
            'tenant_id' => $this->tenant->id, 'reference' => 'EXC-1', 'source_type' => 'Manual', 'title' => 'Late', 'severity' => 'High',
            'status' => 'Open', 'is_overdue' => true, 'date_raised' => now(),
        ]);

        $this->assertStringStartsWith('1 overdue high-severity exception(s)', app(AtlasLookup::class)->answer($this->officer, 'Which high exceptions are overdue?')['answer']);
    }

    public function test_a_reference_in_the_answer_is_its_citation(): void
    {
        $this->control('CTL-001', ['title' => 'Vault dual custody', 'objective' => 'Two people open the vault.']);
        $this->model(['answer' => 'CTL-001 - two people open the vault.', 'confidence' => 95]);

        $reply = $this->ask('How is the vault opened?');

        $this->assertFalse($reply['insufficient_context']);
        $this->assertSame(['CTL-001'], array_column($reply['citations'], 'reference'));
    }

    public function test_an_invented_reference_withholds_the_answer_and_offers_the_records_instead(): void
    {
        $this->control('CTL-001', ['title' => 'Vault dual custody']);
        $this->model(['answer' => 'CTL-001 and CTL-999 cover the vault.', 'suggested_actions' => ['Review CTL-999']]);

        $reply = $this->ask('How is the vault opened?');

        $this->assertTrue($reply['insufficient_context']);
        $this->assertSame('', $reply['answer']);
        $this->assertSame([], $reply['suggested_actions']);
        $this->assertSame(['CTL-001'], array_column($reply['related'], 'reference'));
    }

    public function test_general_knowledge_is_withheld_even_when_a_record_is_listed(): void
    {
        $control = $this->control('CTL-001', ['title' => 'Capital adequacy return']);
        $this->model(['answer' => 'The capital of France is Paris.', 'citations' => [['record_type' => 'control', 'record_id' => $control->id]]]);

        $this->assertTrue($this->ask('What is the capital of France?')['insufficient_context']);
    }

    public function test_an_unreachable_model_is_said_plainly(): void
    {
        $this->control('CTL-001', ['title' => 'Vault dual custody']);
        Http::fake(['localhost:11434/*' => Http::response(['error' => 'down'], 500)]);

        $reply = $this->ask('How is the vault opened?');
        $this->assertTrue($reply['error']);
        $this->assertNotEmpty($reply['message']);
    }

    public function test_a_sentence_finds_the_record_it_is_about_ahead_of_newer_ones(): void
    {
        $this->control('CTL-001', ['title' => 'Suspense account reconciliation']);

        foreach (range(2, 8) as $n) {
            $this->control("CTL-00{$n}", ['title' => "Unrelated thing {$n}"]);
        }

        $hits = app(RetrievalService::class)->retrieve($this->officer, 'What do we have over reconciliations, please tell me?');
        $this->assertSame(['CTL-001'], $hits->map(fn ($h) => $h['chunk']->metadata['reference'])->all());
    }

    public function test_a_record_the_policy_closes_never_reaches_the_model(): void
    {
        $owner = $this->user('Control Owner');
        $this->control('CTL-001', ['title' => 'Vault dual custody', 'objective' => 'Secret of another desk']);
        $mine = $this->control('CTL-002', ['title' => 'Vault key register', 'owner_id' => $owner->id]);
        $exception = ControlException::create([
            'tenant_id' => $this->tenant->id, 'reference' => 'EXC-1', 'source_type' => 'Manual', 'title' => 'Vault left open',
            'description' => 'Not theirs to read', 'severity' => 'High', 'status' => 'Open', 'date_raised' => now(),
        ]);
        app(KnowledgeIndexer::class)->index($exception);
        $retrieval = app(RetrievalService::class);
        $refs = fn (User $user) => $retrieval->retrieve($user, 'vault')->map(fn ($h) => $h['chunk']->metadata['reference'])->sort()->values()->all();

        $this->assertSame(['CTL-001', 'CTL-002', 'EXC-1'], $refs($this->officer));
        $this->assertSame(['CTL-002'], $refs($owner));
        $this->assertTrue($retrieval->retrieveForSubject($owner, 'exception', $exception->id, 'vault')->every(fn ($h) => $h['chunk']->source_id === $mine->id));

        $this->actingAs($owner);
        $this->model(['answer' => 'CTL-001 says the vault needs two people.']);
        $reply = $this->ask('How is the vault opened?');

        $this->assertTrue($reply['insufficient_context']);
        $this->assertSame(['CTL-002'], array_column($reply['related'], 'reference'));
        Http::assertSent(fn ($request) => ! str_contains($request->body(), 'Secret of another desk') && ! str_contains($request->body(), 'Not theirs to read'));
    }

    public function test_a_deleted_record_is_not_answered_from(): void
    {
        $this->control('CTL-001', ['title' => 'Vault dual custody'])->deleteQuietly();

        $this->assertTrue(app(RetrievalService::class)->retrieve($this->officer, 'vault')->isEmpty());
    }

    public function test_a_topic_is_listed_from_the_search_without_the_model(): void
    {
        Http::fake();
        $this->control('CTL-001', ['title' => 'Suspense account reconciliations']);
        $this->control('CTL-002', ['title' => 'Vault custody', 'objective' => 'Reconciliation of suspense balances']);
        $this->control('CTL-003', ['title' => 'Daily reconciliation']);
        $this->control('CTL-004', ['title' => 'Unrelated']);

        $reply = $this->ask('What controls do we have over suspense reconciliation?');

        $this->assertStringStartsWith('2 controls mentioning', $reply['answer']);
        $this->assertEqualsCanonicalizing(['CTL-001', 'CTL-002'], array_column($reply['citations'], 'reference'));
        Http::assertNothingSent();

        $lookup = app(AtlasLookup::class);
        $this->assertNotNull($lookup->answer($this->officer, 'List our controls on the vault'));

        foreach (['Which controls for the vault are not tested?', 'How do controls over the vault work?', 'What controls failed on the vault last month?', 'What controls do we have over elephants?'] as $question) {
            $this->assertNull($lookup->answer($this->officer, $question), $question);
        }

        $this->assertNull($lookup->answer($this->user('Control Owner'), 'List our controls on the vault'));
    }

    public function test_the_answer_is_plain_text_and_a_cut_off_one_keeps_its_whole_sentences(): void
    {
        $this->control('CTL-001', ['title' => 'Vault dual custody', 'objective' => 'Two officers open the vault']);
        $this->model(['answer' => "**CTL-001** - two officers open the vault.\n\nCited records:\n- record_type=control, record_id=1", 'references' => ['CTL-001']]);
        $this->assertSame('CTL-001 - two officers open the vault.', $this->ask('How is the vault opened?')['answer']);

        Http::swap(new Factory);
        Http::fake(['localhost:11434/*' => Http::response(['done' => true, 'done_reason' => 'length',
            'message' => ['content' => '{"answer": "CTL-001 - two officers \"open\" the vault. Then they cl']])]);
        $this->assertSame('CTL-001 - two officers "open" the vault.', $this->ask('How is the vault opened?')['answer']);
        Http::assertSentCount(1);
    }

    public function test_a_listed_reference_cites_only_a_record_the_answer_is_about(): void
    {
        $this->control('CTL-001', ['title' => 'Vault dual custody', 'objective' => 'Two officers open the vault together']);
        $this->model(['answer' => 'Two officers open the vault together.', 'references' => ['CTL-001', 'CTL-999']]);
        $this->assertSame(['CTL-001'], array_column($this->ask('How is the vault opened?')['citations'], 'reference'));
    }

    public function test_a_title_as_long_as_its_column_is_indexed(): void
    {
        $this->control('CTL-001', ['title' => str_repeat('long ', 50)]);

        $this->assertLessThanOrEqual(255, mb_strlen(AiKnowledgeChunk::withoutGlobalScopes()->sole()->title));
    }

    public function test_a_failed_index_run_says_which_record_and_never_what_it_holds(): void
    {
        $this->control('CTL-001', ['objective' => 'Confidential words']);
        $this->control('CTL-002');
        AiKnowledgeChunk::withoutGlobalScopes()->delete();
        $calls = 0;
        AiKnowledgeChunk::creating(function () use (&$calls) {
            throw_if($calls++ === 0, new \RuntimeException('insert into ... Confidential words'));
        });

        $this->assertSame(1, Artisan::call('ai:reindex', ['--all' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('not indexed', $output);
        $this->assertStringNotContainsString('Confidential', $output);
        $this->assertSame(1, AiKnowledgeChunk::withoutGlobalScopes()->count());
    }

    public function test_the_starter_library_is_not_indexed(): void
    {
        $this->control('TPL-001', ['is_template' => true]);

        $this->assertSame(0, AiKnowledgeChunk::withoutGlobalScopes()->count());
    }

    public function test_the_check_reports_what_stops_atlas(): void
    {
        Http::fake(['localhost:11434/api/tags' => Http::response(['models' => [['name' => config('services.ollama.default_model')]]])]);
        $this->artisan('ai:check')->expectsOutputToContain('0 indexed passage(s)')->assertFailed();

        $this->control('CTL-001');
        $this->artisan('ai:check')->expectsOutputToContain('prompt version 3')->assertSuccessful();
    }
}
