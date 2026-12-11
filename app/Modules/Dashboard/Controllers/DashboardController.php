<?php

namespace App\Modules\Dashboard\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Dashboard\Resources\DashboardResource;
use App\Modules\Dashboard\Services\DashboardService;
use App\Services\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DashboardController extends Controller
{
    public function __construct(
        protected DashboardService $dashboardService
    ) {}

    /**
     * Retrieve dashboard information.
     */
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'annual_period_id' => [
                'nullable',
                'uuid',
            ],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $dashboardData = $this->dashboardService->getDashboard(
            $request->input('annual_period_id')
        );

        $resource = new DashboardResource($dashboardData);

        return ApiResponse::success(
            data: $resource->resolve($request),
            message: 'Dashboard data retrieved successfully.'
        );
    }
}
