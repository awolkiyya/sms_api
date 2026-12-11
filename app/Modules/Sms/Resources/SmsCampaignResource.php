<?php

namespace App\Modules\Sms\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SmsCampaignResource extends JsonResource
{
    /**
     * Transform the campaign into an API response.
     */
    public function toArray(Request $request): array
    {
        /*
        |--------------------------------------------------------------------------
        | RECIPIENT COUNTS
        |--------------------------------------------------------------------------
        */

        $totalRecipients = (int) ($this->recipients_count ?? 0);

        $pendingCount = (int) ($this->pending_recipients_count ?? 0);

        $queuedCount = (int) ($this->queued_recipients_count ?? 0);

        $sentCount = (int) ($this->sent_recipients_count ?? 0);

        $failedCount = (int) ($this->failed_recipients_count ?? 0);

        $failedOnlyCount = (int) (
            $this->failed_only_recipients_count ?? 0
        );

        $rejectedCount = (int) (
            $this->rejected_recipients_count ?? 0
        );

        $retryEligibleCount = (int) (
            $this->retry_eligible_recipients_count ?? 0
        );

        $retryExhaustedCount = (int) (
            $this->retry_exhausted_recipients_count ?? 0
        );

        /*
        |--------------------------------------------------------------------------
        | CAMPAIGN RECOVERY ELIGIBILITY
        |--------------------------------------------------------------------------
        |
        | Conservative recovery rule:
        |
        | A failed campaign with no recipient records can be safely
        | considered for recovery because no recipient submission
        | has been recorded.
        |
        | The recovery endpoint must independently enforce this
        | condition inside a database transaction.
        |
        */

        $canRecover = (
            $this->status === 'FAILED' &&
            $totalRecipients === 0
        );

        return [
            'id' => $this->id,

            'title' => $this->title,

            'campaign_type' => $this->campaign_type,

            'recipient_filter' => $this->recipient_filter,

            'message_body' => $this->message_body,

            'scheduled_at' => $this->scheduled_at?->toISOString(),

            'status' => $this->status,

            /*
            |--------------------------------------------------------------------------
            | CAMPAIGN RECOVERY
            |--------------------------------------------------------------------------
            */

            'can_recover' => $canRecover,

            /*
            |--------------------------------------------------------------------------
            | CAMPAIGN TIMESTAMPS
            |--------------------------------------------------------------------------
            */

            'started_at' => $this->started_at?->toISOString(),

            'completed_at' => $this->completed_at?->toISOString(),

            'failed_at' => $this->failed_at?->toISOString(),

            /*
            |--------------------------------------------------------------------------
            | DELIVERY STATISTICS
            |--------------------------------------------------------------------------
            */

            'statistics' => [
                /*
                |--------------------------------------------------------------------------
                | Campaign counters
                |--------------------------------------------------------------------------
                */

                'total_recipients' => (int) $this->total_recipients,

                'total_queued' => (int) $this->total_queued,

                'total_sent' => (int) $this->total_sent,

                'total_failed' => (int) $this->total_failed,

                /*
                |--------------------------------------------------------------------------
                | Actual recipient record counts
                |--------------------------------------------------------------------------
                */

                'pending_recipients_count' => $pendingCount,

                'queued_recipients_count' => $queuedCount,

                'sent_recipients_count' => $sentCount,

                /*
                 * Includes FAILED and REJECTED for the combined UI display.
                 */
                'failed_recipients_count' => $failedCount,

                'failed_only_recipients_count' => $failedOnlyCount,

                'rejected_recipients_count' => $rejectedCount,

                'total_rejected' => $rejectedCount,

                /*
                |--------------------------------------------------------------------------
                | Retry statistics
                |--------------------------------------------------------------------------
                */

                'retry_eligible' => $retryEligibleCount,

                'retry_exhausted' => $retryExhaustedCount,
            ],

            /*
            |--------------------------------------------------------------------------
            | ANNUAL PERIOD
            |--------------------------------------------------------------------------
            */

            'annual_period' => $this->whenLoaded(
                'annualPeriod',
                function () {
                    $period = $this->annualPeriod;

                    if (!$period) {
                        return null;
                    }

                    return [
                        'id' => $period->id,

                        'name' => $period->name,

                        'year' => $period->year,

                        'start_date' => $period->start_date?->toDateString(),

                        'end_date' => $period->end_date?->toDateString(),

                        'status' => $period->status,
                    ];
                }
            ),

            /*
            |--------------------------------------------------------------------------
            | CAMPAIGN CREATOR
            |--------------------------------------------------------------------------
            */

            'created_by' => $this->whenLoaded(
                'creator',
                function () {
                    $creator = $this->creator;

                    if (!$creator) {
                        return null;
                    }

                    return [
                        'id' => $creator->id,

                        'name' => $creator->name,
                    ];
                }
            ),

            /*
            |--------------------------------------------------------------------------
            | RECORD TIMESTAMPS
            |--------------------------------------------------------------------------
            */

            'created_at' => $this->created_at?->toISOString(),

            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
