<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: one row of the risk and control matrix — this control answers
     * this risk for this account, over these assertions.
     *
     * Separate from risk_control_map, which stays the residual-risk
     * engine's link and is unique on (risk, control): the same pair can
     * legitimately appear under two accounts with different assertions.
     * RacmService keeps the mapping in step whenever a line is written.
     */
    public function up(): void
    {
        Schema::create('racm_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // The client's process number, e.g. QAG1.1. Control numbers are
            // NOT a safe key: two tabs of the source reuse one.
            $table->string('process_ref', 40)->nullable();
            $table->foreignId('financial_statement_item_id')->nullable()
                ->constrained('financial_statement_items')->restrictOnDelete();
            $table->foreignId('risk_id')->constrained('risks')->cascadeOnDelete();
            $table->foreignId('control_id')->constrained('controls')->cascadeOnDelete();

            $table->boolean('completeness')->default(false);
            $table->boolean('accuracy')->default(false);
            $table->boolean('classification')->default(false);
            $table->boolean('existence_occurrence')->default(false);
            $table->boolean('rights_obligations')->default(false);
            $table->boolean('valuation_allocation')->default(false);
            $table->boolean('presentation_disclosure')->default(false);

            // The originating workbook cell, e.g. Consolidated!A8.
            $table->string('source_ref', 60)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'process_ref']);
            $table->unique(['risk_id', 'control_id', 'financial_statement_item_id'], 'racm_lines_risk_control_fsli_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('racm_lines');
    }
};
