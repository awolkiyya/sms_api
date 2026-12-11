<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('traders', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // Official trader information
            $table->string('tin', 50)->unique();
            $table->string('business_name');
            $table->string('owner_name')->nullable();
            $table->string('phone_number', 30);

            // Last successful import timestamp
            $table->timestampTz('last_imported_at')->nullable();

            $table->timestamps();

            // Search indexes
            $table->index('business_name');
            $table->index('phone_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traders');
    }
};
