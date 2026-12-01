<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * CR-05 phase 4: the matrix as the auditor was given it, frozen. Written
 * only by RacmSnapshotService; never edited or deleted.
 */
class RacmSnapshot extends Model
{
    use Auditable, BelongsToTenant, HasFactory;

    public const SOURCES = ['matrix', 'workbook'];

    protected $fillable = [
        'tenant_id', 'reference', 'name', 'source', 'racm_import_id', 'sheet', 'filters', 'content_hash',
        'auditor', 'sent_on', 'notes', 'lines_count', 'created_by',
    ];

    protected $casts = [
        'filters' => 'array',
        'sent_on' => 'date',
        'lines_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('An auditor snapshot cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('An auditor snapshot cannot be deleted.'));
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RacmSnapshotLine::class)->orderBy('sequence');
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(RacmImport::class, 'racm_import_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
