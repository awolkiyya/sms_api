<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();

            $table->foreignUuid('import_batch_id')
                ->constrained('import_batches')
                ->cascadeOnDelete();

            // Original row number in the uploaded file.
            $table->unsignedBigInteger('row_number');

            // Normalized trader information.
            $table->string('tin', 50)->nullable();
            $table->string('business_name')->nullable();
            $table->string('owner_name')->nullable();
            $table->string('phone_number', 30)->nullable();

            // Original source row.
            $table->jsonb('raw_data')->nullable();

            // Validation result.
            $table->enum('validation_status', [
                'VALID',
                'INVALID',
            ])->default('VALID');

            $table->jsonb('validation_errors')->nullable();

            // Processing result.
            $table->enum('processing_status', [
                'PENDING',
                'PROCESSED',
                'FAILED',
                'SKIPPED',
            ])->default('PENDING');

            $table->text('processing_error')->nullable();

            $table->timestampTz('processed_at')->nullable();

            $table->timestamps();

            // Prevent duplicate source rows in the same batch.
            $table->unique(
                ['import_batch_id', 'row_number'],
                'import_rows_batch_row_unique'
            );

            // Main processing query:
            // batch + validation status + processing status + row order.
            $table->index(
                [
                    'import_batch_id',
                    'validation_status',
                    'processing_status',
                    'row_number',
                ],
                'import_rows_processing_composite_index'
            );

            // Find duplicate TINs within a batch.
            $table->index(
                ['import_batch_id', 'tin'],
                'import_rows_batch_tin_index'
            );

            // Useful for batch validation and summary queries.
            $table->index(
                ['import_batch_id', 'validation_status'],
                'import_rows_batch_validation_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_rows');
    }
};
