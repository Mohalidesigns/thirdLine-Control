<?php

namespace Tests\Feature;

use App\Models\AuditTrail;
use App\Models\Control;
use App\Models\ControlException;
use App\Models\EffectivenessRating;
use App\Models\Tenant;
use App\Models\TestInstance;
use App\Models\User;
use Database\Seeders\NotificationEventSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * IC-DM-05 / IC-CT-06: an exception on a control is closed only once a
 * linked retest has been reviewed and passed, or by a reasoned override.
 */
class RetestGatedClosureTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $cfh;

    private User $owner;

    private User $tester;

    private Control $control;

    private TestInstance $original;

    private ControlException $exception;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(NotificationEventSeeder::class);
        Notification::fake();

        $this->tenant = Tenant::create(['name' => 'Test Bank', 'status' => 'active']);

        $this->cfh = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->cfh->assignRole('Control Function Head');
        $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->owner->assignRole('Control Owner');
        $this->tester = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->tester->assignRole('Control Officer');

        $this->control = Control::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'control_ref' => 'CTL-007',
            'title' => 'Daily nostro reconciliation',
            'type' => 'Detective',
            'nature' => 'Manual',
            'frequency' => 'Daily',
            'status' => 'Active',
            'owner_id' => $this->owner->id,
        ]);

        $this->original = TestInstance::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'control_id' => $this->control->id,
            'reference' => 'TST-ORIG-1',
            'period_label' => '2026-Q3',
            'period_start' => '2026-07-01',
            'period_end' => '2026-09-30',
            'assigned_tester_id' => $this->tester->id,
            'status' => 'Reviewed',
        ]);

        $this->exception = ControlException::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'reference' => 'EXC-2026-101',
            'source_type' => 'Test',
            'source_id' => $this->original->id,
            'control_id' => $this->control->id,
            'title' => 'Reconciliation not reviewed',
            'severity' => 'High',
            'status' => 'Remediated',
            'owner_id' => $this->owner->id,
            'responsible_party_id' => $this->owner->id,
            'remediated_by' => $this->owner->id,
            'raised_by' => $this->tester->id,
            'date_raised' => now()->toDateString(),
            'target_closure_date' => now()->addDays(14)->toDateString(),
        ]);
    }

    private function close(array $extra = [])
    {
        return $this->actingAs($this->cfh)->post(route('exceptions.close', $this->exception), [
            'verification_method' => 'Re-performed the reconciliation on a fresh sample.',
            ...$extra,
        ]);
    }

    private function requestRetest(): TestInstance
    {
        $this->actingAs($this->cfh)
            ->post(route('exceptions.request-retest', $this->exception), ['tester_id' => $this->tester->id])
            ->assertSessionHasNoErrors();

        return TestInstance::withoutGlobalScopes()->where('retest_of_exception_id', $this->exception->id)->latest('id')->firstOrFail();
    }

    public function test_requesting_a_retest_links_it_to_the_exception_and_the_original_test(): void
    {
        $retest = $this->requestRetest();

        $this->assertSame($this->control->id, $retest->control_id);
        $this->assertSame($this->original->id, $retest->retest_of_test_instance_id);
        $this->assertSame($this->tester->id, $retest->assigned_tester_id);
        $this->assertSame('Scheduled', $retest->status);
        $this->assertTrue(AuditTrail::where('action', 'retest_requested')->exists());
    }

    public function test_the_owner_cannot_be_assigned_the_retest(): void
    {
        $this->actingAs($this->cfh)
            ->post(route('exceptions.request-retest', $this->exception), ['tester_id' => $this->owner->id])
            ->assertSessionHasErrors('tester_id');
    }

    public function test_closure_is_blocked_without_a_retest(): void
    {
        $this->close()->assertSessionHasErrors('closure');

        $this->assertSame('Remediated', $this->exception->fresh()->status);
    }

    public function test_closure_is_blocked_while_the_retest_is_not_reviewed(): void
    {
        $this->requestRetest();

        $this->close()->assertSessionHasErrors('closure');
        $this->assertSame('Remediated', $this->exception->fresh()->status);
    }

    public function test_closure_is_blocked_on_a_failed_retest(): void
    {
        $retest = $this->requestRetest();
        $retest->forceFill(['status' => 'Reviewed', 'reviewer_id' => $this->cfh->id, 'reviewed_at' => now()])->save();

        EffectivenessRating::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'test_instance_id' => $retest->id,
            'control_id' => $this->control->id,
            'period_label' => $retest->period_label,
            'design_effectiveness' => 'Effective',
            'operating_effectiveness' => 'Ineffective',
            'operating_rationale' => 'Reconciliation still not reviewed.',
            'overall_rating' => 'Ineffective',
            'status' => 'Pending Approval',
            'rated_by' => $this->tester->id,
        ]);

        $this->close()->assertSessionHasErrors('closure');
        $this->assertSame('Remediated', $this->exception->fresh()->status);
    }

    public function test_closure_is_allowed_after_a_passing_retest(): void
    {
        $retest = $this->requestRetest();
        $retest->forceFill(['status' => 'Reviewed', 'reviewer_id' => $this->cfh->id, 'reviewed_at' => now()])->save();

        $this->close()->assertSessionHasNoErrors();

        $this->assertSame('Verified-Closed', $this->exception->fresh()->status);
        $this->assertFalse(AuditTrail::where('action', 'retest_override')->exists());
    }

    public function test_an_approver_can_override_with_a_reason_written_to_the_audit_trail(): void
    {
        $this->close(['retest_override_reason' => 'Control retired; replacement control tested under CTL-008.'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Verified-Closed', $this->exception->fresh()->status);

        $audit = AuditTrail::where('action', 'retest_override')->firstOrFail();
        $this->assertStringContainsString('Control retired', json_encode($audit->new_values ?? $audit->toArray()));
    }

    public function test_the_override_needs_the_override_permission(): void
    {
        Role::findByName('Control Function Head', 'web')->revokePermissionTo('override exception-retest');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->close(['retest_override_reason' => 'Trust me.'])->assertSessionHasErrors('retest_override_reason');

        $this->assertSame('Remediated', $this->exception->fresh()->status);
    }
}
