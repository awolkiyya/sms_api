<?php

namespace App\Modules\Import\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompleteImportUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'checksum' => [
                'nullable',
                'string',
                'size:64',
                'regex:/\A[a-fA-F0-9]{64}\z/',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'checksum.size' =>
                'The SHA-256 checksum must contain exactly 64 characters.',

            'checksum.regex' =>
                'The checksum must be a valid SHA-256 hexadecimal value.',
        ];
    }

    public function attributes(): array
    {
        return [
            'checksum' => 'file checksum',
        ];
    }
}
