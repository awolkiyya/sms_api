<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_upload_chunks', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('upload_id')
                ->constrained('import_uploads')
                ->cascadeOnDelete();

            // Zero-based chunk index.
            $table->unsignedInteger('chunk_index');

            $table->string('file_path');

            $table->unsignedInteger('file_size');

            // SHA-256 checksum of this individual chunk.
            $table->char('checksum', 64)->nullable();

            $table->timestampTz('uploaded_at');

            $table->timestamps();

            $table->unique(
                ['upload_id', 'chunk_index'],
                'import_upload_chunks_upload_index_unique'
            );

            $table->index('uploaded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_upload_chunks');
    }
};