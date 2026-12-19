<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessImportBatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public bool $failOnTimeout = true;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public string $batchId
    ) {
        $this->onQueue('imports');
    }

    /**
     * Start the chunk-processing and finalization chain.
     */
    public function handle(): void
    {
        $batch = ImportBatch::query()
            ->find($this->batchId);

        if (!$batch || $batch->status !== 'PROCESSING') {
            return;
        }

        ProcessImportChunkJob::dispatch($this->batchId)
            ->onQueue('imports')
            ->afterCommit();
    }

    /**
     * Handle a permanently failed launcher job.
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
