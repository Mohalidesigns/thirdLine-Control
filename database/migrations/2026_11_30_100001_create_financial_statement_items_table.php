<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: the financial statement line items (FSLIs) a RACM is scoped
     * by. This is the top of the ICFR chain — significant account →
     * process → risk → control — that the FRC management report has had to
     * ask an officer to type in, because nothing on the platform held it.
     *
     * `normalised` is the lookup key so "Derivative Assets" and
     * "Derivative assets" in one workbook resolve to one account.
     */
    public function up(): void
    {
        Schema::create('financial_statement_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30)->nullable();
            $table->string('name');
            $table->string('normalised', 191);
            // `process` is the period-end close: in scope, but not an account.
            $table->enum('statement', ['balance_sheet', 'income_statement', 'disclosure', 'process'])->nullable();
            // NULL = nobody has decided. Significance is management's call.
            $table->boolean('is_significant')->nullable();
            $table->text('materiality_basis')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'normalised']);
            $table->index(['tenant_id', 'is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_statement_items');
    }
};
