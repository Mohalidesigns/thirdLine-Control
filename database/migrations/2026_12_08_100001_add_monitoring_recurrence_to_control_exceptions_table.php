<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A monitoring rule that keeps failing used to raise a fresh exception on
 * every run. The run-level exception now carries the rule that raised it,
 * so a later run can find the one still open and update it instead.
 *
 * monitoring_rule_id is set only on run-level exceptions; exceptions raised
 * from a single confirmed finding stay unset, so they are never merged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('control_exceptions', function (Blueprint $table) {
            $table->unsignedBigInteger('monitoring_rule_id')->nullable()->after('source_id');
            $table->unsignedBigInteger('last_monitoring_run_id')->nullable()->after('monitoring_rule_id');
            $table->timestamp('last_seen_at')->nullable()->after('last_monitoring_run_id');
            $table->unsignedInteger('occurrence_count')->default(1)->after('last_seen_at');
            $table->index(['tenant_id', 'monitoring_rule_id', 'status'], 'control_exceptions_monitoring_rule_status');
        });

        // Backfill the run-level exceptions already raised, so the next run
        // and the duplicate cleanup command can both find them.
        DB::table('control_exceptions')
            ->where('source_type', 'Monitoring')
            ->where('title', 'not like', 'Confirmed monitoring finding%')
            ->update([
                'monitoring_rule_id' => DB::raw('(select rule_id from monitoring_runs where monitoring_runs.id = control_exceptions.source_id)'),
                'last_monitoring_run_id' => DB::raw('source_id'),
            ]);
    }

    public function down(): void
    {
        Schema::table('control_exceptions', function (Blueprint $table) {
            $table->dropIndex('control_exceptions_monitoring_rule_status');
            $table->dropColumn(['monitoring_rule_id', 'last_monitoring_run_id', 'last_seen_at', 'occurrence_count']);
        });
    }
};
