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

class ProcessImportChunkJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public array $backoff = [10, 30, 60];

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
                "import-processing:{$this->batchId}"
            ))
                ->releaseAfter(10)
                ->expireAfter(960),
        ];
    }

    /**
     * Process the next chunk of staged import rows.
     */
    public function handle(
        ImportProcessingService $processingService
    ): void {
        $batch = ImportBatch::query()
            ->find($this->batchId);

        if (!$batch || $batch->status !== 'PROCESSING') {
            return;
        }

        /*
         * true  = more valid pending rows remain.
         * false = no valid pending rows remain.
         *
         * The processing service commits its transaction
         * before returning.
         */
        $hasMore = $processingService->processNextChunk($batch);

        /*
         * Recheck the batch status because processing may
         * have changed it.
         */
        $currentStatus = ImportBatch::query()
            ->whereKey($this->batchId)
            ->value('status');

        if ($currentStatus !== 'PROCESSING') {
            return;
        }

        if ($hasMore) {
            self::dispatch($this->batchId)
                ->onQueue('imports')
                ->delay(now()->addSecond())
                ->afterCommit();

            return;
        }

        /*
         * No more valid pending rows.
         * FinalizeImportJob handles validation checks,
         * unpaid reconciliation, and batch completion.
         */
        FinalizeImportJob::dispatch($this->batchId)
            ->onQueue('imports')
            ->afterCommit();
    }

    /**
     * Handle permanent job failure after all attempts.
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
                        ?? 'Import chunk processing failed.',
                    0,
                    5000
                ),
                'failed_at' => now(),
            ]);
    }
}
