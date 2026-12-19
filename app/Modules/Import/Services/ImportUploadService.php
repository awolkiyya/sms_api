<?php

namespace App\Modules\Import\Services;

use App\Jobs\AssembleImportUploadJob;
use App\Models\AnnualPeriod;
use App\Models\ImportUpload;
use App\Models\ImportUploadChunk;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
    | Create Upload
    |--------------------------------------------------------------------------
    */

    public function create(array $data, User $user): ImportUpload
    {
        if (!in_array(
            $data['import_type'] ?? null,
            self::ALLOWED_IMPORT_TYPES,
            true
        )) {
            throw ValidationException::withMessages([
                'import_type' => [
                    'The import type must be MASTER, PAID, or UNPAID.',
                ],
            ]);
        }

        if (!in_array(
            $data['import_mode'] ?? null,
            self::ALLOWED_IMPORT_MODES,
            true
        )) {
            throw ValidationException::withMessages([
                'import_mode' => [
                    'The import mode must be FULL or INCREMENTAL.',
                ],
            ]);
        }

        $annualPeriod = AnnualPeriod::query()
            ->whereKey($data['annual_period_id'] ?? null)
            ->where('status', 'ACTIVE')
            ->first();

        if (!$annualPeriod) {
            throw ValidationException::withMessages([
                'annual_period_id' => [
                    'The selected annual period does not exist or is not active.',
                ],
            ]);
        }

        $originalName = trim(
            basename((string) ($data['original_name'] ?? ''))
        );

        if ($originalName === '') {
            throw ValidationException::withMessages([
                'original_name' => [
                    'A valid original filename is required.',
                ],
            ]);
        }

        $fileSize = filter_var(
            $data['file_size'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            $fileSize === false ||
            $fileSize < 1 ||
            $fileSize > self::MAX_FILE_SIZE
        ) {
            throw ValidationException::withMessages([
                'file_size' => [
                    'The file size must be greater than zero and must not exceed 1 GB.',
                ],
            ]);
        }

        $chunkSize = filter_var(
            $data['chunk_size'] ?? self::DEFAULT_CHUNK_SIZE,
            FILTER_VALIDATE_INT
        );

        if (
            $chunkSize === false ||
            $chunkSize < 1 ||
            $chunkSize > self::MAX_CHUNK_SIZE
        ) {
            throw ValidationException::withMessages([
                'chunk_size' => [
                    'The chunk size must be greater than zero and must not exceed 10 MB.',
                ],
            ]);
        }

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

        if ($totalChunks < 1) {
            throw new RuntimeException(
                'Unable to calculate the expected upload chunks.'
            );
        }

        $upload = ImportUpload::query()->create([
            'original_name' => $originalName,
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
            ): ImportUpload {
                $lockedUpload = ImportUpload::query()
                    ->whereKey($uploadId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->ensureUploadAcceptsChunks($lockedUpload);

                $existingChunk = ImportUploadChunk::query()
                    ->where('upload_id', $lockedUpload->id)
                    ->where('chunk_index', $chunkIndex)
                    ->first();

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
            }, 3);
        } catch (Throwable $exception) {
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
        ): ImportUpload {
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

                $expectedTotalSize = (int) $lockedUpload->file_size;

                $actualTotalSize = (int) $chunks->sum('file_size');

                if ($actualTotalSize !== $expectedTotalSize) {
                    throw ValidationException::withMessages([
                        'chunks' => [
                            'The uploaded chunks do not match the expected file size.',
                        ],
                    ]);
                }

                foreach ($chunks as $position => $chunk) {
                    if ((int) $chunk->chunk_index !== $position) {
                        throw ValidationException::withMessages([
                            'chunks' => [
                                'The uploaded file contains a missing or invalid chunk.',
                            ],
                        ]);
                    }
                }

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

                $lockedUpload->refresh();
            } elseif ($lockedUpload->status === 'ASSEMBLING') {
                if ($providedChecksum !== null) {
                    if ($lockedUpload->checksum === null) {
                        throw ValidationException::withMessages([
                            'checksum' => [
                                'A checksum cannot be added after file assembly has started.',
                            ],
                        ]);
                    }

                    if (!hash_equals(
                        strtolower($lockedUpload->checksum),
                        $providedChecksum
                    )) {
                        throw ValidationException::withMessages([
                            'checksum' => [
                                'The supplied checksum does not match the initialized upload checksum.',
                            ],
                        ]);
                    }
                }
            } else {
                throw ValidationException::withMessages([
                    'upload' => [
                        'This upload cannot be completed.',
                    ],
                ]);
            }

            AssembleImportUploadJob::dispatch($lockedUpload->id)
                ->onQueue('imports')
                ->afterCommit();

            return $lockedUpload;
        }, 3);

        return $upload->fresh()->load([
            'chunks',
            'importBatch',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Cancel Upload
    |--------------------------------------------------------------------------
    */

    public function cancel(
        string $uploadId,
        User $user
    ): ImportUpload {
        /*
         * Lock the upload and remove its chunk records atomically.
         *
         * This serializes cancellation against uploadChunk() and
         * complete(), which also lock the same upload row.
         */
        $result = DB::transaction(function () use (
            $uploadId,
            $user
        ): array {
            $upload = ImportUpload::query()
                ->whereKey($uploadId)
                ->where('uploaded_by', $user->id)
                ->lockForUpdate()
                ->first();

            if (!$upload) {
                throw new NotFoundHttpException(
                    'Import upload not found.'
                );
            }

            /*
             * Cancellation is idempotent.
             */
            if ($upload->status === 'CANCELLED') {
                return [
                    'upload' => $upload,
                    'chunk_paths' => [],
                ];
            }

            /*
             * Never cancel an upload after assembly has started.
             */
            if ($upload->status !== 'UPLOADING') {
                throw ValidationException::withMessages([
                    'upload' => [
                        'This upload can no longer be cancelled because it is no longer accepting chunks.',
                    ],
                ]);
            }

            /*
             * Collect file paths before deleting chunk records.
             */
            $chunkPaths = ImportUploadChunk::query()
                ->where('upload_id', $upload->id)
                ->pluck('file_path')
                ->filter()
                ->values()
                ->all();

            /*
             * Delete chunk records inside the same transaction.
             */
            ImportUploadChunk::query()
                ->where('upload_id', $upload->id)
                ->delete();

            /*
             * Mark upload as cancelled.
             */
            $upload->update([
                'status' => 'CANCELLED',
            ]);

            return [
                'upload' => $upload->fresh(),
                'chunk_paths' => $chunkPaths,
            ];
        }, 3);

        /*
         * Physical storage cleanup happens only after the database
         * transaction commits successfully.
         */
        $upload = $result['upload'];

        try {
            $diskName = $upload->disk ?: self::DISK;

            $disk = Storage::disk($diskName);

            $paths = array_values(array_filter(array_merge(
                $result['chunk_paths'],
                [$upload->file_path]
            )));

            if ($paths !== []) {
                $disk->delete($paths);
            }

            /*
             * Each upload has its own isolated directory.
             */
            $directory = "imports/{$upload->id}";

            if ($disk->directoryExists($directory)) {
                $disk->deleteDirectory($directory);
            }
        } catch (Throwable $exception) {
            /*
             * Cancellation has already committed.
             *
             * Do not report cancellation as failed merely because
             * physical cleanup encountered a storage error.
             * The orphaned directory can be cleaned by maintenance.
             */
            Log::warning(
                'Import upload storage cleanup failed after cancellation.',
                [
                    'upload_id' => $upload->id,
                    'disk' => $upload->disk,
                    'exception' => $exception->getMessage(),
                ]
            );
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
