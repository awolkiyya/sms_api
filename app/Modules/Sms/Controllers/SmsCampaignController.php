<?php

namespace App\Modules\Sms\Controllers;

use App\Http\Controllers\Controller;
use App\Models\SmsCampaign;
use App\Modules\Sms\Resources\SmsCampaignResource;
use App\Services\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SmsCampaignController extends Controller
{
    /**
     * Maximum total SMS attempts, including the first attempt.
     */
    private const MAX_SMS_ATTEMPTS = 3;

    /**
     * List SMS campaigns.
     *
     * Supports:
     * - Search by campaign title.
     * - Filter by campaign type.
     * - Filter by campaign status.
     * - Filter by annual period.
     * - Pagination.
     * - Campaign summary.
     * - Recipient delivery statistics.
     * - Retry eligibility statistics.
     */
    public function index(Request $request): JsonResponse
    {
        /*
        |--------------------------------------------------------------------------
        | VALIDATE FILTERS
        |--------------------------------------------------------------------------
        */

        $validator = Validator::make($request->all(), [
            'search' => [
                'nullable',
                'string',
                'max:150',
            ],

            'campaign_type' => [
                'nullable',
                'in:PAYMENT_REMINDER,PENALTY_NOTICE',
            ],

            'status' => [
                'nullable',
                'in:DRAFT,SCHEDULED,PROCESSING,COMPLETED,FAILED,CANCELLED',
            ],

            'annual_period_id' => [
                'nullable',
                'uuid',
            ],

            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],

            'page' => [
                'nullable',
                'integer',
                'min:1',
            ],
        ]);

        if ($validator->fails()) {
            return ApiResponse::validation(
                $validator->errors(),
                'Invalid campaign filters.'
            );
        }

        $filters = $validator->validated();

        $perPage = (int) ($filters['per_page'] ?? 15);

        /*
        |--------------------------------------------------------------------------
        | BASE QUERY
        |--------------------------------------------------------------------------
        */

        $query = SmsCampaign::query();

        $this->applyFilters($query, $filters);

        /*
        |--------------------------------------------------------------------------
        | CAMPAIGN RELATIONSHIPS AND RECIPIENT COUNTS
        |--------------------------------------------------------------------------
        */

        $query->with([
            'annualPeriod',
            'creator',
        ])->withCount([

            /*
            |--------------------------------------------------------------------------
            | TOTAL RECIPIENTS
            |--------------------------------------------------------------------------
            */

            'recipients as recipients_count',

            /*
            |--------------------------------------------------------------------------
            | PENDING RECIPIENTS
            |--------------------------------------------------------------------------
            */

            'recipients as pending_recipients_count' => function (
                Builder $query
            ) {
                $query->where(
                    'delivery_status',
                    'PENDING'
                );
            },

            /*
            |--------------------------------------------------------------------------
            | QUEUED RECIPIENTS
            |--------------------------------------------------------------------------
            */

            'recipients as queued_recipients_count' => function (
                Builder $query
            ) {
                $query->where(
                    'delivery_status',
                    'QUEUED'
                );
            },

            /*
            |--------------------------------------------------------------------------
            | SENT RECIPIENTS
            |--------------------------------------------------------------------------
            */

            'recipients as sent_recipients_count' => function (
                Builder $query
            ) {
                $query->where(
                    'delivery_status',
                    'SENT'
                );
            },

            /*
            |--------------------------------------------------------------------------
            | FAILED RECIPIENTS
            |--------------------------------------------------------------------------
            |
            | Only FAILED recipients are retry candidates.
            |
            */

            'recipients as failed_only_recipients_count' => function (
                Builder $query
            ) {
                $query->where(
                    'delivery_status',
                    'FAILED'
                );
            },

            /*
            |--------------------------------------------------------------------------
            | FAILED AND REJECTED RECIPIENTS
            |--------------------------------------------------------------------------
            |
            | Used for the combined Failed / Rejected display.
            |
            */

            'recipients as failed_recipients_count' => function (
                Builder $query
            ) {
                $query->whereIn(
                    'delivery_status',
                    ['FAILED', 'REJECTED']
                );
            },

            /*
            |--------------------------------------------------------------------------
            | REJECTED RECIPIENTS
            |--------------------------------------------------------------------------
            |
            | Rejected recipients must never be retried.
            |
            */

            'recipients as rejected_recipients_count' => function (
                Builder $query
            ) {
                $query->where(
                    'delivery_status',
                    'REJECTED'
                );
            },

            /*
            |--------------------------------------------------------------------------
            | RETRY-ELIGIBLE RECIPIENTS
            |--------------------------------------------------------------------------
            |
            | FAILED recipients with fewer than 3 total attempts.
            |
            */

            'recipients as retry_eligible_recipients_count' => function (
                Builder $query
            ) {
                $query
                    ->where('delivery_status', 'FAILED')
                    ->where('attempts', '<', self::MAX_SMS_ATTEMPTS);
            },

            /*
            |--------------------------------------------------------------------------
            | RETRY-EXHAUSTED RECIPIENTS
            |--------------------------------------------------------------------------
            |
            | FAILED recipients that reached the maximum attempts.
            |
            */

            'recipients as retry_exhausted_recipients_count' => function (
                Builder $query
            ) {
                $query
                    ->where('delivery_status', 'FAILED')
                    ->where('attempts', '>=', self::MAX_SMS_ATTEMPTS);
            },
        ]);

        /*
        |--------------------------------------------------------------------------
        | CAMPAIGN SUMMARY
        |--------------------------------------------------------------------------
        |
        | Calculated across all matching campaigns, independently
        | of pagination.
        |
        */

        $summaryQuery = SmsCampaign::query();

        $this->applyFilters($summaryQuery, $filters);

        $statusCounts = (clone $summaryQuery)
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $typeCounts = (clone $summaryQuery)
            ->selectRaw('campaign_type, COUNT(*) AS total')
            ->groupBy('campaign_type')
            ->pluck('total', 'campaign_type');

        $totalCampaigns = (int) $statusCounts->sum();

        $summary = [
            'total_campaigns' => $totalCampaigns,

            'by_type' => [
                'payment_reminder' => (int) (
                    $typeCounts[SmsCampaign::TYPE_PAYMENT_REMINDER] ?? 0
                ),

                'penalty_notice' => (int) (
                    $typeCounts[SmsCampaign::TYPE_PENALTY_NOTICE] ?? 0
                ),
            ],

            'by_status' => [
                'draft' => (int) ($statusCounts['DRAFT'] ?? 0),

                'scheduled' => (int) ($statusCounts['SCHEDULED'] ?? 0),

                'processing' => (int) ($statusCounts['PROCESSING'] ?? 0),

                'completed' => (int) ($statusCounts['COMPLETED'] ?? 0),

                'failed' => (int) ($statusCounts['FAILED'] ?? 0),

                'cancelled' => (int) ($statusCounts['CANCELLED'] ?? 0),
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | PAGINATION
        |--------------------------------------------------------------------------
        */

        $campaigns = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        /*
        |--------------------------------------------------------------------------
        | RESOURCE RESPONSE
        |--------------------------------------------------------------------------
        */

        return ApiResponse::success(
            SmsCampaignResource::collection($campaigns),
            'SMS campaigns retrieved successfully.',
            summary: $summary
        );
    }

    /**
     * Apply campaign filters to a query.
     */
    private function applyFilters(
        Builder $query,
        array $filters
    ): Builder {

        /*
        |--------------------------------------------------------------------------
        | SEARCH BY CAMPAIGN TITLE
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['search'])) {
            $search = trim($filters['search']);

            $query->where(
                'title',
                'ILIKE',
                '%' . $search . '%'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | FILTER BY CAMPAIGN TYPE
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['campaign_type'])) {
            $query->where(
                'campaign_type',
                $filters['campaign_type']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | FILTER BY CAMPAIGN STATUS
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['status'])) {
            $query->where(
                'status',
                $filters['status']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | FILTER BY ANNUAL PERIOD
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['annual_period_id'])) {
            $query->where(
                'annual_period_id',
                $filters['annual_period_id']
            );
        }

        return $query;
    }
}
