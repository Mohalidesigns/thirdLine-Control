<?php

namespace App\Http\Requests;

use App\Models\RacmLine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RacmLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $tenantId = $this->user()->tenant_id;
        $mine = fn (string $table) => Rule::exists($table, 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at');

        return [
            'risk_id' => $creating ? ['required', $mine('risks')] : ['prohibited'],
            'control_id' => $creating ? ['required', $mine('controls')] : ['prohibited'],
            // A name, so an account not seen before can be added here.
            'account' => ['nullable', 'string', 'max:190'],
            'assertions' => ['present', 'array'],
            'assertions.*' => [Rule::in(array_keys(RacmLine::ASSERTIONS))],
            'process_ref' => ['nullable', 'string', 'max:40'],
            'process_name' => ['nullable', 'string', 'max:255'],
            'control_number' => ['nullable', 'string', 'max:60'],
        ];
    }
}
