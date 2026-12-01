<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: an account the client's matrix limits to some of its entities.
     * Account (folded) => entity ids; an account not listed covers them all.
     */
    public function up(): void
    {
        Schema::table('racm_imports', function (Blueprint $table) {
            $table->json('account_entities')->nullable()->after('entity_ids');
        });
    }

    public function down(): void
    {
        Schema::table('racm_imports', function (Blueprint $table) {
            $table->dropColumn('account_entities');
        });
    }
};
