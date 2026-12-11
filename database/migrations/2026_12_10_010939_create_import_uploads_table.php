<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('import_uploads', function (Blueprint $table) {
            /*
            |--------------------------------------------------------------------------
            | Primary Key
            |--------------------------------------------------------------------------
            */

            $table->uuid('id')->primary();

            /*
            |--------------------------------------------------------------------------
            | File Information
            |--------------------------------------------------------------------------
            */

            $table->string('original_name');

            $table->string('disk')->default('local');

            $table->string('file_path')->nullable();

            $table->string('mime_type')->nullable();

            // File size in bytes.
            $table->unsignedBigInteger('file_size');

            // Expected SHA-256 checksum.
            $table->char('checksum', 64)->nullable();

            /*
            |--------------------------------------------------------------------------
            | Chunk Upload Configuration
            |--------------------------------------------------------------------------
            */

            // Default chunk size: 5 MB.
            $table->unsignedInteger('chunk_size')
                ->default(5242880);

            $table->unsignedInteger('total_chunks');

            /*
            |--------------------------------------------------------------------------
            | Upload Status
            |--------------------------------------------------------------------------
            */

            $table->enum('status', [
                'UPLOADING',
                'ASSEMBLING',
                'COMPLETED',
                'EXPIRED',
                'FAILED',
                'CANCELLED',
            ])->default('UPLOADING');

            $table->text('error_message')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Import Metadata
            |--------------------------------------------------------------------------
            |
            | Stores:
            | - annual_period_id
            | - import_type: MASTER or PAID
            | - import_mode: FULL or INCREMENTAL
            |
            | PostgreSQL JSONB allows structured metadata storage.
            |
            */

            $table->jsonb('metadata')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Upload Expiration
            |--------------------------------------------------------------------------
            */

            $table->timestampTz('expires_at');

            $table->timestampTz('completed_at')->nullable();

            /*
            |--------------------------------------------------------------------------
            | User Relationship
            |--------------------------------------------------------------------------
            */

            $table->foreignUuid('uploaded_by')
                ->constrained('users')
                ->restrictOnDelete();

            /*
            |--------------------------------------------------------------------------
            | Timestamps
            |--------------------------------------------------------------------------
            */

            $table->timestamps();

            /*
            |--------------------------------------------------------------------------
            | Indexes
            |--------------------------------------------------------------------------
            */

            $table->index(
                ['status', 'expires_at'],
                'import_uploads_status_expiry_index'
            );

            $table->index('uploaded_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('import_uploads');
    }
};
