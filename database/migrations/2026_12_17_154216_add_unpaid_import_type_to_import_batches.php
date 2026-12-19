<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('
            ALTER TABLE import_batches
            DROP CONSTRAINT IF EXISTS import_batches_import_type_check
        ');

        DB::statement("
            ALTER TABLE import_batches
            ADD CONSTRAINT import_batches_import_type_check
            CHECK (import_type IN ('MASTER', 'PAID', 'UNPAID'))
        ");
    }

    public function down(): void
    {
        DB::statement("
            ALTER TABLE import_batches
            DROP CONSTRAINT IF EXISTS import_batches_import_type_check
        ");

        DB::statement("
            ALTER TABLE import_batches
            ADD CONSTRAINT import_batches_import_type_check
            CHECK (import_type IN ('MASTER', 'PAID'))
        ");
    }
};
