<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: what a RACM records about a control that the library did not.
     * The two nullable answers are nullable on purpose — a blank cell in
     * the client's workbook is not a "No".
     */
    public function up(): void
    {
        Schema::table('controls', function (Blueprint $table) {
            $table->boolean('is_icfr')->default(false)->after('is_key_control');
            $table->boolean('is_fraud_control')->nullable()->after('is_icfr');
            $table->enum('key_spreadsheet', ['Yes', 'No', 'N/A'])->nullable()->after('is_fraud_control');
            // The RACM names a role or team ("Head, Financial Reporting"),
            // not a user. It sits beside owner_id and never replaces it.
            $table->string('owner_role')->nullable()->after('owner_id');

            $table->index(['tenant_id', 'is_icfr']);
        });
    }

    public function down(): void
    {
        Schema::table('controls', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'is_icfr']);
            $table->dropColumn(['is_icfr', 'is_fraud_control', 'key_spreadsheet', 'owner_role']);
        });
    }
};
