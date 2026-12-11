<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [

            // Dashboard
            'dashboard.view',

            // Traders
            'traders.view',
            'traders.create',
            'traders.update',
            'traders.delete',
            'traders.import',
            'traders.export',

            // Annual periods
            'annual_periods.view',
            'annual_periods.create',
            'annual_periods.update',
            'annual_periods.activate',
            'annual_periods.close',

            // Annual traders
            'annual_traders.view',
            'annual_traders.update',
            'annual_traders.remove',
            'annual_traders.restore',

            // Imports
            'imports.view',
            'imports.create',
            'imports.verify',
            'imports.delete',

            // Notification settings
            'notification_settings.view',
            'notification_settings.create',
            'notification_settings.update',
            'notification_settings.delete',

            // SMS campaigns
            'sms_campaigns.view',
            'sms_campaigns.create',
            'sms_campaigns.approve',
            'sms_campaigns.send',
            'sms_campaigns.cancel',

            // SMS recipients
            'sms_recipients.view',

            // Reports
            'reports.view',
            'reports.export',

            // Users
            'users.view',
            'users.create',
            'users.update',
            'users.delete',

            // System settings
            'settings.view',
            'settings.update',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'api',
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
