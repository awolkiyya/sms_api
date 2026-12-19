<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_rows', function (Blueprint $table) {
            $table->string('license_number', 100)
                ->nullable()
                ->after('tin')
                ->index();

            $table->unsignedInteger('duplicate_of_row_number')
                ->nullable()
                ->after('license_number')
                ->index();
        });
    }

    public function down(): void
    {
        Schema::table('import_rows', function (Blueprint $table) {
            $table->dropIndex(['duplicate_of_row_number']);
            $table->dropIndex(['license_number']);

            $table->dropColumn([
                'duplicate_of_row_number',
                'license_number',
            ]);
        });
    }
};
