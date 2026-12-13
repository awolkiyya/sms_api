<?php

namespace App\Modules\Import\Services;

use App\Models\ImportBatch;
use App\Models\ImportRow;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ImportProcessingService
{
    private const ROWS_PER_CHUNK = 1000;

    /**
     * Process one bounded chunk of valid pending rows.
     *
     * Returns:
     * true  = more valid pending rows remain.
     * false = no more valid pending rows remain.
     */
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

            $rows = ImportRow::query()
                ->where('import_batch_id', $lockedBatch->id)
                ->where('validation_status', 'VALID')
                ->where('processing_status', 'PENDING')
                ->orderBy('row_number')
                ->limit(self::ROWS_PER_CHUNK)
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) {
                return false;
            }

            match ($lockedBatch->import_type) {
                'MASTER' => $this->processMasterChunk(
                    $lockedBatch,
                    $rows
                ),

                'PAID' => $this->processPaidChunk(
                    $lockedBatch,
                    $rows
                ),

                default => throw new RuntimeException(
                    'Unsupported import type: ' . $lockedBatch->import_type
                ),
            };

            $this->refreshCounters($lockedBatch);

            return ImportRow::query()
                ->where('import_batch_id', $lockedBatch->id)
                ->where('validation_status', 'VALID')
                ->where('processing_status', 'PENDING')
                ->exists();
        }, 3);
    }

    /**
     * Bulk process MASTER trader records.
     *
     * Includes optional city, subcity, and wereda fields.
     *
     * Uses PostgreSQL INSERT ... ON CONFLICT.
     */
    private function processMasterChunk(
        ImportBatch $batch,
        Collection $rows
    ): void {
        $now = now();

        $records = [];
        $failedRows = [];
        $skippedRows = [];
        $seenTins = [];

        foreach ($rows as $row) {
            try {
                $tin = $this->normalizeTin($row->tin);

                /*
                 * Duplicate TINs should already have been detected
                 * during staging. This is an additional safeguard.
                 */
                if (isset($seenTins[$tin])) {
                    $skippedRows[] = $row->id;

                    continue;
                }

                $seenTins[$tin] = true;

                $businessName = trim(
                    (string) ($row->business_name ?? '')
                );

                $phoneNumber = trim(
                    (string) ($row->phone_number ?? '')
                );

                if ($businessName === '') {
                    throw new RuntimeException(
                        'Business name is empty.'
                    );
                }

                if ($phoneNumber === '') {
                    throw new RuntimeException(
                        'Phone number is empty.'
                    );
                }

                $ownerName = trim(
                    (string) ($row->owner_name ?? '')
                );

                /*
                 * Read the original imported row.
                 *
                 * Location fields are preserved in raw_data
                 * by StageImportRowsJob.
                 */
                $rawData = $this->getRawData($row);

                $location = $this->extractLocation($rawData);

                $records[] = [
                    'id' => (string) Str::uuid(),
                    'tin' => $tin,
                    'business_name' => $businessName,

                    'owner_name' => $ownerName !== ''
                        ? $ownerName
                        : null,

                    'phone_number' => $phoneNumber,

                    // Optional trader location information.
                    'city' => $location['city'],
                    'subcity' => $location['subcity'],
                    'wereda' => $location['wereda'],

                    'last_imported_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'import_row_id' => $row->id,
                ];
            } catch (Throwable $exception) {
                report($exception);

                $failedRows[$row->id] = mb_substr(
                    $exception->getMessage(),
                    0,
                    2000
                );
            }
        }

        if ($records !== []) {
            /*
             * Create or update master trader records.
             */
            $this->upsertTraders($records);

            /*
             * Retrieve the actual trader UUIDs after upsert.
             */
            $tradersByTin = DB::table('traders')
                ->whereIn(
                    'tin',
                    array_column($records, 'tin')
                )
                ->pluck('id', 'tin')
                ->all();

            $annualRecords = [];

            foreach ($records as $record) {
                $traderId = $tradersByTin[$record['tin']] ?? null;

                if (!$traderId) {
                    throw new RuntimeException(
                        'Trader could not be retrieved after bulk upsert: '
                        . $record['tin']
                    );
                }

                $annualRecords[] = [
                    'id' => (string) Str::uuid(),
                    'annual_period_id' => $batch->annual_period_id,
                    'trader_id' => $traderId,
                    'registration_status' => 'ACTIVE',
                    'payment_status' => 'UNPAID',
                    'joined_at' => $now,
                    'removed_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            /*
             * Create or reactivate annual memberships.
             *
             * Existing payment statuses remain unchanged.
             */
            $this->upsertAnnualMemberships($annualRecords);

            $this->markRows(
                array_column($records, 'import_row_id'),
                'PROCESSED'
            );
        }

        if ($skippedRows !== []) {
            $this->markRows(
                $skippedRows,
                'SKIPPED',
                'Duplicate TIN within the processing chunk.'
            );
        }

        foreach ($failedRows as $rowId => $error) {
            $this->markRows(
                [$rowId],
                'FAILED',
                $error
            );
        }
    }

    /**
     * Bulk upsert master traders.
     *
     * Existing optional information is preserved when the
     * corresponding imported value is NULL or empty.
     */
    private function upsertTraders(array $records): void
    {
        if ($records === []) {
            return;
        }

        $values = [];
        $bindings = [];

        foreach ($records as $record) {
            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

            $bindings[] = $record['id'];
            $bindings[] = $record['tin'];
            $bindings[] = $record['business_name'];
            $bindings[] = $record['owner_name'];
            $bindings[] = $record['phone_number'];
            $bindings[] = $record['city'];
            $bindings[] = $record['subcity'];
            $bindings[] = $record['wereda'];
            $bindings[] = $record['last_imported_at'];
            $bindings[] = $record['created_at'];
            $bindings[] = $record['updated_at'];
        }

        $sql = '
            INSERT INTO traders (
                id,
                tin,
                business_name,
                owner_name,
                phone_number,
                city,
                subcity,
                wereda,
                last_imported_at,
                created_at,
                updated_at
            )
            VALUES ' . implode(', ', $values) . '

            ON CONFLICT (tin)
            DO UPDATE SET
                business_name = EXCLUDED.business_name,

                phone_number = EXCLUDED.phone_number,

                owner_name = CASE
                    WHEN NULLIF(BTRIM(EXCLUDED.owner_name), \'\') IS NOT NULL
                    THEN EXCLUDED.owner_name
                    ELSE traders.owner_name
                END,

                city = CASE
                    WHEN NULLIF(BTRIM(EXCLUDED.city), \'\') IS NOT NULL
                    THEN EXCLUDED.city
                    ELSE traders.city
                END,

                subcity = CASE
                    WHEN NULLIF(BTRIM(EXCLUDED.subcity), \'\') IS NOT NULL
                    THEN EXCLUDED.subcity
                    ELSE traders.subcity
                END,

                wereda = CASE
                    WHEN NULLIF(BTRIM(EXCLUDED.wereda), \'\') IS NOT NULL
                    THEN EXCLUDED.wereda
                    ELSE traders.wereda
                END,

                last_imported_at = EXCLUDED.last_imported_at,
                updated_at = EXCLUDED.updated_at

            RETURNING id, tin
        ';

        DB::select($sql, $bindings);
    }

    /**
     * Retrieve the original imported row from raw_data.
     *
     * Supports both an already-decoded array and JSON string.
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

    /**
     * Extract optional trader location information.
     *
     * Supports common variations in source column names.
     */
    private function extractLocation(array $rawData): array
    {
        return [
            'city' => $this->firstAvailableValue(
                $rawData,
                [
                    'city',
                    'town',
                ]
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

    /**
     * Return the first non-empty normalized value.
     */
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

    /**
     * Normalize optional text values.
     */
    private function normalizeOptionalText(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Bulk create or reactivate annual memberships.
     *
     * Existing payment_status and last_payment_import_id
     * are deliberately NOT updated on conflict.
     */
    private function upsertAnnualMemberships(array $records): void
    {
        if ($records === []) {
            return;
        }

        $values = [];
        $bindings = [];

        foreach ($records as $record) {
            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';

            $bindings[] = $record['id'];
            $bindings[] = $record['annual_period_id'];
            $bindings[] = $record['trader_id'];
            $bindings[] = $record['registration_status'];
            $bindings[] = $record['payment_status'];
            $bindings[] = $record['joined_at'];
            $bindings[] = $record['removed_at'];
            $bindings[] = $record['created_at'];
            $bindings[] = $record['updated_at'];
        }

        $sql = '
            INSERT INTO annual_traders (
                id,
                annual_period_id,
                trader_id,
                registration_status,
                payment_status,
                joined_at,
                removed_at,
                created_at,
                updated_at
            )
            VALUES ' . implode(', ', $values) . '

            ON CONFLICT (annual_period_id, trader_id)
            DO UPDATE SET
                registration_status = \'ACTIVE\',
                removed_at = NULL,
                updated_at = EXCLUDED.updated_at
        ';

        DB::statement($sql, $bindings);
    }

    /**
     * Bulk process authoritative PAID-status imports.
     *
     * This method deliberately does not update master traders.
     */
    private function processPaidChunk(
        ImportBatch $batch,
        Collection $rows
    ): void {
        $records = [];
        $failedRows = [];
        $skippedRows = [];
        $seenTins = [];

        foreach ($rows as $row) {
            try {
                $tin = $this->normalizeTin($row->tin);

                if (isset($seenTins[$tin])) {
                    $skippedRows[$row->id] =
                        'Duplicate TIN within the processing chunk.';

                    continue;
                }

                $seenTins[$tin] = true;

                $records[] = [
                    'row_id' => $row->id,
                    'tin' => $tin,
                ];
            } catch (Throwable $exception) {
                report($exception);

                $failedRows[$row->id] = mb_substr(
                    $exception->getMessage(),
                    0,
                    2000
                );
            }
        }

        if ($records === []) {
            $this->markFailedAndSkippedRows(
                $failedRows,
                $skippedRows
            );

            return;
        }

        $tins = array_column($records, 'tin');

        /*
         * Retrieve all matching master traders in one query.
         */
        $tradersByTin = DB::table('traders')
            ->whereIn('tin', $tins)
            ->get(['id', 'tin'])
            ->keyBy('tin');

        $traderIds = $tradersByTin
            ->pluck('id')
            ->all();

        /*
         * Retrieve annual memberships in one query.
         */
        $membershipsByTraderId = $traderIds === []
            ? collect()
            : DB::table('annual_traders')
                ->where('annual_period_id', $batch->annual_period_id)
                ->whereIn('trader_id', $traderIds)
                ->get([
                    'id',
                    'trader_id',
                    'registration_status',
                ])
                ->keyBy('trader_id');

        $paidMembershipIds = [];
        $processedRowIds = [];

        foreach ($records as $record) {
            $rowId = $record['row_id'];
            $tin = $record['tin'];

            $trader = $tradersByTin->get($tin);

            if (!$trader) {
                $skippedRows[$rowId] =
                    'TIN does not exist in the master trader register.';

                continue;
            }

            $membership = $membershipsByTraderId->get($trader->id);

            if (!$membership) {
                $skippedRows[$rowId] =
                    'Trader is not registered in the selected annual period.';

                continue;
            }

            if ($membership->registration_status !== 'ACTIVE') {
                $skippedRows[$rowId] =
                    'Trader is not active in the selected annual period.';

                continue;
            }

            $paidMembershipIds[] = $membership->id;
            $processedRowIds[] = $rowId;
        }

        /*
         * Update eligible annual memberships only.
         */
        if ($paidMembershipIds !== []) {
            DB::table('annual_traders')
                ->whereIn('id', $paidMembershipIds)
                ->update([
                    'payment_status' => 'PAID',
                    'last_payment_import_id' => $batch->id,
                    'updated_at' => now(),
                ]);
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

    /**
     * Mark import rows in bulk.
     */
    private function markRows(
        array $rowIds,
        string $status,
        ?string $error = null
    ): void {
        if ($rowIds === []) {
            return;
        }

        DB::table('import_rows')
            ->whereIn('id', $rowIds)
            ->update([
                'processing_status' => $status,
                'processing_error' => $error,
                'processed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Record row-level failures and skipped rows.
     */
    private function markFailedAndSkippedRows(
        array $failedRows,
        array $skippedRows
    ): void {
        foreach ($failedRows as $rowId => $error) {
            $this->markRows(
                [$rowId],
                'FAILED',
                $error
            );
        }

        foreach ($skippedRows as $rowId => $reason) {
            $this->markRows(
                [$rowId],
                'SKIPPED',
                $reason
            );
        }
    }

    /**
     * Normalize TIN consistently across imports.
     */
    private function normalizeTin(?string $tin): string
    {
        $normalized = strtoupper(trim((string) $tin));

        if ($normalized === '') {
            throw new RuntimeException(
                'TIN is empty after normalization.'
            );
        }

        return $normalized;
    }

    /**
     * Recalculate processing counters from staged rows.
     */
    private function refreshCounters(ImportBatch $batch): void
    {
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
