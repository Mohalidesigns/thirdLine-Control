<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: a risk nobody has scored is NULL, not 3 × 3. The old default
     * put an unassessed risk on the heatmap as a Moderate 9 and let it
     * breach appetite on a number no person ever chose. Existing rows are
     * untouched — a genuine 9 and a defaulted 9 cannot be told apart.
     */
    public function up(): void
    {
        Schema::table('risks', function (Blueprint $table) {
            $table->unsignedTinyInteger('inherent_likelihood')->nullable()->default(null)->change();
            $table->unsignedTinyInteger('inherent_impact')->nullable()->default(null)->change();
            $table->unsignedTinyInteger('inherent_rating')->nullable()->default(null)->change();
        });
    }

    /** Refuses rather than inventing scores for unassessed risks. */
    public function down(): void
    {
        $unassessed = DB::table('risks')->whereNull('inherent_rating')->count();

        if ($unassessed > 0) {
            throw new RuntimeException(sprintf(
                'Cannot roll back: %d risk(s) have no inherent score, and the old columns cannot hold that. '
                .'Assess or remove them first.',
                $unassessed,
            ));
        }

        Schema::table('risks', function (Blueprint $table) {
            $table->unsignedTinyInteger('inherent_likelihood')->default(3)->nullable(false)->change();
            $table->unsignedTinyInteger('inherent_impact')->default(3)->nullable(false)->change();
            $table->unsignedTinyInteger('inherent_rating')->default(9)->nullable(false)->change();
        });
    }
};
