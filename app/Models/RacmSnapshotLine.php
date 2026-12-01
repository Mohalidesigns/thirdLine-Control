<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CR-05 phase 4: one frozen matrix row. Reached only through its snapshot,
 * which carries the tenant scope. `fields` uses RacmWorkbookReader's field
 * names, so a snapshot and a workbook row compare directly.
 */
class RacmSnapshotLine extends Model
{
    protected $fillable = [
        'racm_snapshot_id', 'sequence', 'process_ref', 'process_key',
        'racm_line_id', 'control_id', 'row_no', 'fields',
    ];

    protected $casts = [
        'fields' => 'array',
        'sequence' => 'integer',
        'row_no' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('An auditor snapshot cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('An auditor snapshot cannot be deleted.'));
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(RacmSnapshot::class, 'racm_snapshot_id');
    }
}
