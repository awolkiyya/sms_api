<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        /*
        |--------------------------------------------------------------------------
        | 1. Add Historical Identity and SMS Content Snapshots
        |--------------------------------------------------------------------------
        */

        Schema::table('sms_campaign_recipients', function (Blueprint $table) {
            $table->string('tin_snapshot', 50)->nullable();
            $table->string('business_name_snapshot')->nullable();
            $table->string('owner_name_snapshot')->nullable();

            // Snapshot used to generate the payment reminder SMS.
            // NULL is allowed for historical recipients.
            $table->unsignedInteger('unpaid_licenses_count')->nullable();
        });

        /*
        |--------------------------------------------------------------------------
        | 2. Backfill Existing Recipient Identity
        |--------------------------------------------------------------------------
        */

        DB::statement("
            UPDATE sms_campaign_recipients AS scr
            SET
                tin_snapshot = t.tin,
                business_name_snapshot = t.business_name,
                owner_name_snapshot = t.owner_name
            FROM annual_traders AS at
            INNER JOIN traders AS t
                ON t.id = at.trader_id
            WHERE scr.annual_trader_id = at.id
        ");

        /*
        |--------------------------------------------------------------------------
        | 3. Validate Historical Identity
        |--------------------------------------------------------------------------
        */

        $missingSnapshots = DB::table('sms_campaign_recipients')
            ->where(function ($query) {
                $query->whereNull('tin_snapshot')
                    ->orWhereNull('business_name_snapshot');
            })
            ->exists();

        if ($missingSnapshots) {
            throw new RuntimeException(
                'SMS recipient identity backfill incomplete. '
                . 'Migration stopped to protect historical SMS records.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | 4. Remove Annual Trader Foreign Key
        |--------------------------------------------------------------------------
        */

        Schema::table('sms_campaign_recipients', function (Blueprint $table) {
            $table->dropForeign(['annual_trader_id']);

            $table->uuid('annual_trader_id')
                ->nullable()
                ->change();
        });

        /*
        |--------------------------------------------------------------------------
        | 5. Add Historical Reference Index
        |--------------------------------------------------------------------------
        */

        Schema::table('sms_campaign_recipients', function (Blueprint $table) {
            $table->index(
                'annual_trader_id',
                'campaign_recipient_annual_trader_reference_index'
            );
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'This migration is intentionally irreversible because historical SMS records must be preserved.'
        );
    }
};
