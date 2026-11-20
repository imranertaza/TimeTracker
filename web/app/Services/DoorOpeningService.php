<?php

namespace App\Services;

use App\Models\DoorOpening;
use App\Models\User;
use App\Support\WorkSchedule;
use Illuminate\Database\QueryException;

class DoorOpeningService
{
    public function bonusSeconds(): int
    {
        return max(1, (int) config('tracker.door_open_bonus_seconds', 300));
    }

    public function today(): ?DoorOpening
    {
        return DoorOpening::query()
            ->with('user')
            ->whereDate('claimed_on', WorkSchedule::now()->toDateString())
            ->first();
    }

    /**
     * Claim today's door-open bonus. The unique date column guarantees that
     * only the first staff member wins, even when two desktop apps race.
     *
     * @return array{opening: DoorOpening, created: bool}
     */
    public function claim(User $user): array
    {
        $today = WorkSchedule::now()->toDateString();
        $existing = DoorOpening::query()->with('user')->whereDate('claimed_on', $today)->first();

        if ($existing) {
            return ['opening' => $existing, 'created' => false];
        }

        $session = $user->workSessions()
            ->whereIn('status', ['running', 'paused'])
            ->latest('started_at')
            ->first();

        try {
            $opening = DoorOpening::query()->create([
                'user_id' => $user->id,
                'work_session_id' => $session?->id,
                'claimed_on' => $today,
                'bonus_seconds' => $this->bonusSeconds(),
                'status' => DoorOpening::STATUS_PENDING,
                'claimed_at' => WorkSchedule::now()->utc(),
            ]);
            $created = true;
        } catch (QueryException) {
            $opening = DoorOpening::query()
                ->with('user')
                ->whereDate('claimed_on', $today)
                ->firstOrFail();
            $created = false;
        }

        return ['opening' => $opening->loadMissing('user'), 'created' => $created];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function todayPayload(?User $viewer = null): ?array
    {
        $opening = $this->today();

        return $opening ? $this->payload($opening, $viewer) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(DoorOpening $opening, ?User $viewer = null): array
    {
        return [
            'id' => $opening->id,
            'date' => $opening->claimed_on?->format('Y-m-d'),
            'bonus_seconds' => (int) $opening->bonus_seconds,
            'status' => $opening->status,
            'claimed_at' => $opening->claimed_at?->toIso8601String(),
            'reviewed_at' => $opening->reviewed_at?->toIso8601String(),
            'is_mine' => $viewer !== null && $opening->user_id === $viewer->id,
            'user' => [
                'id' => $opening->user_id,
                'name' => $opening->user?->name,
            ],
        ];
    }
}
