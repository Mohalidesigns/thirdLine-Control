<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** CR-05 phase 2: one run of the RACM workbook importer. */
class RacmImport extends Model
{
    use Auditable, BelongsToTenant, HasFactory;

    public const STATUSES = ['Dry Run', 'Committed', 'Failed', 'Discarded'];

    protected $fillable = [
        'tenant_id', 'reference', 'source_name', 'source_hash', 'source_company', 'status',
        'entity_ids', 'account_entities', 'tab_details', 'include_comments', 'sheets',
        'rows_total', 'rows_blocked', 'rows_added', 'rows_changed', 'rows_review',
        'rows_unchanged', 'rows_incomplete', 'rows_conflicting',
        'controls_total', 'controls_added', 'controls_changed', 'risks_added',
        'diff_report', 'warnings', 'error', 'created_by', 'committed_by', 'committed_at',
    ];

    protected $casts = [
        'entity_ids' => 'array',
        'account_entities' => 'array',
        'tab_details' => 'array',
        'include_comments' => 'boolean',
        'sheets' => 'array',
        'diff_report' => 'array',
        'warnings' => 'array',
        'committed_at' => 'datetime',
    ];

    public function rows(): HasMany
    {
        return $this->hasMany(RacmImportRow::class)->orderBy('sequence');
    }

    /** Auditor tabs waiting for the commit that keeps them (phase 4). */
    public function tabRows(): HasMany
    {
        return $this->hasMany(RacmImportTabRow::class)->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function committer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'committed_by');
    }

    public function isCommittable(): bool
    {
        return $this->status === 'Dry Run' && (int) $this->rows_blocked === 0;
    }
}
