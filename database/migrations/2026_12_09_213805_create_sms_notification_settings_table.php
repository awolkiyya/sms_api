<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_notification_settings', function (Blueprint $table) {
            $table->id();

            // Notification rule name.
            $table->string('name');

            // Type of notification.
            $table->enum('notification_type', [
                'PAYMENT_REMINDER',
                'PENALTY_NOTICE',
            ]);

            // BEFORE or AFTER the payment deadline.
            $table->enum('timing_type', [
                'BEFORE',
                'AFTER',
            ]);

            // Number of days relative to the payment deadline.
            $table->unsignedInteger('days_offset');

            // Daily sending times in 24-hour format.
            // Example: ["08:00", "12:00", "17:00"].
            $table->json('notification_times');

            // Enable or disable this notification rule.
            $table->boolean('is_enabled')->default(true);

            // Display ordering.
            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamps();

            $table->index(
                ['is_enabled', 'notification_type', 'sort_order'],
                'sms_notification_settings_type_order_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_notification_settings');
    }
};
