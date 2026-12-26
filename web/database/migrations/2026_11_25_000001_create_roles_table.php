<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_tracked')->default(false);
            $table->json('permissions')->nullable();
            $table->timestamps();
        });

        $now = now();

        $admin = [
            'dashboard.view',
            'reports.mine.view',
            'reports.daily.view',
            'reports.monthly.view',
            'reports.export',
            'reports.door_open.review',
            'sessions.view_all',
            'screenshots.view_all',
            'manual_time.add',
            'manual_time.add_others',
            'manual_time.view_all',
            'manual_time.edit_any',
            'manual_time.approve',
            'manual_time.permit',
            'staff.view',
            'staff.manage',
            'settings.manage',
            'roles.manage',
        ];

        $manager = [
            'dashboard.view',
            'reports.daily.view',
            'reports.monthly.view',
            'reports.export',
            'reports.door_open.review',
            'sessions.view_all',
            'screenshots.view_all',
            'manual_time.add',
            'manual_time.add_others',
            'manual_time.view_all',
            'manual_time.edit_any',
            'manual_time.approve',
            'manual_time.permit',
            'staff.view',
        ];

        $staff = [
            'dashboard.view',
            'reports.mine.view',
        ];

        DB::table('roles')->insert([
            [
                'name' => 'Administrator',
                'slug' => 'admin',
                'is_system' => true,
                'is_tracked' => false,
                'permissions' => json_encode($admin),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Manager',
                'slug' => 'manager',
                'is_system' => true,
                'is_tracked' => true,
                'permissions' => json_encode($manager),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Staff',
                'slug' => 'staff',
                'is_system' => true,
                'is_tracked' => true,
                'permissions' => json_encode($staff),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
