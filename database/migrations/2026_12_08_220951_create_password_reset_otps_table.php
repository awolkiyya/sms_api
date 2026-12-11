<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_reset_otps', function (Blueprint $table) {

            // UUID primary key
            $table->uuid('id')->primary();

            // Administrator account
            $table->foreignUuid('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            // OTP information
            $table->string('otp_hash');

            $table->string('phone_number', 20);

            $table->unsignedTinyInteger('attempts')->default(0);

            $table->timestamp('expires_at');

            $table->timestamp('verified_at')->nullable();

            $table->timestamp('used_at')->nullable();

            // Password reset authorization token
            // Store only the SHA-256 hash, never the plaintext token.
            $table->char('reset_token_hash', 64)
                ->nullable()
                ->unique();

            $table->timestamp('reset_token_expires_at')
                ->nullable();

            $table->timestamp('reset_token_used_at')
                ->nullable();

            $table->timestamps();

            // Query optimization
            $table->index(['user_id', 'created_at']);

            $table->index(['user_id', 'used_at']);

            $table->index('expires_at');

            $table->index('reset_token_expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_otps');
    }
};
