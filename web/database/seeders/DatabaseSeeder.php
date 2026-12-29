<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['slug' => 'admin', 'name' => 'Administrator', 'is_system' => true, 'is_tracked' => false],
            ['slug' => 'manager', 'name' => 'Manager', 'is_system' => true, 'is_tracked' => true],
            ['slug' => 'staff', 'name' => 'Staff', 'is_system' => true, 'is_tracked' => true],
        ] as $role) {
            Role::query()->firstOrCreate(
                ['slug' => $role['slug']],
                $role + [
                    'permissions' => Role::defaultsFor($role['slug']),
                ],
            );
        }

        if (User::query()->exists()) {
            return;
        }

        User::query()->firstOrCreate(
            ['email' => 'admin@officetracker.test'],
            [
                'name' => 'Office Admin',
                'password' => 'Admin@12345',
                'role' => 'admin',
                'is_active' => true,
                'timezone' => config('tracker.timezone', 'Asia/Dhaka'),
            ],
        );

        User::query()->firstOrCreate(
            ['email' => 'manager@officetracker.test'],
            [
                'name' => 'Office Manager',
                'password' => 'Manager@12345',
                'role' => 'manager',
                'is_active' => true,
                'timezone' => config('tracker.timezone', 'Asia/Dhaka'),
            ],
        );

        User::query()->firstOrCreate(
            ['email' => 'staff@officetracker.test'],
            [
                'name' => 'Demo Staff',
                'password' => 'Staff@12345',
                'role' => 'staff',
                'is_active' => true,
                'timezone' => config('tracker.timezone', 'Asia/Dhaka'),
            ],
        );

        User::query()->firstOrCreate(
            ['email' => 'staff2@officetracker.test'],
            [
                'name' => 'Second Staff',
                'password' => 'Staff@12345',
                'role' => 'staff',
                'is_active' => true,
                'timezone' => config('tracker.timezone', 'Asia/Dhaka'),
            ],
        );
    }
}
