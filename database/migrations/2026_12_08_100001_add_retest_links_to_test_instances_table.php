<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * IC-DM-05 / IC-CT-06: a retest is an ordinary test instance that names
     * the exception it validates and the failed test it repeats. Closure of
     * the exception is gated on the latest such retest passing.
     */
    public function up(): void
    {
        Schema::table('test_instances', function (Blueprint $table) {
            $table->foreignId('retest_of_exception_id')->nullable()->after('trigger_context')
                ->constrained('control_exceptions')->nullOnDelete();
            $table->foreignId('retest_of_test_instance_id')->nullable()->after('retest_of_exception_id')
                ->constrained('test_instances')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('test_instances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('retest_of_test_instance_id');
            $table->dropConstrainedForeignId('retest_of_exception_id');
        });
    }
};
