<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05 phase 4: an exception raised from the risk and control matrix —
     * a failure the client stated in its RACM, or one of our own ratings
     * that nobody had yet raised. `external_ref` (unique per tenant) keys
     * it to its source, so raising twice returns the first.
     */
    private const EXISTING = [
        'Test', 'Spot Check', 'Manual', 'CSA', 'KRI', 'Incident', 'Complaint',
        'Monitoring', 'SoD', 'Third Party', 'Sustainability', 'Assurance', 'Internal Audit',
    ];

    public function up(): void
    {
        Schema::table('control_exceptions', function (Blueprint $table) {
            $table->enum('source_type', [...self::EXISTING, 'RACM'])->default('Manual')->change();
        });
    }

    public function down(): void
    {
        DB::table('control_exceptions')->where('source_type', 'RACM')->update(['source_type' => 'Manual']);

        Schema::table('control_exceptions', function (Blueprint $table) {
            $table->enum('source_type', self::EXISTING)->default('Manual')->change();
        });
    }
};
