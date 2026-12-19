<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            ALTER TABLE import_rows
            ADD CONSTRAINT import_rows_row_number_positive
            CHECK (row_number >= 1)
        ");
    }

    public function down(): void
    {
        DB::statement("
            ALTER TABLE import_rows
            DROP CONSTRAINT IF EXISTS import_rows_row_number_positive
        ");
    }
};