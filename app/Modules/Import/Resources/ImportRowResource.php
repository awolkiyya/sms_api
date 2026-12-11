<?php

namespace App\Modules\Import\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ImportRowResource extends JsonResource
{
    /**
     * Transform the import row into an API response.
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'row_number' => (int) $this->row_number,

            'trader' => [
                'tin' => $this->tin,
                'business_name' => $this->business_name,
                'owner_name' => $this->owner_name,
                'phone_number' => $this->phone_number,
            ],

            'validation_status' => $this->validation_status,

            'validation_errors' => $this->validation_errors ?? [],

            'processing_status' => $this->processing_status,

            'processing_error' => $this->processing_error,

            'processed_at' => $this->processed_at?->toISOString(),

            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
