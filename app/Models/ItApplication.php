<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasNormalisedName;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A system one or more controls depend on (CR-05). */
class ItApplication extends Model
{
    use Auditable, BelongsToTenant, HasFactory, HasNormalisedName;

    /** Workbook wording for "depends on nothing" — never an application. */
    public const NONE = ['', 'n/a', 'na', 'nil', 'none', '-'];

    protected $fillable = ['tenant_id', 'name', 'normalised', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function controls(): BelongsToMany
    {
        return $this->belongsToMany(Control::class, 'control_it_application')->withTimestamps();
    }

    /**
     * Names → ids for the tenant, creating the ones not seen before.
     *
     * @param  array<int, string|null>  $names
     * @return array<int, int>
     */
    public static function idsFor(array $names, int $tenantId): array
    {
        return collect($names)
            ->reject(fn (?string $name) => in_array(static::normalise($name), self::NONE, true))
            ->map(fn (string $name) => static::resolve($name, $tenantId)->id)
            ->unique()
            ->values()
            ->all();
    }
}
