<?php

namespace App\Modules\Import\Services;

use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Support\TinNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use Throwable;

class ImportProcessingService
{
    private const ROWS_PER_CHUNK = 1000;

    private const MAX_ERROR_LENGTH = 2000;

    private const MASTER_TIN_NOT_FOUND =
        'MASTER_TIN_NOT_FOUND: TIN does not exist in the master trader register.';

    public function processNextChunk(ImportBatch $batch): bool
    {
        return DB::transaction(function () use ($batch): bool {
            $lockedBatch = ImportBatch::query()
                ->whereKey($batch->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedBatch->status !== 'PROCESSING') {
                return false;
            }

            if (!in_array(
                $lockedBatch->import_type,
                ['MASTER', 'PAID', 'UNPAID'],
                true
            )) {
                throw new RuntimeException(
                    'Unsupported import type: '
                    . $lockedBatch->import_type
                );
            }

            if (!$lockedBatch->annual_period_id) {
                throw new RuntimeException(
                    'The import batch has no annual period assigned.'
                );
            }

            $rows = ImportRow::query()
                ->where('import_batch_id', $lockedBatch->id)
                ->where('validation_status', 'VALID')
                ->where('processing_status', 'PENDING')
                ->orderBy('row_number')
                ->limit(self::ROWS_PER_CHUNK)
                ->lockForUpdate()
                ->get();

            if ($rows->isNotEmpty()) {
                match ($lockedBatch->import_type) {
                    'MASTER' => $this->processMasterChunk(
                        $lockedBatch,
                        $rows
                    ),

                    'PAID' => $this->processPaidChunk(
                        $lockedBatch,
                        $rows
                    ),

                    'UNPAID' => $this->processUnpaidChunk(
                        $lockedBatch,
                        $rows
                    ),
                };
            }

            $this->refreshCounters($lockedBatch);

            return ImportRow::query()
                ->where('import_batch_id', $lockedBatch->id)
                ->where('validation_status', 'VALID')
                ->where('processing_status', 'PENDING')
                ->exists();
        }, 3);
    }

    /*
    |--------------------------------------------------------------------------
    | MASTER IMPORT
    |--------------------------------------------------------------------------
    */

