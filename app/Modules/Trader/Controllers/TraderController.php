<?php

namespace App\Modules\Trader\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Trader;
use App\Modules\Trader\Requests\IndexTraderRequest;
use App\Modules\Trader\Resources\TraderResource;
use App\Modules\Trader\Services\TraderService;
use App\Services\ApiResponse;
use Illuminate\Http\JsonResponse;

class TraderController extends Controller
{
    public function __construct(
        private readonly TraderService $traderService
    ) {}

    /**
     * Display paginated traders.
     */
    public function index(IndexTraderRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $traders = $this->traderService->paginate($filters);

        return ApiResponse::success(
            TraderResource::collection($traders),
            'Traders retrieved successfully.',
            summary: $this->traderService->summary()
        );
    }

    /**
     * Display trader details and annual history.
     */
    public function show(Trader $trader): JsonResponse
    {
        $trader = $this->traderService->find($trader->id);

        return ApiResponse::success(
            new TraderResource($trader),
            'Trader retrieved successfully.'
        );
    }
}
