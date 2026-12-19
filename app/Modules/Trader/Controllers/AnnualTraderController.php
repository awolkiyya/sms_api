<?php

namespace App\Modules\Trader\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AnnualTrader;
use App\Modules\Trader\Requests\IndexAnnualTraderRequest;
use App\Modules\Trader\Resources\AnnualTraderResource;
use App\Modules\Trader\Services\AnnualTraderService;
use App\Services\ApiResponse;
use Illuminate\Http\JsonResponse;

class AnnualTraderController extends Controller
{
    public function __construct(
        private readonly AnnualTraderService $annualTraderService
    ) {}

    /**
     * Display cursor-paginated annual traders with period summary.
     */
    public function index(
        IndexAnnualTraderRequest $request
    ): JsonResponse {
        $filters = $request->validated();

        $annualTraders = $this->annualTraderService->paginate($filters);

        $summary = $this->annualTraderService->summary(
            $filters['annual_period_id']
        );

        return ApiResponse::success(
            AnnualTraderResource::collection($annualTraders),
            'Annual traders retrieved successfully.',
            summary: $summary
        );
    }

    /**
     * Display one annual trader with individual license details.
     */
    public function show(AnnualTrader $annualTrader): JsonResponse
    {
        $annualTrader = $this->annualTraderService->find(
            $annualTrader->id
        );

        return ApiResponse::success(
            new AnnualTraderResource($annualTrader),
            'Annual trader retrieved successfully.'
        );
    }
}
