<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Modules\Import\Services\ImportProcessingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessImportBatchJob implements ShouldQueue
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
    public int $timeout = 900;

    /**
     * Retry delays in seconds.
     */
    public array $backoff = [10, 30, 60];

    /**
     * Do not retry jobs that exceed the timeout.
     */
    public bool $failOnTimeout = true;

    public function __construct(
        public string $batchId
    ) {
        $this->onQueue('imports');
    }

    /**
     * Prevent concurrent processing of the same import batch.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                "import-batch:{$this->batchId}"
            ))
                ->releaseAfter(10)
                ->expireAfter(1200),
        ];
    }

    /**
     * Process one chunk and schedule the next chunk if necessary.
     */
    public function handle(
        ImportProcessingService $processingService
    ): void {
        $batch = ImportBatch::query()
            ->find($this->batchId);

        if (!$batch) {
            return;
        }

        // Do not process batches that are no longer processing.
        if ($batch->status !== 'PROCESSING') {
            return;
        }

        $batch = $processingService->processNextChunk($batch);

        // Schedule another job only when valid rows remain.
        if ($batch->status === 'PROCESSING') {
            self::dispatch($this->batchId)
                ->onQueue('imports')
                ->delay(now()->addSecond());
        }
    }

    /**
     * Handle a permanently failed job.
     */
    public function failed(?Throwable $exception): void
    {
        ImportBatch::query()
            ->whereKey($this->batchId)
            ->where('status', 'PROCESSING')
            ->update([
                'status' => 'FAILED',
                'error_message' => mb_substr(
                    $exception?->getMessage()
                        ?? 'The import processing job failed.',
                    0,
                    2000
                ),
                'failed_at' => now(),
            ]);
    }
}
