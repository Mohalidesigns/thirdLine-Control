<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\GeneratesReference;
use App\Models\Concerns\HasRichText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class ControlException extends Model
{
    use Auditable, BelongsToTenant, GeneratesReference, HasFactory, HasRichText, SoftDeletes;

    public const STATUSES = ['Open', 'Assigned', 'In Progress', 'Remediated', 'Verified-Closed', 'Risk Accepted'];

    public const SEVERITIES = ['Critical', 'High', 'Medium', 'Low'];

    public const OPEN_STATUSES = ['Open', 'Assigned', 'In Progress', 'Remediated'];

    /**
     * IC-DM-02: ICFR deficiency classification, kept beside severity.
     * Severity says how bad; the classification is the reporting grade.
     */
    public const DEFICIENCY_CLASSIFICATIONS = [
        'control_deficiency' => 'Control deficiency',
        'significant_deficiency' => 'Significant deficiency',
        'material_weakness' => 'Material weakness',
    ];

    protected $table = 'control_exceptions';

    protected $fillable = [
        'tenant_id', 'reference', 'source_type', 'source_id', 'external_ref', 'control_id', 'risk_id',
        'check_result_id', 'title', 'description', 'root_cause', 'severity', 'deficiency_classification',
        'owner_id', 'responsible_party_id', 'unit_id', 'raised_by',
        'date_raised', 'target_closure_date', 'status', 'remediation_plan',
        'remediated_at', 'remediated_by', 'verification_method', 'verified_by',
        'verified_at', 'closure_notes', 'risk_acceptance_reason', 'risk_accepted_by',
        'risk_acceptance_expiry', 'age_days', 'is_overdue', 'is_recurring',
        'recurrence_of_exception_id', 'extension_count',
        // CR-01 denormalised caches — maintained by ExceptionEscalationService,
        // never the source of truth (the exception_escalations rows are).
        'escalation_status', 'first_escalated_at', 'last_response_at',
        'open_escalation_count', 'is_response_overdue', 'closure_type',
        // Run-level monitoring exceptions: the rule that raised it, and how
        // often later runs have seen the same failure while it stayed open.
        'monitoring_rule_id', 'last_monitoring_run_id', 'last_seen_at', 'occurrence_count',
    ];

    /** Editor.js-backed fields — see HasRichText. */
    protected array $richText = ['description', 'root_cause', 'remediation_plan', 'closure_notes', 'risk_acceptance_reason'];

    protected $casts = [
        'date_raised' => 'date',
        'target_closure_date' => 'date',
        'remediated_at' => 'datetime',
        'verified_at' => 'datetime',
        'risk_acceptance_expiry' => 'date',
        'age_days' => 'integer',
        'is_overdue' => 'boolean',
        'is_recurring' => 'boolean',
        'extension_count' => 'integer',
        'first_escalated_at' => 'datetime',
        'last_response_at' => 'datetime',
        'open_escalation_count' => 'integer',
        'is_response_overdue' => 'boolean',
        'last_seen_at' => 'datetime',
        'occurrence_count' => 'integer',
    ];

    public function control(): BelongsTo
    {
        return $this->belongsTo(Control::class);
    }

    public function risk(): BelongsTo
    {
        return $this->belongsTo(Risk::class);
    }

    public function checkResult(): BelongsTo
    {
        return $this->belongsTo(CheckResult::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function responsibleParty(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_party_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(OrganisationUnit::class, 'unit_id');
    }

    public function raisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(ExceptionActivity::class, 'exception_id')->latest();
    }

    public function compensatingControls(): HasMany
    {
        return $this->hasMany(CompensatingControl::class, 'exception_id');
    }

    public function escalationEvents(): HasMany
    {
        return $this->hasMany(EscalationEvent::class, 'exception_id');
    }

    public function recurrenceOf(): BelongsTo
    {
        return $this->belongsTo(ControlException::class, 'recurrence_of_exception_id');
    }

    /** CR-01: the addressed departmental escalations issued on this exception. */
    public function escalations(): HasMany
    {
        return $this->hasMany(ExceptionEscalation::class, 'exception_id');
    }

    public function escalationResponses(): HasMany
    {
        return $this->hasMany(ExceptionResponse::class, 'exception_id');
    }

    public function escalationActions(): HasMany
    {
        return $this->hasMany(ExceptionAction::class, 'exception_id');
    }

    /** CR-01 (R-D): escalations that still block Verified-Closed. */
    public function openEscalations(): HasMany
    {
        return $this->escalations()->whereIn('status', ExceptionEscalation::OPEN_STATUSES);
    }

    /** IC-DM-05: retests raised to validate this exception's remediation. */
    public function retests(): HasMany
    {
        return $this->hasMany(TestInstance::class, 'retest_of_exception_id');
    }

    public function latestRetest(): HasOne
    {
        return $this->hasOne(TestInstance::class, 'retest_of_exception_id')->latestOfMany();
    }

    /** A control-linked exception can only be closed once a retest passes. */
    public function requiresRetest(): bool
    {
        return $this->control_id !== null;
    }

    /**
     * Why Verified-Closed is blocked by the retest gate, or null when the
     * latest linked retest has passed (or none is required).
     */
    public function retestBlockReason(): ?string
    {
        if (! $this->requiresRetest()) {
            return null;
        }

        $retest = $this->retests()->withoutGlobalScopes()->latest('id')->first();

        if ($retest === null) {
            return 'A retest must pass before this exception can be verified and closed. Request a retest first.';
        }

        if (! $retest->isLocked()) {
            return "Retest {$retest->reference} is {$retest->status}. It must be reviewed and pass before closure.";
        }

        if (! $retest->retestPassed()) {
            return "Retest {$retest->reference} did not pass. Remediate again and request a new retest.";
        }

        return null;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /** The latest extension request, if no decision has been recorded since. */
    public function pendingExtensionRequest(): ?ExceptionActivity
    {
        $latest = $this->activities()
            ->whereIn('activity_type', ['Extension Request', 'Extension Decision'])
            ->reorder('id', 'desc')
            ->first();

        return $latest?->activity_type === 'Extension Request' ? $latest : null;
    }

    /**
     * A starting suggestion only — the user's choice always wins. Critical
     * on a key control points at a material weakness; Critical elsewhere or
     * High on a key control at a significant deficiency; the rest at a
     * control deficiency.
     */
    public static function suggestDeficiencyClassification(?string $severity, bool $keyControl = false): ?string
    {
        return match (true) {
            $severity === null => null,
            $severity === 'Critical' && $keyControl => 'material_weakness',
            $severity === 'Critical', $severity === 'High' && $keyControl => 'significant_deficiency',
            default => 'control_deficiency',
        };
    }

    public static function deficiencyClassificationOptions(): array
    {
        return collect(self::DEFICIENCY_CLASSIFICATIONS)
            ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->open()->where('is_overdue', true);
    }

    public function logActivity(string $type, ?string $from = null, ?string $to = null, ?string $note = null): ExceptionActivity
    {
        return $this->activities()->create([
            'activity_type' => $type,
            'actor_id' => auth()->id(),
            'from_value' => $from,
            'to_value' => $to,
            'note' => $note,
        ]);
    }
}
