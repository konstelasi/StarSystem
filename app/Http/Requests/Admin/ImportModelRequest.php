<?php

namespace App\Http\Requests\Admin;

use App\Concerns\ModelIdentityRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ImportModelRequest extends FormRequest
{
    use ModelIdentityRules;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['nullable', 'required_without:text', 'file', 'extensions:json', 'max:1024'],
            // An answer pasted from an AI assistant, instead of a file.
            'text' => ['nullable', 'required_without:file', 'string', 'max:200000'],
            'slug' => $this->slugRules(required: false),
            'label' => $this->labelRules(required: false),
            'leave_out_links' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required_without' => 'Choose a file or paste the answer.',
            'text.required_without' => 'Choose a file or paste the answer.',
        ];
    }
}
