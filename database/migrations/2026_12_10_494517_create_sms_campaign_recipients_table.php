<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_campaign_recipients', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // Campaign associated with this SMS.
            $table->foreignUuid('campaign_id')
                ->constrained('sms_campaigns')
                ->restrictOnDelete();

            // Annual trader receiving the SMS.
            $table->foreignUuid('annual_trader_id')
                ->constrained('annual_traders')
                ->restrictOnDelete();

            // Preserve the recipient phone number at sending time.
            $table->string('phone_number_snapshot', 30);

            // Individual SMS delivery lifecycle.
            $table->enum('delivery_status', [
                'PENDING',
                'QUEUED',
                'SENT',
                'FAILED',
                'REJECTED',
            ])->default('PENDING');

            // Dagu provider reference.
            $table->string('provider_message_id')->nullable();

            // Latest failure information.
            $table->text('error_message')->nullable();

            // Latest response received from Dagu.
            $table->jsonb('provider_response')->nullable();

            // Queue and delivery timestamps.
            $table->timestampTz('queued_at')->nullable();
            $table->timestampTz('last_attempted_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('failed_at')->nullable();

            // Number of sending attempts.
            $table->unsignedSmallInteger('attempts')->default(0);

            $table->timestamps();

            // A trader can appear only once in a campaign.
            $table->unique(
                ['campaign_id', 'annual_trader_id'],
                'campaign_recipient_unique'
            );

            // Campaign delivery monitoring.
            $table->index(
                ['campaign_id', 'delivery_status'],
                'campaign_recipient_status_index'
            );

            // Efficient retry selection.
            $table->index(
                ['campaign_id', 'delivery_status', 'attempts'],
                'campaign_recipient_retry_index'
            );

            // Efficient ordered selection of pending recipients.
            $table->index(
                ['campaign_id', 'delivery_status', 'id'],
                'campaign_recipient_processing_index'
            );

            // Provider callback lookup.
            $table->index(
                'provider_message_id',
                'campaign_recipient_provider_message_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_campaign_recipients');
    }
};
