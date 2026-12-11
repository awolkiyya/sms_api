<?php

namespace App\Jobs;

use App\Models\ImportUpload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CleanupImportUploadJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const DISK = 'local';

    /**
     * Remove at most 100 uploads per execution.
     */
    private const BATCH_SIZE = 100;

    /**
     * Temporary files are retained for at least 24 hours.
     */
    public int $tries = 3;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    public array $backoff = [30, 60, 120];

    public function __construct()
    {
        $this->onQueue('imports');
    }

    /**
     * Prevent simultaneous cleanup executions.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('import-upload-cleanup'))
                ->releaseAfter(30)
                ->expireAfter(360),
        ];
    }

    /**
     * Clean expired incomplete uploads.
     */
    public function handle(): void
    {
        $uploads = ImportUpload::query()
            ->whereIn('status', [
                'UPLOADING',
                'FAILED',
                'CANCELLED',
                'EXPIRED',
            ])
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->limit(self::BATCH_SIZE)
            ->get();

        foreach ($uploads as $upload) {
            $this->cleanupUpload($upload);
        }
    }

    /**
     * Delete one expired upload and its temporary files.
     */
    private function cleanupUpload(ImportUpload $upload): void
    {
        $diskName = $upload->disk ?: self::DISK;

        $disk = Storage::disk($diskName);

        try {
            DB::transaction(function () use ($upload, $disk) {
                $lockedUpload = ImportUpload::query()
                    ->whereKey($upload->id)
                    ->lockForUpdate()
                    ->first();

                if (!$lockedUpload) {
                    return;
                }

                if (
                    !in_array(
                        $lockedUpload->status,
                        ['UPLOADING', 'FAILED', 'CANCELLED', 'EXPIRED'],
                        true
                    )
                ) {
                    return;
                }

                if ($lockedUpload->expires_at->isFuture()) {
                    return;
                }

                // Collect file paths before deleting database records.
                $chunkPaths = $lockedUpload->chunks()
                    ->pluck('file_path')
                    ->filter()
                    ->all();

                $assembledPath = $lockedUpload->file_path;

                $directory = "imports/{$lockedUpload->id}";

                /*
                 * Delete temporary files.
                 * This upload has no active import batch because only
                 * incomplete or failed upload statuses are eligible.
                 */
                $disk->deleteDirectory($directory);

                foreach ($chunkPaths as $path) {
                    $disk->delete($path);
                }

                if ($assembledPath) {
                    $disk->delete($assembledPath);
                }

                $lockedUpload->chunks()->delete();

                // Preserve the upload record as an audit reference.
                $lockedUpload->update([
                    'status' => 'EXPIRED',
                    'error_message' => null,
                    'file_path' => null,
                ]);
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Handle permanent cleanup failure.
     */
    public function failed(?Throwable $exception): void
    {
        report(
            $exception ?? new \RuntimeException(
                'Import upload cleanup failed.'
            )
        );
    }
}
