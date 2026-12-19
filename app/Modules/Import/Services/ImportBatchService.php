<?php

namespace App\Modules\Import\Services;

use App\Models\ImportBatch;
use App\Support\TinNormalizer;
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

    private const MAX_LICENSE_NUMBER_LENGTH = 100;

    private const MAX_BUSINESS_NAME_LENGTH = 255;

    private const MAX_OWNER_NAME_LENGTH = 255;

    private const REQUIRED_COLUMNS = [
        'MASTER' => [
            'tin',
            'license_number',
            'business_name',
            'phone_number',
        ],
        'PAID' => [
            'tin',
            'license_number',
        ],
        'UNPAID' => [
            'tin',
            'license_number',
        ],
    ];

    /**
     * Read, validate and stage an uploaded import batch.
     *
     * Valid rows are staged for automatic processing.
     * Invalid rows are retained for reporting.
     *
     * A TIN may appear multiple times when each row has a
     * different license number.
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

        if (
            !$upload->file_path ||
            !$disk->exists($upload->file_path)
        ) {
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

        /*
         * Track exact normalized TIN + license combinations.
         *
         * The same TIN with different license numbers is allowed.
         */
        $seenLicensePairs = [];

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

                    /*
                     * Normalize TIN BEFORE validation and duplicate
                     * detection.
                     *
                     * Invalid TINs become null and are rejected by
                     * validateRow().
                     */
                    $tin = TinNormalizer::normalize(
                        $normalized['tin'] ?? null
                    );

                    $normalized['tin'] = $tin;

                    /*
                     * Normalize license number without converting
                     * it to an integer.
                     *
                     * Leading zeros must be preserved.
                     */
                    $licenseNumber = $normalized['license_number'] ?? null;

                    if ($licenseNumber !== null) {
                        $licenseNumber = trim($licenseNumber);

                        $normalized['license_number'] = $licenseNumber;
                    }

                    /*
                     * Validate the normalized row.
                     */
                    $errors = $this->validateRow(
                        $normalized,
                        $batch->import_type
                    );

                    /*
                     * Reject duplicate normalized TIN + license pairs.
                     *
                     * Different licenses belonging to the same TIN
                     * are allowed.
                     */
                    if (
                        $tin !== null &&
                        $licenseNumber !== null &&
                        $licenseNumber !== ''
                    ) {
                        $pairKey = $this->licensePairKey(
                            $tin,
                            $licenseNumber
                        );

                        if (isset($seenLicensePairs[$pairKey])) {
                            $errors[] = (
                                'Duplicate TIN and license number '
                                . 'combination in this import file.'
                            );
                        } else {
                            $seenLicensePairs[$pairKey] = true;
                        }
                    }

                    $isValid = $errors === [];

                    if ($isValid) {
                        $validRows++;
                    } else {
                        $invalidRows++;
                    }

                    $now = now();

                    $insertBuffer[] = [
                        'import_batch_id' => $batch->id,
                        'row_number' => $dataRowNumber + 1,

                        'tin' => $normalized['tin'] ?? null,
                        'license_number' => $normalized['license_number'] ?? null,

                        'business_name' => $normalized['business_name'] ?? null,
                        'owner_name' => $normalized['owner_name'] ?? null,
                        'phone_number' => $normalized['phone_number'] ?? null,

                        'raw_data' => json_encode(
                            $this->mapRawRow($headers, $values),
                            JSON_UNESCAPED_UNICODE
                                | JSON_INVALID_UTF8_SUBSTITUTE
                        ),

                        'validation_status' => $isValid
                            ? 'VALID'
                            : 'INVALID',

                        'validation_errors' => json_encode(
                            $errors,
                            JSON_UNESCAPED_UNICODE
                                | JSON_INVALID_UTF8_SUBSTITUTE
                        ),

                        'processing_status' => 'PENDING',
                        'processing_error' => null,
                        'processed_at' => null,

                        'created_at' => $now,
                        'updated_at' => $now,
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

                $metadata['duplicate_detection'] = 'TIN_AND_LICENSE_NUMBER';

                $metadata['tin_normalization'] = 'PAD_LEFT_TO_10_DIGITS';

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
                        'error_message' => (
                            'No valid rows were found in the import file.'
                        ),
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
             * Only a batch that is still VALIDATING can be changed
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

                if (
                    !$lockedBatch ||
                    $lockedBatch->status !== 'VALIDATING'
                ) {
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
            $header = mb_strtolower($header, 'UTF-8');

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
        $requiredColumns = self::REQUIRED_COLUMNS[$importType] ?? null;

        if ($requiredColumns === null) {
            throw new RuntimeException(
                'Unsupported import type: ' . $importType
            );
        }

        $columnAliases = [
            'tin' => [
                'tin',
                'taxidentificationnumber',
            ],

            'license_number' => [
                'licensenumber',
                'licenseno',
                'licensenum',
                'businesslicensenumber',
                'tradelicensenumber',
                'license',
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
        ];

        $missing = [];

        foreach ($requiredColumns as $column) {
            $aliases = $columnAliases[$column] ?? [$column];

            if (!array_intersect($aliases, $headers)) {
                $missing[] = $column;
            }
        }

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'headers' => [
                    'Missing required columns: '
                        . implode(', ', $missing),
                ],
            ]);
        }
    }

    /**
     * Map a spreadsheet row to normalized import fields.
     *
     * Supports:
     * - TIN
     * - License number
     * - Business name
     * - Phone number
     * - first_name + middle_name + last_name
     * - owner_name
     * - manager_name
     *
     * Separate name fields are combined into owner_name.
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

            'license_number' => $this->firstValue($mapped, [
                'licensenumber',
                'licenseno',
                'licensenum',
                'businesslicensenumber',
                'tradelicensenumber',
                'license',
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
     * Validate a normalized import row.
     */
    private function validateRow(
        array $row,
        string $importType
    ): array {
        $errors = [];

        $tin = $row['tin'] ?? null;
        $licenseNumber = $row['license_number'] ?? null;

        if ($tin === null || trim($tin) === '') {
            $errors[] = 'TIN is required.';
        } elseif (!preg_match('/^[0-9]{10}$/', $tin)) {
            $errors[] = 'TIN must contain exactly 10 digits.';
        }

        if (
            $licenseNumber === null ||
            trim($licenseNumber) === ''
        ) {
            $errors[] = 'License number is required.';
        } elseif (
            mb_strlen($licenseNumber, 'UTF-8')
            > self::MAX_LICENSE_NUMBER_LENGTH
        ) {
            $errors[] = 'License number must not exceed 100 characters.';
        }

        if ($importType === 'MASTER') {
            $businessName = $row['business_name'] ?? null;
            $phoneNumber = $row['phone_number'] ?? null;
            $ownerName = $row['owner_name'] ?? null;

            if (
                $businessName === null ||
                trim($businessName) === ''
            ) {
                $errors[] = 'Business name is required.';
            } elseif (
                mb_strlen($businessName, 'UTF-8')
                > self::MAX_BUSINESS_NAME_LENGTH
            ) {
                $errors[] = 'Business name must not exceed 255 characters.';
            }

            if (
                $phoneNumber === null ||
                trim($phoneNumber) === ''
            ) {
                $errors[] = 'Phone number is required.';
            } elseif (!$this->isValidPhoneNumber($phoneNumber)) {
                $errors[] = 'Phone number format is invalid.';
            }

            if (
                $ownerName !== null &&
                mb_strlen($ownerName, 'UTF-8')
                > self::MAX_OWNER_NAME_LENGTH
            ) {
                $errors[] = 'Owner name must not exceed 255 characters.';
            }
        }

        return $errors;
    }

    /**
     * Generate a collision-safe key for a normalized TIN + license pair.
     */
    private function licensePairKey(
        string $tin,
        string $licenseNumber
    ): string {
        $normalizedTin = TinNormalizer::normalize($tin);

        if ($normalizedTin === null) {
            throw new RuntimeException(
                'Cannot generate a license pair key for an invalid TIN.'
            );
        }

        return 'license:' . hash(
            'sha256',
            $normalizedTin . "\0" . trim($licenseNumber)
        );
    }

    /**
     * Basic phone number validation.
     *
     * Accepts 7–20 digits, optionally starting with +.
     * This is a trader data format check, not OTP validation.
     */
    private function isValidPhoneNumber(string $phone): bool
    {
        $normalized = preg_replace(
            '/[\s\-()]/',
            '',
            trim($phone)
        );

        return $normalized !== null && (bool) preg_match(
            '/^\+?[0-9]{7,20}$/',
            $normalized
        );
    }

    /**
     * Preserve original spreadsheet values for audit.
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
