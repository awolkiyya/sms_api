<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Models\ImportRow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class FinalizeImportJob implements ShouldQueue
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
     * Prevent simultaneous finalization of the same batch.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                "import-finalization:{$this->batchId}"
            ))
                ->dontRelease()
                ->expireAfter(360),
        ];
    }

    /**
     * Recalculate statistics and finalize the import.
     */
    public function handle(): void
    {
        DB::transaction(function (): void {
            $batch = ImportBatch::query()
                ->whereKey($this->batchId)
                ->lockForUpdate()
                ->first();

            if (!$batch) {
                return;
            }

            // Repeated finalization requests are harmless.
            if ($batch->status === 'COMPLETED') {
                return;
            }

            if ($batch->status !== 'PROCESSING') {
                return;
            }

            $statistics = ImportRow::query()
                ->where('import_batch_id', $batch->id)
                ->selectRaw('COUNT(*) AS total_rows')
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                    ) AS valid_rows
                ")
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'INVALID'
                    ) AS invalid_rows
                ")
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                        AND processing_status = 'PROCESSED'
                    ) AS successful_rows
                ")
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                        AND processing_status = 'FAILED'
                    ) AS failed_rows
                ")
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                        AND processing_status = 'SKIPPED'
                    ) AS skipped_rows
                ")
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                        AND processing_status = 'PENDING'
                    ) AS pending_rows
                ")
                ->first();

            $totalRows = (int) $statistics->total_rows;
            $validRows = (int) $statistics->valid_rows;
            $invalidRows = (int) $statistics->invalid_rows;
            $successfulRows = (int) $statistics->successful_rows;
            $failedRows = (int) $statistics->failed_rows;
            $skippedRows = (int) $statistics->skipped_rows;
            $pendingRows = (int) $statistics->pending_rows;

            /*
             * Recovery:
             * If valid rows are still pending, restart processing.
             */
            if ($pendingRows > 0) {
                ProcessImportChunkJob::dispatch($batch->id)
                    ->onQueue('imports')
                    ->afterCommit();

                return;
            }

            /*
             * A batch with no valid rows should not be completed.
             */
            if ($validRows === 0) {
                $batch->update([
                    'total_rows' => $totalRows,
                    'valid_rows' => 0,
                    'invalid_rows' => $invalidRows,
                    'processed_rows' => 0,
                    'successful_rows' => 0,
                    'failed_rows' => 0,
                    'skipped_rows' => 0,
                    'status' => 'FAILED',
                    'error_message' =>
                        'Import processing completed without any valid rows.',
                    'failed_at' => now(),
                ]);

                return;
            }

            $processedRows = $successfulRows
                + $failedRows
                + $skippedRows;

            /*
             * Every valid row must be accounted for.
             *
             * If a row has an unexpected processing status,
             * do not silently mark the batch as completed.
             */
            if ($processedRows !== $validRows) {
                throw new RuntimeException(
                    sprintf(
                        'Import processing is incomplete. Expected %d terminal rows, found %d.',
                        $validRows,
                        $processedRows
                    )
                );
            }

            /*
             * All valid rows have reached a terminal state.
             * The import can now be completed.
             */
            $batch->update([
                'total_rows' => $totalRows,
                'valid_rows' => $validRows,
                'invalid_rows' => $invalidRows,
                'processed_rows' => $processedRows,
                'successful_rows' => $successfulRows,
                'failed_rows' => $failedRows,
                'skipped_rows' => $skippedRows,
                'status' => 'COMPLETED',
                'completed_at' => now(),
                'failed_at' => null,
                'error_message' => null,
            ]);
        });
    }

    /**
     * Handle permanent finalization failure.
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
                        ?? 'Import finalization failed.',
                    0,
                    5000
                ),
                'failed_at' => now(),
            ]);
    }
}
