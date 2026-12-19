<?php

namespace App\Modules\Import\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ImportUploadResource extends JsonResource
{
    /**
     * Transform the upload into an API response.
     */
    public function toArray(Request $request): array
    {
        $totalChunks = (int) $this->total_chunks;

        $uploadedChunksCount = null;

        if (isset($this->chunks_count)) {
            $uploadedChunksCount = (int) $this->chunks_count;
        } elseif ($this->relationLoaded('chunks')) {
            $uploadedChunksCount = $this->chunks->count();
        }

        $isCancelled = $this->status === 'CANCELLED';

        if ($isCancelled) {
            $uploadedChunksCount = 0;
        }

        $remainingChunks = $uploadedChunksCount !== null
            ? max(0, $totalChunks - $uploadedChunksCount)
            : null;

        $progress = null;

        if ($uploadedChunksCount !== null) {
            $progress = $totalChunks > 0
                ? min(
                    100,
                    round(
                        ($uploadedChunksCount / $totalChunks) * 100,
                        2
                    )
                )
                : 0;
        }

        $importBatch = $this->whenLoaded('importBatch');

        $importStatistics = null;

        if ($this->relationLoaded('importBatch') && $this->importBatch) {
            $batch = $this->importBatch;

            $importStatistics = [
                'total_rows' => (int) $batch->total_rows,

                'valid_rows' => (int) $batch->valid_rows,

                'invalid_rows' => (int) $batch->invalid_rows,

                'processed_rows' => (int) $batch->processed_rows,

                'successful_rows' => (int) $batch->successful_rows,

                'failed_rows' => (int) $batch->failed_rows,

                'skipped_rows' => (int) $batch->skipped_rows,

                'unique_valid_traders' => isset($batch->unique_valid_traders)
                    ? (int) $batch->unique_valid_traders
                    : null,
            ];
        }

        return [
            /*
            |--------------------------------------------------------------------------
            | Upload Information
            |--------------------------------------------------------------------------
            */

            'id' => $this->id,

            'import_batch_id' => $this->whenLoaded(
                'importBatch',
                fn () => $this->importBatch?->id
            ),

            'original_name' => $this->original_name,

            'disk' => $this->disk,

            'mime_type' => $this->mime_type,

            'file_size' => (int) $this->file_size,

            'file_size_mb' => round(
                ((int) $this->file_size) / 1024 / 1024,
                2
            ),

            'checksum' => $this->checksum,

            /*
            |--------------------------------------------------------------------------
            | Chunk Upload Progress
            |--------------------------------------------------------------------------
            */

            'chunk_size' => (int) $this->chunk_size,

            'total_chunks' => $totalChunks,

            'uploaded_chunks' => $uploadedChunksCount,

            'remaining_chunks' => $remainingChunks,

            'upload_progress' => $progress,

            /*
            |--------------------------------------------------------------------------
            | Upload and Import Status
            |--------------------------------------------------------------------------
            */

            'status' => $this->status,

            'import_batch_status' => $this->whenLoaded(
                'importBatch',
                fn () => $this->importBatch?->status
            ),

            /*
            |--------------------------------------------------------------------------
            | Import Statistics
            |--------------------------------------------------------------------------
            */

            'import_statistics' => $importStatistics,

            /*
            |--------------------------------------------------------------------------
            | Errors and Metadata
            |--------------------------------------------------------------------------
            */

            'error_message' => $this->error_message,

            'metadata' => $this->metadata,

            /*
            |--------------------------------------------------------------------------
            | Timestamps and Ownership
            |--------------------------------------------------------------------------
            */

            'expires_at' => $this->expires_at?->toISOString(),

            'completed_at' => $this->completed_at?->toISOString(),

            'uploaded_by' => $this->uploaded_by,

            'created_at' => $this->created_at?->toISOString(),

            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
