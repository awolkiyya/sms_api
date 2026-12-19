<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('annual_traders', function (Blueprint $table) {
            // Remove indexes before dropping their columns.
            $table->dropIndex('annual_payment_status_index');
            $table->dropIndex('annual_registration_status_index');

            // Remove the payment import foreign key.
            $table->dropForeign(['last_payment_import_id']);

            // Remove obsolete trader-level status and date fields.
            $table->dropColumn([
                'last_payment_import_id',
                'registration_status',
                'payment_status',
                'joined_at',
                'removed_at',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('annual_traders', function (Blueprint $table) {
            $table->enum('registration_status', [
                'ACTIVE',
                'REMOVED',
            ])->default('ACTIVE');

            $table->enum('payment_status', [
                'UNPAID',
                'PAID',
            ])->default('UNPAID');

            $table->foreignUuid('last_payment_import_id')
                ->nullable()
                ->constrained('import_batches')
                ->nullOnDelete();

            $table->timestampTz('joined_at')->nullable();
            $table->timestampTz('removed_at')->nullable();

            $table->index(
                ['annual_period_id', 'payment_status'],
                'annual_payment_status_index'
            );

            $table->index(
                ['annual_period_id', 'registration_status'],
                'annual_registration_status_index'
            );
        });
    }
};
