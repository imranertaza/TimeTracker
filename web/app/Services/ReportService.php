<?php

namespace App\Services;

use App\Models\DoorOpening;
use App\Models\ManualTime;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkSession;
use App\Support\WorkSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class ReportService
{
    public const TOTAL_MODES = [
        'active' => 'Exact working time only',
        'active_idle' => 'Exact working time + idle time',
        'active_namaz' => 'Exact working time + namaz break time',
        'active_idle_namaz' => 'Exact working time + idle time + namaz break time',
    ];

    /**
     * @return array<string, string>
     */
    public static function totalModes(): array
    {
        return self::TOTAL_MODES;
    }

    public static function normaliseMode(?string $mode): string
    {
        $mode = (string) $mode;

        return array_key_exists($mode, self::TOTAL_MODES) ? $mode : 'active';
    }

    public static function combinedTotal(
        int $activeSeconds,
        int $idleSeconds,
        int $namazSeconds,
        ?string $mode = 'active',
        int $awaySeconds = 0,
        bool $includeAway = false,
        int $doorOpenSeconds = 0,
        int $manualSeconds = 0,
    ): int {
        $mode = self::normaliseMode($mode);
        $total = $activeSeconds;

        if (str_contains($mode, 'idle')) {
            $total += $idleSeconds;
        }

        if (str_contains($mode, 'namaz')) {
            $total += $namazSeconds;
        }

        if ($includeAway) {
            $total += $awaySeconds;
        }

        // Accepted door-open time is always part of the generated total.
        $total += $doorOpenSeconds;

        // Only approved manual time is ever added to the generated total.
        $total += $manualSeconds;

        return $total;
    }

    /**
     * @return array<string, mixed>
     */
    public function daily(
        User $user,
        CarbonInterface|string|null $date = null,
        ?string $mode = 'active',
        bool $includeAway = false,
    ): array {
        $mode = self::normaliseMode($mode);
        $localDate = $this->localDate($date);
        [$startUtc, $endUtc] = $this->dayBounds($localDate);

        $sessions = $user->workSessions()
            ->withCount(['screenshots', 'breaks'])
            ->where('started_at', '>=', $startUtc)
            ->where('started_at', '<', $endUtc)
            ->orderBy('started_at')
            ->get();

        $sessionIds = $sessions->pluck('id');

        $activity = $user->activityMinutes()
            ->whereIn('work_session_id', $sessionIds)
            ->get();

        $breaks = $user->breakSessions()
            ->whereIn('work_session_id', $sessionIds)
            ->get();

        $doorOpening = $user->doorOpenings()
            ->with('reviewer')
            ->whereDate('claimed_on', $localDate->toDateString())
            ->first();

        $manualTimes = $user->manualTimes()
            ->with('reviewer')
            ->whereDate('work_date', $localDate->toDateString())
            ->orderBy('start_time')
            ->get();

        $activeSeconds = (int) $activity->sum('active_seconds');
        $idleSeconds = (int) $activity->sum('idle_seconds');
        $awaySeconds = (int) $activity->sum('away_seconds');
        $breakSeconds = (int) $breaks->sum('duration_seconds');

        $manualApproved = (int) $manualTimes
            ->where('status', ManualTime::STATUS_APPROVED)
            ->sum('duration_seconds');
        $manualPending = (int) $manualTimes
            ->where('status', ManualTime::STATUS_PENDING)
            ->sum('duration_seconds');
        $manualRejected = (int) $manualTimes
            ->where('status', ManualTime::STATUS_REJECTED)
            ->sum('duration_seconds');

        $namaz = [
            'asor' => (int) $breaks->where('type', 'asor')->sum('duration_seconds'),
            'johor' => (int) $breaks->where('type', 'johor')->sum('duration_seconds'),
            'maghrib' => (int) $breaks->where('type', 'maghrib')->sum('duration_seconds'),
        ];
        $namaz['total'] = $namaz['asor'] + $namaz['johor'] + $namaz['maghrib'];
        $toiletSeconds = (int) $breaks->where('type', 'toilet')->sum('duration_seconds');

        $running = $sessions->first(fn (WorkSession $session) => $session->is_running);
        $doorOpenSeconds = $doorOpening && $doorOpening->isAccepted() ? (int) $doorOpening->bonus_seconds : 0;

        return [
            'user' => $user,
            'date' => $localDate,
            'sessions' => $sessions,
            'activity' => $activity,
            'breaks' => $breaks,
            'screenshots' => $sessions->sum('screenshots_count'),
            'active_seconds' => $activeSeconds,
            'idle_seconds' => $idleSeconds,
            'away_seconds' => $awaySeconds,
            'tracked_seconds' => $activeSeconds + $idleSeconds + $awaySeconds,
            'break_seconds' => $breakSeconds,
            'keystrokes' => (int) $activity->sum('keystrokes'),
            'clicks' => (int) $activity->sum('clicks'),
            'namaz' => $namaz,
            'toilet_seconds' => $toiletSeconds,
            'status' => $running ? $running->status : ($sessions->isEmpty() ? 'not_started' : 'stopped'),
            'away' => (bool) ($running?->away),
            'door_opening' => $doorOpening,
            'door_open_claimed_seconds' => $doorOpening ? (int) $doorOpening->bonus_seconds : 0,
            'door_open_seconds' => $doorOpenSeconds,
            'door_open_status' => $doorOpening?->status ?? 'none',
            'manual_times' => $manualTimes,
            'manual_seconds' => $manualApproved,
            'manual_pending_seconds' => $manualPending,
            'manual_rejected_seconds' => $manualRejected,
            'manual_pending' => $manualTimes->where('status', ManualTime::STATUS_PENDING)->count(),
            'total_seconds' => self::combinedTotal(
                $activeSeconds,
                $idleSeconds,
                $namaz['total'],
                $mode,
                $awaySeconds,
                $includeAway,
                $doorOpenSeconds,
                $manualApproved,
            ),
            'mode' => $mode,
            'include_away' => $includeAway,
            'last_seen_at' => $user->last_seen_at,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function teamDaily(
        CarbonInterface|string|null $date = null,
        bool $includeInactive = false,
        ?string $mode = 'active',
        bool $includeAway = false,
    ): Collection {
        $date = $this->localDate($date);

        return User::query()
            ->whereIn('role', Role::trackedSlugs())
            ->when(! $includeInactive, fn ($query) => $query->where('is_active', true))
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => $this->daily($user, $date, $mode, $includeAway));
    }

    /**
     * @return array<string, int>
     */
    public function teamTotals(Collection $team): array
    {
        return [
            'staff' => $team->count(),
            'active_seconds' => (int) $team->sum('active_seconds'),
            'idle_seconds' => (int) $team->sum('idle_seconds'),
            'away_seconds' => (int) $team->sum('away_seconds'),
            'tracked_seconds' => (int) $team->sum('tracked_seconds'),
            'break_seconds' => (int) $team->sum('break_seconds'),
            'namaz_seconds' => (int) $team->sum(fn (array $row) => $row['namaz']['total']),
            'toilet_seconds' => (int) $team->sum('toilet_seconds'),
            'door_open_seconds' => (int) $team->sum('door_open_seconds'),
            'door_open_pending' => $team->filter(fn (array $row) => $row['door_open_status'] === DoorOpening::STATUS_PENDING)->count(),
            'manual_seconds' => (int) $team->sum('manual_seconds'),
            'manual_pending_seconds' => (int) $team->sum('manual_pending_seconds'),
            'manual_pending' => (int) $team->sum('manual_pending'),
            'total_seconds' => (int) $team->sum('total_seconds'),
            'keystrokes' => (int) $team->sum('keystrokes'),
            'clicks' => (int) $team->sum('clicks'),
            'screenshots' => (int) $team->sum('screenshots'),
            'online' => (int) $team->filter(function (array $row) {
                return in_array($row['status'], ['running', 'paused'], true)
                    && $row['last_seen_at']
                    && $row['last_seen_at']->greaterThan(now()->subMinutes(3));
            })->count(),
        ];
    }

    /**
     * Monthly totals and a per-day breakdown for one staff member.
     *
     * @return array<string, mixed>
     */
    public function monthly(
        User $user,
        CarbonInterface|string|null $month = null,
        ?string $mode = 'active',
        bool $includeAway = false,
    ): array {
        $mode = self::normaliseMode($mode);
        $monthStart = $this->localMonth($month);
        $nextMonth = $monthStart->addMonth();
        [$startUtc, $endUtc] = [$monthStart->utc(), $nextMonth->utc()];

        $sessions = $user->workSessions()
            ->withCount(['screenshots', 'breaks'])
            ->where('started_at', '>=', $startUtc)
            ->where('started_at', '<', $endUtc)
            ->orderBy('started_at')
            ->get();

        $sessionIds = $sessions->pluck('id');
        $activity = $user->activityMinutes()
            ->whereIn('work_session_id', $sessionIds)
            ->get();
        $breaks = $user->breakSessions()
            ->whereIn('work_session_id', $sessionIds)
            ->get();

        $doorOpenings = $user->doorOpenings()
            ->with('reviewer')
            ->whereDate('claimed_on', '>=', $monthStart->toDateString())
            ->whereDate('claimed_on', '<', $nextMonth->toDateString())
            ->orderBy('claimed_on')
            ->get();
        $doorByDate = $doorOpenings->keyBy(
            fn (DoorOpening $opening) => $opening->claimed_on->format('Y-m-d')
        );

        $manualTimes = $user->manualTimes()
            ->with('reviewer')
            ->whereDate('work_date', '>=', $monthStart->toDateString())
            ->whereDate('work_date', '<', $nextMonth->toDateString())
            ->orderBy('work_date')
            ->orderBy('start_time')
            ->get();

        $days = [];
        for ($day = $monthStart; $day->lessThan($nextMonth); $day = $day->addDay()) {
            $days[$day->format('Y-m-d')] = [
                'date' => $day,
                'active_seconds' => 0,
                'idle_seconds' => 0,
                'away_seconds' => 0,
                'namaz_seconds' => 0,
                'toilet_seconds' => 0,
                'door_open_seconds' => 0,
                'door_open_claimed_seconds' => 0,
                'door_open_status' => 'none',
                'manual_seconds' => 0,
                'manual_pending_seconds' => 0,
                'manual_rejected_seconds' => 0,
                'total_seconds' => 0,
            ];
        }

        foreach ($activity as $row) {
            $key = WorkSchedule::local($row->minute_start)->format('Y-m-d');
            if (! isset($days[$key])) {
                continue;
            }
            $days[$key]['active_seconds'] += (int) $row->active_seconds;
            $days[$key]['idle_seconds'] += (int) $row->idle_seconds;
            $days[$key]['away_seconds'] += (int) $row->away_seconds;
        }

        foreach ($breaks as $row) {
            $key = WorkSchedule::local($row->started_at)->format('Y-m-d');
            if (! isset($days[$key])) {
                continue;
            }

            if ($row->type === 'toilet') {
                $days[$key]['toilet_seconds'] += (int) $row->duration_seconds;
            } else {
                $days[$key]['namaz_seconds'] += (int) $row->duration_seconds;
            }
        }

        foreach ($doorByDate as $key => $opening) {
            if (! isset($days[$key])) {
                continue;
            }

            $days[$key]['door_open_claimed_seconds'] = (int) $opening->bonus_seconds;
            $days[$key]['door_open_status'] = $opening->status;

            if ($opening->isAccepted()) {
                $days[$key]['door_open_seconds'] = (int) $opening->bonus_seconds;
            }
        }

        foreach ($manualTimes as $manualTime) {
            $key = $manualTime->work_date->format('Y-m-d');

            if (! isset($days[$key])) {
                continue;
            }

            if ($manualTime->isApproved()) {
                $days[$key]['manual_seconds'] += (int) $manualTime->duration_seconds;
            } elseif ($manualTime->isPending()) {
                $days[$key]['manual_pending_seconds'] += (int) $manualTime->duration_seconds;
            } else {
                $days[$key]['manual_rejected_seconds'] += (int) $manualTime->duration_seconds;
            }
        }

        foreach ($days as $key => $day) {
            $days[$key]['total_seconds'] = self::combinedTotal(
                $day['active_seconds'],
                $day['idle_seconds'],
                $day['namaz_seconds'],
                $mode,
                $day['away_seconds'],
                $includeAway,
                $day['door_open_seconds'],
                $day['manual_seconds'],
            );
        }

        $activeSeconds = (int) $activity->sum('active_seconds');
        $idleSeconds = (int) $activity->sum('idle_seconds');
        $awaySeconds = (int) $activity->sum('away_seconds');
        $breakSeconds = (int) $breaks->sum('duration_seconds');
        $namaz = [
            'asor' => (int) $breaks->where('type', 'asor')->sum('duration_seconds'),
            'johor' => (int) $breaks->where('type', 'johor')->sum('duration_seconds'),
            'maghrib' => (int) $breaks->where('type', 'maghrib')->sum('duration_seconds'),
        ];
        $namaz['total'] = $namaz['asor'] + $namaz['johor'] + $namaz['maghrib'];
        $toiletSeconds = (int) $breaks->where('type', 'toilet')->sum('duration_seconds');
        $doorOpenSeconds = (int) $doorOpenings->where('status', DoorOpening::STATUS_ACCEPTED)->sum('bonus_seconds');
        $doorOpenPendingSeconds = (int) $doorOpenings->where('status', DoorOpening::STATUS_PENDING)->sum('bonus_seconds');
        $doorOpenRejectedSeconds = (int) $doorOpenings->where('status', DoorOpening::STATUS_REJECTED)->sum('bonus_seconds');

        $manualApproved = (int) $manualTimes
            ->where('status', ManualTime::STATUS_APPROVED)
            ->sum('duration_seconds');
        $manualPending = (int) $manualTimes
            ->where('status', ManualTime::STATUS_PENDING)
            ->sum('duration_seconds');
        $manualRejected = (int) $manualTimes
            ->where('status', ManualTime::STATUS_REJECTED)
            ->sum('duration_seconds');

        return [
            'user' => $user,
            'month' => $monthStart,
            'days' => array_values($days),
            'sessions' => $sessions,
            'screenshots' => $sessions->sum('screenshots_count'),
            'active_seconds' => $activeSeconds,
            'idle_seconds' => $idleSeconds,
            'away_seconds' => $awaySeconds,
            'break_seconds' => $breakSeconds,
            'keystrokes' => (int) $activity->sum('keystrokes'),
            'clicks' => (int) $activity->sum('clicks'),
            'namaz' => $namaz,
            'toilet_seconds' => $toiletSeconds,
            'door_openings' => $doorOpenings,
            'door_open_seconds' => $doorOpenSeconds,
            'door_open_pending_seconds' => $doorOpenPendingSeconds,
            'door_open_rejected_seconds' => $doorOpenRejectedSeconds,
            'door_open_pending' => $doorOpenings->where('status', DoorOpening::STATUS_PENDING)->count(),
            'manual_times' => $manualTimes,
            'manual_seconds' => $manualApproved,
            'manual_pending_seconds' => $manualPending,
            'manual_rejected_seconds' => $manualRejected,
            'manual_pending' => $manualTimes->where('status', ManualTime::STATUS_PENDING)->count(),
            'total_seconds' => self::combinedTotal(
                $activeSeconds,
                $idleSeconds,
                $namaz['total'],
                $mode,
                $awaySeconds,
                $includeAway,
                $doorOpenSeconds,
                $manualApproved,
            ),
            'mode' => $mode,
            'include_away' => $includeAway,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function teamMonthly(
        CarbonInterface|string|null $month = null,
        ?string $mode = 'active',
        bool $includeAway = false,
    ): Collection {
        $month = $this->localMonth($month);

        return User::query()
            ->whereIn('role', Role::trackedSlugs())
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => $this->monthly($user, $month, $mode, $includeAway));
    }

    /**
     * @return array<string, int>
     */
    public function teamMonthlyTotals(Collection $team): array
    {
        return [
            'staff' => $team->count(),
            'active_seconds' => (int) $team->sum('active_seconds'),
            'idle_seconds' => (int) $team->sum('idle_seconds'),
            'away_seconds' => (int) $team->sum('away_seconds'),
            'break_seconds' => (int) $team->sum('break_seconds'),
            'namaz_seconds' => (int) $team->sum(fn (array $row) => $row['namaz']['total']),
            'toilet_seconds' => (int) $team->sum('toilet_seconds'),
            'door_open_seconds' => (int) $team->sum('door_open_seconds'),
            'door_open_pending_seconds' => (int) $team->sum('door_open_pending_seconds'),
            'door_open_pending' => (int) $team->sum('door_open_pending'),
            'manual_seconds' => (int) $team->sum('manual_seconds'),
            'manual_pending_seconds' => (int) $team->sum('manual_pending_seconds'),
            'manual_pending' => (int) $team->sum('manual_pending'),
            'total_seconds' => (int) $team->sum('total_seconds'),
            'keystrokes' => (int) $team->sum('keystrokes'),
            'clicks' => (int) $team->sum('clicks'),
            'screenshots' => (int) $team->sum('screenshots'),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function weekly(User $user, int $days = 7): array
    {
        $today = WorkSchedule::now()->startOfDay();
        $rows = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $today->subDays($i);
            $summary = $this->daily($user, $day);
            $rows[] = [
                'date' => $day,
                'label' => $day->format('D'),
                'active_seconds' => $summary['active_seconds'],
                'idle_seconds' => $summary['idle_seconds'],
                'away_seconds' => $summary['away_seconds'],
                'namaz_seconds' => $summary['namaz']['total'],
                'toilet_seconds' => $summary['toilet_seconds'],
                'door_open_seconds' => $summary['door_open_seconds'],
                'manual_seconds' => $summary['manual_seconds'],
            ];
        }

        return $rows;
    }

    public function localMonth(CarbonInterface|string|null $month = null): CarbonImmutable
    {
        if ($month instanceof CarbonInterface) {
            return CarbonImmutable::instance($month)->timezone(WorkSchedule::timezone())->startOfMonth();
        }

        if (is_string($month) && $month !== '') {
            if (preg_match('/^\d{4}-\d{2}$/', $month)) {
                return CarbonImmutable::parse($month.'-01', WorkSchedule::timezone())->startOfMonth();
            }

            return CarbonImmutable::parse($month, WorkSchedule::timezone())->startOfMonth();
        }

        return WorkSchedule::now()->startOfMonth();
    }

    private function localDate(CarbonInterface|string|null $date): CarbonImmutable
    {
        if ($date instanceof CarbonInterface) {
            return CarbonImmutable::instance($date)->timezone(WorkSchedule::timezone())->startOfDay();
        }

        if (is_string($date) && $date !== '') {
            return CarbonImmutable::parse($date, WorkSchedule::timezone())->startOfDay();

        }

        return WorkSchedule::now()->startOfDay();
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function dayBounds(CarbonImmutable $localDate): array
    {
        return [
            $localDate->startOfDay()->utc(),
            $localDate->addDay()->startOfDay()->utc(),
        ];
    }
}
