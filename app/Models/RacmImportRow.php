<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CR-05 phase 2: one staged matrix row. Reached only through its import,
 * which carries the tenant scope.
 */
class RacmImportRow extends Model
{
    use HasFactory;

    public const OUTCOMES = ['added', 'changed', 'review', 'unchanged', 'blocked'];

    protected $fillable = [
        'racm_import_id', 'sequence', 'sheet', 'row_no', 'process_ref', 'process_key',
        'master', 'other', 'differences', 'comments',
        'parsed', 'conflicts', 'choices', 'warnings', 'missing', 'blockers', 'changes',
        'outcome', 'action', 'can_apply', 'risk_id', 'control_id', 'racm_line_id',
    ];

    protected $casts = [
        'master' => 'array',
        'other' => 'array',
        'differences' => 'array',
        'comments' => 'array',
        'parsed' => 'array',
        'conflicts' => 'array',
        'choices' => 'array',
        'warnings' => 'array',
        'missing' => 'array',
        'blockers' => 'array',
        'changes' => 'array',
        'can_apply' => 'boolean',
        'sequence' => 'integer',
        'row_no' => 'integer',
    ];

    public function import(): BelongsTo
    {
        return $this->belongsTo(RacmImport::class, 'racm_import_id');
    }
}
