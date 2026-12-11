<?php

namespace App\Modules\Import\Services;

use App\Jobs\ValidateImportFileJob;
use App\Models\AnnualPeriod;
use App\Models\ImportBatch;
use App\Models\ImportUpload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ImportAssemblyService
{
    private const DISK = 'local';

    private const BUFFER_SIZE = 1024 * 1024;

    /**
     * Assemble all uploaded chunks into the original file.
     */
    public function assemble(string $uploadId): ImportUpload
    {
        $upload = ImportUpload::query()
            ->with('chunks')
            ->findOrFail($uploadId);

        /*
        |--------------------------------------------------------------------------
        | Recover Validation Dispatch
        |--------------------------------------------------------------------------
        */

        if ($upload->status === 'COMPLETED') {
            $batch = $upload->importBatch;

            if (!$batch) {
                throw new RuntimeException(
                    'The upload is completed but its import batch does not exist.'
                );
            }

            $this->dispatchValidationIfNeeded($batch);

            return $upload;
        }

        if ($upload->status !== 'ASSEMBLING') {
            throw new RuntimeException(
                'The upload is not ready for assembly.'
            );
        }

        $disk = Storage::disk(self::DISK);

        $chunks = $upload->chunks
            ->sortBy('chunk_index')
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Verify Chunk Count
        |--------------------------------------------------------------------------
        */

        if ($chunks->count() !== (int) $upload->total_chunks) {
            throw new RuntimeException(
                'Some uploaded chunks are missing.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Prepare Assembly Paths
        |--------------------------------------------------------------------------
        */

        $extension = strtolower(
            pathinfo(
                $upload->original_name,
                PATHINFO_EXTENSION
            )
        );

        $extension = preg_replace(
            '/[^a-z0-9]/',
            '',
            $extension
        );

        $fileName = $upload->id
            . ($extension ? ".{$extension}" : '');

        $directory = "imports/{$upload->id}/assembled";

        $assembledPath = "{$directory}/{$fileName}";

        $temporaryPath = "{$assembledPath}.assembling";

        $absolutePath = $disk->path($assembledPath);

        $temporaryAbsolutePath = $disk->path($temporaryPath);

        try {
            /*
            |--------------------------------------------------------------------------
            | Prepare Assembly Directory
            |--------------------------------------------------------------------------
            */

            $parentDirectory = dirname($absolutePath);

            if (
                !is_dir($parentDirectory) &&
                !mkdir($parentDirectory, 0750, true) &&
                !is_dir($parentDirectory)
            ) {
                throw new RuntimeException(
                    'Unable to create the assembly directory.'
                );
            }

            /*
             * Remove an incomplete file from a previous attempt.
             */
            if ($disk->exists($temporaryPath)) {
                $disk->delete($temporaryPath);
            }

            $destination = fopen(
                $temporaryAbsolutePath,
                'wb'
            );

            if ($destination === false) {
                throw new RuntimeException(
                    'Unable to open the temporary assembled file.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Assemble Chunks And Calculate Checksums
            |--------------------------------------------------------------------------
            */

            $totalBytes = 0;

            $hashContext = hash_init('sha256');

            try {
                foreach ($chunks as $index => $chunk) {
                    /*
                     * Verify zero-based chunk order.
                     */
                    if ((int) $chunk->chunk_index !== $index) {
                        throw new RuntimeException(
                            "Chunk {$index} is missing or incorrectly ordered."
                        );
                    }

                    /*
                     * Verify expected chunk size.
                     */
                    $expectedChunkSize = min(
                        (int) $upload->chunk_size,
                        (int) $upload->file_size -
                            ($index * (int) $upload->chunk_size)
                    );

                    if (
                        (int) $chunk->file_size !== $expectedChunkSize
                    ) {
                        throw new RuntimeException(
                            "Chunk {$index} has an invalid recorded size."
                        );
                    }

                    /*
                     * Verify physical chunk file exists.
                     */
                    if (!$disk->exists($chunk->file_path)) {
                        throw new RuntimeException(
                            "Uploaded chunk {$index} is missing."
                        );
                    }

                    $source = $disk->readStream(
                        $chunk->file_path
                    );

                    if (!is_resource($source)) {
                        throw new RuntimeException(
                            "Unable to read uploaded chunk {$index}."
                        );
                    }

                    $chunkBytes = 0;

                    $chunkHash = hash_init('sha256');

                    try {
                        while (!feof($source)) {
                            $buffer = fread(
                                $source,
                                self::BUFFER_SIZE
                            );

                            if ($buffer === false) {
                                throw new RuntimeException(
                                    "Failed reading chunk {$index}."
                                );
                            }

                            if ($buffer === '') {
                                if (!feof($source)) {
                                    throw new RuntimeException(
                                        "Unexpected empty read from chunk {$index}."
                                    );
                                }

                                break;
                            }

                            $length = strlen($buffer);

                            /*
                             * Handle partial writes safely.
                             */
                            $written = 0;

                            while ($written < $length) {
                                $bytes = fwrite(
                                    $destination,
                                    substr($buffer, $written)
                                );

                                if ($bytes === false || $bytes === 0) {
                                    throw new RuntimeException(
                                        'Unable to write the assembled file.'
                                    );
                                }

                                $written += $bytes;
                            }

                            hash_update(
                                $hashContext,
                                $buffer
                            );

                            hash_update(
                                $chunkHash,
                                $buffer
                            );

                            $chunkBytes += $length;

                            $totalBytes += $length;
                        }
                    } finally {
                        fclose($source);
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Verify Individual Chunk
                    |--------------------------------------------------------------------------
                    */

                    $actualChunkChecksum = hash_final($chunkHash);

                    if ($chunkBytes !== $expectedChunkSize) {
                        throw new RuntimeException(
                            "Chunk {$index} has an unexpected physical size."
                        );
                    }

                    if (
                        !$chunk->checksum ||
                        !hash_equals(
                            strtolower($chunk->checksum),
                            $actualChunkChecksum
                        )
                    ) {
                        throw new RuntimeException(
                            "Chunk {$index} checksum verification failed."
                        );
                    }
                }
            } finally {
                if (is_resource($destination)) {
                    fclose($destination);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Verify Complete File
            |--------------------------------------------------------------------------
            */

            if ($totalBytes !== (int) $upload->file_size) {
                throw new RuntimeException(
                    'The assembled file size does not match the original file size.'
                );
            }

            /*
             * Calculate SHA-256 of the complete assembled file.
             */
            $finalChecksum = hash_final($hashContext);

            /*
             * Compare against the original checksum only when supplied.
             */
            $expectedChecksum = $upload->checksum
                ? strtolower($upload->checksum)
                : null;

            if (
                $expectedChecksum !== null &&
                !hash_equals(
                    $expectedChecksum,
                    $finalChecksum
                )
            ) {
                throw new RuntimeException(
                    'The assembled file checksum does not match the original uploaded file checksum.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Promote Temporary File
            |--------------------------------------------------------------------------
            */

            if (!rename(
                $temporaryAbsolutePath,
                $absolutePath
            )) {
                throw new RuntimeException(
                    'Unable to finalize the assembled file.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Create Import Batch And Complete Upload
            |--------------------------------------------------------------------------
            */

            $batch = DB::transaction(function () use (
                $upload,
                $assembledPath,
                $finalChecksum
            ) {
                $lockedUpload = ImportUpload::query()
                    ->whereKey($upload->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                /*
                 * Another worker may have completed this upload.
                 */
                if ($lockedUpload->status === 'COMPLETED') {
                    $existingBatch = $lockedUpload->importBatch;

                    if (!$existingBatch) {
                        throw new RuntimeException(
                            'The completed upload has no associated import batch.'
                        );
                    }

                    return $existingBatch;
                }

                if ($lockedUpload->status !== 'ASSEMBLING') {
                    throw new RuntimeException(
                        'The upload status changed during assembly.'
                    );
                }

                /*
                 * Verify import metadata.
                 */
                $metadata = $lockedUpload->metadata ?? [];

                $annualPeriodId = $metadata['annual_period_id'] ?? null;

                $importType = $metadata['import_type'] ?? null;

                $importMode = $metadata['import_mode'] ?? null;

                if (
                    !$annualPeriodId ||
                    !$importType ||
                    !$importMode
                ) {
                    throw new RuntimeException(
                        'The import upload is missing its import metadata.'
                    );
                }

                /*
                 * Ensure the selected annual period still exists
                 * and is active.
                 */
                $annualPeriod = AnnualPeriod::query()
                    ->whereKey($annualPeriodId)
                    ->where('status', 'ACTIVE')
                    ->first();

                if (!$annualPeriod) {
                    throw new RuntimeException(
                        'The selected annual period is no longer active.'
                    );
                }

                /*
                 * Create the batch only once per upload.
                 */
                $batch = ImportBatch::query()->firstOrCreate(
                    [
                        'upload_id' => $lockedUpload->id,
                    ],
                    [
                        'batch_number' => 'IMP-' . strtoupper(
                            Str::random(10)
                        ),

                        'annual_period_id' => $annualPeriod->id,

                        'import_type' => $importType,

                        'import_mode' => $importMode,

                        'status' => 'VALIDATING',

                        'metadata' => [
                            'original_name' => $lockedUpload->original_name,
                            'file_checksum' => $finalChecksum,
                        ],

                        'imported_by' => $lockedUpload->uploaded_by,
                    ]
                );

                /*
                 * Store the verified calculated checksum.
                 *
                 * If an original checksum was supplied, it has
                 * already been verified above.
                 */
                $lockedUpload->update([
                    'file_path' => $assembledPath,

                    'checksum' => $finalChecksum,

                    'status' => 'COMPLETED',

                    'completed_at' => now(),

                    'error_message' => null,
                ]);

                return $batch;
            });

            /*
            |--------------------------------------------------------------------------
            | Dispatch Automatic Validation
            |--------------------------------------------------------------------------
            */

            $this->dispatchValidationIfNeeded($batch);

            /*
            |--------------------------------------------------------------------------
            | Return Refreshed Upload
            |--------------------------------------------------------------------------
            */

            return ImportUpload::query()
                ->with([
                    'chunks',
                    'importBatch',
                ])
                ->findOrFail($upload->id);

        } catch (Throwable $exception) {
            /*
             * Preserve completed uploads and their final files.
             */
            $currentUpload = ImportUpload::query()
                ->find($upload->id);

            if (
                !$currentUpload ||
                $currentUpload->status !== 'COMPLETED'
            ) {
                $disk->delete($temporaryPath);

                $disk->delete($assembledPath);

                ImportUpload::query()
                    ->whereKey($upload->id)
                    ->where('status', 'ASSEMBLING')
                    ->update([
                        'status' => 'FAILED',

                        'error_message' => mb_substr(
                            $exception->getMessage(),
                            0,
                            5000
                        ),
                    ]);
            }

            throw $exception;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Validation Job Dispatch
    |--------------------------------------------------------------------------
    */

    private function dispatchValidationIfNeeded(
        ImportBatch $batch
    ): void {
        if ($batch->status !== 'VALIDATING') {
            return;
        }

        ValidateImportFileJob::dispatch($batch->id)
            ->onQueue('imports');
    }
}
