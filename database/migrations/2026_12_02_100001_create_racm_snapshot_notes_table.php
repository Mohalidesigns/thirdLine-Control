<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: who a snapshot went to, and when, recorded after the fact. The
     * snapshot itself never changes; a note sits beside it, and a later note
     * supersedes an earlier one without removing it.
     */
    public function up(): void
    {
        Schema::create('racm_snapshot_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('racm_snapshot_id')->constrained('racm_snapshots')->cascadeOnDelete();
            $table->string('auditor')->nullable();
            $table->date('sent_on')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['racm_snapshot_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('racm_snapshot_notes');
    }
};
