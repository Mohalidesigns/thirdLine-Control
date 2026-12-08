<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IC-DM-02: the ICFR deficiency classification (control deficiency,
 * significant deficiency, material weakness) sits beside severity.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('control_exceptions', function (Blueprint $table) {
            $table->string('deficiency_classification', 32)->nullable()->after('severity')->index();
        });
    }

    public function down(): void
    {
        Schema::table('control_exceptions', function (Blueprint $table) {
            $table->dropIndex(['deficiency_classification']);
            $table->dropColumn('deficiency_classification');
        });
    }
};
