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

        return [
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

            'chunk_size' => (int) $this->chunk_size,

            'total_chunks' => $totalChunks,

            'uploaded_chunks' => $uploadedChunksCount,

            'remaining_chunks' => $remainingChunks,

            'upload_progress' => $progress,

            'status' => $this->status,

            'import_batch_status' => $this->whenLoaded(
                'importBatch',
                fn () => $this->importBatch?->status
            ),

            'error_message' => $this->error_message,

            'metadata' => $this->metadata,

            'expires_at' => $this->expires_at?->toISOString(),

            'completed_at' => $this->completed_at?->toISOString(),

            'uploaded_by' => $this->uploaded_by,

            'created_at' => $this->created_at?->toISOString(),

            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
