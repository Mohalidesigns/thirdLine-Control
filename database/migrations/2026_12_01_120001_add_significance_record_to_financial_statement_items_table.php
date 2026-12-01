<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05 phase 4: who decided an account is (or is not) significant, and
     * when. The rationale is `materiality_basis`, already there.
     */
    public function up(): void
    {
        Schema::table('financial_statement_items', function (Blueprint $table) {
            $table->foreignId('significance_set_by')->nullable()->after('materiality_basis')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('significance_set_at')->nullable()->after('significance_set_by');
        });
    }

    public function down(): void
    {
        Schema::table('financial_statement_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('significance_set_by');
            $table->dropColumn('significance_set_at');
        });
    }
};
