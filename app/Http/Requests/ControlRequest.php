<?php

namespace App\Http\Requests;

use App\Models\Control;
use App\Rules\RichTextRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ControlRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route + policy gate access; rules only here.
    }

    public function rules(): array
    {
        // An amendment that leaves is_icfr out keeps the control's own answer.
        $isIcfr = $this->boolean('is_icfr', (bool) $this->route('control')?->is_icfr);

        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'description_rich' => ['nullable', 'array', new RichTextRule],
            'objective' => ['nullable', 'string'],
            'objective_rich' => ['nullable', 'array', new RichTextRule],
            'type' => ['required', Rule::in(Control::TYPES)],
            'nature' => ['required', Rule::in(Control::NATURES)],
            'category_id' => ['nullable', 'exists:control_categories,id'],
            'coso_component' => ['nullable', Rule::in(Control::COSO_COMPONENTS)],
            'process_id' => ['nullable', 'exists:business_processes,id'],
            'unit_id' => ['nullable', 'exists:organisation_units,id'],
            'department' => ['nullable', 'string', 'max:255'],
            'owner_id' => ['nullable', 'tenant_user'],
            'frequency' => ['required', Rule::in(Control::FREQUENCIES)],
            'test_frequency' => [
                Rule::requiredIf($isIcfr), 'nullable', Rule::in(Control::FREQUENCIES),
                Rule::when($isIcfr, Rule::notIn(['Event-driven'])),
            ],
            'is_icfr' => ['boolean'],
            'is_fraud_control' => ['nullable', 'boolean'],
            'key_spreadsheet' => ['nullable', Rule::in(Control::KEY_SPREADSHEET)],
            'owner_role' => ['nullable', 'string', 'max:255'],
            'it_applications' => ['nullable', 'array', 'max:30'],
            'it_applications.*' => ['string', 'max:120'],
            'legal_entities' => ['nullable', 'array'],
            'legal_entities.*' => ['integer', Rule::exists('entities', 'id')
                ->where('tenant_id', $this->user()->tenant_id)->whereNull('deleted_at')],
            'is_key_control' => ['boolean'],
            'library_level' => ['nullable', Rule::in(['group', 'entity'])],
            'function_grouping' => ['nullable', Rule::in(Control::FUNCTION_GROUPINGS)],
            'control_level' => ['nullable', Rule::in(Control::CONTROL_LEVELS)],
            'is_distributable' => ['boolean'],
            'framework_refs' => ['nullable', 'array'],
            'framework_refs.*' => ['string', 'max:255'],
            'control_documentation' => ['nullable', 'string'],
            'control_documentation_rich' => ['nullable', 'array', new RichTextRule],
            'notes' => ['nullable', 'string'],
            'notes_rich' => ['nullable', 'array', new RichTextRule],
            'change_reason' => [$this->isMethod('put') || $this->isMethod('patch') ? 'required' : 'nullable', 'string', 'max:1000'],
        ];
    }
}
