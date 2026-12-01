<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasNormalisedName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A financial statement line item (FSLI) the RACM is scoped by (CR-05). */
class FinancialStatementItem extends Model
{
    use Auditable, BelongsToTenant, HasFactory, HasNormalisedName;

    public const STATEMENTS = ['balance_sheet', 'income_statement', 'disclosure', 'process'];

    protected $fillable = [
        'tenant_id', 'code', 'name', 'normalised', 'statement', 'is_significant',
        'materiality_basis', 'significance_set_by', 'significance_set_at', 'sort_order', 'is_active',
    ];

    protected $casts = [
        'is_significant' => 'boolean',
        'is_active' => 'boolean',
        'significance_set_at' => 'datetime',
        'sort_order' => 'integer',
    ];

    public function racmLines(): HasMany
    {
        return $this->hasMany(RacmLine::class);
    }

    /** Who decided whether the account is significant (phase 4). */
    public function significanceSetter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'significance_set_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
