<?php

namespace App\Modules\AnnualPeriod\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AnnualPeriod;
use App\Modules\AnnualPeriod\Requests\StoreAnnualPeriodRequest;
use App\Modules\AnnualPeriod\Requests\UpdateAnnualPeriodRequest;
use App\Modules\AnnualPeriod\Resources\AnnualPeriodResource;
use App\Modules\AnnualPeriod\Services\AnnualPeriodService;
use App\Services\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnualPeriodController extends Controller
{
    public function __construct(
        private readonly AnnualPeriodService $annualPeriodService
    ) {}

    /**
     * List annual periods with pagination and summary statistics.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->only([
            'search',
            'status',
            'year',
            'sort_by',
            'sort_direction',
            'per_page',
        ]);

        $periods = $this->annualPeriodService->paginate($filters);

        $summary = $this->annualPeriodService->summary();

        return ApiResponse::success(
            AnnualPeriodResource::collection($periods),
            'Annual periods retrieved successfully.',
            summary: $summary
        );
    }

    /**
     * Create an annual period.
     */
    public function store(
        StoreAnnualPeriodRequest $request
    ): JsonResponse {
        $annualPeriod = $this->annualPeriodService->create(
            $request->validated()
        );

        return ApiResponse::created(
            new AnnualPeriodResource($annualPeriod),
            'Annual period created successfully.'
        );
    }

    /**
     * Show an annual period with trader statistics.
     */
    public function show(
        AnnualPeriod $annualPeriod
    ): JsonResponse {
        $period = $this->annualPeriodService->find(
            $annualPeriod->id
        );

        $period->loadCount([
            'annualTraders',
            'activeAnnualTraders',
            'paidAnnualTraders',
            'unpaidAnnualTraders',
        ]);

        return ApiResponse::success(
            new AnnualPeriodResource($period),
            'Annual period retrieved successfully.'
        );
    }

    /**
     * Update a draft annual period.
     */
    public function update(
        UpdateAnnualPeriodRequest $request,
        AnnualPeriod $annualPeriod
    ): JsonResponse {
        $updatedPeriod = $this->annualPeriodService->update(
            $annualPeriod,
            $request->validated()
        );

        return ApiResponse::updated(
            new AnnualPeriodResource($updatedPeriod),
            'Annual period updated successfully.'
        );
    }

    /**
     * Activate an annual period.
     */
    public function activate(
        AnnualPeriod $annualPeriod
    ): JsonResponse {
        $period = $this->annualPeriodService->activate(
            $annualPeriod
        );

        return ApiResponse::updated(
            new AnnualPeriodResource($period),
            'Annual period activated successfully.'
        );
    }

    /**
     * Close an annual period.
     */
    public function close(
        AnnualPeriod $annualPeriod
    ): JsonResponse {
        $period = $this->annualPeriodService->close(
            $annualPeriod
        );

        return ApiResponse::updated(
            new AnnualPeriodResource($period),
            'Annual period closed successfully.'
        );
    }

    /**
     * Archive an annual period.
     */
    public function archive(
        AnnualPeriod $annualPeriod
    ): JsonResponse {
        $period = $this->annualPeriodService->archive(
            $annualPeriod
        );

        return ApiResponse::updated(
            new AnnualPeriodResource($period),
            'Annual period archived successfully.'
        );
    }
}
