<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Models\ImportRow;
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

class StageImportRowsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const BATCH_SIZE = 1000;

    public int $tries = 10;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public array $backoff = [30, 60, 120, 300];

    public function __construct(
        public readonly string $batchId
    ) {
        $this->onQueue('imports');
    }

    /**
     * Prevent concurrent staging of the same import batch.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("import-staging:{$this->batchId}"))
                ->releaseAfter(60)
                ->expireAfter(3700),
        ];
    }

    /**
     * Read, validate, stage, and start processing the import.
     */
    public function handle(
        ImportValidationService $validationService
    ): void {
        $batch = ImportBatch::query()
            ->with('upload')
            ->find($this->batchId);

        if (!$batch) {
            Log::warning('Import staging skipped: batch not found.', [
                'batch_id' => $this->batchId,
            ]);

            return;
        }

        /*
         * Recovery:
         * If staging already completed and the batch moved to
         * PROCESSING, resume processing instead of staging again.
         */
        if ($batch->status === 'PROCESSING') {
            ProcessImportChunkJob::dispatch($this->batchId)
                ->onQueue('imports');

            return;
        }

        if ($batch->status !== 'VALIDATING') {
            return;
        }

        /*
         * Validate the file before deleting previously staged rows.
         */
        $reader = $validationService->validateFile($batch);

        $upload = $batch->upload;

        if (!$upload || !$upload->file_path || !$upload->disk) {
            throw new RuntimeException(
                'The assembled import file is unavailable.'
            );
        }

        $filePath = $this->resolveFilePath($upload);

        /*
         * Start a fresh staging attempt.
         */
        if (!$this->prepareStaging()) {
            return;
        }

        $rows = [];
        $stagedCount = 0;

        foreach ($reader->read($filePath) as $record) {
            if (
                !is_array($record) ||
                !array_key_exists('row_number', $record) ||
                !isset($record['data']) ||
                !is_array($record['data'])
            ) {
                throw new RuntimeException(
                    'The import reader returned an invalid row structure.'
                );
            }

            $rowNumber = filter_var(
                $record['row_number'],
                FILTER_VALIDATE_INT
            );

            if ($rowNumber === false || $rowNumber < 1) {
                throw new RuntimeException(
                    'The import reader returned an invalid row number.'
                );
            }

            /*
             * Normalize source headers and aliases.
             *
             * Examples:
             * license_no -> license_number
             * firstname -> first_name
             * middlename -> middle_name
             * lastname -> last_name
             */
            $rawData = $this->normalizeImportColumns(
                $record['data'],
                $validationService
            );

            /*
             * Validate the normalized row.
             */
            $result = $validationService->validateRow(
                $batch,
                $rawData
            );

            if (
                !is_array($result) ||
                !isset($result['data']) ||
                !is_array($result['data']) ||
                !isset($result['errors']) ||
                !is_array($result['errors'])
            ) {
                throw new RuntimeException(
                    "Invalid validation result at row {$rowNumber}."
                );
            }

            $data = $result['data'];
            $errors = $result['errors'];

            /*
             * Extract normalized fields.
             */
            $tin = $data['tin'] ?? null;

            $licenseNumber = $data['license_number'] ?? null;

            $businessName = $data['business_name'] ?? null;

            $ownerName = $data['owner_name'] ?? null;

            $phoneNumber = $data['phone_number'] ?? null;

            $city = $data['city'] ?? null;

            $subcity = $data['subcity'] ?? null;

            $wereda = $data['wereda'] ?? null;

            /*
             * Update raw_data with canonical normalized values.
             *
             * Keep original name components for auditing.
             */
            $rawData['tin'] = $tin;
            $rawData['license_number'] = $licenseNumber;
            $rawData['business_name'] = $businessName;
            $rawData['owner_name'] = $ownerName;
            $rawData['phone_number'] = $phoneNumber;
            $rawData['city'] = $city;
            $rawData['subcity'] = $subcity;
            $rawData['wereda'] = $wereda;

            /*
             * Build a database-ready staging row.
             */
            $rows[] = [
                'import_batch_id' => $batch->id,
                'row_number' => $rowNumber,

                'tin' => $tin,
                'license_number' => $licenseNumber,

                'duplicate_of_row_number' => null,

                'business_name' => $businessName,
                'owner_name' => $ownerName,
                'phone_number' => $phoneNumber,

                'raw_data' => json_encode(
                    $rawData,
                    JSON_UNESCAPED_UNICODE |
                    JSON_INVALID_UTF8_SUBSTITUTE |
                    JSON_THROW_ON_ERROR
                ),

                'validation_status' => empty($errors)
                    ? 'VALID'
                    : 'INVALID',

                'validation_errors' => empty($errors)
                    ? null
                    : json_encode(
                        $errors,
                        JSON_UNESCAPED_UNICODE |
                        JSON_INVALID_UTF8_SUBSTITUTE |
                        JSON_THROW_ON_ERROR
                    ),

                'processing_status' => 'PENDING',
                'processing_error' => null,
                'processed_at' => null,

                'created_at' => now(),
                'updated_at' => now(),
            ];

            /*
             * Insert bounded groups to control memory usage.
             */
            if (count($rows) >= self::BATCH_SIZE) {
                $this->insertRows($rows);

                $stagedCount += count($rows);
                $rows = [];
            }
        }

        /*
         * Insert remaining rows.
         */
        if ($rows !== []) {
            $this->insertRows($rows);

            $stagedCount += count($rows);
        }

        /*
         * PAID and UNPAID imports:
         *
         * A trader may have multiple licenses.
         * Duplicate detection therefore uses TIN + license_number.
         *
         * MASTER imports deliberately preserve multiple licenses.
         */
        if (in_array($batch->import_type, ['PAID', 'UNPAID'], true)) {
            $this->markDuplicateTinLicensePairs();
        }

        /*
         * Recalculate authoritative statistics.
         */
        $statistics = $this->calculateStatistics();

        if ($statistics['total_rows'] === 0) {
            throw new RuntimeException(
                'The import file does not contain any data rows.'
            );
        }

        Log::info('Import rows staged successfully.', [
            'batch_id' => $this->batchId,
            'import_type' => $batch->import_type,
            'staged_rows' => $stagedCount,
            'total_rows' => $statistics['total_rows'],
            'valid_rows' => $statistics['valid_rows'],
            'invalid_rows' => $statistics['invalid_rows'],
            'duplicate_rows' => $statistics['duplicate_rows'],
        ]);

        $this->finalizeStaging($statistics);
    }

    /**
     * Resolve and verify the assembled file path.
     */
    private function resolveFilePath($upload): string
    {
        $disk = Storage::disk($upload->disk);

        if (!$disk->exists($upload->file_path)) {
            throw new RuntimeException(
                'The assembled import file does not exist.'
            );
        }

        if (!method_exists($disk, 'path')) {
            throw new RuntimeException(
                'Import staging requires a local filesystem disk.'
            );
        }

        $filePath = $disk->path($upload->file_path);

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(
                'The assembled import file cannot be read.'
            );
        }

        return $filePath;
    }

    /**
     * Normalize source column names and aliases.
     */
    private function normalizeImportColumns(
        array $row,
        ImportValidationService $validationService
    ): array {
        $normalized = [];

        foreach ($row as $key => $value) {
            $canonicalKey = $validationService->normalizeHeaderName(
                (string) $key
            );

            if ($canonicalKey === '') {
                continue;
            }

            if (!array_key_exists($canonicalKey, $normalized)) {
                $normalized[$canonicalKey] = $value;

                continue;
            }

            /*
             * Prefer a non-empty value over an empty value.
             */
            if (
                $this->isBlankValue($normalized[$canonicalKey]) &&
                !$this->isBlankValue($value)
            ) {
                $normalized[$canonicalKey] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Determine whether a source value is empty.
     */
    private function isBlankValue(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        return false;
    }

    /**
     * Prepare the batch for a fresh staging attempt.
     */
    private function prepareStaging(): bool
    {
        return DB::transaction(function (): bool {
            $batch = ImportBatch::query()
                ->whereKey($this->batchId)
                ->lockForUpdate()
                ->first();

            if (!$batch || $batch->status !== 'VALIDATING') {
                return false;
            }

            ImportRow::query()
                ->where('import_batch_id', $this->batchId)
                ->delete();

            return true;
        });
    }

    /**
     * Insert a bounded group of staging rows.
     */
    private function insertRows(array $rows): void
    {
        DB::transaction(function () use ($rows): void {
            $batch = ImportBatch::query()
                ->whereKey($this->batchId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($batch->status !== 'VALIDATING') {
                throw new RuntimeException(
                    'The import batch is no longer accepting staged rows.'
                );
            }

            ImportRow::query()->insert($rows);
        });
    }

    /**
     * Mark repeated TIN + license-number combinations as duplicate skips.
     *
     * Only structurally VALID rows participate.
     *
     * The first occurrence remains:
     * validation_status = VALID
     * processing_status = PENDING
     *
     * Subsequent occurrences become:
     * validation_status = VALID
     * processing_status = SKIPPED
     *
     * duplicate_of_row_number records the first occurrence's row number.
     *
     * TIN comparison is case-insensitive and trims whitespace.
     * License comparison trims whitespace but preserves leading zeros.
     */
    private function markDuplicateTinLicensePairs(): void
    {
        $sql = <<<'SQL'
            WITH ranked_rows AS (
                SELECT
                    id,
                    row_number,

                    ROW_NUMBER() OVER (
                        PARTITION BY
                            UPPER(BTRIM(tin)),
                            BTRIM(license_number)
                        ORDER BY row_number ASC, id ASC
                    ) AS occurrence_number,

                    FIRST_VALUE(row_number) OVER (
                        PARTITION BY
                            UPPER(BTRIM(tin)),
                            BTRIM(license_number)
                        ORDER BY row_number ASC, id ASC
                    ) AS first_row_number

                FROM import_rows

                WHERE import_batch_id = ?
                  AND validation_status = 'VALID'
                  AND NULLIF(BTRIM(tin), '') IS NOT NULL
                  AND NULLIF(BTRIM(license_number), '') IS NOT NULL
            ),

            duplicate_rows AS (
                SELECT
                    id,
                    first_row_number
                FROM ranked_rows
                WHERE occurrence_number > 1
            )

            UPDATE import_rows AS target

            SET
                validation_status = 'VALID',

                processing_status = 'SKIPPED',

                duplicate_of_row_number =
                    duplicate_rows.first_row_number,

                processing_error =
                    'DUPLICATE_PAIR: This TIN and license number '
                    || 'combination already appeared in the import file. '
                    || 'The first occurrence is Excel row '
                    || duplicate_rows.first_row_number
                    || '. This duplicate was skipped.',

                processed_at = NOW(),

                updated_at = NOW()

            FROM duplicate_rows

            WHERE target.id = duplicate_rows.id
        SQL;

        DB::statement($sql, [$this->batchId]);
    }

    /**
     * Calculate authoritative staging statistics.
     */
    private function calculateStatistics(): array
    {
        $statistics = DB::table('import_rows')
            ->where('import_batch_id', $this->batchId)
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
                    WHERE duplicate_of_row_number IS NOT NULL
                ) AS duplicate_rows
            ")
            ->first();

        return [
            'total_rows' => (int) $statistics->total_rows,
            'valid_rows' => (int) $statistics->valid_rows,
            'invalid_rows' => (int) $statistics->invalid_rows,
            'duplicate_rows' => (int) $statistics->duplicate_rows,
        ];
    }

    /**
     * Finalize staging and dispatch processing.
     */
    private function finalizeStaging(array $statistics): void
    {
        DB::transaction(function () use ($statistics): void {
            $batch = ImportBatch::query()
                ->whereKey($this->batchId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($batch->status !== 'VALIDATING') {
                return;
            }

            $now = now();

            if ($statistics['valid_rows'] === 0) {
                $batch->update([
                    'total_rows' => $statistics['total_rows'],
                    'valid_rows' => 0,
                    'invalid_rows' => $statistics['invalid_rows'],
                    'processed_rows' => 0,
                    'successful_rows' => 0,
                    'failed_rows' => 0,
                    'skipped_rows' => 0,
                    'status' => 'FAILED',
                    'error_message' =>
                        'Import validation completed, but no valid rows were found.',
                    'failed_at' => $now,
                    'completed_at' => null,
                ]);

                return;
            }

            $batch->update([
                'total_rows' => $statistics['total_rows'],
                'valid_rows' => $statistics['valid_rows'],
                'invalid_rows' => $statistics['invalid_rows'],
                'processed_rows' => 0,
                'successful_rows' => 0,
                'failed_rows' => 0,
                'skipped_rows' => 0,
                'status' => 'PROCESSING',
                'started_at' => $now,
                'completed_at' => null,
                'failed_at' => null,
                'error_message' => null,
            ]);

            ProcessImportChunkJob::dispatch($this->batchId)
                ->onQueue('imports')
                ->afterCommit();
        });
    }

    /**
     * Mark the batch failed after all retries are exhausted.
     *
     * Never overwrite a batch that has already left VALIDATING.
     */
    private function markFailed(Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $batch = ImportBatch::query()
                ->whereKey($this->batchId)
                ->lockForUpdate()
                ->first();

            if (!$batch || $batch->status !== 'VALIDATING') {
                return;
            }

            $batch->update([
                'status' => 'FAILED',
                'error_message' => mb_substr(
                    $exception->getMessage(),
                    0,
                    5000
                ),
                'failed_at' => now(),
                'completed_at' => null,
            ]);
        });
    }

    /**
     * Handle permanent job failure.
     */
    public function failed(?Throwable $exception): void
    {
        $exception ??= new RuntimeException(
            'Import row staging failed.'
        );

        try {
            $this->markFailed($exception);
        } catch (Throwable $failureException) {
            Log::critical(
                'Unable to mark import staging batch as failed.',
                [
                    'batch_id' => $this->batchId,
                    'original_error' => $exception->getMessage(),
                    'failure_error' => $failureException->getMessage(),
                ]
            );
        }

        Log::error('Import row staging permanently failed.', [
            'batch_id' => $this->batchId,
            'error' => $exception->getMessage(),
        ]);
    }
}
