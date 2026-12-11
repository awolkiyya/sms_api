<?php

namespace App\Modules\NotificationSetting\Controllers;

use App\Http\Controllers\Controller;
use App\Models\SmsNotificationSetting;
use App\Modules\NotificationSetting\Requests\StoreNotificationSettingRequest;
use App\Modules\NotificationSetting\Requests\UpdateNotificationSettingRequest;
use App\Modules\NotificationSetting\Resources\NotificationSettingResource;
use App\Modules\NotificationSetting\Services\NotificationSettingService;
use App\Services\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationSettingController extends Controller
{
    public function __construct(
        private readonly NotificationSettingService $notificationSettingService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only([
            'search',
            'notification_type',
            'timing_type',
            'is_enabled',
            'sort_by',
            'sort_direction',
            'per_page',
        ]);

        $settings = $this->notificationSettingService->paginate($filters);

        return ApiResponse::success(
            NotificationSettingResource::collection($settings),
            'Notification settings retrieved successfully.'
        );
    }

    public function store(
        StoreNotificationSettingRequest $request
    ): JsonResponse {
        $setting = $this->notificationSettingService->create(
            $request->validated()
        );

        return ApiResponse::created(
            new NotificationSettingResource($setting),
            'Notification setting created successfully.'
        );
    }

    public function show(
        SmsNotificationSetting $notificationSetting
    ): JsonResponse {
        $setting = $this->notificationSettingService->find(
            $notificationSetting->id
        );

        return ApiResponse::success(
            new NotificationSettingResource($setting),
            'Notification setting retrieved successfully.'
        );
    }

    public function update(
        UpdateNotificationSettingRequest $request,
        SmsNotificationSetting $notificationSetting
    ): JsonResponse {
        $setting = $this->notificationSettingService->update(
            $notificationSetting,
            $request->validated()
        );

        return ApiResponse::updated(
            new NotificationSettingResource($setting),
            'Notification setting updated successfully.'
        );
    }

    public function destroy(
        SmsNotificationSetting $notificationSetting
    ): JsonResponse {
        $this->notificationSettingService->delete($notificationSetting);

        return ApiResponse::deleted(
            'Notification setting deleted successfully.'
        );
    }
}