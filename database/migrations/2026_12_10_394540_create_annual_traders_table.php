
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('annual_traders', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('annual_period_id')
                ->constrained('annual_periods')
                ->restrictOnDelete();

            $table->foreignUuid('trader_id')
                ->constrained('traders')
                ->restrictOnDelete();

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

            $table->timestamps();

            $table->unique(
                ['annual_period_id', 'trader_id'],
                'annual_trader_unique'
            );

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

    public function down(): void
    {
        Schema::dropIfExists('annual_traders');
    }
};
