<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CR-05: the auditor and sent date of a snapshot, recorded after it was
 * kept. Added to, never edited or deleted: the newest note is the one shown.
 */
class RacmSnapshotNote extends Model
{
    use Auditable, BelongsToTenant;

    protected $fillable = ['tenant_id', 'racm_snapshot_id', 'auditor', 'sent_on', 'note', 'created_by'];

    protected $casts = ['sent_on' => 'date'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('A snapshot note cannot be changed. Add another.'));
        static::deleting(fn () => throw new \LogicException('A snapshot note cannot be deleted.'));
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(RacmSnapshot::class, 'racm_snapshot_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
