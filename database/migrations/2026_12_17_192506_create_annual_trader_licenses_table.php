<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('annual_trader_licenses', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('annual_trader_id')
                ->constrained('annual_traders')
                ->restrictOnDelete();

            $table->foreignUuid('trader_license_id')
                ->constrained('trader_licenses')
                ->restrictOnDelete();

            $table->enum('payment_status', [
                'UNPAID',
                'PAID',
            ])->default('UNPAID');

            $table->foreignUuid('last_payment_import_id')
                ->nullable()
                ->constrained('import_batches')
                ->nullOnDelete();

            $table->timestamps();

            $table->unique(
                ['annual_trader_id', 'trader_license_id'],
                'annual_trader_license_unique'
            );

            $table->index(
                ['annual_trader_id', 'payment_status'],
                'annual_trader_license_payment_index'
            );

            $table->index('trader_license_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('annual_trader_licenses');
    }
};