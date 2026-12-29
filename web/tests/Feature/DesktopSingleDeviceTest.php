<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DesktopSingleDeviceTest extends TestCase
{
    use RefreshDatabase;

    private function freezeAt(string $localTime): void
    {
        \Carbon\CarbonImmutable::setTestNow(
            \Carbon\CarbonImmutable::parse($localTime, 'Asia/Dhaka')
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function loginFrom(string $deviceId, string $deviceName): array
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
            'device_id' => $deviceId,
            'device_name' => $deviceName,
        ])->json();
    }

    private function authed(string $token, ?string $deviceId = null)
    {
        $this->flushHeaders()->withToken($token);
        if ($deviceId !== null) {
            $this->withHeader('X-Device-Id', $deviceId);
        }

        return $this;
    }

    public function test_second_device_cannot_login_while_first_device_is_online(): void
    {
        $this->seed();
        $this->freezeAt('2026-11-09 10:00:00');

        $first = $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
            'device_id' => 'pc-one',
            'device_name' => 'Office PC One',
        ])->assertOk()->json();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'staff@officetracker.test',
            'password' => 'Staff@12345',
            'device_id' => 'pc-two',
            'device_name' => 'Office PC Two',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'device_conflict');

        $this->authed($first['token'], 'pc-one')
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_token_only_works_from_its_bound_device(): void
    {
        $this->seed();
        $this->freezeAt('2026-11-09 10:00:00');

        $token = $this->loginFrom('pc-one', 'Office PC One')['token'];

        $this->authed($token, 'pc-two')
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('code', 'device_replaced');

        $this->authed($token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('code', 'device_replaced');

        $this->authed($token, 'pc-one')
            ->postJson('/api/v1/sessions/start', [
                'uuid' => (string) Str::uuid(),
                'started_at' => now()->utc()->toIso8601String(),
                'device_name' => 'Office PC One',
            ])
            ->assertCreated();
    }

    public function test_same_device_can_login_again_and_old_token_is_replaced(): void
    {
        $this->seed();
        $this->freezeAt('2026-11-09 10:00:00');

        $firstToken = $this->loginFrom('pc-one', 'Office PC One')['token'];
        $secondToken = $this->loginFrom('pc-one', 'Office PC One')['token'];

        $this->assertNotSame($firstToken, $secondToken);

        $this->authed($firstToken, 'pc-one')
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        $this->authed($secondToken, 'pc-one')
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_logout_releases_the_device_for_another_pc(): void
    {
        $this->seed();
        $this->freezeAt('2026-11-09 10:00:00');

        $firstToken = $this->loginFrom('pc-one', 'Office PC One')['token'];

        $this->authed($firstToken, 'pc-one')
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $secondToken = $this->loginFrom('pc-two', 'Office PC Two')['token'];

        $this->authed($secondToken, 'pc-two')
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_offline_old_device_is_replaced_and_cannot_track_anymore(): void
    {
        $this->seed();
        $this->freezeAt('2026-11-09 10:00:00');

        $oldToken = $this->loginFrom('pc-one', 'Office PC One')['token'];

        // Old PC has been closed for more than the active device window.
        $this->freezeAt('2026-11-09 10:03:00');

        $newToken = $this->loginFrom('pc-two', 'Office PC Two')['token'];

        $this->authed($oldToken, 'pc-one')
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        $this->authed($oldToken, 'pc-one')
            ->postJson('/api/v1/sessions/start', [
                'uuid' => (string) Str::uuid(),
                'started_at' => now()->utc()->toIso8601String(),
                'device_name' => 'Office PC One',
            ])
            ->assertStatus(401);

        $this->authed($newToken, 'pc-two')
            ->postJson('/api/v1/sessions/start', [
                'uuid' => (string) Str::uuid(),
                'started_at' => now()->utc()->toIso8601String(),
                'device_name' => 'Office PC Two',
            ])
            ->assertCreated();
    }
}
