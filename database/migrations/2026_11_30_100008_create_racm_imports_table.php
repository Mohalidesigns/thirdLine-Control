<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05 phase 2: a RACM workbook run. The dry run writes these two
     * tables and nothing else. The staged row is also the record of what
     * the workbook last said, which is how a later revision tells "the
     * client changed this" from "we edited it here".
     */
    public function up(): void
    {
        Schema::create('racm_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 30);
            $table->string('source_name');
            $table->string('source_hash', 64)->nullable();
            // The organisation the workbook names, for the operator to check.
            $table->string('source_company')->nullable();
            $table->enum('status', ['Dry Run', 'Committed', 'Failed', 'Discarded'])->default('Dry Run');
            $table->json('entity_ids')->nullable();
            $table->boolean('include_comments')->default(false);
            $table->json('sheets')->nullable();
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_blocked')->default(0);
            $table->unsignedInteger('rows_added')->default(0);
            $table->unsignedInteger('rows_changed')->default(0);
            $table->unsignedInteger('rows_review')->default(0);
            $table->unsignedInteger('rows_unchanged')->default(0);
            $table->unsignedInteger('rows_incomplete')->default(0);
            $table->unsignedInteger('rows_conflicting')->default(0);
            $table->unsignedInteger('controls_total')->default(0);
            $table->unsignedInteger('controls_added')->default(0);
            $table->unsignedInteger('controls_changed')->default(0);
            $table->unsignedInteger('risks_added')->default(0);
            $table->json('diff_report')->nullable();
            $table->json('warnings')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('committed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('racm_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('racm_import_id')->constrained('racm_imports')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('sheet', 60);
            $table->unsignedInteger('row_no');
            $table->string('process_ref')->nullable();
            // Uppercased, no spaces: what a re-import matches on.
            $table->string('process_key')->nullable();
            // As written, per tab, with merged cells resolved.
            $table->json('master')->nullable();
            $table->json('other')->nullable();
            $table->json('differences')->nullable();
            $table->json('comments')->nullable();
            // What the importer made of it.
            $table->json('parsed')->nullable();
            $table->json('conflicts')->nullable();
            $table->json('choices')->nullable();
            $table->json('warnings')->nullable();
            $table->json('missing')->nullable();
            $table->json('blockers')->nullable();
            $table->json('changes')->nullable();
            $table->enum('outcome', ['added', 'changed', 'review', 'unchanged', 'blocked'])->default('added');
            $table->enum('action', ['apply', 'keep'])->default('apply');
            $table->boolean('can_apply')->default(true);
            $table->foreignId('risk_id')->nullable()->constrained('risks')->nullOnDelete();
            $table->foreignId('control_id')->nullable()->constrained('controls')->nullOnDelete();
            $table->foreignId('racm_line_id')->nullable()->constrained('racm_lines')->nullOnDelete();
            $table->timestamps();

            $table->index(['racm_import_id', 'outcome']);
            $table->index('process_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('racm_import_rows');
        Schema::dropIfExists('racm_imports');
    }
};
