<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\DoorOpeningService;
use App\Support\WorkSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /**
     * How long a desktop device is treated as "currently online" for the
     * one-device-per-account lock. The desktop app polls settings every couple
     * of seconds, and the API middleware refreshes last_seen_at at least once
     * a minute, so a running tracker is always well inside this window.
     */
    private const DESKTOP_DEVICE_ACTIVE_SECONDS = 120;

    public function __construct(private readonly DoorOpeningService $doorOpenings)
    {
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'device_id' => ['nullable', 'string', 'max:120'],
        ]);

        $key = 'desktop-login:'.Str::lower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 8)) {
            return response()->json([
                'message' => 'Too many login attempts. Please wait a minute and try again.',
            ], 429);
        }
        RateLimiter::hit($key, 60);

        $user = User::query()->where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'The email or password is incorrect.'], 422);
        }

        if (! $user->is_active) {
            return response()->json(['message' => 'This staff account is inactive. Contact your administrator.'], 403);
        }

        RateLimiter::clear($key);

        $deviceId = trim((string) ($data['device_id'] ?? ''));
        $deviceName = trim((string) ($data['device_name'] ?? ''));
        $currentId = trim((string) ($user->api_device_id ?? ''));
        $currentName = trim((string) ($user->api_device_name ?? ''));

        $boundId = $deviceId !== '' ? $deviceId : null;
        $boundName = $deviceName !== '' ? $deviceName : null;

        if ($user->api_token_hash) {
            $sameDevice = false;
            if ($currentId !== '' && $deviceId !== '') {
                $sameDevice = hash_equals($currentId, $deviceId);
            } elseif ($currentName !== '' && $deviceName !== '') {
                $sameDevice = strcasecmp($currentName, $deviceName) === 0;
            }

            if ($sameDevice) {
                // Same PC signing in again: keep its identity even if an older
                // desktop build did not send device_id.
                $boundId = $deviceId !== '' ? $deviceId : ($currentId !== '' ? $currentId : null);
                $boundName = $deviceName !== '' ? $deviceName : ($currentName !== '' ? $currentName : null);
            } else {
                $lastSeen = $user->last_seen_at;
                $deviceIsOnline = $lastSeen
                    && $lastSeen->greaterThan(now()->subSeconds(self::DESKTOP_DEVICE_ACTIVE_SECONDS));

                if ($deviceIsOnline) {
                    $label = $currentName !== '' ? $currentName : ($currentId !== '' ? $currentId : 'another device');

                    return response()->json([
                        'message' => "This account is already signed in on another device ({$label}). Please sign out from that device before signing in here.",
                        'code' => 'device_conflict',
                    ], 409);
                }

                // The previous device has not contacted the server for a while
                // (closed/crashed PC), so allow this login to take over. Its
                // old token is revoked below and the desktop app will sign out
                // and stop tracking as soon as it reaches the server.
            }
        }

        $token = $user->issueApiToken($boundId, $boundName);
        $user->forceFill([
            'last_seen_at' => now(),
            'timezone' => config('tracker.timezone', 'Asia/Dhaka'),
        ])->save();

        return response()->json([
            'message' => 'Login successful.',
            'token' => $token,
            'user' => $this->userPayload($user),
            'server_time' => WorkSchedule::now()->toIso8601String(),
            'schedule' => WorkSchedule::apiPayload($user),
            'door_opening' => $this->doorOpenings->todayPayload($user),
            'door_opening_bonus_seconds' => $this->doorOpenings->bonusSeconds(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => $this->userPayload($user),
            'server_time' => WorkSchedule::now()->toIso8601String(),
            'schedule' => WorkSchedule::apiPayload($user),
            'door_opening' => $this->doorOpenings->todayPayload($user),
            'door_opening_bonus_seconds' => $this->doorOpenings->bonusSeconds(),
            'current_session' => $user->workSessions()
                ->whereIn('status', ['running', 'paused'])
                ->latest('started_at')
                ->first(),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->revokeApiToken();

        return response()->json(['message' => 'Logged out.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'timezone' => $user->timezone ?: config('tracker.timezone', 'Asia/Dhaka'),
        ];
    }
}
