<?php

namespace App\Modules\Import\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UploadImportChunkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'chunk' => [
                'required',
                'file',
                'max:10240',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'chunk.required' =>
                'An upload chunk is required.',

            'chunk.file' =>
                'The uploaded chunk must be a valid file.',

            'chunk.max' =>
                'The maximum chunk size is 10 MB.',
        ];
    }

    public function attributes(): array
    {
        return [
            'chunk' => 'upload chunk',
        ];
    }
}
