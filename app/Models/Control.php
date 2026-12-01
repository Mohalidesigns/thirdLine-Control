<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GeneratesReference;
use App\Models\Concerns\HasRichText;
use App\Services\FrequencyResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Control extends Model
{
    use Auditable, BelongsToTenant, GeneratesReference, HasFactory, HasRichText, SoftDeletes;

    public const STATUSES = ['Draft', 'Pending Approval', 'Active', 'Under Review', 'Retired'];

    public const TYPES = ['Preventive', 'Detective', 'Corrective'];

    public const NATURES = ['Manual', 'Automated', 'Hybrid', 'IT-Dependent Manual'];

    public const FREQUENCIES = ['Daily', 'Weekly', 'Monthly', 'Quarterly', 'Semi-annual', 'Annual', 'Event-driven'];

    public const COSO_COMPONENTS = [
        'Control Environment', 'Risk Assessment', 'Control Activities',
        'Information & Communication', 'Monitoring Activities',
    ];

    public const DESIGN_RATINGS = ['Adequate', 'Inadequate', 'Not Assessed'];

    public const OPERATING_RATINGS = ['Effective', 'Partially Effective', 'Ineffective', 'Not Tested'];

    public const OVERALL_RATINGS = ['Strong', 'Moderate', 'Weak'];

    public const FUNCTION_GROUPINGS = ['Identify', 'Protect', 'Detect', 'Respond', 'Recover', 'Govern'];

    public const CONTROL_LEVELS = ['Strategic', 'Operational', 'Transactional'];

    public const KEY_SPREADSHEET = ['Yes', 'No', 'N/A'];

    public const IMPLEMENTATION_STATUSES = [
        'Not Started', 'In Progress', 'Implemented', 'Partially Implemented', 'Not Applicable',
    ];

    protected $fillable = [
        'tenant_id', 'control_ref', 'external_ref', 'title', 'description', 'objective',
        'type', 'nature', 'category_id', 'coso_component', 'process_id', 'unit_id',
        'control_unit_id', 'control_entity_id',
        'department', 'owner_id', 'owner_role', 'frequency', 'frequency_id', 'frequency_raw',
        'source_ref', 'is_control_function', 'test_frequency', 'is_key_control',
        'is_icfr', 'is_fraud_control', 'key_spreadsheet',
        'framework_refs', 'control_documentation', 'notes',
        'design_effectiveness', 'operating_effectiveness', 'overall_rating', 'last_assessed_at',
        'status', 'current_version',
        'library_level', 'parent_control_id', 'function_grouping', 'control_level',
        'implementation_status', 'implementation_progress', 'is_distributable',
        'is_template', 'created_by', 'approved_by', 'approved_at', 'sync_status',
        'return_reason', 'returned_by', 'returned_at',
    ];

    /** Matches the column default, so an unrefreshed model copies cleanly. */
    protected $attributes = ['is_icfr' => false];

    /** Editor.js-backed fields — see HasRichText. */
    protected array $richText = ['description', 'objective', 'control_documentation', 'notes'];

    protected $casts = [
        'is_key_control' => 'boolean',
        'is_icfr' => 'boolean',
        'is_fraud_control' => 'boolean',
        'is_control_function' => 'boolean',
        'is_template' => 'boolean',
        'is_distributable' => 'boolean',
        'framework_refs' => 'array',
        'approved_at' => 'datetime',
        'returned_at' => 'datetime',
        'last_assessed_at' => 'datetime',
        'current_version' => 'integer',
        'implementation_progress' => 'integer',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ControlCategory::class, 'category_id');
    }

    // ── Frequency (CR-03) ────────────────────────────────────────────

    /**
     * The catalogue rhythm. NULL means the legacy `frequency` enum is
     * still the only word on it — the enum is not going anywhere, it is
     * the compatibility surface every existing reader uses (§C.1).
     */
    public function controlFrequency(): BelongsTo
    {
        return $this->belongsTo(ControlFrequency::class, 'frequency_id');
    }

    /**
     * The rhythm this control actually works to, catalogue row first,
     * enum second. Callers that need a period should go through this
     * rather than reading either column directly.
     */
    public function resolvedFrequency(): ?ControlFrequency
    {
        if ($this->frequency_id) {
            return $this->controlFrequency;
        }

        return app(FrequencyResolver::class)->fromLegacy($this->frequency, $this->tenant_id);
    }

    /**
     * How often the control is TESTED, which is not how often it runs. A
     * test frequency wins; without one the two are assumed equal — except
     * on an ICFR control, where that assumption would raise a daily
     * control's test every day. There, unset means not planned (CR-05).
     */
    public function testRhythm(): ?string
    {
        $rhythm = $this->test_frequency ?: ($this->is_icfr ? null : $this->frequency);

        return $rhythm === 'Event-driven' ? null : $rhythm;
    }

    /** The client's own wording where we have it, ours otherwise. */
    public function getFrequencyLabelAttribute(): ?string
    {
        return $this->frequency_raw
            ?: ($this->frequency_id ? $this->controlFrequency?->label : $this->frequency);
    }

    /** The second-line sub-unit that owns this function (CR-03 §D.1). */
    public function controlUnit(): BelongsTo
    {
        return $this->belongsTo(ControlUnit::class, 'control_unit_id');
    }

    /**
     * The single desk this function belongs to, where it belongs to one.
     * NULL on a branch function: that one is a template every branch
     * executes, and its entities come through control_entity_control.
     */
    public function homeEntity(): BelongsTo
    {
        return $this->belongsTo(ControlEntity::class, 'control_entity_id');
    }

    /**
     * CR-03 §C.4: who actually performs this function, resolved the same
     * way ControlTaskService::resolveAssignment() resolves it — the
     * desk's or branch's control officer first, the control's own owner
     * only as a fallback.
     *
     * controls.owner_id is a point-in-time snapshot taken at import. Read
     * on its own it goes stale the moment a desk names a new officer, and
     * shows "Unassigned" for every function imported before anybody was
     * named. The entity is the authority; this accessor says so.
     *
     * Returns null for a branch template function, which is executed by
     * many branches and owned by no single person — the caller should
     * render the entity count instead of a name.
     */
    public function getEffectiveOwnerAttribute(): ?User
    {
        $entity = $this->homeEntity;

        if ($entity) {
            return $entity->defaultOfficer ?? $entity->owner ?? $this->owner;
        }

        return $this->owner;
    }

    /** Controls imported from the departmental checklist workbook. */
    public function scopeControlFunctions(Builder $query): Builder
    {
        return $query->where('is_control_function', true);
    }

    public function process(): BelongsTo
    {
        return $this->belongsTo(BusinessProcess::class, 'process_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(OrganisationUnit::class, 'unit_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ControlVersion::class)->orderByDesc('version_no');
    }

    public function risks(): BelongsToMany
    {
        return $this->belongsToMany(Risk::class, 'risk_control_map')
            ->withPivot(['contribution_weight', 'mapped_by', 'mapped_at'])
            ->withTimestamps();
    }

    /** Matrix rows this control appears on (CR-05). */
    public function racmLines(): HasMany
    {
        return $this->hasMany(RacmLine::class);
    }

    /** Systems this control depends on (CR-05). */
    public function itApplications(): BelongsToMany
    {
        return $this->belongsToMany(ItApplication::class, 'control_it_application')->withTimestamps();
    }

    /** Legal entities this control operates for (CR-05). */
    public function legalEntities(): BelongsToMany
    {
        return $this->belongsToMany(Entity::class, 'control_legal_entity')->withTimestamps();
    }

    public function testScripts(): HasMany
    {
        return $this->hasMany(TestScript::class);
    }

    public function activeTestScript(): ?TestScript
    {
        return $this->testScripts()->where('status', 'Active')->orderByDesc('version_no')->first();
    }

    public function testInstances(): HasMany
    {
        return $this->hasMany(TestInstance::class);
    }

    /** Continuous monitoring rules testing this control (12.4). */
    public function monitoringRules(): HasMany
    {
        return $this->hasMany(MonitoringRule::class);
    }

    public function effectivenessRatings(): HasMany
    {
        return $this->hasMany(EffectivenessRating::class);
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(ControlAssessment::class)->latest();
    }

    /**
     * Overall score derived from the latest design + operating assessments:
     * Adequate + Effective = Strong; any Inadequate/Ineffective = Weak;
     * anything else assessed = Moderate; unassessed = null.
     */
    public function deriveOverallRating(): ?string
    {
        $design = $this->design_effectiveness;
        $operating = $this->operating_effectiveness;

        if ($design === 'Not Assessed' && in_array($operating, ['Not Tested', null], true)) {
            return null;
        }

        if ($design === 'Inadequate' || $operating === 'Ineffective') {
            return 'Weak';
        }

        if ($design === 'Adequate' && $operating === 'Effective') {
            return 'Strong';
        }

        return 'Moderate';
    }

    public function exceptions(): HasMany
    {
        return $this->hasMany(ControlException::class);
    }

    /** Framework requirements this control claims to satisfy (Phase 8). */
    public function requirementMappings(): HasMany
    {
        return $this->hasMany(ControlRequirementMap::class);
    }

    public function requirements(): BelongsToMany
    {
        return $this->belongsToMany(FrameworkRequirement::class, 'control_requirement_map', 'control_id', 'requirement_id')
            ->withPivot(['coverage', 'mapped_by', 'mapped_at', 'approved_by', 'approved_at'])
            ->withTimestamps();
    }

    public function latestPublishedRating(): ?EffectivenessRating
    {
        return $this->effectivenessRatings()
            ->where('status', 'Published')
            ->orderByDesc('approved_at')
            ->first();
    }

    /**
     * What this platform itself last concluded: a published test rating or
     * an assessment of the control, whichever is later (CR-05 phase 4). A
     * client's own statement is never one of these.
     *
     * @param  'design'|'operating'  $dimension
     * @return array{value: string, kind: 'tested'|'assessed', at: ?string, key: string, period: ?string}|null
     */
    public function ownRating(string $dimension): ?array
    {
        $column = "{$dimension}_effectiveness";
        $published = $this->relationLoaded('effectivenessRatings')
            ? $this->effectivenessRatings->where('status', 'Published')->sortByDesc('approved_at')->first()
            : $this->latestPublishedRating();
        $unrated = [null, '', 'Not Tested', 'Not Assessed'];

        $tested = $published && ! in_array($published->{$column}, $unrated, true) ? [
            'value' => $published->{$column}, 'kind' => 'tested',
            'at' => $published->approved_at?->toDateTimeString(),
            'key' => "rating-{$published->id}", 'period' => $published->period_label,
        ] : null;
        $assessed = ! in_array($this->{$column}, $unrated, true) ? [
            'value' => $this->{$column}, 'kind' => 'assessed',
            'at' => $this->last_assessed_at?->toDateTimeString(),
            'key' => 'assessed-'.($this->last_assessed_at?->timestamp ?? 0), 'period' => null,
        ] : null;

        return $tested && $assessed
            ? ($assessed['at'] > $tested['at'] ? $assessed : $tested)
            : ($tested ?? $assessed);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'Active');
    }

    /** Controls with no mapped risk — orphan controls (FR-2.5). */
    public function scopeOrphans(Builder $query): Builder
    {
        return $query->whereDoesntHave('risks')->where('is_template', false);
    }

    // ── Internal control structure (CR2-A) ───────────────────────────

    /** Control-universe entities this control is attached to. */
    public function controlEntities(): BelongsToMany
    {
        return $this->belongsToMany(ControlEntity::class, 'control_entity_control')
            ->withPivot(['id', 'tenant_id', 'is_key'])
            ->withTimestamps();
    }

    /** Cross-functional stakeholder units (owner / co_owner / contributor / consulted). */
    public function stakeholders(): HasMany
    {
        return $this->hasMany(ControlStakeholder::class);
    }

    // ── Group vs entity library (Phase 9.1) ──────────────────────────

    /** The group master this entity control was distributed from. */
    public function parentControl(): BelongsTo
    {
        return $this->belongsTo(Control::class, 'parent_control_id');
    }

    /** Entity instances created by distributing this group control. */
    public function entityInstances(): HasMany
    {
        return $this->hasMany(Control::class, 'parent_control_id');
    }

    public function distributions(): HasMany
    {
        return $this->hasMany(ControlDistribution::class);
    }

    public function isGroupControl(): bool
    {
        return $this->library_level === 'group';
    }

    public function scopeGroupLevel(Builder $query): Builder
    {
        return $query->where('library_level', 'group');
    }
}
