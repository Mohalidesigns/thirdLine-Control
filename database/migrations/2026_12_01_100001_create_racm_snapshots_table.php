<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05 phase 4: what the auditor was given, frozen.
     *
     * A snapshot is either taken from the live matrix ("send to auditor")
     * or kept from a "Sent to auditor …" tab of a committed workbook. Its
     * lines hold the client's 25 columns as they read on the day, so a
     * later change to a control never rewrites what was sent.
     *
     * Snapshots are evidence: nothing edits or deletes them. A dry run's
     * tabs are therefore not snapshots yet; they wait in
     * racm_import_tab_rows, which a commit or discard empties.
     */
    public function up(): void
    {
        Schema::create('racm_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 30);
            $table->string('name');
            $table->enum('source', ['matrix', 'workbook']);
            $table->foreignId('racm_import_id')->nullable()->constrained('racm_imports')->nullOnDelete();
            $table->string('sheet', 60)->nullable();
            // A batch may be part of the matrix: the filters it was cut with.
            $table->json('filters')->nullable();
            // Same content, same hash: re-importing a file does not keep
            // its auditor tabs twice.
            $table->char('content_hash', 64);
            $table->string('auditor')->nullable();
            $table->date('sent_on')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('lines_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference']);
            $table->index(['tenant_id', 'source']);
            $table->index(['tenant_id', 'content_hash']);
        });

        Schema::create('racm_snapshot_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('racm_snapshot_id')->constrained('racm_snapshots')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('process_ref')->nullable();
            $table->string('process_key')->nullable();
            // Where it came from, if it still exists. Never needed to read
            // the snapshot: `fields` is complete on its own.
            $table->foreignId('racm_line_id')->nullable()->constrained('racm_lines')->nullOnDelete();
            $table->foreignId('control_id')->nullable()->constrained('controls')->nullOnDelete();
            $table->unsignedInteger('row_no')->nullable();
            $table->json('fields');
            $table->timestamps();

            $table->index(['racm_snapshot_id', 'process_key']);
        });

        Schema::create('racm_import_tab_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('racm_import_id')->constrained('racm_imports')->cascadeOnDelete();
            $table->string('sheet', 60);
            $table->unsignedInteger('sequence');
            $table->unsignedInteger('row_no');
            $table->string('process_ref')->nullable();
            $table->string('process_key')->nullable();
            $table->json('fields');
            $table->timestamps();

            $table->index(['racm_import_id', 'sheet']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('racm_import_tab_rows');
        Schema::dropIfExists('racm_snapshot_lines');
        Schema::dropIfExists('racm_snapshots');
    }
};
