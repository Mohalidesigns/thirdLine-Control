<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: who each "Sent to auditor" tab went to, and when. The workbook
     * does not say, and the snapshot it becomes cannot be changed, so it is
     * recorded before the commit. Sheet => {auditor, sent_on}.
     */
    public function up(): void
    {
        Schema::table('racm_imports', function (Blueprint $table) {
            $table->json('tab_details')->nullable()->after('account_entities');
        });
    }

    public function down(): void
    {
        Schema::table('racm_imports', function (Blueprint $table) {
            $table->dropColumn('tab_details');
        });
    }
};
