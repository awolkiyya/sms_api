<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;

class SystemAdminSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $user = User::updateOrCreate(
                [
                    'email' => 'admin@adamacity.gov.et',
                ],
                [
                    'name' => 'System Administrator',
                    'phone_number' => '+251911996750',
                    'password' => Hash::make(
                        env('SYSTEM_ADMIN_PASSWORD', 'ChangeMe@12345')
                    ),
                    'email_verified_at' => now(),
                ]
            );

            $user->syncRoles(['SYSTEM_ADMIN']);
        });
    }
}
