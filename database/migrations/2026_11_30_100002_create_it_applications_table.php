<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: the systems a control depends on ("Ledger, CoreApp, Desk"). Held
     * as rows rather than text so an application's ITGC failure can be
     * traced to every control relying on it.
     */
    public function up(): void
    {
        Schema::create('it_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('normalised', 120);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'normalised']);
        });

        Schema::create('control_it_application', function (Blueprint $table) {
            $table->id();
            $table->foreignId('control_id')->constrained('controls')->cascadeOnDelete();
            $table->foreignId('it_application_id')->constrained('it_applications')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['control_id', 'it_application_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('control_it_application');
        Schema::dropIfExists('it_applications');
    }
};
