<?php

namespace App\Modules\Import\Services;

use App\Jobs\AssembleImportUploadJob;
use App\Models\AnnualPeriod;
use App\Models\ImportUpload;
use App\Models\ImportUploadChunk;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class ImportUploadService
{
    private const DISK = 'local';

    private const DEFAULT_CHUNK_SIZE = 5 * 1024 * 1024;

    private const MAX_CHUNK_SIZE = 10 * 1024 * 1024;

    private const MAX_FILE_SIZE = 1024 * 1024 * 1024;

    private const UPLOAD_EXPIRY_HOURS = 24;

    /*
    |--------------------------------------------------------------------------
    | Create Upload
    |--------------------------------------------------------------------------
    */

    public function create(array $data, User $user): ImportUpload
    {
        $annualPeriod = AnnualPeriod::query()
            ->whereKey($data['annual_period_id'])
            ->where('status', 'ACTIVE')
            ->first();

        if (!$annualPeriod) {
            throw ValidationException::withMessages([
                'annual_period_id' => [
                    'The selected annual period is not active.',
                ],
            ]);
        }

        $fileSize = (int) $data['file_size'];

        if ($fileSize < 1 || $fileSize > self::MAX_FILE_SIZE) {
            throw ValidationException::withMessages([
                'file_size' => [
                    'The file size must be greater than zero and must not exceed 1 GB.',
                ],
            ]);
        }

        $chunkSize = (int) (
            $data['chunk_size'] ?? self::DEFAULT_CHUNK_SIZE
        );

        if ($chunkSize < 1 || $chunkSize > self::MAX_CHUNK_SIZE) {
            throw ValidationException::withMessages([
                'chunk_size' => [
                    'The chunk size must be greater than zero and must not exceed 10 MB.',
                ],
            ]);
        }

        /*
         * Validate optional whole-file SHA-256 checksum.
         */
        $checksum = $data['checksum'] ?? null;

        if ($checksum !== null) {
            $checksum = strtolower(trim($checksum));

            if (!preg_match('/\A[a-f0-9]{64}\z/', $checksum)) {
                throw ValidationException::withMessages([
                    'checksum' => [
                        'The file checksum must be a valid SHA-256 hexadecimal string.',
                    ],
                ]);
            }
        }

        $totalChunks = (int) ceil($fileSize / $chunkSize);

        $upload = ImportUpload::query()->create([
            'original_name' => basename($data['original_name']),

            'disk' => self::DISK,

            'file_path' => null,

            'mime_type' => $data['mime_type'] ?? null,

            'file_size' => $fileSize,

            'checksum' => $checksum,

            'chunk_size' => $chunkSize,

            'total_chunks' => $totalChunks,

            'status' => 'UPLOADING',

            'metadata' => [
                'annual_period_id' => $annualPeriod->id,
                'import_type' => $data['import_type'],
                'import_mode' => $data['import_mode'],
            ],

            'expires_at' => now()->addHours(
                self::UPLOAD_EXPIRY_HOURS
            ),

            'uploaded_by' => $user->id,
        ]);

        return $upload->load([
            'chunks',
            'importBatch',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Upload Chunk
    |--------------------------------------------------------------------------
    */

    public function uploadChunk(
        string $uploadId,
        int $chunkIndex,
        UploadedFile $file,
        User $user
    ): ImportUpload {
        $upload = $this->findOwnedUpload($uploadId, $user);

        $this->ensureUploadAcceptsChunks($upload);

        if (
            $chunkIndex < 0 ||
            $chunkIndex >= (int) $upload->total_chunks
        ) {
            throw ValidationException::withMessages([
                'chunk' => [
                    'The supplied chunk index is invalid.',
                ],
            ]);
        }

        $expectedSize = min(
            (int) $upload->chunk_size,
            (int) $upload->file_size -
                ($chunkIndex * (int) $upload->chunk_size)
        );

        $actualSize = (int) $file->getSize();

        if ($actualSize !== $expectedSize) {
            throw ValidationException::withMessages([
                'chunk' => [
                    "Invalid chunk size. Expected {$expectedSize} bytes.",
                ],
            ]);
        }

        $realPath = $file->getRealPath();

        if (!$realPath || !is_file($realPath)) {
            throw ValidationException::withMessages([
                'chunk' => [
                    'Unable to read the uploaded chunk.',
                ],
            ]);
        }

        $checksum = hash_file('sha256', $realPath);

        if ($checksum === false) {
            throw ValidationException::withMessages([
                'chunk' => [
                    'Unable to calculate the chunk checksum.',
                ],
            ]);
        }

        $disk = Storage::disk(self::DISK);

        $directory = "imports/{$upload->id}/chunks";

        $fileName = "{$chunkIndex}.part";

        $storedPath = null;

        try {
            return DB::transaction(function () use (
                $uploadId,
                $chunkIndex,
                $checksum,
                $expectedSize,
                $directory,
                $fileName,
                $disk,
                $file,
                &$storedPath
            ) {
                $lockedUpload = ImportUpload::query()
                    ->whereKey($uploadId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->ensureUploadAcceptsChunks($lockedUpload);

                $existingChunk = ImportUploadChunk::query()
                    ->where('upload_id', $lockedUpload->id)
                    ->where('chunk_index', $chunkIndex)
                    ->first();

                /*
                 * Identical retries are safe and idempotent.
                 */
                if ($existingChunk) {
                    $sameSize = (int) $existingChunk->file_size
                        === $expectedSize;

                    $sameChecksum = $existingChunk->checksum !== null
                        && hash_equals(
                            (string) $existingChunk->checksum,
                            $checksum
                        );

                    if ($sameSize && $sameChecksum) {
                        return $lockedUpload->fresh()->load([
                            'chunks',
                            'importBatch',
                        ]);
                    }

                    throw ValidationException::withMessages([
                        'chunk' => [
                            'This chunk index has already been uploaded with different content.',
                        ],
                    ]);
                }

                /*
                 * Store the chunk on private local storage.
                 */
                $storedPath = $file->storeAs(
                    $directory,
                    $fileName,
                    self::DISK
                );

                if (!$storedPath) {
                    throw new RuntimeException(
                        'Unable to store the uploaded chunk.'
                    );
                }

                /*
                 * Record the chunk and its server-calculated checksum.
                 */
                ImportUploadChunk::query()->create([
                    'upload_id' => $lockedUpload->id,

                    'chunk_index' => $chunkIndex,

                    'file_path' => $storedPath,

                    'file_size' => $expectedSize,

                    'checksum' => $checksum,

                    'uploaded_at' => now(),
                ]);

                return $lockedUpload->fresh()->load([
                    'chunks',
                    'importBatch',
                ]);
            });
        } catch (Throwable $exception) {
            /*
             * Delete files that were not successfully registered.
             */
            if ($storedPath) {
                $chunkExists = ImportUploadChunk::query()
                    ->where('file_path', $storedPath)
                    ->exists();

                if (!$chunkExists) {
                    $disk->delete($storedPath);
                }
            }

            throw $exception;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Complete Upload
    |--------------------------------------------------------------------------
    */

    public function complete(
        string $uploadId,
        User $user,
        ?string $providedChecksum = null
    ): ImportUpload {
        /*
         * Validate the optional checksum supplied at completion.
         */
        if ($providedChecksum !== null) {
            $providedChecksum = strtolower(
                trim($providedChecksum)
            );

            if (!preg_match('/\A[a-f0-9]{64}\z/', $providedChecksum)) {
                throw ValidationException::withMessages([
                    'checksum' => [
                        'The file checksum must be a valid SHA-256 hexadecimal string.',
                    ],
                ]);
            }
        }

        $upload = DB::transaction(function () use (
            $uploadId,
            $user,
            $providedChecksum
        ) {
            $lockedUpload = ImportUpload::query()
                ->whereKey($uploadId)
                ->where('uploaded_by', $user->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedUpload) {
                throw new NotFoundHttpException(
                    'Import upload not found.'
                );
            }

            /*
             * Completion is idempotent.
             */
            if ($lockedUpload->status === 'COMPLETED') {
                return $lockedUpload;
            }

            if ($lockedUpload->status === 'UPLOADING') {
                if (
                    !$lockedUpload->expires_at ||
                    $lockedUpload->expires_at->isPast()
                ) {
                    throw ValidationException::withMessages([
                        'upload' => [
                            'This upload has expired.',
                        ],
                    ]);
                }

                $chunks = ImportUploadChunk::query()
                    ->where('upload_id', $lockedUpload->id)
                    ->orderBy('chunk_index')
                    ->get();

                /*
                 * Verify the number of uploaded chunks.
                 */
                if (
                    $chunks->count() !==
                    (int) $lockedUpload->total_chunks
                ) {
                    throw ValidationException::withMessages([
                        'chunks' => [
                            'Some file chunks are missing.',
                        ],
                    ]);
                }

                /*
                 * Verify total uploaded size.
                 */
                $expectedTotalSize = (int) $lockedUpload->file_size;

                $actualTotalSize = (int) $chunks->sum('file_size');

                if ($actualTotalSize !== $expectedTotalSize) {
                    throw ValidationException::withMessages([
                        'chunks' => [
                            'The uploaded chunks do not match the expected file size.',
                        ],
                    ]);
                }

                /*
                 * Verify every expected zero-based chunk index.
                 */
                foreach ($chunks as $position => $chunk) {
                    if ((int) $chunk->chunk_index !== $position) {
                        throw ValidationException::withMessages([
                            'chunks' => [
                                'The uploaded file contains a missing or invalid chunk.',
                            ],
                        ]);
                    }
                }

                /*
                 * Resolve the expected whole-file checksum.
                 */
                $storedChecksum = $lockedUpload->checksum
                    ? strtolower($lockedUpload->checksum)
                    : null;

                if (
                    $storedChecksum !== null &&
                    $providedChecksum !== null &&
                    !hash_equals(
                        $storedChecksum,
                        $providedChecksum
                    )
                ) {
                    throw ValidationException::withMessages([
                        'checksum' => [
                            'The supplied checksum does not match the initialized upload checksum.',
                        ],
                    ]);
                }

                $expectedChecksum = $providedChecksum
                    ?? $storedChecksum;

                $lockedUpload->update([
                    'checksum' => $expectedChecksum,

                    'status' => 'ASSEMBLING',
                ]);

                return $lockedUpload->fresh();
            }

            if ($lockedUpload->status !== 'ASSEMBLING') {
                throw ValidationException::withMessages([
                    'upload' => [
                        'This upload cannot be completed.',
                    ],
                ]);
            }

            /*
             * A retry must not replace the checksum of an
             * upload that is already being assembled.
             */
            if (
                $providedChecksum !== null &&
                $lockedUpload->checksum !== null &&
                !hash_equals(
                    strtolower($lockedUpload->checksum),
                    $providedChecksum
                )
            ) {
                throw ValidationException::withMessages([
                    'checksum' => [
                        'The supplied checksum does not match the initialized upload checksum.',
                    ],
                ]);
            }

            return $lockedUpload;
        });

        /*
         * Dispatch assembly for new and retryable uploads.
         */
        if ($upload->status === 'ASSEMBLING') {
            AssembleImportUploadJob::dispatch($upload->id)
                ->onQueue('imports')
                ->afterCommit();
        }

        return $upload->fresh()->load([
            'chunks',
            'importBatch',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Upload Validation
    |--------------------------------------------------------------------------
    */

    private function ensureUploadAcceptsChunks(
        ImportUpload $upload
    ): void {
        if ($upload->status !== 'UPLOADING') {
            throw ValidationException::withMessages([
                'upload' => [
                    'This upload is no longer accepting chunks.',
                ],
            ]);
        }

        if (
            !$upload->expires_at ||
            $upload->expires_at->isPast()
        ) {
            throw ValidationException::withMessages([
                'upload' => [
                    'This upload has expired.',
                ],
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Ownership
    |--------------------------------------------------------------------------
    */

    private function findOwnedUpload(
        string $uploadId,
        User $user
    ): ImportUpload {
        $upload = ImportUpload::query()
            ->whereKey($uploadId)
            ->where('uploaded_by', $user->id)
            ->first();

        if (!$upload) {
            throw new NotFoundHttpException(
                'Import upload not found.'
            );
        }

        return $upload;
    }
}
