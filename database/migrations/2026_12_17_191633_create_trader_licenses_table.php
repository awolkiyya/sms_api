<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trader_licenses', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('trader_id')
                ->constrained('traders')
                ->cascadeOnDelete();

            $table->string('license_number', 100)->unique();
            $table->string('business_name');

            $table->string('city', 100)->nullable();
            $table->string('subcity', 100)->nullable();
            $table->string('wereda', 100)->nullable();

            $table->timestampTz('last_imported_at')->nullable();

            $table->timestamps();

            $table->index('business_name');
            $table->index(['city', 'subcity', 'wereda']);
            $table->index(['subcity', 'wereda']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trader_licenses');
    }
};