<?php

namespace Tests\Feature;

use App\Models\Control;
use App\Models\EscalationEvent;
use App\Models\EscalationMatrix;
use App\Models\Tenant;
use App\Models\TestInstance;
use App\Models\User;
use App\Notifications\EscalationNotification;
use Database\Seeders\FeatureFlagSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * An escalation step fires once per subject and tier.
 *
 * The seeded matrix carries one tier-1 `test_overdue` row per severity
 * (thresholds 1/3/7/14 days). A test instance has no severity, so a test
 * overdue by 14+ days matched all four rows and fired tier 1 four times
 * in the same run — four `escalation_fired` audit records with the same
 * timestamp (seen on TST-2026-008).
 */
class EscalationFiresOnceTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_overdue_test_fires_each_tier_once_however_many_severity_rows_match(): void
    {
        Notification::fake();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FeatureFlagSeeder::class);

        $tenant = Tenant::create(['name' => 'Test Bank', 'status' => 'active']);
        $cfh = User::factory()->create(['email' => 'cfh@test.local', 'tenant_id' => $tenant->id]);
        $cfh->assignRole('Control Function Head');

        foreach (['Critical' => 1, 'High' => 3, 'Medium' => 7, 'Low' => 14] as $severity => $days) {
            EscalationMatrix::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'severity' => $severity,
                'tier_no' => 1,
                'trigger_condition' => 'test_overdue',
                'days_threshold' => $days,
                'recipient_role' => 'Control Function Head',
                'channel' => 'in_app',
                'is_active' => true,
            ]);
        }

        $control = Control::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'control_ref' => 'CTL-951',
            'title' => 'Daily cash reconciliation',
            'description' => 'Cash is reconciled to the ledger every day.',
            'type' => 'Detective',
            'nature' => 'Manual',
            'frequency' => 'Daily',
            'status' => 'Active',
            'current_version' => 1,
            'owner_id' => $cfh->id,
            'created_by' => $cfh->id,
        ]);

        $instance = TestInstance::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'control_id' => $control->id,
            'reference' => 'TST-2026-008',
            'period_label' => 'Oct 2026',
            'period_start' => now()->subDays(50)->toDateString(),
            'period_end' => now()->subDays(20)->toDateString(),
            'due_date' => now()->subDays(20)->toDateString(),
            'status' => 'In Progress',
        ]);

        $this->artisan('secondline:run-escalations')->assertSuccessful();
        // A second run the same day must not fire it again.
        $this->artisan('secondline:run-escalations')->assertSuccessful();

        $events = EscalationEvent::withoutGlobalScopes()->where('test_instance_id', $instance->id)->get();
        $this->assertCount(1, $events, 'tier 1 fired more than once for one test instance');
        $this->assertSame(1, $events->first()->tier_no);

        $this->assertSame(1, DB::table('audit_trails')
            ->where('action', 'escalation_fired')
            ->where('entity_id', $instance->id)
            ->where('entity_type', $instance->getMorphClass())
            ->count());

        Notification::assertSentToTimes($cfh, EscalationNotification::class, 1);
    }
}
