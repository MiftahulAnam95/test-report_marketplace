<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Akun awal. Kata sandi dapat ditimpa lewat env SEED_ADMIN_PASSWORD dsb.
 * Jangan pakai kata sandi bawaan di lingkungan produksi.
 */
class UserSeeder extends Seeder
{
    public function run(): void
    {
        $users = [
            ['name' => 'Super Admin', 'email' => env('SEED_ADMIN_EMAIL', 'admin@example.com'), 'role' => User::ROLE_SUPER_ADMIN, 'password' => env('SEED_ADMIN_PASSWORD', 'admin123')],
            ['name' => 'Admin Operasional', 'email' => env('SEED_OPERATOR_EMAIL', 'operator@example.com'), 'role' => User::ROLE_ADMIN_OPERATIONAL, 'password' => env('SEED_OPERATOR_PASSWORD', 'operator123')],
            ['name' => 'Staff', 'email' => env('SEED_STAFF_EMAIL', 'staff@example.com'), 'role' => User::ROLE_STAFF, 'password' => env('SEED_STAFF_PASSWORD', 'staff123')],
        ];

        foreach ($users as $u) {
            User::updateOrCreate(
                ['email' => $u['email']],
                ['name' => $u['name'], 'role' => $u['role'], 'is_active' => true, 'password' => Hash::make($u['password'])],
            );
        }
    }
}
