<?php

namespace App\Http\Requests;

use App\Modules\ClientPortal\Application\PortalClientMessages;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordManualAttributionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return app(PortalClientMessages::class)->validationMessages('attribution');
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'source' => [
                'required',
                'string',
                'max:120',
                Rule::in(array_values(array_unique([
                    ...config('attribution.manual_sources', []),
                    ...config('attribution.portal_sources', []),
                ]))),
            ],
            'source_detail' => ['nullable', 'string', 'max:500'],
            'return_to' => ['sometimes', 'string', 'in:profile'],
        ];
    }
}
