<?php

namespace Tests\Feature;

use App\Models\AuditTrail;
use App\Models\ControlException;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\NotificationEventSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * IC-DM-02 — the ICFR deficiency classification beside severity:
 * saving on raise and later, validation, the audit trail, the register
 * filter and the export column.
 */
class ExceptionDeficiencyClassificationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $officer;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(NotificationEventSeeder::class);
        $this->seed(FeatureFlagSeeder::class);

        $this->tenant = Tenant::create(['name' => 'Test Bank', 'status' => 'active']);
        $this->officer = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->officer->assignRole('Control Officer');
        $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->owner->assignRole('Control Owner');
    }

    private function makeException(array $overrides = []): ControlException
    {
        return ControlException::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'reference' => 'EXC-'.fake()->unique()->numberBetween(1000, 9999),
            'source_type' => 'Manual',
            'title' => 'Unreconciled suspense balances',
            'severity' => 'High',
            'raised_by' => $this->officer->id,
            'date_raised' => now()->toDateString(),
            'target_closure_date' => now()->addDays(30)->toDateString(),
            'status' => 'Open',
            ...$overrides,
        ]);
    }

    private function raisePayload(array $overrides = []): array
    {
        return [
            'title' => 'Manual journal approvals missing',
            'severity' => 'Critical',
            'target_closure_date' => now()->addDays(14)->toDateString(),
            ...$overrides,
        ];
    }

    public function test_raise_saves_the_classification(): void
    {
        $this->actingAs($this->officer)
            ->post(route('exceptions.store'), $this->raisePayload(['deficiency_classification' => 'material_weakness']))
            ->assertSessionHasNoErrors();

        $this->assertSame('material_weakness', ControlException::withoutGlobalScopes()->first()->deficiency_classification);
    }

    public function test_raise_allows_no_classification(): void
    {
        $this->actingAs($this->officer)
            ->post(route('exceptions.store'), $this->raisePayload())
            ->assertSessionHasNoErrors();

        $this->assertNull(ControlException::withoutGlobalScopes()->first()->deficiency_classification);
    }

    public function test_raise_rejects_an_unknown_classification(): void
    {
        $this->actingAs($this->officer)
            ->post(route('exceptions.store'), $this->raisePayload(['deficiency_classification' => 'catastrophic']))
            ->assertSessionHasErrors('deficiency_classification');

        $this->assertSame(0, ControlException::withoutGlobalScopes()->count());
    }

    public function test_classify_changes_it_and_writes_the_audit_trail(): void
    {
        $exception = $this->makeException(['deficiency_classification' => 'control_deficiency']);

        $this->actingAs($this->officer)
            ->patch(route('exceptions.classify', $exception), ['deficiency_classification' => 'significant_deficiency'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('significant_deficiency', $exception->fresh()->deficiency_classification);

        $audit = AuditTrail::withoutGlobalScopes()
            ->where('entity_type', $exception->getMorphClass())
            ->where('entity_id', $exception->id)
            ->where('action', 'updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame('control_deficiency', $audit->before['deficiency_classification']);
        $this->assertSame('significant_deficiency', $audit->after['deficiency_classification']);
    }

    public function test_classify_can_clear_it(): void
    {
        $exception = $this->makeException(['deficiency_classification' => 'material_weakness']);

        $this->actingAs($this->officer)
            ->patch(route('exceptions.classify', $exception), ['deficiency_classification' => null])
            ->assertSessionHasNoErrors();

        $this->assertNull($exception->fresh()->deficiency_classification);
    }

    public function test_classify_rejects_an_unknown_value(): void
    {
        $exception = $this->makeException(['deficiency_classification' => 'control_deficiency']);

        $this->actingAs($this->officer)
            ->patch(route('exceptions.classify', $exception), ['deficiency_classification' => 'Critical'])
            ->assertSessionHasErrors('deficiency_classification');

        $this->assertSame('control_deficiency', $exception->fresh()->deficiency_classification);
    }

    public function test_control_owner_cannot_classify(): void
    {
        $exception = $this->makeException(['owner_id' => $this->owner->id]);

        $this->actingAs($this->owner)
            ->patch(route('exceptions.classify', $exception), ['deficiency_classification' => 'material_weakness'])
            ->assertForbidden();

        $this->assertNull($exception->fresh()->deficiency_classification);
    }

    public function test_register_filters_by_classification(): void
    {
        $weakness = $this->makeException(['deficiency_classification' => 'material_weakness']);
        $this->makeException(['deficiency_classification' => 'control_deficiency']);
        $this->makeException();

        $this->actingAs($this->officer)
            ->get(route('exceptions.index', ['deficiency_classification' => 'material_weakness']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Exceptions/Index')
                ->where('filters.deficiency_classification', 'material_weakness')
                ->has('classifications', 3)
                ->has('exceptions.data', 1)
                ->where('exceptions.data.0.id', $weakness->id));
    }

    public function test_suggestion_follows_severity_and_key_control(): void
    {
        $this->assertSame('material_weakness', ControlException::suggestDeficiencyClassification('Critical', true));
        $this->assertSame('significant_deficiency', ControlException::suggestDeficiencyClassification('Critical'));
        $this->assertSame('significant_deficiency', ControlException::suggestDeficiencyClassification('High', true));
        $this->assertSame('control_deficiency', ControlException::suggestDeficiencyClassification('High'));
        $this->assertSame('control_deficiency', ControlException::suggestDeficiencyClassification('Low', true));
        $this->assertNull(ControlException::suggestDeficiencyClassification(null));
    }
}
