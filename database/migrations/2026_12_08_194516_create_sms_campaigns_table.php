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

            $table->foreignUuid('annual_period_id')
                ->constrained('annual_periods')
                ->restrictOnDelete();

            $table->string('title');

            // Only supported campaign types.
            $table->enum('campaign_type', [
                'PAYMENT_REMINDER',
                'PENALTY_NOTICE',
            ]);

            // Determines which annual traders receive the campaign.
            $table->enum('recipient_filter', [
                'ALL',
                'UNPAID',
            ])->default('UNPAID');

            // Snapshot of the fully rendered multilingual SMS content.
            // Historical messages remain unchanged if configuration changes.
            $table->text('message_body');

            // NULL means send immediately.
            $table->timestampTz('scheduled_at')->nullable();

            // Campaign lifecycle.
            $table->enum('status', [
                'DRAFT',
                'SCHEDULED',
                'PROCESSING',
                'COMPLETED',
                'FAILED',
                'CANCELLED',
            ])->default('DRAFT');

            // Campaign execution timestamps.
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('failed_at')->nullable();

            // Recipient generation lifecycle.
            $table->timestampTz('recipient_generation_started_at')
                ->nullable();

            $table->timestampTz('recipients_generated_at')
                ->nullable();

            // Recipient and sending statistics.
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('total_queued')->default(0);
            $table->unsignedInteger('total_sent')->default(0);
            $table->unsignedInteger('total_failed')->default(0);

            // Additional execution information.
            $table->jsonb('settings')->nullable();

            // Staff member who initiated the campaign, if applicable.
            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->index(
                ['annual_period_id', 'campaign_type', 'status'],
                'campaign_period_type_status_index'
            );

            $table->index(
                ['status', 'scheduled_at'],
                'campaign_status_scheduled_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_campaigns');
    }
};
