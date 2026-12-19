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

    private const DUPLICATE_PREFIX = 'DUPLICATE_PAIR:';

    private const MASTER_TIN_NOT_FOUND_PREFIX = 'MASTER_TIN_NOT_FOUND:';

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
     * Prevent concurrent finalization of the same batch.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                "import-finalization:{$this->batchId}"
            ))
                ->releaseAfter(10)
                ->expireAfter(360),
        ];
    }

    /**
     * Recalculate statistics, reconcile UNPAID imports,
     * and finalize the import batch.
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

            if (in_array($batch->status, ['COMPLETED', 'FAILED'], true)) {
                return;
            }

            if ($batch->status !== 'PROCESSING') {
                return;
            }

            if (!in_array(
                $batch->import_type,
                ['MASTER', 'PAID', 'UNPAID'],
                true
            )) {
                $this->failBatch(
                    $batch,
                    'Unsupported import type: ' . $batch->import_type
                );

                return;
            }

            /*
             * Recalculate authoritative row statistics.
             */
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
                        WHERE validation_status IS NULL
                    ) AS unvalidated_rows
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

                /*
                 * Correctly identified duplicate rows.
                 */
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                        AND processing_status = 'SKIPPED'
                        AND duplicate_of_row_number IS NOT NULL
                        AND processing_error LIKE ?
                    ) AS duplicate_skipped_rows
                ", [self::DUPLICATE_PREFIX . '%'])

                /*
                 * Expected missing-master skips.
                 *
                 * TIN comparison supports both normalized and
                 * legacy unpadded numeric TIN values.
                 */
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                        AND processing_status = 'SKIPPED'
                        AND duplicate_of_row_number IS NULL
                        AND processing_error LIKE ?
                        AND NOT EXISTS (
                            SELECT 1
                            FROM traders AS trader
                            WHERE
                                CASE
                                    WHEN BTRIM(trader.tin) ~ '^[0-9]{1,10}$'
                                    THEN LPAD(BTRIM(trader.tin), 10, '0')
                                    ELSE NULL
                                END
                                =
                                CASE
                                    WHEN BTRIM(import_rows.tin) ~ '^[0-9]{1,10}$'
                                    THEN LPAD(BTRIM(import_rows.tin), 10, '0')
                                    ELSE NULL
                                END
                        )
                    ) AS expected_missing_master_rows
                ", [self::MASTER_TIN_NOT_FOUND_PREFIX . '%'])

                /*
                 * Every other skipped row is genuine and blocks
                 * UNPAID reconciliation.
                 */
                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                        AND processing_status = 'SKIPPED'
                        AND NOT (
                            duplicate_of_row_number IS NOT NULL
                            AND processing_error LIKE ?
                        )
                        AND NOT (
                            duplicate_of_row_number IS NULL
                            AND processing_error LIKE ?
                            AND NOT EXISTS (
                                SELECT 1
                                FROM traders AS trader
                                WHERE
                                    CASE
                                        WHEN BTRIM(trader.tin) ~ '^[0-9]{1,10}$'
                                        THEN LPAD(BTRIM(trader.tin), 10, '0')
                                        ELSE NULL
                                    END
                                    =
                                    CASE
                                        WHEN BTRIM(import_rows.tin) ~ '^[0-9]{1,10}$'
                                        THEN LPAD(BTRIM(import_rows.tin), 10, '0')
                                        ELSE NULL
                                    END
                            )
                        )
                    ) AS genuine_skipped_rows
                ", [
                    self::DUPLICATE_PREFIX . '%',
                    self::MASTER_TIN_NOT_FOUND_PREFIX . '%',
                ])

                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                        AND processing_status = 'PENDING'
                    ) AS pending_rows
                ")

                ->selectRaw("
                    COUNT(*) FILTER (
                        WHERE validation_status = 'VALID'
                        AND (
                            processing_status IS NULL
                            OR processing_status NOT IN (
                                'PENDING',
                                'PROCESSED',
                                'FAILED',
                                'SKIPPED'
                            )
                        )
                    ) AS unexpected_rows
                ")

                ->first();

            $totalRows = (int) $statistics->total_rows;
            $validRows = (int) $statistics->valid_rows;
            $invalidRows = (int) $statistics->invalid_rows;
            $unvalidatedRows = (int) $statistics->unvalidated_rows;

            $successfulRows = (int) $statistics->successful_rows;
            $failedRows = (int) $statistics->failed_rows;
            $skippedRows = (int) $statistics->skipped_rows;

            $duplicateSkippedRows =
                (int) $statistics->duplicate_skipped_rows;

            $expectedMissingMasterRows =
                (int) $statistics->expected_missing_master_rows;

            $genuineSkippedRows =
                (int) $statistics->genuine_skipped_rows;

            $pendingRows = (int) $statistics->pending_rows;
            $unexpectedRows = (int) $statistics->unexpected_rows;

            /*
             * All terminal rows count toward processed_rows.
             */
            $processedRows = $successfulRows
                + $failedRows
                + $skippedRows;

            $batch->forceFill([
                'total_rows' => $totalRows,
                'valid_rows' => $validRows,
                'invalid_rows' => $invalidRows,
                'processed_rows' => $processedRows,
                'successful_rows' => $successfulRows,
                'failed_rows' => $failedRows,
                'skipped_rows' => $skippedRows,
            ])->save();

            /*
             * A batch with no valid rows must not be completed.
             */
            if ($validRows === 0) {
                $this->failBatch(
                    $batch,
                    'Import processing completed without any valid rows.'
                );

                return;
            }

            /*
             * Unexpected statuses indicate inconsistent processing.
             */
            if ($unexpectedRows > 0) {
                $this->failBatch(
                    $batch,
                    sprintf(
                        'Import finalization blocked: %d valid rows have unexpected processing statuses.',
                        $unexpectedRows
                    )
                );

                return;
            }

            /*
             * Dispatch another chunk when pending rows remain.
             */
            if ($pendingRows > 0) {
                ProcessImportChunkJob::dispatch($batch->id)
                    ->onQueue('imports')
                    ->afterCommit();

                return;
            }

            /*
             * Every valid row must have a terminal processing status.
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
             * UNPAID IMPORT RECONCILIATION.
             *
             * The UNPAID import is treated as a complete authoritative
             * list of unpaid licenses for the selected annual period.
             */
            if ($batch->import_type === 'UNPAID') {
                $this->reconcileUnpaidImport(
                    $batch,
                    $validRows,
                    $invalidRows,
                    $unvalidatedRows,
                    $successfulRows,
                    $failedRows,
                    $duplicateSkippedRows,
                    $expectedMissingMasterRows,
                    $genuineSkippedRows
                );

                /*
                 * Reconciliation may mark the batch FAILED.
                 */
                if ($batch->status === 'FAILED') {
                    return;
                }
            }

            /*
             * Complete the batch.
             */
            $batch->forceFill([
                'status' => 'COMPLETED',
                'completed_at' => now(),
                'failed_at' => null,
                'error_message' => null,
            ])->save();
        }, 3);
    }

    /**
     * Validate and reconcile a complete UNPAID import.
     *
     * Listed TIN + license pairs become/remain UNPAID.
     * Annual license pairs absent from the file become PAID.
     */
    private function reconcileUnpaidImport(
        ImportBatch $batch,
        int $validRows,
        int $invalidRows,
        int $unvalidatedRows,
        int $successfulRows,
        int $failedRows,
        int $duplicateSkippedRows,
        int $expectedMissingMasterRows,
        int $genuineSkippedRows
    ): void {
        /*
         * Invalid and unvalidated rows always block reconciliation.
         */
        if ($invalidRows > 0 || $unvalidatedRows > 0) {
            $this->failBatch(
                $batch,
                sprintf(
                    'UNPAID reconciliation blocked: %d invalid and %d unvalidated rows exist. No payment statuses were reconciled.',
                    $invalidRows,
                    $unvalidatedRows
                )
            );

            return;
        }

        /*
         * Failed processing always blocks reconciliation.
         */
        if ($failedRows > 0) {
            $this->failBatch(
                $batch,
                sprintf(
                    'UNPAID reconciliation blocked: %d valid rows failed processing. No payment statuses were reconciled.',
                    $failedRows
                )
            );

            return;
        }

        /*
         * Genuine skips always block reconciliation.
         *
         * Only correctly tagged duplicate rows and confirmed
         * missing-master TIN rows are allowed.
         */
        if ($genuineSkippedRows > 0) {
            $this->failBatch(
                $batch,
                sprintf(
                    'UNPAID reconciliation blocked: %d valid rows were genuinely skipped. Resolve those records and retry the import. No payment statuses were reconciled.',
                    $genuineSkippedRows
                )
            );

            return;
        }

        /*
         * Every unique valid row must either:
         * - have been successfully processed, or
         * - be a confirmed missing-master TIN, or
         * - be a correctly identified duplicate.
         */
        $expectedSuccessfulRows = $validRows
            - $duplicateSkippedRows
            - $expectedMissingMasterRows;

        if ($successfulRows !== $expectedSuccessfulRows) {
            $this->failBatch(
                $batch,
                sprintf(
                    'UNPAID reconciliation blocked: expected %d successful rows but found %d. No payment statuses were reconciled.',
                    $expectedSuccessfulRows,
                    $successfulRows
                )
            );

            return;
        }

        if (!$batch->annual_period_id) {
            $this->failBatch(
                $batch,
                'UNPAID reconciliation blocked: no annual period is associated with this import.'
            );

            return;
        }

        /*
         * Reconcile at the annual license level.
         *
         * Only the selected annual period is affected.
         *
         * Matching uses:
         * - normalized 10-digit TIN
         * - exact license number
         *
         * License numbers remain strings, preserving leading zeros.
         *
         * Listed pairs remain UNPAID.
         * Unlisted existing pairs become PAID.
         */
        $updatedRows = DB::update(
            "
            UPDATE annual_trader_licenses AS atl
            SET
                payment_status = 'PAID',
                last_payment_import_id = ?,
                updated_at = ?
            FROM
                annual_traders AS atr
            INNER JOIN traders AS t
                ON t.id = atr.trader_id
            INNER JOIN trader_licenses AS tl
                ON tl.trader_id = t.id
            WHERE atl.annual_trader_id = atr.id
                AND atl.trader_license_id = tl.id
                AND atr.annual_period_id = ?
                AND NOT EXISTS (
                    SELECT 1
                    FROM import_rows AS ir
                    WHERE ir.import_batch_id = ?
                        AND ir.validation_status = 'VALID'
                        AND
                            CASE
                                WHEN BTRIM(ir.tin) ~ '^[0-9]{1,10}$'
                                THEN LPAD(BTRIM(ir.tin), 10, '0')
                                ELSE NULL
                            END
                            =
                            CASE
                                WHEN BTRIM(t.tin) ~ '^[0-9]{1,10}$'
                                THEN LPAD(BTRIM(t.tin), 10, '0')
                                ELSE NULL
                            END
                        AND BTRIM(ir.license_number)
                            = BTRIM(tl.license_number)
                )
            ",
            [
                $batch->id,
                now(),
                $batch->annual_period_id,
                $batch->id,
            ]
        );

        logger()->info(
            'UNPAID import reconciliation completed.',
            [
                'batch_id' => $batch->id,
                'annual_period_id' => $batch->annual_period_id,
                'unpaid_import_rows' => $validRows,
                'licenses_marked_paid' => $updatedRows,
            ]
        );
    }

    /**
     * Mark the batch as failed without performing reconciliation.
     */
    private function failBatch(
        ImportBatch $batch,
        string $message
    ): void {
        $batch->forceFill([
            'status' => 'FAILED',
            'error_message' => mb_substr($message, 0, 5000),
            'failed_at' => now(),
            'completed_at' => null,
        ])->save();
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
                'completed_at' => null,
            ]);
    }
}