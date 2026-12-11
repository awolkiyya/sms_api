<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Modules\Import\Services\ImportValidationService;
use App\Modules\Import\Readers\ImportFileReaderInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ValidateImportFileJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public string $batchId
    ) {
        $this->onQueue('imports');
    }

    /**
     * Prevent concurrent validation of the same batch.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                "import-validation:{$this->batchId}"
            ))
                ->dontRelease()
                ->expireAfter(360),
        ];
    }

    /**
     * Validate the assembled file and its headers.
     */
    public function handle(
        ImportValidationService $validationService
    ): void {
        $batch = ImportBatch::query()
            ->with('upload')
            ->find($this->batchId);

        if (!$batch || $batch->status !== 'VALIDATING') {
            return;
        }

        $upload = $batch->upload;

        if (!$upload || !$upload->file_path) {
            throw new RuntimeException(
                'The assembled import file is unavailable.'
            );
        }

        $disk = Storage::disk($upload->disk);

        if (!$disk->exists($upload->file_path)) {
            throw new RuntimeException(
                'The assembled import file does not exist on storage.'
            );
        }

        $filePath = $disk->path($upload->file_path);

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(
                'The assembled import file cannot be read.'
            );
        }

        /*
         * Validate the file format and obtain its reader.
         */
        $reader = $validationService->validateFile($batch);

        /*
         * Read normalized column names and validate
         * the required headers for this import type.
         */
        $headers = $this->readHeaders(
            $reader,
            $filePath
        );

        $validationService->validateHeaders(
            $batch,
            $headers
        );

        /*
         * Header validation succeeded.
         * Row staging starts automatically.
         */
        StageImportRowsJob::dispatch($batch->id)
            ->onQueue('imports')
            ->afterCommit();
    }

    /**
     * Read the first data row to obtain normalized headers.
     */
    private function readHeaders(
        ImportFileReaderInterface $reader,
        string $filePath
    ): array {
        foreach ($reader->read($filePath) as $row) {
            if (
                !is_array($row)
                || !isset($row['data'])
                || !is_array($row['data'])
            ) {
                throw new RuntimeException(
                    'The import reader returned an invalid row structure.'
                );
            }

            return array_keys($row['data']);
        }

        throw new RuntimeException(
            'The import file does not contain any data rows.'
        );
    }

    /**
     * Mark the batch as failed after all retry attempts are exhausted.
     */
    private function markFailed(
        string $batchId,
        Throwable $exception
    ): void {
        ImportBatch::query()
            ->whereKey($batchId)
            ->where('status', 'VALIDATING')
            ->update([
                'status' => 'FAILED',
                'error_message' => mb_substr(
                    $exception->getMessage(),
                    0,
                    5000
                ),
                'failed_at' => now(),
            ]);
    }

    /**
     * Handle a permanently failed job.
     */
    public function failed(?Throwable $exception): void
    {
        $this->markFailed(
            $this->batchId,
            $exception ?? new RuntimeException(
                'Import file validation failed.'
            )
        );
    }
}
