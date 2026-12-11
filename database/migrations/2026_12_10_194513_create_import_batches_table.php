<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // Human-readable import reference.
            $table->string('batch_number')->unique();

            // Each upload can create only one import batch.
            $table->foreignUuid('upload_id')
                ->unique()
                ->constrained('import_uploads')
                ->restrictOnDelete();

            // Annual period associated with this import.
            $table->foreignUuid('annual_period_id')
                ->constrained('annual_periods')
                ->restrictOnDelete();

            // MASTER: register/update traders.
            // PAID: update payment status from authoritative payment data.
            $table->enum('import_type', [
                'MASTER',
                'PAID',
            ]);

            // FULL or INCREMENTAL import.
            $table->enum('import_mode', [
                'FULL',
                'INCREMENTAL',
            ]);

            // Automatic import lifecycle:
            // VALIDATING -> PROCESSING -> COMPLETED
            // Any processing stage may end in FAILED or CANCELLED.
            $table->enum('status', [
                'VALIDATING',
                'PROCESSING',
                'COMPLETED',
                'FAILED',
                'CANCELLED',
            ])->default('VALIDATING');

            // Validation statistics.
            $table->unsignedBigInteger('total_rows')->default(0);
            $table->unsignedBigInteger('valid_rows')->default(0);
            $table->unsignedBigInteger('invalid_rows')->default(0);

            // Automatic processing statistics.
            $table->unsignedBigInteger('processed_rows')->default(0);
            $table->unsignedBigInteger('successful_rows')->default(0);
            $table->unsignedBigInteger('failed_rows')->default(0);
            $table->unsignedBigInteger('skipped_rows')->default(0);

            // Additional import information.
            $table->jsonb('metadata')->nullable();

            // General batch-level error information.
            $table->text('error_message')->nullable();

            // User who uploaded the import file.
            $table->foreignUuid('imported_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // Processing timestamps.
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('failed_at')->nullable();

            $table->timestamps();

            // Filter batches by annual period, type, and status.
            $table->index(
                ['annual_period_id', 'import_type', 'status'],
                'import_period_type_status_index'
            );

            // Filter batches by annual period and import mode.
            $table->index(
                ['annual_period_id', 'import_mode'],
                'import_period_mode_index'
            );

            // Find batches uploaded by a particular user.
            $table->index('imported_by');

            // Sort or filter by creation date.
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_batches');
    }
};
