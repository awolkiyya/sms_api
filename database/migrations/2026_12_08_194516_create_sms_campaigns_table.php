<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();

            /*
            |--------------------------------------------------------------------------
            | Campaign Ownership
            |--------------------------------------------------------------------------
            */

            $table->foreignUuid('annual_period_id')
                ->constrained('annual_periods')
                ->restrictOnDelete();

            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            /*
            |--------------------------------------------------------------------------
            | Campaign Details
            |--------------------------------------------------------------------------
            */

            $table->string('title');

            $table->enum('campaign_type', [
                'PAYMENT_REMINDER',
                'PENALTY_NOTICE',
            ]);

            $table->enum('recipient_filter', [
                'ALL',
                'UNPAID',
            ])->default('UNPAID');

            $table->text('message_body');

            /*
            |--------------------------------------------------------------------------
            | Notification Scheduling
            |--------------------------------------------------------------------------
            */

            // Actual date and time the campaign should execute.
            $table->timestampTz('scheduled_at')->nullable();

            // Notification rule that generated this campaign.
            $table->unsignedBigInteger('notification_setting_id')->nullable();

            // Configured daily sending time, e.g. 08:00.
            $table->time('notification_scheduled_time')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Campaign Status
            |--------------------------------------------------------------------------
            */

            $table->enum('status', [
                'DRAFT',
                'SCHEDULED',
                'PROCESSING',
                'COMPLETED',
                'FAILED',
                'CANCELLED',
            ])->default('DRAFT');

            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('failed_at')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Recipient Generation Tracking
            |--------------------------------------------------------------------------
            */

            $table->timestampTz('recipient_generation_started_at')
                ->nullable();

            $table->timestampTz('recipients_generated_at')
                ->nullable();

            // Identifies the worker generating campaign recipients.
            $table->uuid('generation_lock_token')->nullable();

            // Allows recovery after a generation worker crashes.
            $table->timestampTz('generation_lock_expires_at')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Recipient Batch Reservation
            |--------------------------------------------------------------------------
            */

            // Identifies the worker's active batch reservation.
            $table->uuid('active_batch_token')->nullable();

            // Identifies the actual Laravel job batch.
            $table->string('active_batch_id')->nullable();

            // Time at which the batch reservation was created.
            $table->timestampTz('batch_dispatching_at')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Campaign Statistics
            |--------------------------------------------------------------------------
            */

            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('total_queued')->default(0);
            $table->unsignedInteger('total_sent')->default(0);
            $table->unsignedInteger('total_failed')->default(0);

            /*
            |--------------------------------------------------------------------------
            | Additional Execution Metadata
            |--------------------------------------------------------------------------
            */

            $table->jsonb('settings')->nullable();

            $table->timestamps();

            /*
            |--------------------------------------------------------------------------
            | Indexes
            |--------------------------------------------------------------------------
            */

            $table->index(
                ['annual_period_id', 'campaign_type', 'status'],
                'campaign_period_type_status_index'
            );

            $table->index(
                ['status', 'scheduled_at'],
                'campaign_status_scheduled_index'
            );

            $table->index(
                'active_batch_token',
                'campaign_active_batch_token_index'
            );

            $table->index(
                'active_batch_id',
                'campaign_active_batch_id_index'
            );

            $table->index(
                'generation_lock_expires_at',
                'campaign_generation_lock_expiry_index'
            );

            /*
            |--------------------------------------------------------------------------
            | Notification Schedule Uniqueness
            |--------------------------------------------------------------------------
            */

            $table->unique(
                [
                    'annual_period_id',
                    'notification_setting_id',
                    'scheduled_at',
                ],
                'campaign_notification_schedule_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_campaigns');
    }
};
