<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the risk and control matrix (CR-05): a control answering a
 * risk for an account, over the assertions it covers. Write through
 * RacmService so the risk↔control mapping stays in step.
 */
class RacmLine extends Model
{
    use Auditable, BelongsToTenant, HasFactory;

    /** Column => the wording of the client's matrix, in its order. */
    public const ASSERTIONS = [
        'completeness' => 'Completeness',
        'accuracy' => 'Accuracy',
        'classification' => 'Classification',
        'existence_occurrence' => 'Existence & Occurrence',
        'rights_obligations' => 'Rights and Obligations',
        'valuation_allocation' => 'Valuation or Allocation',
        'presentation_disclosure' => 'Presentation & Disclosure',
    ];

    protected $fillable = [
        'tenant_id', 'process_ref', 'process_name', 'financial_statement_item_id',
        'risk_id', 'control_id', 'control_number',
        'completeness', 'accuracy', 'classification', 'existence_occurrence',
        'rights_obligations', 'valuation_allocation', 'presentation_disclosure',
        'source_ref', 'sort_order', 'created_by',
    ];

    protected $casts = [
        'completeness' => 'boolean',
        'accuracy' => 'boolean',
        'classification' => 'boolean',
        'existence_occurrence' => 'boolean',
        'rights_obligations' => 'boolean',
        'valuation_allocation' => 'boolean',
        'presentation_disclosure' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function financialStatementItem(): BelongsTo
    {
        return $this->belongsTo(FinancialStatementItem::class);
    }

    public function risk(): BelongsTo
    {
        return $this->belongsTo(Risk::class);
    }

    public function control(): BelongsTo
    {
        return $this->belongsTo(Control::class);
    }

    /** @return array<int, string> the assertion columns this line covers */
    public function coveredAssertions(): array
    {
        return array_values(array_filter(array_keys(self::ASSERTIONS), fn (string $column) => (bool) $this->{$column}));
    }
}
