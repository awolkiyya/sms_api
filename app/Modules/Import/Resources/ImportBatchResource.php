<?php

namespace App\Modules\Import\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ImportBatchResource extends JsonResource
{
    /**
     * Transform the import batch into an API response.
     */
    public function toArray(Request $request): array
    {
        $totalRows = (int) $this->total_rows;
        $validRows = (int) $this->valid_rows;
        $invalidRows = (int) $this->invalid_rows;
        $processedRows = (int) $this->processed_rows;

        $successfulRows = (int) $this->successful_rows;
        $failedRows = (int) $this->failed_rows;
        $skippedRows = (int) $this->skipped_rows;

        $validationProgress = $totalRows > 0
            ? round(
                (($validRows + $invalidRows) / $totalRows) * 100,
                2
            )
            : 0;

        $processingProgress = $validRows > 0
            ? round(
                ($processedRows / $validRows) * 100,
                2
            )
            : 0;

        return [
            'id' => $this->id,

            'batch_number' => $this->batch_number,

            'upload_id' => $this->upload_id,

            'annual_period_id' => $this->annual_period_id,

            'import_type' => $this->import_type,

            'import_mode' => $this->import_mode,

            'status' => $this->status,

            'statistics' => [
                'total_rows' => $totalRows,

                'valid_rows' => $validRows,

                'invalid_rows' => $invalidRows,

                'processed_rows' => $processedRows,

                'successful_rows' => $successfulRows,

                'failed_rows' => $failedRows,

                'skipped_rows' => $skippedRows,

                'pending_rows' => max(
                    0,
                    $validRows - $processedRows
                ),

                'validation_progress' => min(
                    100,
                    $validationProgress
                ),

                'processing_progress' => min(
                    100,
                    $processingProgress
                ),
            ],

            'metadata' => $this->metadata,

            'error_message' => $this->error_message,

            'annual_period' => $this->whenLoaded(
                'annualPeriod',
                fn () => $this->annualPeriod
                    ? [
                        'id' => $this->annualPeriod->id,
                        'name' => $this->annualPeriod->name,
                        'year' => $this->annualPeriod->year,
                        'status' => $this->annualPeriod->status,
                        'start_date' => $this->annualPeriod->start_date?->format('Y-m-d'),
                        'end_date' => $this->annualPeriod->end_date?->format('Y-m-d'),
                    ]
                    : null
            ),

            'upload' => $this->whenLoaded(
                'upload',
                fn () => $this->upload
                    ? new ImportUploadResource($this->upload)
                    : null
            ),

            'imported_by' => $this->whenLoaded(
                'importedBy',
                fn () => $this->importedBy
                    ? [
                        'id' => $this->importedBy->id,
                        'name' => $this->importedBy->name,
                    ]
                    : null
            ),

            'started_at' => $this->started_at?->toISOString(),

            'completed_at' => $this->completed_at?->toISOString(),

            'failed_at' => $this->failed_at?->toISOString(),

            'created_at' => $this->created_at?->toISOString(),

            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
