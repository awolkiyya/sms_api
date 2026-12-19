<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Modules\Import\Services\ImportValidationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ValidateImportFileJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Maximum number of attempts.
     */
    public int $tries = 3;

    /**
     * Maximum execution time in seconds.
     */
    public int $timeout = 300;

    /**
     * Fail the job when it exceeds the timeout.
     */
    public bool $failOnTimeout = true;

    /**
     * Retry intervals in seconds.
     */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public readonly string $batchId
    ) {
        $this->onQueue('imports');
    }

    /**
     * Prevent simultaneous validation of the same batch.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                "import-validation:{$this->batchId}"
            ))
                ->releaseAfter(60)
                ->expireAfter(360),
        ];
    }

    /**
     * Validate the assembled import file and dispatch staging.
     */
    public function handle(
        ImportValidationService $validationService
    ): void {
        /*
        |--------------------------------------------------------------------------
        | 1. Load import batch
        |--------------------------------------------------------------------------
        */

        $batch = ImportBatch::with('upload')
            ->find($this->batchId);

        if (!$batch) {
            Log::warning(
                'Import validation skipped: batch not found.',
                [
                    'batch_id' => $this->batchId,
                ]
            );

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | 2. Check batch status
        |--------------------------------------------------------------------------
        */

        if ($batch->status !== 'VALIDATING') {
            return;
        }

        if (!$batch->upload) {
            throw new RuntimeException(
                'The import batch does not have an associated upload.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | 3. Validate assembled file and resolve reader
        |--------------------------------------------------------------------------
        */

        $reader = $validationService->validateFile($batch);

        $upload = $batch->upload;

        $disk = Storage::disk($upload->disk);

        if (!method_exists($disk, 'path')) {
            throw new RuntimeException(
                'The import reader requires a local filesystem disk.'
            );
        }

        $filePath = $disk->path($upload->file_path);

        if (
            !is_file($filePath) ||
            !is_readable($filePath)
        ) {
            throw new RuntimeException(
                'The assembled import file cannot be read.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | 4. Read headers independently
        |--------------------------------------------------------------------------
        |
        | This works even when the uploaded file contains only headers
        | and no data rows.
        |
        */

        $sourceHeaders = $reader->readHeaders($filePath);

        if (empty($sourceHeaders)) {
            throw new RuntimeException(
                'The import file does not contain column headers.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | 5. Normalize header aliases
        |--------------------------------------------------------------------------
        */

        $canonicalHeaders = [];

        foreach ($sourceHeaders as $header) {
            $canonical = $validationService->normalizeHeaderName(
                (string) $header
            );

            if ($canonical === '') {
                continue;
            }

            $canonicalHeaders[] = $canonical;
        }

        if (empty($canonicalHeaders)) {
            throw new RuntimeException(
                'The import file does not contain usable column headers.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | 6. Reject duplicate canonical headers
        |--------------------------------------------------------------------------
        |
        | Example:
        | TIN and Tax ID both normalize to tin.
        |
        */

        if (
            count($canonicalHeaders) !==
            count(array_unique($canonicalHeaders))
        ) {
            throw new RuntimeException(
                'The import file contains duplicate columns after '
                . 'header normalization. Remove duplicate columns '
                . 'before importing.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | 7. Validate required headers
        |--------------------------------------------------------------------------
        */

        $validationService->validateHeaders(
            $batch,
            $canonicalHeaders
        );

        /*
        |--------------------------------------------------------------------------
        | 8. Dispatch staging safely
        |--------------------------------------------------------------------------
        |
        | Recheck the batch status inside a database transaction.
        | The staging job is dispatched only when the batch is still
        | in VALIDATING state.
        |
        */

        $stagingDispatched = DB::transaction(
            function () use ($batch): bool {
                $lockedBatch = ImportBatch::query()
                    ->lockForUpdate()
                    ->find($batch->id);

                if (
                    !$lockedBatch ||
                    $lockedBatch->status !== 'VALIDATING'
                ) {
                    return false;
                }

                StageImportRowsJob::dispatch(
                    $lockedBatch->id
                )
                    ->onQueue('imports')
                    ->afterCommit();

                return true;
            }
        );

        /*
        |--------------------------------------------------------------------------
        | 9. Log result
        |--------------------------------------------------------------------------
        */

        Log::info(
            'Import file validation completed.',
            [
                'batch_id' => $batch->id,
                'import_type' => $batch->import_type,
                'header_count' => count($canonicalHeaders),
                'staging_dispatched' => $stagingDispatched,
            ]
        );
    }

    /**
     * Mark the batch as failed after all retry attempts are exhausted.
     */
    public function failed(?Throwable $exception): void
    {
        try {
            DB::transaction(function (): void {
                $batch = ImportBatch::query()
                    ->lockForUpdate()
                    ->find($this->batchId);

                if (
                    !$batch ||
                    $batch->status !== 'VALIDATING'
                ) {
                    return;
                }

                $batch->update([
                    'status' => 'FAILED',
                ]);
            });
        } catch (Throwable $failureException) {
            Log::critical(
                'Unable to mark import batch as failed after validation failure.',
                [
                    'batch_id' => $this->batchId,
                    'exception' => $failureException->getMessage(),
                ]
            );
        }

        Log::error(
            'Import file validation job failed.',
            [
                'batch_id' => $this->batchId,
                'exception' => $exception?->getMessage(),
            ]
        );
    }
}
