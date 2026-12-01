<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: the legal entities one control operates for. Bank and Holdco
     * share a control, so the control is held once and scoped here rather
     * than copied. Not control_entity_control, which is the internal
     * control team's own structure (CR2-A).
     */
    public function up(): void
    {
        Schema::create('control_legal_entity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('control_id')->constrained('controls')->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained('entities')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['control_id', 'entity_id']);
            $table->index(['tenant_id', 'entity_id']);
        });

        // The client's own words for a row, which the export has to give
        // back. Neither is a key: control numbers repeat across tabs.
        Schema::table('racm_lines', function (Blueprint $table) {
            $table->string('process_name')->nullable()->after('process_ref');
            $table->string('control_number', 60)->nullable()->after('control_id');
        });
    }

    public function down(): void
    {
        Schema::table('racm_lines', function (Blueprint $table) {
            $table->dropColumn(['process_name', 'control_number']);
        });

        Schema::dropIfExists('control_legal_entity');
    }
};