    private function processMasterChunk(
        ImportBatch $batch,
        Collection $rows
    ): void {
        $now = now();

        $groups = [];
        $failedRows = [];
        $skippedRows = [];

        foreach ($rows as $row) {
            try {
                $tin = $this->normalizeTin($row->tin);
                $key = $this->tinGroupKey($tin);

                $groups[$key] ??= [
                    'tin' => $tin,
                    'rows' => [],
                ];

                $groups[$key]['rows'][] = $row;
            } catch (RuntimeException $exception) {
                $failedRows[$row->id] = $this->errorMessage(
                    $exception
                );
            }
        }

        if ($groups === []) {
            $this->markFailedAndSkippedRows(
                $failedRows,
                $skippedRows
            );

            return;
        }

        $preparedGroups = [];

        foreach ($groups as $key => $group) {
            $eligibleRows = [];

            foreach ($group['rows'] as $row) {
                try {
                    $prepared = $this->prepareMasterLicenseRow(
                        $row,
                        $group['tin']
                    );

                    if ($prepared === null) {
                        $skippedRows[$row->id] =
                            'This license number already belongs to another TIN. The existing license ownership was not changed.';

                        continue;
                    }

                    $eligibleRows[$row->id] = $prepared;
                } catch (RuntimeException $exception) {
                    $failedRows[$row->id] = $this->errorMessage(
                        $exception
                    );
                }
            }

            if ($eligibleRows !== []) {
                $preparedGroups[$key] = [
                    'tin' => $group['tin'],
                    'rows' => $eligibleRows,
                ];
            }
        }

        if ($preparedGroups === []) {
            $this->markFailedAndSkippedRows(
                $failedRows,
                $skippedRows
            );

            return;
        }

        $tins = array_values(
            array_unique(
                array_column($preparedGroups, 'tin')
            )
        );

        $canonicalRows = $this->getCanonicalMasterRows(
            $batch,
            $tins
        );

        $traderRecords = [];
        $traderGroupKeys = [];

        foreach ($preparedGroups as $key => $group) {
            $tin = $group['tin'];

            try {
                $canonical = $canonicalRows->get($key);

                if (!$canonical) {
                    throw new RuntimeException(
                        "No valid master information found for TIN: {$tin}"
                    );
                }

                $phoneNumber = $this->normalizeOptionalText(
                    $canonical->phone_number
                );

                if ($phoneNumber === null) {
                    throw new RuntimeException(
                        "Phone number is missing for TIN: {$tin}"
                    );
                }

                $ownerName = $this->normalizeOptionalText(
                    $canonical->owner_name
                );

                $traderRecords[] = [
                    'id' => (string) Str::uuid(),
                    'tin' => $tin,
                    'owner_name' => $ownerName,
                    'phone_number' => $phoneNumber,
                    'last_imported_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $traderGroupKeys[$key] = $group;
            } catch (RuntimeException $exception) {
                foreach ($group['rows'] as $rowId => $prepared) {
                    $failedRows[$rowId] = $this->errorMessage(
                        $exception
                    );
                }
            }
        }

        if ($traderRecords === []) {
            $this->markFailedAndSkippedRows(
                $failedRows,
                $skippedRows
            );

            return;
        }

        $this->upsertTraders($traderRecords);

        /*
         * Retrieve traders using normalized TIN matching.
         *
         * This supports older database records such as 21876
         * while the new canonical value is 0000021876.
         */
        $traders = DB::table('traders')
            ->whereIn(
                DB::raw("
                    CASE
                        WHEN BTRIM(tin) ~ '^[0-9]{1,10}$'
                        THEN LPAD(BTRIM(tin), 10, '0')
                        ELSE NULL
                    END
                "),
                array_column($traderRecords, 'tin')
            )
            ->get([
                'id',
                'tin',
            ]);

        $tradersByTin = $traders->keyBy(
            fn ($trader) => $this->tinGroupKey(
                $this->normalizeTin($trader->tin)
            )
        );

        $processedRowIds = [];

        foreach ($traderGroupKeys as $key => $group) {
            $tin = $group['tin'];
            $trader = $tradersByTin->get($key);

            if (!$trader) {
                foreach ($group['rows'] as $rowId => $prepared) {
                    $failedRows[$rowId] =
                        "Trader could not be retrieved after upsert for TIN: {$tin}";
                }

                continue;
            }

            $annualTraderId = null;

            foreach ($group['rows'] as $rowId => $prepared) {
                try {
                    $existingLicense = DB::table('trader_licenses')
                        ->where(
                            'license_number',
                            $prepared['license_number']
                        )
                        ->first([
                            'id',
                            'trader_id',
                        ]);

                    if (
                        $existingLicense
                        && (string) $existingLicense->trader_id
                            !== (string) $trader->id
                    ) {
                        $skippedRows[$rowId] =
                            'This license number already belongs to another TIN. The existing license ownership was not changed.';

                        continue;
                    }

                    if ($annualTraderId === null) {
                        $annualTraderId = $this->getOrCreateAnnualTrader(
                            $batch,
                            (string) $trader->id,
                            $now
                        );
                    }

                    if ($existingLicense) {
                        $this->updateExistingLicense(
                            (string) $existingLicense->id,
                            $prepared['business_name'],
                            $prepared['location'],
                            $now
                        );

                        $licenseId = (string) $existingLicense->id;
                    } else {
                        $licenseId = (string) Str::uuid();

                        DB::table('trader_licenses')->insert([
                            'id' => $licenseId,
                            'trader_id' => $trader->id,
                            'license_number' => $prepared['license_number'],
                            'business_name' => $prepared['business_name'],
                            'city' => $prepared['location']['city'],
                            'subcity' => $prepared['location']['subcity'],
                            'wereda' => $prepared['location']['wereda'],
                            'last_imported_at' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    DB::table('annual_trader_licenses')
                        ->insertOrIgnore([
                            'id' => (string) Str::uuid(),
                            'annual_trader_id' => $annualTraderId,
                            'trader_license_id' => $licenseId,
                            'payment_status' => 'UNPAID',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                    $processedRowIds[] = $rowId;
                } catch (PDOException $exception) {
                    throw $exception;
                } catch (RuntimeException $exception) {
                    $failedRows[$rowId] = $this->errorMessage(
                        $exception
                    );
                }
            }
        }

        $this->markRows(
            $processedRowIds,
            'PROCESSED'
        );

        $this->markFailedAndSkippedRows(
            $failedRows,
            $skippedRows
        );
    }

    private function prepareMasterLicenseRow(
        ImportRow $row,
        string $tin
    ): ?array {
        $licenseNumber = $this->normalizeLicenseNumber(
            $row->license_number
        );

        $businessName = $this->normalizeOptionalText(
            $row->business_name
        );

        if ($businessName === null) {
            throw new RuntimeException(
                'License business name is missing.'
            );
        }

        $location = $this->extractLocation(
            $this->getRawData($row)
        );

        $existingLicense = DB::table('trader_licenses as license')
            ->join(
                'traders as trader',
                'trader.id',
                '=',
                'license.trader_id'
            )
            ->where(
                'license.license_number',
                $licenseNumber
            )
            ->first([
                'license.id',
                'license.trader_id',
                'trader.tin',
            ]);

        if ($existingLicense) {
            $existingTin = $this->normalizeTin(
                $existingLicense->tin
            );

            if ($existingTin !== $tin) {
                return null;
            }
        }

        return [
            'license_number' => $licenseNumber,
            'business_name' => $businessName,
            'location' => $location,
        ];
    }

    private function getCanonicalMasterRows(
        ImportBatch $batch,
        array $tins
    ): Collection {
        if ($tins === []) {
            return collect();
        }

        $placeholders = implode(
            ', ',
            array_fill(0, count($tins), '?')
        );

        /*
         * Compare TINs in their normalized 10-digit form.
         *
         * The regex guard is important because PostgreSQL LPAD()
         * can truncate values longer than the requested length.
         */
        $sql = "
            SELECT DISTINCT ON (
                LPAD(BTRIM(tin), 10, '0')
            ) *
            FROM import_rows
            WHERE import_batch_id = ?
                AND validation_status = 'VALID'
                AND BTRIM(tin) ~ '^[0-9]{1,10}$'
                AND LPAD(BTRIM(tin), 10, '0') IN ({$placeholders})
            ORDER BY
                LPAD(BTRIM(tin), 10, '0'),
                CASE
                    WHEN NULLIF(BTRIM(phone_number), '') IS NOT NULL
                    THEN 0
                    ELSE 1
                END,
                CASE
                    WHEN NULLIF(BTRIM(owner_name), '') IS NOT NULL
                    THEN 0
                    ELSE 1
                END,
                row_number ASC
        ";

        $results = DB::select(
            $sql,
            array_merge(
                [$batch->id],
                $tins
            )
        );

        return ImportRow::hydrate($results)
            ->keyBy(
                fn (ImportRow $row) => $this->tinGroupKey(
                    $this->normalizeTin($row->tin)
                )
            );
    }

    private function upsertTraders(array $records): void
    {
        if ($records === []) {
            return;
        }

        $values = [];
        $bindings = [];

        foreach ($records as $record) {
            $values[] = '(?, ?, ?, ?, ?, ?, ?)';

            $bindings[] = $record['id'];
            $bindings[] = $record['tin'];
            $bindings[] = $record['owner_name'];
            $bindings[] = $record['phone_number'];
            $bindings[] = $record['last_imported_at'];
            $bindings[] = $record['created_at'];
            $bindings[] = $record['updated_at'];
        }

        $sql = '
            INSERT INTO traders (
                id,
                tin,
                owner_name,
                phone_number,
                last_imported_at,
                created_at,
                updated_at
            )
            VALUES ' . implode(', ', $values) . '

            ON CONFLICT (tin)
            DO UPDATE SET
                owner_name = CASE
                    WHEN NULLIF(BTRIM(EXCLUDED.owner_name), \'\') IS NOT NULL
                    THEN EXCLUDED.owner_name
                    ELSE traders.owner_name
                END,
                phone_number = EXCLUDED.phone_number,
                last_imported_at = EXCLUDED.last_imported_at,
                updated_at = EXCLUDED.updated_at
        ';

        DB::statement($sql, $bindings);
    }

    private function getOrCreateAnnualTrader(
        ImportBatch $batch,
        string $traderId,
        mixed $now
    ): string {
        DB::table('annual_traders')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'annual_period_id' => $batch->annual_period_id,
            'trader_id' => $traderId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $annualTrader = DB::table('annual_traders')
            ->where('annual_period_id', $batch->annual_period_id)
            ->where('trader_id', $traderId)
            ->first(['id']);

        if (!$annualTrader) {
            throw new RuntimeException(
                'Unable to create or retrieve the annual trader registration.'
            );
        }

        return (string) $annualTrader->id;
    }

    private function updateExistingLicense(
        string $licenseId,
        string $businessName,
        array $location,
        mixed $now
    ): void {
        $updates = [
            'business_name' => $businessName,
            'last_imported_at' => $now,
            'updated_at' => $now,
        ];

        foreach (['city', 'subcity', 'wereda'] as $field) {
            if (($location[$field] ?? null) !== null) {
                $updates[$field] = $location[$field];
            }
        }

        DB::table('trader_licenses')
            ->where('id', $licenseId)
            ->update($updates);
    }

    /*
    |--------------------------------------------------------------------------
    | PAID AND UNPAID IMPORTS
    |--------------------------------------------------------------------------
    */

    private function processPaymentStatusChunk(
        ImportBatch $batch,
        Collection $rows,
        string $paymentStatus
    ): void {
        if (!in_array($paymentStatus, ['PAID', 'UNPAID'], true)) {
            throw new RuntimeException(
                "Unsupported payment status: {$paymentStatus}"
            );
        }

        $processedRows = [];
        $failedRows = [];
        $skippedRows = [];

        foreach ($rows as $row) {
            try {
                $tin = $this->normalizeTin($row->tin);

                $licenseNumber = $this->normalizeLicenseNumber(
                    $row->license_number
                );

                /*
                 * Match both padded and legacy unpadded numeric TINs.
                 */
                $trader = DB::table('traders')
                    ->whereRaw(
                        "
                        CASE
                            WHEN BTRIM(tin) ~ '^[0-9]{1,10}$'
                            THEN LPAD(BTRIM(tin), 10, '0')
                            ELSE NULL
                        END = ?
                        ",
                        [$tin]
                    )
                    ->first(['id']);

                /*
                 * EXPECTED SKIP:
                 *
                 * A TIN absent from the master register cannot
                 * have a valid master trader-license relationship.
                 */
                if (!$trader) {
                    $skippedRows[$row->id] =
                        self::MASTER_TIN_NOT_FOUND;

                    continue;
                }

                $license = DB::table('trader_licenses')
                    ->where('trader_id', $trader->id)
                    ->where('license_number', $licenseNumber)
                    ->first(['id']);

                if (!$license) {
                    $skippedRows[$row->id] =
                        'LICENSE_NOT_FOUND: This license number does not exist under the supplied TIN.';

                    continue;
                }

                $annualTrader = DB::table('annual_traders')
                    ->where(
                        'annual_period_id',
                        $batch->annual_period_id
                    )
                    ->where('trader_id', $trader->id)
                    ->first(['id']);

                if (!$annualTrader) {
                    $skippedRows[$row->id] =
                        'ANNUAL_TRADER_NOT_FOUND: Trader is not registered in the selected annual period.';

                    continue;
                }

                $annualLicense = DB::table('annual_trader_licenses')
                    ->where(
                        'annual_trader_id',
                        $annualTrader->id
                    )
                    ->where(
                        'trader_license_id',
                        $license->id
                    )
                    ->first(['id']);

                if (!$annualLicense) {
                    $skippedRows[$row->id] =
                        'ANNUAL_LICENSE_NOT_FOUND: This license does not have a record in the selected annual period.';

                    continue;
                }

                DB::table('annual_trader_licenses')
                    ->where('id', $annualLicense->id)
                    ->update([
                        'payment_status' => $paymentStatus,
                        'last_payment_import_id' => $batch->id,
                        'updated_at' => now(),
                    ]);

                $processedRows[] = $row->id;
            } catch (PDOException $exception) {
                throw $exception;
            } catch (RuntimeException $exception) {
                $failedRows[$row->id] = $this->errorMessage(
                    $exception
                );
            }
        }

        $this->markRows(
            $processedRows,
            'PROCESSED'
        );

        $this->markFailedAndSkippedRows(
            $failedRows,
            $skippedRows
        );
    }

    private function processPaidChunk(
        ImportBatch $batch,
        Collection $rows
    ): void {
        $this->processPaymentStatusChunk(
            $batch,
            $rows,
            'PAID'
        );
    }

    private function processUnpaidChunk(
        ImportBatch $batch,
        Collection $rows
    ): void {
        $this->processPaymentStatusChunk(
            $batch,
            $rows,
            'UNPAID'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | RAW DATA AND LOCATION HELPERS
    |--------------------------------------------------------------------------
    */

    private function getRawData(ImportRow $row): array
    {
        $rawData = $row->raw_data;

        if (is_array($rawData)) {
            return $rawData;
        }

        if (is_object($rawData)) {
            return (array) $rawData;
        }

        if (!is_string($rawData) || trim($rawData) === '') {
            return [];
        }

        $decoded = json_decode($rawData, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function extractLocation(array $rawData): array
    {
        return [
            'city' => $this->firstAvailableValue(
                $rawData,
                ['city', 'town']
            ),

            'subcity' => $this->firstAvailableValue(
                $rawData,
                [
                    'subcity',
                    'sub_city',
                    'sub_city_name',
                    'subcity_name',
                ]
            ),

            'wereda' => $this->firstAvailableValue(
                $rawData,
                [
                    'wereda',
                    'woreda',
                    'wereda_number',
                    'woreda_number',
                ]
            ),
        ];
    }

    private function firstAvailableValue(
        array $data,
        array $keys
    ): ?string {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }

            $value = $this->normalizeOptionalText(
                $data[$key]
            );

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function normalizeOptionalText(
        mixed $value
    ): ?string {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function normalizeLicenseNumber(
        mixed $licenseNumber
    ): string {
        if (!is_scalar($licenseNumber)) {
            throw new RuntimeException(
                'License number must be a scalar value.'
            );
        }

        $licenseNumber = trim((string) $licenseNumber);

        if ($licenseNumber === '') {
            throw new RuntimeException(
                'License number is empty.'
            );
        }

        return $licenseNumber;
    }

    /*
    |--------------------------------------------------------------------------
    | IMPORT ROW HELPERS
    |--------------------------------------------------------------------------
    */

    private function markRows(
        array $rowIds,
        string $status,
        ?string $error = null
    ): void {
        $rowIds = array_values(
            array_unique($rowIds)
        );

        if ($rowIds === []) {
            return;
        }

        DB::table('import_rows')
            ->whereIn('id', $rowIds)
            ->where('processing_status', 'PENDING')
            ->update([
                'processing_status' => $status,
                'processing_error' => $error,
                'processed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function markFailedAndSkippedRows(
        array $failedRows,
        array $skippedRows
    ): void {
        $this->markRowsByError(
            $failedRows,
            'FAILED'
        );

        $this->markRowsByError(
            $skippedRows,
            'SKIPPED'
        );
    }

    private function markRowsByError(
        array $rowsByError,
        string $status
    ): void {
        if ($rowsByError === []) {
            return;
        }

        $grouped = [];

        foreach ($rowsByError as $rowId => $error) {
            $grouped[$error][] = $rowId;
        }

        foreach ($grouped as $error => $rowIds) {
            $this->markRows(
                $rowIds,
                $status,
                $error
            );
        }
    }

    /**
     * Normalize TIN to exactly 10 numeric digits.
     *
     * Shorter numeric values are left-padded with zeros.
     * Invalid values throw an exception.
     */
    private function normalizeTin(mixed $tin): string
    {
        $normalized = TinNormalizer::normalize($tin);

        if ($normalized === null) {
            throw new RuntimeException(
                'TIN must contain 1–10 numeric digits.'
            );
        }

        return $normalized;
    }

    private function tinGroupKey(string $tin): string
    {
        return 'tin:' . $tin;
    }

    private function errorMessage(
        Throwable $exception
    ): string {
        return mb_substr(
            $exception->getMessage(),
            0,
            self::MAX_ERROR_LENGTH
        );
    }

    /*
    |--------------------------------------------------------------------------
    | PROCESSING COUNTERS
    |--------------------------------------------------------------------------
    */

    private function refreshCounters(
        ImportBatch $batch
    ): void {
        $counts = ImportRow::query()
            ->where('import_batch_id', $batch->id)
            ->where('validation_status', 'VALID')
            ->selectRaw("
                COUNT(*) FILTER (
                    WHERE processing_status IN (
                        'PROCESSED',
                        'FAILED',
                        'SKIPPED'
                    )
                ) AS processed_count
            ")
            ->selectRaw("
                COUNT(*) FILTER (
                    WHERE processing_status = 'PROCESSED'
                ) AS successful_count
            ")
            ->selectRaw("
                COUNT(*) FILTER (
                    WHERE processing_status = 'FAILED'
                ) AS failed_count
            ")
            ->selectRaw("
                COUNT(*) FILTER (
                    WHERE processing_status = 'SKIPPED'
                ) AS skipped_count
            ")
            ->first();

        $batch->update([
            'processed_rows' => (int) $counts->processed_count,
            'successful_rows' => (int) $counts->successful_count,
            'failed_rows' => (int) $counts->failed_count,
            'skipped_rows' => (int) $counts->skipped_count,
        ]);
    }
}
