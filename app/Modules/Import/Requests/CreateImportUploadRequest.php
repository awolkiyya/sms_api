<?php

namespace App\Modules\Import\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateImportUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'annual_period_id' => [
                'required',
                'uuid',
                Rule::exists('annual_periods', 'id')
                    ->where('status', 'ACTIVE'),
            ],

            'import_type' => [
                'required',
                Rule::in([
                    'MASTER',
                    'PAID',
                    'UNPAID',
                ]),
            ],

            'import_mode' => [
                'required',
                Rule::in([
                    'FULL',
                    'INCREMENTAL',
                ]),
            ],

            'original_name' => [
                'required',
                'string',
                'max:255',
            ],

            'file_size' => [
                'required',
                'integer',
                'min:1',
                'max:1073741824',
            ],

            'mime_type' => [
                'nullable',
                'string',
                'max:150',
            ],

            'checksum' => [
                'nullable',
                'string',
                'size:64',
                'regex:/\A[a-fA-F0-9]{64}\z/',
            ],

            'chunk_size' => [
                'nullable',
                'integer',
                'min:1048576',
                'max:10485760',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'annual_period_id.exists' =>
                'The selected annual period does not exist or is not active.',

            'import_type.in' =>
                'The import type must be MASTER, PAID, or UNPAID.',

            'import_mode.in' =>
                'The import mode must be FULL or INCREMENTAL.',

            'file_size.max' =>
                'The maximum permitted import file size is 1 GB.',

            'checksum.regex' =>
                'The checksum must be a valid SHA-256 hexadecimal value.',

            'chunk_size.min' =>
                'The minimum chunk size is 1 MB.',

            'chunk_size.max' =>
                'The maximum chunk size is 10 MB.',
        ];
    }

    public function attributes(): array
    {
        return [
            'annual_period_id' => 'annual period',
            'import_type' => 'import type',
            'import_mode' => 'import mode',
            'original_name' => 'file name',
            'file_size' => 'file size',
            'mime_type' => 'file type',
            'checksum' => 'file checksum',
            'chunk_size' => 'chunk size',
        ];
    }
}
