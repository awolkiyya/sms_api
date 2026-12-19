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

    private const ALLOWED_IMPORT_TYPES = [
        'MASTER',
        'PAID',
        'UNPAID',
    ];

    private const ALLOWED_IMPORT_MODES = [
        'FULL',
        'INCREMENTAL',
    ];

    /*
    |--------------------------------------------------------------------------
    | Assemble Uploaded File
    |--------------------------------------------------------------------------
    */

    public function assemble(string $uploadId): ImportUpload
    {
        $upload = ImportUpload::query()
            ->with('chunks')
            ->findOrFail($uploadId);

        /*
         * Always use the configured upload disk.
         */
        if ($upload->disk !== self::DISK) {
            throw new RuntimeException(
                'The upload is stored on an unsupported storage disk.'
            );
        }

        $disk = Storage::disk(self::DISK);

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

        /*
        |--------------------------------------------------------------------------
        | Validate Upload Metadata
        |--------------------------------------------------------------------------
        */

        $metadata = $upload->metadata ?? [];

        if (!is_array($metadata)) {
            throw new RuntimeException(
                'The import upload metadata is invalid.'
            );
        }

        $annualPeriodId = $metadata['annual_period_id'] ?? null;

        $importType = $metadata['import_type'] ?? null;

        $importMode = $metadata['import_mode'] ?? null;

        if (!$annualPeriodId) {
            throw new RuntimeException(
                'The annual period is missing from the import upload metadata.'
            );
        }

        if (!in_array(
            $importType,
            self::ALLOWED_IMPORT_TYPES,
            true
        )) {
            throw new RuntimeException(
                'The import type in the upload metadata is invalid.'
            );
        }

        if (!in_array(
            $importMode,
            self::ALLOWED_IMPORT_MODES,
            true
        )) {
            throw new RuntimeException(
                'The import mode in the upload metadata is invalid.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Verify Upload Configuration
        |--------------------------------------------------------------------------
        */

        $fileSize = (int) $upload->file_size;

        $chunkSize = (int) $upload->chunk_size;

        $totalChunks = (int) $upload->total_chunks;

        if (
            $fileSize < 1 ||
            $chunkSize < 1 ||
            $totalChunks < 1
        ) {
            throw new RuntimeException(
                'The upload contains invalid file or chunk configuration.'
            );
        }

        $expectedTotalChunks = (int) ceil(
            $fileSize / $chunkSize
        );

        if ($totalChunks !== $expectedTotalChunks) {
            throw new RuntimeException(
                'The expected number of upload chunks is inconsistent.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Verify Chunk Count
        |--------------------------------------------------------------------------
        */

        $chunks = $upload->chunks
            ->sortBy('chunk_index')
            ->values();

        if ($chunks->count() !== $totalChunks) {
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
             * Remove incomplete temporary output from an earlier attempt.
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
                     * Verify zero-based chunk ordering.
                     */
                    if ((int) $chunk->chunk_index !== $index) {
                        throw new RuntimeException(
                            "Chunk {$index} is missing or incorrectly ordered."
                        );
                    }

                    /*
                     * Calculate exact expected chunk size.
                     */
                    $expectedChunkSize = min(
                        $chunkSize,
                        $fileSize - ($index * $chunkSize)
                    );

                    if (
                        (int) $chunk->file_size !==
                        $expectedChunkSize
                    ) {
                        throw new RuntimeException(
                            "Chunk {$index} has an invalid recorded size."
                        );
                    }

                    /*
                     * Verify the expected private storage path.
                     *
                     * This prevents a modified database path from
                     * referencing an unrelated file.
                     */
                    $expectedChunkPath =
                        "imports/{$upload->id}/chunks/{$index}.part";

                    if (
                        !$chunk->file_path ||
                        $chunk->file_path !== $expectedChunkPath
                    ) {
                        throw new RuntimeException(
                            "Chunk {$index} has an invalid storage path."
                        );
                    }

                    /*
                     * Verify physical chunk exists.
                     */
                    if (!$disk->exists($expectedChunkPath)) {
                        throw new RuntimeException(
                            "Uploaded chunk {$index} is missing."
                        );
                    }

                    $source = $disk->readStream(
                        $expectedChunkPath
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

                            /*
                             * Update whole-file checksum.
                             */
                            hash_update(
                                $hashContext,
                                $buffer
                            );

                            /*
                             * Update individual chunk checksum.
                             */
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

                    $actualChunkChecksum = hash_final(
                        $chunkHash
                    );

                    if ($chunkBytes !== $expectedChunkSize) {
                        throw new RuntimeException(
                            "Chunk {$index} has an unexpected physical size."
                        );
                    }

                    if (
                        !$chunk->checksum ||
                        !preg_match(
                            '/\A[a-f0-9]{64}\z/i',
                            (string) $chunk->checksum
                        ) ||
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

            if ($totalBytes !== $fileSize) {
                throw new RuntimeException(
                    'The assembled file size does not match the original file size.'
                );
            }

            /*
             * Calculate SHA-256 of the complete assembled file.
             */
            $finalChecksum = hash_final($hashContext);

            /*
             * Verify original checksum when supplied.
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
                $finalChecksum,
                $annualPeriodId,
                $importType,
                $importMode
            ): ImportBatch {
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
                 * Verify annual period remains active.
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
                 *
                 * A unique database constraint on upload_id is
                 * required for final concurrency protection.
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
                 * Verify an existing batch belongs to this upload
                 * and matches its import configuration.
                 */
                if (
                    (string) $batch->annual_period_id !==
                        (string) $annualPeriod->id ||
                    $batch->import_type !== $importType ||
                    $batch->import_mode !== $importMode
                ) {
                    throw new RuntimeException(
                        'The existing import batch does not match the upload metadata.'
                    );
                }

                /*
                 * Persist verified assembled file information.
                 */
                $lockedUpload->update([
                    'file_path' => $assembledPath,

                    'checksum' => $finalChecksum,

                    'status' => 'COMPLETED',

                    'completed_at' => now(),

                    'error_message' => null,
                ]);

                return $batch;
            }, 3);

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
             * Do not mark the upload FAILED here.
             *
             * The queue job must be allowed to retry temporary
             * filesystem or database failures.
             *
             * If the transaction committed successfully, preserve
             * the completed file and batch. The next job attempt
             * can recover validation dispatch.
             */
            $currentUpload = ImportUpload::query()
                ->find($upload->id);

            if (
                !$currentUpload ||
                $currentUpload->status !== 'COMPLETED'
            ) {
                try {
                    $disk->delete($temporaryPath);

                    $disk->delete($assembledPath);
                } catch (Throwable) {
                    /*
                     * Preserve the original exception.
                     * A separate cleanup process can handle leftovers.
                     */
                }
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
            ->onQueue('imports')
            ->afterCommit();
    }
}
