<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        /*
        |--------------------------------------------------------------------------
        | System Administrator
        |--------------------------------------------------------------------------
        */

        $systemAdmin = Role::firstOrCreate([
            'name' => 'SYSTEM_ADMIN',
            'guard_name' => 'api',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Assign All API Permissions
        |--------------------------------------------------------------------------
        */

        $permissions = Permission::where('guard_name', 'api')->get();

        $systemAdmin->syncPermissions($permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
