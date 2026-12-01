<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CR-05: rhythms the RACM uses that no existing cycle can express —
     * every 2 days, every 2 years, every 3 years. Rows and aliases come
     * from ControlFrequencySeeder, which every deploy runs.
     */
    private const ORIGINAL = [
        'daily', 'weekly', 'monthly', 'quarterly', 'semiannual', 'annual',
        'continuous', 'event',
    ];

    private const ADDED = ['every_2_days', 'biennial', 'triennial'];

    public function up(): void
    {
        Schema::table('control_frequencies', function (Blueprint $table) {
            $table->enum('cycle', [...self::ORIGINAL, ...self::ADDED])->change();
        });
    }

    /** Remapped to the nearest original cycle before the enum narrows. */
    public function down(): void
    {
        DB::table('control_frequencies')->where('cycle', 'every_2_days')->update(['cycle' => 'daily']);
        DB::table('control_frequencies')->whereIn('cycle', ['biennial', 'triennial'])->update(['cycle' => 'annual']);

        Schema::table('control_frequencies', function (Blueprint $table) {
            $table->enum('cycle', self::ORIGINAL)->change();
        });
    }
};
