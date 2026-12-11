<?php

namespace App\Modules\Import\Services;

use App\Models\ImportBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;
use Throwable;

class ImportBatchService
{
    private const INSERT_BATCH_SIZE = 1000;

    private const REQUIRED_MASTER_COLUMNS = [
        'tin',
        'business_name',
        'phone_number',
    ];

    /**
     * Read, validate and stage an uploaded import batch.
     *
     * Valid rows are staged for automatic processing.
     * Invalid rows are retained for reporting.
     */
    public function validateAndStage(ImportBatch $batch): ImportBatch
    {
        $batch->loadMissing('upload');

        if (!$batch->upload) {
            throw new RuntimeException(
                'The import batch has no associated upload.'
            );
        }

        if ($batch->status !== 'VALIDATING') {
            throw ValidationException::withMessages([
                'status' => [
                    'Only batches awaiting validation can be validated.',
                ],
            ]);
        }

        $upload = $batch->upload;
        $disk = Storage::disk($upload->disk);

        if (!$upload->file_path || !$disk->exists($upload->file_path)) {
            throw new RuntimeException(
                'The assembled import file could not be found.'
            );
        }

        $filePath = $disk->path($upload->file_path);

        $extension = strtolower(
            pathinfo($upload->original_name, PATHINFO_EXTENSION)
        );

        $reader = $this->makeReader($extension);

        $totalRows = 0;
        $validRows = 0;
        $invalidRows = 0;

        $seenTins = [];
        $insertBuffer = [];

        $headers = null;
        $dataRowNumber = 0;
        $firstSheetProcessed = false;

        try {
            $reader->open($filePath);

            foreach ($reader->getSheetIterator() as $sheet) {
                if ($firstSheetProcessed) {
                    break;
                }

                $firstSheetProcessed = true;

                foreach ($sheet->getRowIterator() as $row) {
                    $values = $row->toArray();

                    if ($headers === null) {
                        $headers = $this->normalizeHeaders($values);

                        $this->validateHeaders(
                            $headers,
                            $batch->import_type
                        );

                        continue;
                    }

                    $dataRowNumber++;

                    if ($this->isEmptyRow($values)) {
                        continue;
                    }

                    $totalRows++;

                    $normalized = $this->mapRow(
                        $headers,
                        $values
                    );

                    $errors = $this->validateRow(
                        $normalized,
                        $batch->import_type
                    );

                    $tin = $normalized['tin'] ?? null;

                    if ($tin !== null && $tin !== '') {
                        $normalizedTin = strtoupper(trim($tin));

                        if (isset($seenTins[$normalizedTin])) {
                            $errors[] = 'Duplicate TIN in this import file.';
                        } else {
                            $seenTins[$normalizedTin] = true;
                        }

                        $normalized['tin'] = $normalizedTin;
                    }

                    $isValid = $errors === [];

                    if ($isValid) {
                        $validRows++;
                    } else {
                        $invalidRows++;
                    }

                    $insertBuffer[] = [
                        'import_batch_id' => $batch->id,
                        'row_number' => $dataRowNumber + 1,

                        'tin' => $normalized['tin'] ?? null,
                        'business_name' => $normalized['business_name'] ?? null,
                        'owner_name' => $normalized['owner_name'] ?? null,
                        'phone_number' => $normalized['phone_number'] ?? null,

                        'raw_data' => json_encode(
                            $this->mapRawRow($headers, $values),
                            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                        ),

                        'validation_status' => $isValid
                            ? 'VALID'
                            : 'INVALID',

                        'validation_errors' => json_encode(
                            $errors,
                            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                        ),

                        'processing_status' => 'PENDING',
                        'processing_error' => null,
                        'processed_at' => null,

                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    if (count($insertBuffer) >= self::INSERT_BATCH_SIZE) {
                        $this->insertRows($insertBuffer);
                        $insertBuffer = [];
                    }
                }
            }

            if ($headers === null) {
                throw new RuntimeException(
                    'The import file is empty or does not contain a header row.'
                );
            }

            if ($insertBuffer !== []) {
                $this->insertRows($insertBuffer);
                $insertBuffer = [];
            }

            if ($totalRows === 0) {
                throw new RuntimeException(
                    'The import file does not contain any data rows.'
                );
            }

            return DB::transaction(function () use (
                $batch,
                $totalRows,
                $validRows,
                $invalidRows
            ): ImportBatch {
                $lockedBatch = ImportBatch::query()
                    ->whereKey($batch->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedBatch->status !== 'VALIDATING') {
                    throw new RuntimeException(
                        'The import batch status changed during validation.'
                    );
                }

                $metadata = $lockedBatch->metadata ?? [];

                if (!is_array($metadata)) {
                    $metadata = [];
                }

                $metadata['validation_completed_at'] = now()->toISOString();

                if ($validRows === 0) {
                    $lockedBatch->update([
                        'total_rows' => $totalRows,
                        'valid_rows' => 0,
                        'invalid_rows' => $invalidRows,
                        'processed_rows' => 0,
                        'successful_rows' => 0,
                        'failed_rows' => 0,
                        'skipped_rows' => 0,
                        'status' => 'FAILED',
                        'error_message' => 'No valid rows were found in the import file.',
                        'failed_at' => now(),
                        'metadata' => $metadata,
                    ]);

                    return $lockedBatch->fresh();
                }

                $lockedBatch->update([
                    'total_rows' => $totalRows,
                    'valid_rows' => $validRows,
                    'invalid_rows' => $invalidRows,
                    'processed_rows' => 0,
                    'successful_rows' => 0,
                    'failed_rows' => 0,
                    'skipped_rows' => 0,
                    'status' => 'PROCESSING',
                    'error_message' => null,
                    'failed_at' => null,
                    'metadata' => $metadata,
                ]);

                return $lockedBatch->fresh();
            });
        } catch (Throwable $exception) {
            /*
             * Remove partially staged rows and mark the batch failed.
             *
             * Only the batch that is still VALIDATING can be changed
             * by this failure handler.
             */
            DB::transaction(function () use (
                $batch,
                $exception
            ): void {
                $lockedBatch = ImportBatch::query()
                    ->whereKey($batch->id)
                    ->lockForUpdate()
                    ->first();

                if (!$lockedBatch || $lockedBatch->status !== 'VALIDATING') {
                    return;
                }

                DB::table('import_rows')
                    ->where('import_batch_id', $lockedBatch->id)
                    ->delete();

                $lockedBatch->update([
                    'status' => 'FAILED',
                    'error_message' => mb_substr(
                        $exception->getMessage(),
                        0,
                        2000
                    ),
                    'failed_at' => now(),
                ]);
            });

            throw $exception;
        } finally {
            try {
                $reader->close();
            } catch (Throwable) {
                // The reader may not have opened successfully.
            }
        }
    }

    /**
     * Create the appropriate streaming reader.
     */
    private function makeReader(string $extension): object
    {
        return match ($extension) {
            'csv' => new CsvReader(),
            'xlsx' => new XlsxReader(),

            default => throw ValidationException::withMessages([
                'file' => [
                    'Only CSV and XLSX files are supported for streaming imports.',
                ],
            ]),
        };
    }

    /**
     * Normalize spreadsheet column headers.
     */
    private function normalizeHeaders(array $headers): array
    {
        return array_map(function ($header): string {
            $header = trim((string) $header);
            $header = mb_strtolower($header);

            return preg_replace('/[^a-z0-9]/', '', $header) ?? '';
        }, $headers);
    }

    /**
     * Ensure the required columns exist.
     */
    private function validateHeaders(
        array $headers,
        string $importType
    ): void {
        $requiredColumns = match ($importType) {
            'MASTER' => self::REQUIRED_MASTER_COLUMNS,
            'PAID' => ['tin'],

            default => throw new RuntimeException(
                'Unsupported import type: ' . $importType
            ),
        };

        $missing = [];

        foreach ($requiredColumns as $column) {
            $aliases = match ($column) {
                'tin' => [
                    'tin',
                    'taxidentificationnumber',
                ],

                'business_name' => [
                    'businessname',
                    'business',
                    'tradename',
                ],

                'phone_number' => [
                    'phonenumber',
                    'phone',
                    'mobilenumber',
                    'mobile',
                    'managerphone',
                ],

                default => [$column],
            };

            if (!array_intersect($aliases, $headers)) {
                $missing[] = $column;
            }
        }

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'headers' => [
                    'Missing required columns: ' . implode(', ', $missing),
                ],
            ]);
        }
    }

    /**
     * Map a spreadsheet row to normalized trader fields.
     *
     * Supports:
     * - first_name + middle_name + last_name
     * - owner_name
     * - manager_name
     *
     * Separate name fields are combined into owner_name.
     * A supplied combined name is used when separate names are empty.
     */
    private function mapRow(
        array $headers,
        array $values
    ): array {
        $mapped = [];

        foreach ($headers as $index => $header) {
            $value = $values[$index] ?? null;

            $mapped[$header] = $value !== null
                ? trim((string) $value)
                : null;
        }

        $firstName = $this->firstValue($mapped, [
            'firstname',
            'givenname',
            'first',
        ]);

        $middleName = $this->firstValue($mapped, [
            'middlename',
            'middle',
        ]);

        $lastName = $this->firstValue($mapped, [
            'lastname',
            'surname',
            'familyname',
            'last',
        ]);

        $combinedName = implode(' ', array_filter(
            [
                $firstName,
                $middleName,
                $lastName,
            ],
            fn (?string $name): bool => $name !== null && $name !== ''
        ));

        $ownerName = $this->firstValue($mapped, [
            'ownername',
            'managername',
            'ownermanagername',
            'owner',
            'manager',
        ]);

        return [
            'tin' => $this->firstValue($mapped, [
                'tin',
                'taxidentificationnumber',
            ]),

            'business_name' => $this->firstValue($mapped, [
                'businessname',
                'business',
                'tradename',
            ]),

            'owner_name' => $combinedName !== ''
                ? $combinedName
                : $ownerName,

            'phone_number' => $this->firstValue($mapped, [
                'phonenumber',
                'phone',
                'mobilenumber',
                'mobile',
                'managerphone',
            ]),
        ];
    }

    /**
     * Return the first non-empty value for a set of aliases.
     */
    private function firstValue(
        array $row,
        array $aliases
    ): ?string {
        foreach ($aliases as $alias) {
            if (
                isset($row[$alias]) &&
                $row[$alias] !== ''
            ) {
                return $row[$alias];
            }
        }

        return null;
    }

    /**
     * Validate a normalized trader row.
     */
    private function validateRow(
        array $row,
        string $importType
    ): array {
        $errors = [];

        if (empty($row['tin'])) {
            $errors[] = 'TIN is required.';
        } elseif (mb_strlen($row['tin']) > 50) {
            $errors[] = 'TIN must not exceed 50 characters.';
        }

        if ($importType === 'MASTER') {
            if (empty($row['business_name'])) {
                $errors[] = 'Business name is required.';
            } elseif (mb_strlen($row['business_name']) > 255) {
                $errors[] = 'Business name must not exceed 255 characters.';
            }

            if (empty($row['phone_number'])) {
                $errors[] = 'Phone number is required.';
            } elseif (!$this->isValidPhoneNumber($row['phone_number'])) {
                $errors[] = 'Phone number format is invalid.';
            }

            if (
                !empty($row['owner_name']) &&
                mb_strlen($row['owner_name']) > 255
            ) {
                $errors[] = 'Owner name must not exceed 255 characters.';
            }
        }

        return $errors;
    }

    /**
     * Basic phone number validation.
     */
    private function isValidPhoneNumber(string $phone): bool
    {
        $normalized = preg_replace('/[\s\-()]/', '', $phone);

        return (bool) preg_match(
            '/^\+?[0-9]{7,20}$/',
            $normalized
        );
    }

    /**
     * Preserve the original spreadsheet column values for audit.
     */
    private function mapRawRow(
        array $headers,
        array $values
    ): array {
        $raw = [];

        foreach ($headers as $index => $header) {
            $raw[$header] = $values[$index] ?? null;
        }

        return $raw;
    }

    /**
     * Detect completely empty spreadsheet rows.
     */
    private function isEmptyRow(array $values): bool
    {
        foreach ($values as $value) {
            if (
                $value !== null &&
                trim((string) $value) !== ''
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Insert staged rows in manageable batches.
     */
    private function insertRows(array $rows): void
    {
        DB::table('import_rows')->insert($rows);
    }
}
