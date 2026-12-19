<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('traders', function (Blueprint $table) {
            $table->dropIndex('traders_business_name_index');
            $table->dropIndex('traders_city_subcity_wereda_index');
            $table->dropIndex('traders_subcity_wereda_index');

            $table->dropColumn([
                'business_name',
                'city',
                'subcity',
                'wereda',
                'license_count',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('traders', function (Blueprint $table) {
            $table->string('business_name')->nullable();

            $table->string('city', 100)->nullable();
            $table->string('subcity', 100)->nullable();
            $table->string('wereda', 100)->nullable();

            $table->unsignedInteger('license_count')
                ->default(1);

            $table->index('business_name');
            $table->index(
                ['city', 'subcity', 'wereda'],
                'traders_city_subcity_wereda_index'
            );
            $table->index(
                ['subcity', 'wereda'],
                'traders_subcity_wereda_index'
            );
        });
    }
};
