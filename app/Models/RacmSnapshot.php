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

    /** Added later, newest first. The snapshot's own columns never change. */
    public function annotations(): HasMany
    {
        return $this->hasMany(RacmSnapshotNote::class)->orderByDesc('id');
    }

    /**
     * Who it went to and when: as kept, or else as the newest note says.
     *
     * @return array{auditor: ?string, sent_on: ?string, recorded_later: bool, recorded_by: ?string, recorded_at: ?string}
     */
    public function delivery(): array
    {
        $note = $this->annotations->first(fn (RacmSnapshotNote $n) => $n->auditor !== null || $n->sent_on !== null);
        $later = $note !== null && ($this->auditor === null || $this->sent_on === null);

        return [
            'auditor' => $this->auditor ?? $note?->auditor,
            'sent_on' => ($this->sent_on ?? $note?->sent_on)?->toDateString(),
            'recorded_later' => $later,
            'recorded_by' => $later ? $note->creator?->name : null,
            'recorded_at' => $later ? $note->created_at?->toDateString() : null,
        ];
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
