<?php

namespace App\Modules\Sms\Controllers;

use App\Http\Controllers\Controller;
use App\Models\SmsCampaign;
use App\Modules\Sms\Services\SmsCampaignRecoveryService;
use App\Modules\Sms\Services\SmsCampaignRetryService;
use App\Services\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SmsCampaignRetryController extends Controller
{
    public function __construct(
        protected SmsCampaignRetryService $retryService,
        protected SmsCampaignRecoveryService $recoveryService
    ) {
    }

    /**
     * Retry eligible failed recipients in an SMS campaign.
     */
    public function retryCampaign(string $campaignId): JsonResponse
    {
        try {
            /*
             * Check campaign existence.
             */
            $campaign = SmsCampaign::query()->find($campaignId);

            if (!$campaign) {
                return ApiResponse::notFound(
                    'SMS campaign was not found.'
                );
            }

            /*
             * The service performs the authoritative transactional
             * validation and dispatches retry jobs after commit.
             */
            $result = $this->retryService->retryCampaign(
                $campaign->id
            );

            return ApiResponse::success(
                $result,
                'Eligible failed SMS recipients have been queued for retry.',
                [],
                202
            );

        } catch (RuntimeException $exception) {
            return ApiResponse::conflict(
                $exception->getMessage()
            );

        } catch (Throwable $exception) {
            Log::error(
                'Failed to retry SMS campaign recipients.',
                [
                    'campaign_id' => $campaignId,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]
            );

            return ApiResponse::serverError(
                'Unable to retry failed SMS campaign recipients.',
                $exception
            );
        }
    }

    /**
     * Recover a failed campaign that has no recipient records.
     */
    public function recoverCampaign(string $campaignId): JsonResponse
    {
        try {
            /*
             * Check campaign existence.
             */
            $campaign = SmsCampaign::query()->find($campaignId);

            if (!$campaign) {
                return ApiResponse::notFound(
                    'SMS campaign was not found.'
                );
            }

            /*
             * Recovery service performs the authoritative
             * transactional validation and dispatch.
             */
            $result = $this->recoveryService->recover(
                $campaign->id
            );

            return ApiResponse::success(
                $result,
                'SMS campaign recovery request submitted successfully.',
                [],
                202
            );

        } catch (RuntimeException $exception) {
            return ApiResponse::conflict(
                $exception->getMessage()
            );

        } catch (Throwable $exception) {
            Log::error(
                'Failed to recover SMS campaign.',
                [
                    'campaign_id' => $campaignId,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]
            );

            return ApiResponse::serverError(
                'Unable to recover the SMS campaign.',
                $exception
            );
        }
    }
}
