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
        public string $batchId
    ) {
        $this->onQueue('imports');
    }

    /**
     * Prevent simultaneous staging of the same import batch.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                "import-staging:{$this->batchId}"
            ))
                ->releaseAfter(60)
                ->expireAfter(3700),
        ];
    }

    /**
     * Read, validate, stage, and automatically start processing.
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
         * If staging completed but processing dispatch was interrupted,
         * dispatch the processing job again.
         */
        if ($batch->status === 'PROCESSING') {
            ProcessImportChunkJob::dispatch($this->batchId)
                ->onQueue('imports');

            return;
        }

        if ($batch->status !== 'VALIDATING') {
            return;
        }

        $upload = $batch->upload;

        if (
            !$upload ||
            !$upload->file_path ||
            !$upload->disk
        ) {
            throw new RuntimeException(
                'The assembled import file is unavailable.'
            );
        }

        $disk = Storage::disk($upload->disk);

        if (!$disk->exists($upload->file_path)) {
            throw new RuntimeException(
                'The assembled import file does not exist.'
            );
        }

        $filePath = $disk->path($upload->file_path);

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(
                'The assembled import file cannot be read.'
            );
        }

        /*
         * Remove partial staging rows from a previous failed attempt.
         */
        if (!$this->prepareStaging()) {
            return;
        }

        $reader = $validationService->validateFile($batch);

        $rows = [];

        $stagedCount = 0;

        foreach ($reader->read($filePath) as $record) {
            if (
                !is_array($record) ||
                !isset($record['row_number']) ||
                !isset($record['data']) ||
                !is_array($record['data'])
            ) {
                throw new RuntimeException(
                    'The import reader returned an invalid row structure.'
                );
            }

            $rowNumber = (int) $record['row_number'];

            $rawData = $record['data'];

            /*
             * Normalize source column names.
             *
             * Supports:
             * - First, middle, and last names.
             * - City, subcity, and wereda location fields.
             *
             * Original source values are retained in raw_data.
             */
            $rawData = $this->normalizeImportColumns($rawData);

            $result = $validationService->validateRow(
                $batch,
                $rawData
            );

            if (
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
             * Explicitly construct owner_name if the validation
             * service did not return it.
             */
            $ownerName = $this->resolveOwnerName(
                $rawData,
                $data['owner_name'] ?? null
            );

            $data['owner_name'] = $ownerName;

            /*
             * Log name mapping for diagnosis.
             */
            if ($batch->import_type === 'MASTER') {
                Log::debug('Import owner name mapping.', [
                    'batch_id' => $this->batchId,
                    'row_number' => $rowNumber,
                    'first_name' => $rawData['first_name'] ?? null,
                    'middle_name' => $rawData['middle_name'] ?? null,
                    'last_name' => $rawData['last_name'] ?? null,
                    'owner_name' => $ownerName,
                ]);
            }

            /*
             * Normalize TIN before storing it.
             */
            $tinValue = $data['tin'] ?? null;

            $tin = is_scalar($tinValue)
                ? strtoupper(trim((string) $tinValue))
                : null;

            $tin = $tin !== '' ? $tin : null;

            $rows[] = [
                'import_batch_id' => $batch->id,
                'row_number' => $rowNumber,
                'tin' => $tin,
                'business_name' => $data['business_name'] ?? null,
                'owner_name' => $ownerName,
                'phone_number' => $data['phone_number'] ?? null,

                /*
                 * Keep the complete normalized source row.
                 * This includes city, subcity, and wereda.
                 */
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

            if (count($rows) >= self::BATCH_SIZE) {
                $this->insertRows($rows);

                $stagedCount += count($rows);

                $rows = [];
            }
        }

        if (!empty($rows)) {
            $this->insertRows($rows);

            $stagedCount += count($rows);
        }

        /*
         * Detect repeated TINs using PostgreSQL.
         */
        $this->markDuplicateTins();

        $statistics = $this->calculateStatistics();

        if ($statistics['total_rows'] === 0) {
            throw new RuntimeException(
                'The import file does not contain any data rows.'
            );
        }

        Log::info('Import rows staged successfully.', [
            'batch_id' => $this->batchId,
            'staged_rows' => $stagedCount,
            'total_rows' => $statistics['total_rows'],
            'valid_rows' => $statistics['valid_rows'],
            'invalid_rows' => $statistics['invalid_rows'],
        ]);

        /*
         * Finalize staging and automatically start processing.
         */
        $this->finalizeStaging($statistics);
    }

    /**
     * Normalize import column names.
     *
     * Supports common variations in source Excel/CSV headers.
     */
    private function normalizeImportColumns(array $row): array
    {
        $aliases = [
            /*
             * Owner name columns.
             */
            'first_name' => [
                'first_name',
                'firstname',
                'f_name',
                'fname',
                'first',
            ],

            'middle_name' => [
                'middle_name',
                'middlename',
                'm_name',
                'mname',
                'middle',
            ],

            'last_name' => [
                'last_name',
                'lastname',
                'l_name',
                'lname',
                'last',
            ],

            /*
             * Trader location columns.
             */
            'city' => [
                'city',
                'town',
                'city_name',
                'town_name',
            ],

            'subcity' => [
                'subcity',
                'sub_city',
                'sub_city_name',
                'subcity_name',
                'sub_city_name',
            ],

            'wereda' => [
                'wereda',
                'woreda',
                'wereda_number',
                'woreda_number',
                'wereda_no',
                'woreda_no',
                'wereda_name',
                'woreda_name',
            ],
        ];

        foreach ($aliases as $target => $keys) {
            if (
                isset($row[$target]) &&
                trim((string) $row[$target]) !== ''
            ) {
                continue;
            }

            foreach ($keys as $key) {
                if (
                    isset($row[$key]) &&
                    is_scalar($row[$key]) &&
                    trim((string) $row[$key]) !== ''
                ) {
                    $row[$target] = $row[$key];

                    break;
                }
            }
        }

        return $row;
    }

    /**
     * Resolve the final owner name.
     *
     * Separate Excel name columns take precedence.
     */
    private function resolveOwnerName(
        array $rawData,
        mixed $validatedOwnerName
    ): ?string {
        $firstName = $this->normalizeNameValue(
            $rawData['first_name'] ?? null
        );

        $middleName = $this->normalizeNameValue(
            $rawData['middle_name'] ?? null
        );

        $lastName = $this->normalizeNameValue(
            $rawData['last_name'] ?? null
        );

        $parts = array_filter(
            [
                $firstName,
                $middleName,
                $lastName,
            ],
            fn ($value) => $value !== null
        );

        if (!empty($parts)) {
            return implode(' ', $parts);
        }

        if (is_scalar($validatedOwnerName)) {
            $validatedOwnerName = trim(
                (string) $validatedOwnerName
            );

            if ($validatedOwnerName !== '') {
                return $validatedOwnerName;
            }
        }

        /*
         * Support combined-name source columns.
         */
        foreach ([
            'owner_name',
            'owner_manager_name',
            'manager_name',
            'owner',
            'manager',
        ] as $key) {
            $value = $this->normalizeNameValue(
                $rawData[$key] ?? null
            );

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Normalize a name value.
     */
    private function normalizeNameValue(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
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
     * Insert one staged row batch.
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
     * Mark repeated TINs as invalid using a PostgreSQL window query.
     *
     * The first occurrence is retained.
     * Every subsequent occurrence becomes INVALID.
     */
    private function markDuplicateTins(): void
    {
        $sql = <<<'SQL'
            WITH ranked_rows AS (
                SELECT
                    id,
                    row_number,
                    tin,

                    ROW_NUMBER() OVER (
                        PARTITION BY tin
                        ORDER BY row_number ASC, id ASC
                    ) AS occurrence_number,

                    FIRST_VALUE(row_number) OVER (
                        PARTITION BY tin
                        ORDER BY row_number ASC, id ASC
                    ) AS first_row_number

                FROM import_rows

                WHERE import_batch_id = ?
                  AND tin IS NOT NULL
                  AND BTRIM(tin) <> ''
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
                validation_status = 'INVALID',

                validation_errors =
                    COALESCE(
                        target.validation_errors,
                        '{}'::jsonb
                    )
                    ||
                    jsonb_build_object(
                        'tin',

                        COALESCE(
                            target.validation_errors -> 'tin',
                            '[]'::jsonb
                        )
                        ||
                        jsonb_build_array(
                            'Duplicate TIN in this import file. '
                            ||
                            'First occurrence is row '
                            ||
                            duplicate_rows.first_row_number
                            ||
                            '.'
                        )
                    ),

                updated_at = NOW()

            FROM duplicate_rows

            WHERE target.id = duplicate_rows.id
        SQL;

        DB::statement($sql, [
            $this->batchId,
        ]);
    }

    /**
     * Calculate staging statistics directly from PostgreSQL.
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
            ->first();

        return [
            'total_rows' => (int) $statistics->total_rows,
            'valid_rows' => (int) $statistics->valid_rows,
            'invalid_rows' => (int) $statistics->invalid_rows,
        ];
    }

    /**
     * Finalize staging and dispatch automatic processing.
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

            /*
             * Dispatch processing after the transaction commits.
             */
            ProcessImportChunkJob::dispatch($this->batchId)
                ->onQueue('imports')
                ->afterCommit();
        });
    }

    /**
     * Mark the batch as failed after all queue attempts are exhausted.
     */
    private function markFailed(Throwable $exception): void
    {
        ImportBatch::query()
            ->whereKey($this->batchId)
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
     * Handle permanent job failure.
     */
    public function failed(?Throwable $exception): void
    {
        $this->markFailed(
            $exception ?? new RuntimeException(
                'Import row staging failed.'
            )
        );
    }
}
