<?php

namespace Tests\Feature;

use App\Models\ManualTime;
use App\Models\Role;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualTimeAndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private function freezeAt(string $localTime): void
    {
        \Carbon\CarbonImmutable::setTestNow(
            \Carbon\CarbonImmutable::parse($localTime, 'Asia/Dhaka')
        );
    }

    private function user(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    public function test_staff_can_add_manual_time_only_when_permitted(): void
    {
        $this->seed();
        $this->freezeAt('2026-11-09 09:00:00');

        $admin = $this->user('admin@officetracker.test');
        $staff = $this->user('staff@officetracker.test');

        // Staff role does not include manual time by default.
        $this->actingAs($staff)->get('/manual-time/create')->assertForbidden();
        $this->actingAs($staff)->post('/manual-time', [
            'work_date' => '2026-11-09',
            'start_time' => '09:00',
            'end_time' => '10:00',
        ])->assertForbidden();
        $this->assertSame(0, ManualTime::query()->count());

        // An admin can allow one staff member.
        $this->actingAs($admin)
            ->post('/admin/manual-time/access/'.$staff->id, ['access' => 'allow'])
            ->assertRedirect();

        $staff->refresh();
        $this->assertTrue($staff->manual_time_allowed);

        $this->actingAs($staff)->get('/manual-time/create')->assertOk();

        $this->actingAs($staff)->post('/manual-time', [
            'work_date' => '2026-11-09',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'note' => 'Client meeting',
        ])->assertRedirect('/manual-time');

        $entry = ManualTime::query()->firstOrFail();
        $this->assertSame($staff->id, $entry->user_id);
        $this->assertSame($staff->id, $entry->created_by);
        $this->assertSame(ManualTime::STATUS_PENDING, $entry->status);
        $this->assertSame(3600, $entry->duration_seconds);
        $this->assertSame('Client meeting', $entry->note);

        // Pending entries can still be edited by their owner.
        $this->actingAs($staff)
            ->put('/manual-time/'.$entry->id, [
                'work_date' => '2026-11-09',
                'start_time' => '09:00',
                'end_time' => '10:30',
                'note' => 'Client meeting (updated)',
            ])
            ->assertRedirect('/manual-time');

        $entry->refresh();
        $this->assertSame(5400, $entry->duration_seconds);
        $this->assertSame(ManualTime::STATUS_PENDING, $entry->status);

        // A per-user block also overrides the role permission.
        $this->actingAs($admin)
            ->post('/admin/manual-time/access/'.$staff->id, ['access' => 'block'])
            ->assertRedirect();
        $staff->refresh();
        $this->assertFalse($staff->manual_time_allowed);
        $this->actingAs($staff)->get('/manual-time/create')->assertForbidden();
    }

    public function test_only_approved_manual_time_is_added_to_totals_and_can_be_unapproved(): void
    {
        $this->seed();
        $admin = $this->user('admin@officetracker.test');
        $staff = $this->user('staff@officetracker.test');

        $entry = ManualTime::query()->create([
            'user_id' => $staff->id,
            'work_date' => '2026-11-09',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'duration_seconds' => 3600,
            'note' => 'Recovered tracker time',
            'status' => ManualTime::STATUS_PENDING,
            'created_by' => $admin->id,
        ]);

        $reports = app(ReportService::class);

        $pendingDaily = $reports->daily($staff, '2026-11-09', 'active');
        $this->assertSame(0, $pendingDaily['manual_seconds']);
        $this->assertSame(3600, $pendingDaily['manual_pending_seconds']);
        $this->assertSame(0, $pendingDaily['total_seconds']);

        $pendingMonthly = $reports->monthly($staff, '2026-11', 'active');
        $this->assertSame(0, $pendingMonthly['total_seconds']);
        $this->assertSame(3600, $pendingMonthly['manual_pending_seconds']);

        $this->actingAs($admin)
            ->post('/admin/manual-time/'.$entry->id.'/approve')
            ->assertRedirect();

        $entry->refresh();
        $this->assertSame(ManualTime::STATUS_APPROVED, $entry->status);
        $this->assertSame($admin->id, $entry->reviewed_by);
        $this->assertNotNull($entry->reviewed_at);

        $approvedDaily = $reports->daily($staff, '2026-11-09', 'active');
        $this->assertSame(3600, $approvedDaily['manual_seconds']);
        $this->assertSame(0, $approvedDaily['manual_pending_seconds']);
        $this->assertSame(3600, $approvedDaily['total_seconds']);

        $approvedMonthly = $reports->monthly($staff, '2026-11', 'active');
        $this->assertSame(3600, $approvedMonthly['manual_seconds']);
        $this->assertSame(3600, $approvedMonthly['total_seconds']);
        $this->assertSame(3600, $approvedMonthly['days'][8]['total_seconds']);

        $this->actingAs($staff)
            ->get('/my-reports?date=2026-11-09&month=2026-11')
            ->assertOk()
            ->assertSee('Manual time')
            ->assertSee('1h 00m');

        // Approved time is locked for staff and cannot be edited directly.
        $this->actingAs($staff)
            ->put('/manual-time/'.$entry->id, [
                'work_date' => '2026-11-09',
                'start_time' => '09:00',
                'end_time' => '11:00',
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->get('/admin/manual-time/'.$entry->id.'/edit')
            ->assertForbidden();

        // Unapproving removes it from the totals and unlocks editing.
        $this->actingAs($admin)
            ->post('/admin/manual-time/'.$entry->id.'/unapprove')
            ->assertRedirect();

        $this->assertSame(ManualTime::STATUS_PENDING, $entry->fresh()->status);
        $this->assertSame(0, $reports->daily($staff, '2026-11-09', 'active')['total_seconds']);

        $this->actingAs($admin)
            ->get('/admin/manual-time/'.$entry->id.'/edit')
            ->assertOk();

        // Admin editing keeps the entry pending unless approve is ticked.
        $this->actingAs($admin)
            ->put('/admin/manual-time/'.$entry->id, [
                'user_id' => $staff->id,
                'work_date' => '2026-11-09',
                'start_time' => '09:00',
                'end_time' => '10:15',
                'note' => 'Adjusted by manager',
                'approved' => 0,
            ])
            ->assertRedirect('/admin/manual-time');

        $entry->refresh();
        $this->assertSame(4500, $entry->duration_seconds);
        $this->assertSame(ManualTime::STATUS_PENDING, $entry->status);
    }

    public function test_manager_can_review_manual_time_but_settings_and_roles_need_permission(): void
    {
        $this->seed();
        $manager = $this->user('manager@officetracker.test');
        $staff = $this->user('staff@officetracker.test');

        $this->actingAs($manager)->get('/admin/reports')->assertOk();
        $this->actingAs($manager)->get('/admin/manual-time')->assertOk();
        $this->actingAs($manager)->get('/admin/manual-time/create')->assertOk();
        $this->actingAs($manager)->get('/admin/staff')->assertOk();

        // Manager does not have these by default.
        $this->actingAs($manager)->get('/admin/settings')->assertForbidden();
        $this->actingAs($manager)->get('/admin/roles')->assertForbidden();
        $this->actingAs($manager)->get('/admin/staff/create')->assertForbidden();

        $this->actingAs($manager)
            ->post('/admin/manual-time', [
                'user_id' => $staff->id,
                'work_date' => '2026-11-09',
                'start_time' => '14:00',
                'end_time' => '15:00',
                'note' => 'Manager entered this',
                'approved' => 0,
            ])
            ->assertRedirect('/admin/manual-time');

        $entry = ManualTime::query()->firstOrFail();
        $this->assertSame(ManualTime::STATUS_PENDING, $entry->status);
        $this->assertSame($manager->id, $entry->created_by);

        $this->actingAs($manager)
            ->post('/admin/manual-time/'.$entry->id.'/approve')
            ->assertRedirect();
        $this->assertSame(ManualTime::STATUS_APPROVED, $entry->fresh()->status);

        $this->actingAs($manager)
            ->post('/admin/manual-time/'.$entry->id.'/unapprove')
            ->assertRedirect();
        $this->assertSame(ManualTime::STATUS_PENDING, $entry->fresh()->status);
    }

    public function test_admin_can_create_custom_roles_and_grant_permissions_to_manager(): void
    {
        $this->seed();
        $admin = $this->user('admin@officetracker.test');
        $manager = $this->user('manager@officetracker.test');
        $staff = $this->user('staff@officetracker.test');

        $this->actingAs($staff)->get('/admin/roles')->assertForbidden();

        $this->actingAs($admin)
            ->post('/admin/roles', [
                'name' => 'Supervisor',
                'is_tracked' => 1,
                'permissions' => [
                    'dashboard.view',
                    'reports.daily.view',
                    'manual_time.view_all',
                    'manual_time.approve',
                ],
            ])
            ->assertRedirect('/admin/roles');

        $supervisor = Role::query()->where('slug', 'supervisor')->firstOrFail();
        $this->assertFalse($supervisor->is_system);
        $this->assertTrue($supervisor->is_tracked);
        $this->assertContains('manual_time.approve', $supervisor->permissions);

        // The admin can create a user on the new role.
        $this->actingAs($admin)
            ->post('/admin/staff', [
                'name' => 'Supervisor One',
                'email' => 'supervisor@officetracker.test',
                'password' => 'Supervisor@12345',
                'password_confirmation' => 'Supervisor@12345',
                'is_active' => 1,
                'role' => 'supervisor',
                'manual_time_mode' => 'follow',
                'schedule_mode' => 'global',
                'inactivity_mode' => 'global',
                'break_mode' => 'global',
            ])
            ->assertRedirect('/admin/staff');

        $supervisorUser = $this->user('supervisor@officetracker.test');
        $this->assertSame('supervisor', $supervisorUser->role);

        $this->actingAs($supervisorUser)->get('/admin/reports')->assertOk();
        $this->actingAs($supervisorUser)->get('/admin/manual-time')->assertOk();
        $this->actingAs($supervisorUser)->get('/dashboard')
            ->assertOk()
            ->assertDontSee('Recent screenshots');
        $this->actingAs($supervisorUser)->get('/admin/settings')->assertForbidden();
        $this->actingAs($supervisorUser)->get('/admin/roles')->assertForbidden();

        // The manager role is a system role but its permissions can be changed.
        $managerRole = Role::query()->where('slug', 'manager')->firstOrFail();

        $this->actingAs($admin)
            ->put('/admin/roles/'.$managerRole->id, [
                'name' => 'Manager',
                'permissions' => array_merge($manager->permissionKeys(), ['settings.manage']),
            ])
            ->assertRedirect('/admin/roles');

        $this->assertTrue($managerRole->fresh()->hasPermission('settings.manage'));

        $this->actingAs($this->user('manager@officetracker.test'))
            ->get('/admin/settings')
            ->assertOk();

        // The administrator role can never be limited.
        $adminRole = Role::query()->where('slug', 'admin')->firstOrFail();
        $this->actingAs($admin)
            ->put('/admin/roles/'.$adminRole->id, [
                'name' => 'Administrator',
                'permissions' => [],
            ])
            ->assertForbidden();
    }

    public function test_manual_time_rejects_an_end_time_before_the_start_time(): void
    {
        $this->seed();
        $admin = $this->user('admin@officetracker.test');
        $staff = $this->user('staff@officetracker.test');

        $this->actingAs($admin)
            ->post('/admin/manual-time/access/'.$staff->id, ['access' => 'allow'])
            ->assertRedirect();

        $staff->refresh();

        $this->actingAs($staff)
            ->post('/manual-time', [
                'work_date' => '2026-11-09',
                'start_time' => '10:00',
                'end_time' => '09:00',
            ])
            ->assertSessionHasErrors('end_time');

        $this->assertSame(0, ManualTime::query()->count());
    }
}
