<?php

namespace App\Modules\Import\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Modules\Import\Requests\IndexImportRequest;
use App\Modules\Import\Resources\ImportBatchResource;
use App\Modules\Import\Resources\ImportRowResource;
use App\Services\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ImportController extends Controller
{
    /**
     * Add the number of unique valid traders to the import batch query.
     *
     * A trader is identified by a normalized TIN.
     * Duplicate TINs are counted only once.
     */
    private function addUniqueValidTraders(Builder $query): Builder
    {
        return $query->addSelect([
            'unique_valid_traders' => ImportRow::query()
                ->selectRaw(
                    'COUNT(DISTINCT UPPER(BTRIM(tin)))'
                )
                ->whereColumn(
                    'import_rows.import_batch_id',
                    'import_batches.id'
                )
                ->where('validation_status', 'VALID')
                ->whereNotNull('tin')
                ->whereRaw("BTRIM(tin) <> ''"),
        ]);
    }

    /**
     * List import batches.
     */
    public function index(IndexImportRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $query = $this->addUniqueValidTraders(
            ImportBatch::query()
        )->with([
            'annualPeriod',
            'upload' => function ($query) {
                $query->withCount('chunks');
            },
            'importedBy',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['search'])) {
            $search = trim($filters['search']);

            $query->where(function (Builder $builder) use ($search) {
                $builder
                    ->where('batch_number', 'ILIKE', "%{$search}%")
                    ->orWhereHas(
                        'annualPeriod',
                        function (Builder $periodQuery) use ($search) {
                            $periodQuery->where(
                                'name',
                                'ILIKE',
                                "%{$search}%"
                            );
                        }
                    );
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Filters
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['annual_period_id'])) {
            $query->where(
                'annual_period_id',
                $filters['annual_period_id']
            );
        }

        if (!empty($filters['import_type'])) {
            $query->where(
                'import_type',
                $filters['import_type']
            );
        }

        if (!empty($filters['import_mode'])) {
            $query->where(
                'import_mode',
                $filters['import_mode']
            );
        }

        if (!empty($filters['status'])) {
            $query->where(
                'status',
                $filters['status']
            );
        }

        if (!empty($filters['date_from'])) {
            $query->whereDate(
                'created_at',
                '>=',
                $filters['date_from']
            );
        }

        if (!empty($filters['date_to'])) {
            $query->whereDate(
                'created_at',
                '<=',
                $filters['date_to']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Sorting
        |--------------------------------------------------------------------------
        */

        $allowedSortColumns = [
            'created_at',
            'updated_at',
            'batch_number',
            'total_rows',
            'processed_rows',
            'status',
        ];

        $sortBy = $filters['sort_by'] ?? 'created_at';

        $sortDirection = $filters['sort_direction'] ?? 'desc';

        if (!in_array($sortBy, $allowedSortColumns, true)) {
            $sortBy = 'created_at';
        }

        if (!in_array($sortDirection, ['asc', 'desc'], true)) {
            $sortDirection = 'desc';
        }

        /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */

        $perPage = min(
            max((int) ($filters['per_page'] ?? 10), 1),
            100
        );

        $batches = $query
            ->orderBy($sortBy, $sortDirection)
            ->paginate($perPage)
            ->withQueryString();

        return ApiResponse::success(
            ImportBatchResource::collection($batches),
            'Import batches retrieved successfully.'
        );
    }

    /**
     * Show one import batch.
     */
    public function show(string $batchId): JsonResponse
    {
        $importBatch = $this->addUniqueValidTraders(
            ImportBatch::query()
        )->with([
            'annualPeriod',
            'upload' => function ($query) {
                $query->withCount('chunks');
            },
            'importedBy',
        ])->findOrFail($batchId);

        return ApiResponse::success(
            new ImportBatchResource($importBatch),
            'Import batch retrieved successfully.'
        );
    }

    /**
     * Get staged import rows for read-only preview.
     *
     * Available while processing and after completion.
     */
    public function preview(
        Request $request,
        string $batchId
    ): JsonResponse {
        $importBatch = ImportBatch::query()
            ->findOrFail($batchId);

        $validated = $request->validate([
            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],

            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],

            'validation_status' => [
                'sometimes',
                'in:VALID,INVALID',
            ],

            'processing_status' => [
                'sometimes',
                'in:PENDING,PROCESSED,FAILED,SKIPPED',
            ],
        ]);

        $query = ImportRow::query()
            ->where('import_batch_id', $importBatch->id);

        if (!empty($validated['validation_status'])) {
            $query->where(
                'validation_status',
                $validated['validation_status']
            );
        }

        if (!empty($validated['processing_status'])) {
            $query->where(
                'processing_status',
                $validated['processing_status']
            );
        }

        $perPage = (int) ($validated['per_page'] ?? 20);

        $rows = $query
            ->orderBy('row_number')
            ->paginate($perPage)
            ->withQueryString();

        return ApiResponse::success(
            ImportRowResource::collection($rows),
            'Import rows retrieved successfully.'
        );
    }
}
