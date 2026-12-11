
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('annual_periods', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('name');

            // One annual period per year.
            $table->unsignedSmallInteger('year')->unique();

            // Payment period opening and closing dates.
            $table->date('start_date');
            $table->date('end_date');

            $table->enum('status', [
                'DRAFT',
                'ACTIVE',
                'CLOSED',
                'ARCHIVED',
            ])->default('DRAFT');

            $table->text('description')->nullable();

            $table->timestamps();

            $table->index(
                ['status', 'start_date', 'end_date'],
                'annual_period_status_dates_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('annual_periods');
    }
};
