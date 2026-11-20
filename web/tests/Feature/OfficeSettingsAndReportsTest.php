<?php

namespace Tests\Feature;

use App\Models\ActivityMinute;
use App\Models\BreakSession;
use App\Models\DoorOpening;
use App\Models\OfficeSetting;
use App\Models\User;
use App\Models\WorkSession;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfficeSettingsAndReportsTest extends TestCase
{
    use RefreshDatabase;

    private function freezeAt(string $localTime): void
    {
        \Carbon\CarbonImmutable::setTestNow(
            \Carbon\CarbonImmutable::parse($localTime, 'Asia/Dhaka')
        );
    }

    public function test_admin_can_update_global_office_time_and_api_uses_it(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $this->freezeAt('2026-11-09 09:30:00');

        $this->actingAs($admin)->put('/admin/settings', [
            'windows' => [
                ['start' => '10:00', 'end' => '12:00'],
                ['start' => '', 'end' => ''],
                ['start' => '', 'end' => ''],
            ],
            'idle_threshold_minutes' => 6,
            'stop_after_minutes' => 22,
            'screenshot_interval_minutes' => 12,
            'asor_namaz_minutes' => 25,
            'johor_namaz_minutes' => 21,
            'maghrib_namaz_minutes' => 18,
            'toilet_minutes' => 12,
            'total_time_mode' => 'active_idle',
        ])->assertRedirect('/admin/settings');

        $setting = OfficeSetting::current()->fresh();
        $this->assertSame([['start' => '10:00', 'end' => '12:00']], $setting->windows);
        $this->assertSame(6, $setting->idle_threshold_minutes);
        $this->assertSame(22, $setting->stop_after_minutes);
        $this->assertSame(25, $setting->asor_namaz_minutes);
        $this->assertSame(21, $setting->johor_namaz_minutes);
        $this->assertSame(12, $setting->toilet_minutes);

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
        ])->assertOk()->json('token');

        $this->withToken($token)->postJson('/api/v1/sessions/start', [
            'uuid' => (string) Str::uuid(),
            'started_at' => now()->utc()->toIso8601String(),
        ])->assertStatus(422);

        $this->freezeAt('2026-11-09 10:30:00');

        $response = $this->withToken($token)->postJson('/api/v1/sessions/start', [
            'uuid' => (string) Str::uuid(),
            'started_at' => now()->utc()->toIso8601String(),
        ])->assertCreated()->json();

        $this->assertSame('10:00', $response['schedule']['windows'][0]['start']);
        $this->assertSame('12:00', $response['schedule']['windows'][0]['end']);
        $this->assertSame(22, $response['schedule']['stop_after_minutes']);
        $this->assertSame(25, $response['schedule']['breaks']['asor']['minutes']);
        $this->assertSame(21, $response['schedule']['breaks']['johor']['minutes']);
        $this->assertSame(12, $response['schedule']['breaks']['toilet']['minutes']);
    }

    public function test_per_staff_office_time_overrides_global_schedule(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $staffOne = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();

        $this->actingAs($admin)->put('/admin/staff/'.$staffOne->id, [
            'name' => $staffOne->name,
            'email' => $staffOne->email,
            'is_active' => 1,
            'schedule_mode' => 'custom',
            'inactivity_mode' => 'global',
            'break_mode' => 'global',
            'windows' => [
                ['start' => '12:00', 'end' => '15:00'],
                ['start' => '', 'end' => ''],
                ['start' => '', 'end' => ''],
            ],
        ])->assertRedirect('/admin/staff');

        $this->assertSame([['start' => '12:00', 'end' => '15:00']], $staffOne->fresh()->office_windows);

        $this->freezeAt('2026-11-09 09:30:00');

        $staffOneToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
        ])->json('token');
        $staffTwoToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff2@officetracker.test',
            'password' => 'Staff@12345',
        ])->json('token');

        $this->withToken($staffOneToken)->postJson('/api/v1/sessions/start', [
            'uuid' => (string) Str::uuid(),
            'started_at' => now()->utc()->toIso8601String(),
        ])->assertStatus(422);

        $this->freezeAt('2026-11-09 13:30:00');

        $this->withToken($staffOneToken)->postJson('/api/v1/sessions/start', [
            'uuid' => (string) Str::uuid(),
            'started_at' => now()->utc()->toIso8601String(),
        ])->assertCreated();

        $this->withToken($staffTwoToken)->postJson('/api/v1/sessions/start', [
            'uuid' => (string) Str::uuid(),
            'started_at' => now()->utc()->toIso8601String(),
        ])->assertStatus(422);

        $this->actingAs($admin)->put('/admin/staff/'.$staffOne->id, [
            'name' => $staffOne->name,
            'email' => $staffOne->email,
            'is_active' => 1,
            'schedule_mode' => 'global',
            'inactivity_mode' => 'global',
            'break_mode' => 'global',
            'windows' => [
                ['start' => '12:00', 'end' => '15:00'],
            ],
        ])->assertRedirect('/admin/staff');

        $this->assertNull($staffOne->fresh()->office_windows);
    }

    public function test_desktop_app_receives_setting_changes_instantly(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $staffOne = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();
        $staffTwo = User::query()->where('email', 'staff2@officetracker.test')->firstOrFail();

        $staffOneToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
        ])->assertOk()->json('token');

        $staffTwoToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff2@officetracker.test',
            'password' => 'Staff@12345',
        ])->assertOk()->json('token');

        // First call hands over the full schedule.
        $first = $this->withToken($staffOneToken)->getJson('/api/v1/settings')->assertOk()->json();
        $this->assertTrue($first['changed']);
        $this->assertNotEmpty($first['version']);
        $this->assertArrayHasKey('windows', $first['schedule']);

        // Nothing changed, so the server only confirms the version.
        $this->withToken($staffOneToken)
            ->getJson('/api/v1/settings?since='.$first['version'])
            ->assertOk()
            ->assertJson(['changed' => false])
            ->assertJsonMissingPath('schedule');

        // The admin changes the global office hours.
        $this->actingAs($admin)->put('/admin/settings', [
            'windows' => [
                ['start' => '11:00', 'end' => '15:00'],
                ['start' => '', 'end' => ''],
                ['start' => '', 'end' => ''],
            ],
            'idle_threshold_minutes' => 9,
            'stop_after_minutes' => 19,
            'screenshot_interval_minutes' => 14,
            'asor_namaz_minutes' => 22,
            'johor_namaz_minutes' => 19,
            'maghrib_namaz_minutes' => 17,
            'toilet_minutes' => 11,
            'total_time_mode' => 'active',
        ])->assertRedirect('/admin/settings');

        $afterGlobal = $this->withToken($staffOneToken)
            ->getJson('/api/v1/settings?since='.$first['version'])
            ->assertOk()
            ->json();

        $this->assertTrue($afterGlobal['changed']);
        $this->assertNotSame($first['version'], $afterGlobal['version']);
        $this->assertSame('11:00', $afterGlobal['schedule']['windows'][0]['start']);
        $this->assertSame('15:00', $afterGlobal['schedule']['windows'][0]['end']);
        $this->assertSame(9, $afterGlobal['schedule']['idle_threshold_minutes']);
        $this->assertSame(19, $afterGlobal['schedule']['stop_after_minutes']);
        $this->assertSame(14, $afterGlobal['schedule']['screenshot_interval_minutes']);
        $this->assertSame(22, $afterGlobal['schedule']['breaks']['asor']['minutes']);
        $this->assertSame(19, $afterGlobal['schedule']['breaks']['johor']['minutes']);
        $this->assertSame(11, $afterGlobal['schedule']['breaks']['toilet']['minutes']);

        // A custom schedule for one staff member only changes that person's version.
        $this->actingAs($admin)->put('/admin/staff/'.$staffOne->id, [
            'name' => $staffOne->name,
            'email' => $staffOne->email,
            'is_active' => 1,
            'schedule_mode' => 'custom',
            'inactivity_mode' => 'global',
            'break_mode' => 'global',
            'windows' => [
                ['start' => '12:00', 'end' => '16:00'],
                ['start' => '', 'end' => ''],
                ['start' => '', 'end' => ''],
            ],
        ])->assertRedirect('/admin/staff');

        $afterCustom = $this->withToken($staffOneToken)
            ->getJson('/api/v1/settings?since='.$afterGlobal['version'])
            ->assertOk()
            ->json();

        $this->assertTrue($afterCustom['changed']);
        $this->assertNotSame($afterGlobal['version'], $afterCustom['version']);
        $this->assertSame('12:00', $afterCustom['schedule']['windows'][0]['start']);

        $otherStaff = $this->withToken($staffTwoToken)
            ->getJson('/api/v1/settings?since='.$afterGlobal['version'])
            ->assertOk()
            ->json();

        $this->assertFalse($otherStaff['changed']);
        $this->assertSame($afterGlobal['version'], $otherStaff['version']);

        // Unauthenticated calls are rejected.
        $this->flushHeaders();
        $this->getJson('/api/v1/settings')->assertUnauthorized();
    }

    public function test_per_staff_toilet_break_overrides_the_global_allowance(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $staffOne = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();
        $staffTwo = User::query()->where('email', 'staff2@officetracker.test')->firstOrFail();

        OfficeSetting::current()->forceFill(['toilet_minutes' => 15])->save();

        $this->actingAs($admin)->put('/admin/staff/'.$staffOne->id, [
            'name' => $staffOne->name,
            'email' => $staffOne->email,
            'is_active' => 1,
            'schedule_mode' => 'global',
            'inactivity_mode' => 'global',
            'break_mode' => 'custom',
            'asor_namaz_minutes' => 25,
            'johor_namaz_minutes' => 21,
            'maghrib_namaz_minutes' => 18,
            'toilet_minutes' => 7,
        ])->assertRedirect('/admin/staff');

        $staffOne->refresh();
        $this->assertSame(7, $staffOne->toilet_minutes);
        $this->assertSame(25, $staffOne->asor_namaz_minutes);
        $this->assertSame(21, $staffOne->johor_namaz_minutes);
        $this->assertSame(18, $staffOne->maghrib_namaz_minutes);
        $this->assertNull($staffTwo->fresh()->toilet_minutes);

        $staffOneToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
        ])->json('token');
        $staffTwoToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff2@officetracker.test',
            'password' => 'Staff@12345',
        ])->json('token');

        $this->withToken($staffOneToken)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.breaks.toilet.minutes', 7);

        $this->withToken($staffTwoToken)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.breaks.toilet.minutes', 15);

        $adminResponse = $this->actingAs($admin)
            ->put('/admin/settings', [
                'windows' => [
                    ['start' => '09:00', 'end' => '13:15'],
                    ['start' => '14:15', 'end' => '18:30'],
                ],
                'idle_threshold_minutes' => 5,
                'stop_after_minutes' => 15,
                'screenshot_interval_minutes' => 10,
                'asor_namaz_minutes' => 20,
                'johor_namaz_minutes' => 20,
                'maghrib_namaz_minutes' => 15,
                'toilet_minutes' => 18,
                'total_time_mode' => 'active',
            ]);
        $adminResponse->assertRedirect('/admin/settings');

        $this->withToken($staffOneToken)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.breaks.toilet.minutes', 7);

        $this->withToken($staffTwoToken)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.breaks.toilet.minutes', 18);

        $this->withToken($staffOneToken)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.breaks.asor.minutes', 25)
            ->assertJsonPath('schedule.breaks.johor.minutes', 21)
            ->assertJsonPath('schedule.breaks.maghrib.minutes', 18);
    }

    public function test_johor_namaz_break_uses_the_global_allowance_and_reports_totals(): void
    {
        $this->seed();
        $this->freezeAt('2026-11-09 10:00:00');
        OfficeSetting::current()->forceFill(['johor_namaz_minutes' => 20])->save();

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
        ])->json('token');

        $sessionUuid = (string) Str::uuid();
        $breakUuid = (string) Str::uuid();

        $this->withToken($token)->postJson('/api/v1/sessions/start', [
            'uuid' => $sessionUuid,
            'started_at' => now()->utc()->toIso8601String(),
        ])->assertCreated();

        $this->withToken($token)->postJson('/api/v1/breaks/start', [
            'uuid' => $breakUuid,
            'session_uuid' => $sessionUuid,
            'type' => 'johor',
            'started_at' => now()->utc()->toIso8601String(),
        ])->assertCreated()->assertJsonPath('planned_seconds', 1200);

        $this->freezeAt('2026-11-09 10:10:00');

        $this->withToken($token)->postJson('/api/v1/breaks/'.$breakUuid.'/end', [
            'ended_at' => now()->utc()->toIso8601String(),
        ])->assertOk();

        $this->assertSame(
            600,
            (int) BreakSession::query()->where('type', 'johor')->sum('duration_seconds'),
        );

        $staff = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();
        $summary = app(ReportService::class)->daily($staff, '2026-11-09');

        $this->assertSame(600, $summary['namaz']['johor']);
        $this->assertSame(600, $summary['namaz']['total']);

        $this->withToken($token)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.breaks.johor.minutes', 20)
            ->assertJsonPath('schedule.breaks.johor.label', 'Johor Namaz');
    }

    public function test_per_staff_inactivity_timers_override_global(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $staffOne = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();
        $staffTwo = User::query()->where('email', 'staff2@officetracker.test')->firstOrFail();

        $this->actingAs($admin)->put('/admin/settings', [
            'windows' => [
                ['start' => '09:00', 'end' => '13:15'],
                ['start' => '14:15', 'end' => '18:30'],
            ],
            'idle_threshold_minutes' => 5,
            'stop_after_minutes' => 20,
            'screenshot_interval_minutes' => 10,
            'asor_namaz_minutes' => 20,
            'johor_namaz_minutes' => 20,
            'maghrib_namaz_minutes' => 15,
            'toilet_minutes' => 15,
            'total_time_mode' => 'active',
        ])->assertRedirect('/admin/settings');

        $this->actingAs($admin)->put('/admin/staff/'.$staffOne->id, [
            'name' => $staffOne->name,
            'email' => $staffOne->email,
            'is_active' => 1,
            'schedule_mode' => 'global',
            'inactivity_mode' => 'custom',
            'break_mode' => 'global',
            'idle_threshold_minutes' => 2,
            'stop_after_minutes' => 4,
        ])->assertRedirect('/admin/staff');

        $staffOne->refresh();
        $this->assertSame(2, $staffOne->idle_threshold_minutes);
        $this->assertSame(4, $staffOne->stop_after_minutes);
        $this->assertNull($staffTwo->fresh()->idle_threshold_minutes);
        $this->assertNull($staffTwo->fresh()->stop_after_minutes);

        $staffOneToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
        ])->json('token');
        $staffTwoToken = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff2@officetracker.test',
            'password' => 'Staff@12345',
        ])->json('token');

        $this->withToken($staffOneToken)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.idle_threshold_minutes', 2)
            ->assertJsonPath('schedule.stop_after_minutes', 4);

        $this->withToken($staffTwoToken)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.idle_threshold_minutes', 5)
            ->assertJsonPath('schedule.stop_after_minutes', 20);

        // A per-staff 0 disables that timer without falling back to global.
        $this->actingAs($admin)->put('/admin/staff/'.$staffOne->id, [
            'name' => $staffOne->name,
            'email' => $staffOne->email,
            'is_active' => 1,
            'schedule_mode' => 'global',
            'inactivity_mode' => 'custom',
            'break_mode' => 'global',
            'idle_threshold_minutes' => 0,
            'stop_after_minutes' => 20,
        ])->assertRedirect('/admin/staff');

        $staffOne->refresh();
        $this->assertSame(0, $staffOne->idle_threshold_minutes);
        $this->assertSame(20, $staffOne->stop_after_minutes);

        $this->withToken($staffOneToken)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.idle_threshold_minutes', 0)
            ->assertJsonPath('schedule.stop_after_minutes', 20);

        // Clearing both overrides makes the staff member follow the global rule again.
        $this->actingAs($admin)->put('/admin/staff/'.$staffOne->id, [
            'name' => $staffOne->name,
            'email' => $staffOne->email,
            'is_active' => 1,
            'schedule_mode' => 'global',
            'inactivity_mode' => 'global',
            'break_mode' => 'global',
            'idle_threshold_minutes' => '',
            'stop_after_minutes' => '',
        ])->assertRedirect('/admin/staff');

        $staffOne->refresh();
        $this->assertNull($staffOne->idle_threshold_minutes);
        $this->assertNull($staffOne->stop_after_minutes);

        $this->withToken($staffOneToken)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.idle_threshold_minutes', 5)
            ->assertJsonPath('schedule.stop_after_minutes', 20);
    }

    public function test_zero_global_timers_disable_idle_and_stop(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();

        $this->actingAs($admin)->put('/admin/settings', [
            'windows' => [['start' => '09:00', 'end' => '18:00']],
            'idle_threshold_minutes' => 0,
            'stop_after_minutes' => 0,
            'screenshot_interval_minutes' => 10,
            'asor_namaz_minutes' => 20,
            'johor_namaz_minutes' => 20,
            'maghrib_namaz_minutes' => 15,
            'toilet_minutes' => 15,
            'total_time_mode' => 'active',
        ])->assertRedirect('/admin/settings');

        $setting = OfficeSetting::current()->fresh();
        $this->assertSame(0, $setting->idle_threshold_minutes);
        $this->assertSame(0, $setting->stop_after_minutes);

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
        ])->json('token');

        $this->withToken($token)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertJsonPath('schedule.idle_threshold_minutes', 0)
            ->assertJsonPath('schedule.stop_after_minutes', 0);
    }

    public function test_admin_settings_and_staff_schedule_forms_render(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $staff = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();

        $this->actingAs($admin)->get('/admin/settings')
            ->assertOk()
            ->assertSee('Office time settings')
            ->assertSee('Global office windows')
            ->assertSee('Inactivity handling')
            ->assertSee('Idle time (minutes)')
            ->assertSee('Stop time (minutes)')
            ->assertSee('Johor namaz break (minutes)')
            ->assertSee('0 = idle time disabled');

        $staff->forceFill(['office_windows' => [['start' => '12:00', 'end' => '15:00']]])->save();

        $this->actingAs($admin)->get('/admin/staff/'.$staff->id.'/edit')
            ->assertOk()
            ->assertSee('Custom office time for this staff member')
            ->assertSee('Use global idle time and stop time')
            ->assertSee('Use global break allowances')
            ->assertSee('Custom break allowances for this staff member')
            ->assertSee('12:00');
    }

    public function test_monthly_reports_and_total_time_formulas_are_available_to_admin_and_staff(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $staff = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();

        $startedAt = \Carbon\CarbonImmutable::parse('2026-11-09 10:00:00', 'Asia/Dhaka')->utc();
        $minute = \Carbon\CarbonImmutable::parse('2026-11-09 10:00:00', 'Asia/Dhaka')->utc();
        $breakStart = \Carbon\CarbonImmutable::parse('2026-11-09 11:00:00', 'Asia/Dhaka')->utc();
        $breakEnd = \Carbon\CarbonImmutable::parse('2026-11-09 11:20:00', 'Asia/Dhaka')->utc();

        $session = WorkSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $staff->id,
            'started_at' => $startedAt,
            'ended_at' => $startedAt->addHours(4),
            'status' => 'stopped',
            'active_seconds' => 3600,
            'idle_seconds' => 600,
            'break_seconds' => 2100,
        ]);

        ActivityMinute::query()->create([
            'work_session_id' => $session->id,
            'user_id' => $staff->id,
            'minute_start' => $minute,
            'keystrokes' => 100,
            'clicks' => 20,
            'active_seconds' => 3600,
            'idle_seconds' => 600,
            'is_idle' => false,
        ]);

        BreakSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'work_session_id' => $session->id,
            'user_id' => $staff->id,
            'type' => 'asor',
            'started_at' => $breakStart,
            'ended_at' => $breakEnd,
            'duration_seconds' => 1200,
            'completed' => true,
        ]);

        BreakSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'work_session_id' => $session->id,
            'user_id' => $staff->id,
            'type' => 'maghrib',
            'started_at' => $breakStart->addHours(1),
            'ended_at' => $breakStart->addHours(1)->addMinutes(15),
            'duration_seconds' => 900,
            'completed' => true,
        ]);

        BreakSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'work_session_id' => $session->id,
            'user_id' => $staff->id,
            'type' => 'toilet',
            'started_at' => $breakStart->addHours(2),
            'ended_at' => $breakStart->addHours(2)->addMinutes(5),
            'duration_seconds' => 300,
            'completed' => true,
        ]);

        $reports = app(ReportService::class);
        $all = $reports->monthly($staff, '2026-11', 'active_idle_namaz');
        $exact = $reports->monthly($staff, '2026-11', 'active');
        $withIdle = $reports->monthly($staff, '2026-11', 'active_idle');
        $withNamaz = $reports->monthly($staff, '2026-11', 'active_namaz');

        $this->assertSame(3600, $all['active_seconds']);
        $this->assertSame(600, $all['idle_seconds']);
        $this->assertSame(2100, $all['namaz']['total']);
        $this->assertSame(300, $all['toilet_seconds']);
        $this->assertSame(6300, $all['total_seconds']);
        $this->assertSame(2100, $all['break_seconds'] - $all['toilet_seconds']);
        $this->assertSame(3600, $exact['total_seconds']);
        $this->assertSame(4200, $withIdle['total_seconds']);
        $this->assertSame(5700, $withNamaz['total_seconds']);

        foreach (['active', 'active_idle', 'active_namaz', 'active_idle_namaz'] as $mode) {
            $this->actingAs($admin)
                ->get('/admin/reports/monthly?month=2026-11&mode='.$mode)
                ->assertOk()
                ->assertSee('Monthly time report');
        }

        $this->actingAs($admin)
            ->get('/admin/reports/monthly?month=2026-11&mode=active_idle_namaz')
            ->assertOk()
            ->assertSee('Monthly time report')
            ->assertSee('Exact working time + idle time + namaz break time');

        $this->actingAs($staff)
            ->get('/my-reports?month=2026-11&date=2026-11-09')
            ->assertOk()
            ->assertSee('My time reports')
            ->assertSee('Exact working time + idle time + namaz break time')
            ->assertSee('1h 45m');

        $this->actingAs($staff)->get('/admin/reports/monthly')->assertForbidden();
    }

    public function test_daily_reports_apply_the_total_time_formula_for_admin_and_staff(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $staff = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();

        $startedAt = \Carbon\CarbonImmutable::parse('2026-11-09 10:00:00', 'Asia/Dhaka')->utc();
        $breakStart = \Carbon\CarbonImmutable::parse('2026-11-09 11:00:00', 'Asia/Dhaka')->utc();

        $session = WorkSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $staff->id,
            'started_at' => $startedAt,
            'ended_at' => $startedAt->addHours(4),
            'status' => 'stopped',
            'active_seconds' => 3600,
            'idle_seconds' => 600,
            'away_seconds' => 1200,
            'break_seconds' => 2100,
        ]);

        ActivityMinute::query()->create([
            'work_session_id' => $session->id,
            'user_id' => $staff->id,
            'minute_start' => $startedAt,
            'keystrokes' => 100,
            'clicks' => 20,
            'active_seconds' => 3600,
            'idle_seconds' => 600,
            'away_seconds' => 1200,
            'is_idle' => false,
        ]);

        BreakSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'work_session_id' => $session->id,
            'user_id' => $staff->id,
            'type' => 'asor',
            'started_at' => $breakStart,
            'ended_at' => $breakStart->addMinutes(20),
            'duration_seconds' => 1200,
            'completed' => true,
        ]);

        BreakSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'work_session_id' => $session->id,
            'user_id' => $staff->id,
            'type' => 'maghrib',
            'started_at' => $breakStart->addHours(1),
            'ended_at' => $breakStart->addHours(1)->addMinutes(15),
            'duration_seconds' => 900,
            'completed' => true,
        ]);

        $reports = app(ReportService::class);
        $this->assertSame(3600, $reports->daily($staff, '2026-11-09', 'active')['total_seconds']);
        $this->assertSame(4200, $reports->daily($staff, '2026-11-09', 'active_idle')['total_seconds']);
        $this->assertSame(5700, $reports->daily($staff, '2026-11-09', 'active_namaz')['total_seconds']);
        $this->assertSame(6300, $reports->daily($staff, '2026-11-09', 'active_idle_namaz')['total_seconds']);
        $this->assertSame(4800, $reports->daily($staff, '2026-11-09', 'active', true)['total_seconds']);
        $this->assertSame(7500, $reports->daily($staff, '2026-11-09', 'active_idle_namaz', true)['total_seconds']);

        $this->actingAs($admin)
            ->get('/admin/reports?date=2026-11-09&mode=active_idle_namaz&include_away=1')
            ->assertOk()
            ->assertSee('Daily time report')
            ->assertSee('Exact working time + idle time + namaz break time')
            ->assertSee('Generated total')
            ->assertSee('2h 05m');

        $this->assertSame('active_idle_namaz', OfficeSetting::current()->total_time_mode);
        $this->assertTrue((bool) OfficeSetting::current()->total_time_include_away);

        $this->actingAs($admin)
            ->get('/admin/reports?date=2026-11-09&user_id='.$staff->id)
            ->assertOk()
            ->assertSee('Total (Exact working time + idle time + namaz break time + outside office + door open)')
            ->assertSee('2h 05m');

        $csv = $this->actingAs($admin)
            ->get('/admin/reports/export?date=2026-11-09&mode=active_idle_namaz&include_away=1')
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('Total (', $csv);
        $this->assertStringContainsString('02:05:00', $csv);

        $this->actingAs($staff)
            ->get('/my-reports?date=2026-11-09&month=2026-11')
            ->assertOk()
            ->assertSee('Total working time')
            ->assertSee('Exact working time + idle time + namaz break time')
            ->assertSee('2h 05m');
    }

    public function test_admin_can_accept_away_time_in_monthly_totals_and_staff_sees_the_decision(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $staff = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();

        $startedAt = \Carbon\CarbonImmutable::parse('2026-11-09 10:00:00', 'Asia/Dhaka')->utc();
        $session = WorkSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $staff->id,
            'started_at' => $startedAt,
            'ended_at' => $startedAt->addHours(2),
            'status' => 'stopped',
            'active_seconds' => 1800,
            'idle_seconds' => 0,
            'away_seconds' => 2400,
            'break_seconds' => 0,
        ]);

        ActivityMinute::query()->create([
            'work_session_id' => $session->id,
            'user_id' => $staff->id,
            'minute_start' => $startedAt,
            'keystrokes' => 0,
            'clicks' => 0,
            'active_seconds' => 1800,
            'idle_seconds' => 0,
            'away_seconds' => 2400,
            'is_idle' => false,
        ]);

        $reports = app(ReportService::class);
        $excluded = $reports->monthly($staff, '2026-11', 'active', false);
        $included = $reports->monthly($staff, '2026-11', 'active', true);
        $this->assertSame(1800, $excluded['total_seconds']);
        $this->assertSame(4200, $included['total_seconds']);

        $this->actingAs($admin)
            ->get('/admin/reports/monthly?month=2026-11&mode=active&include_away=1')
            ->assertOk()
            ->assertSee('Outside office')
            ->assertSee('1h 10m');

        $this->assertTrue((bool) OfficeSetting::current()->total_time_include_away);

        $this->actingAs($staff)
            ->get('/my-reports?month=2026-11&date=2026-11-09')
            ->assertOk()
            ->assertSee('Outside office')
            ->assertSee('Accepted in the total')
            ->assertSee('1h 10m');

        $this->actingAs($admin)
            ->get('/admin/reports/monthly?month=2026-11&mode=active&include_away=0')
            ->assertOk();

        $this->assertFalse((bool) OfficeSetting::current()->total_time_include_away);
    }

    public function test_accepted_door_open_bonus_is_added_to_reports_and_admin_can_review(): void
    {
        $this->seed();
        $admin = User::query()->where('email', 'admin@officetracker.test')->firstOrFail();
        $staff = User::query()->where('email', 'staff@officetracker.test')->firstOrFail();
        $this->freezeAt('2026-11-09 10:00:00');

        $startedAt = \Carbon\CarbonImmutable::parse('2026-11-09 10:00:00', 'Asia/Dhaka')->utc();
        $session = WorkSession::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $staff->id,
            'started_at' => $startedAt,
            'ended_at' => $startedAt->addHours(1),
            'status' => 'stopped',
            'active_seconds' => 3600,
            'idle_seconds' => 0,
            'break_seconds' => 0,
        ]);

        ActivityMinute::query()->create([
            'work_session_id' => $session->id,
            'user_id' => $staff->id,
            'minute_start' => $startedAt,
            'keystrokes' => 10,
            'clicks' => 2,
            'active_seconds' => 3600,
            'idle_seconds' => 0,
            'is_idle' => false,
        ]);

        $opening = DoorOpening::query()->create([
            'user_id' => $staff->id,
            'work_session_id' => $session->id,
            'claimed_on' => '2026-11-09',
            'bonus_seconds' => 300,
            'status' => DoorOpening::STATUS_PENDING,
            'claimed_at' => $startedAt,
        ]);

        $reports = app(ReportService::class);
        $pending = $reports->monthly($staff, '2026-11', 'active');
        $this->assertSame(3600, $pending['total_seconds']);
        $this->assertSame(0, $pending['door_open_seconds']);
        $this->assertSame(300, $pending['door_open_pending_seconds']);
        $this->assertSame(1, $pending['door_open_pending']);

        $this->actingAs($admin)
            ->get('/admin/reports?date=2026-11-09')
            ->assertOk()
            ->assertSee('Door-open bonus')
            ->assertSee('Pending')
            ->assertSee('Accept');

        $this->actingAs($admin)
            ->post('/admin/reports/door-openings/'.$opening->id.'/accept')
            ->assertRedirect();

        $opening->refresh();
        $this->assertSame(DoorOpening::STATUS_ACCEPTED, $opening->status);
        $this->assertSame($admin->id, $opening->reviewed_by);
        $this->assertNotNull($opening->reviewed_at);

        $accepted = $reports->monthly($staff, '2026-11', 'active');
        $this->assertSame(300, $accepted['door_open_seconds']);
        $this->assertSame(0, $accepted['door_open_pending_seconds']);
        $this->assertSame(3900, $accepted['total_seconds']);
        $this->assertSame(3900, $accepted['days'][8]['total_seconds']);

        $this->actingAs($admin)
            ->get('/admin/reports/monthly?month=2026-11&mode=active')
            ->assertOk()
            ->assertSee('Door-open claims')
            ->assertSee('Accepted');

        $this->actingAs($staff)
            ->get('/my-reports?month=2026-11&date=2026-11-09')
            ->assertOk()
            ->assertSee('Door-open received')
            ->assertSee('5m');

        $this->actingAs($admin)
            ->post('/admin/reports/door-openings/'.$opening->id.'/reject')
            ->assertRedirect();

        $this->assertSame(DoorOpening::STATUS_REJECTED, $opening->fresh()->status);
        $rejected = $reports->monthly($staff, '2026-11', 'active');
        $this->assertSame(3600, $rejected['total_seconds']);
        $this->assertSame(300, $rejected['door_open_rejected_seconds']);
    }
}
