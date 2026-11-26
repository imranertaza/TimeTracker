<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DoorOpening;
use App\Models\OfficeSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\ReportService;
use App\Support\WorkSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports)
    {
    }

    public function index(Request $request): View
    {
        $data = $this->reportData($request);

        return view('admin.reports.index', $data);
    }

    public function monthly(Request $request): View
    {
        $data = $this->monthlyData($request);

        return view('admin.reports.monthly', $data);
    }

    public function acceptDoorOpening(Request $request, DoorOpening $doorOpening): RedirectResponse
    {
        return $this->reviewDoorOpening($request, $doorOpening, DoorOpening::STATUS_ACCEPTED);
    }

    public function rejectDoorOpening(Request $request, DoorOpening $doorOpening): RedirectResponse
    {
        return $this->reviewDoorOpening($request, $doorOpening, DoorOpening::STATUS_REJECTED);
    }

    public function export(Request $request): StreamedResponse
    {
        $data = $this->reportData($request);
        $rows = $data['selectedUser']
            ? collect([$data['summary']])
            : $data['team'];

        $formula = $this->formulaLabel($data['mode'], $data['includeAway']);
        $filename = 'time-report-'.$data['date']->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows, $formula): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Staff', 'Email', 'Date', 'Exact working', 'Idle', 'Outside office', 'Tracked', 'Asor Namaz', 'Johor Namaz',
                'Maghrib Namaz', 'Total Namaz', 'Toilet Break', 'Door-open claimed', 'Door-open status', 'Door-open accepted',
                'Manual approved', 'Manual pending', 'Total ('.$formula.')', 'Keystrokes', 'Clicks', 'Screenshots', 'Status',
            ]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['user']->name,
                    $row['user']->email,
                    $row['date']->format('Y-m-d'),
                    $this->hms($row['active_seconds']),
                    $this->hms($row['idle_seconds']),
                    $this->hms($row['away_seconds']),
                    $this->hms($row['tracked_seconds']),
                    $this->hms($row['namaz']['asor']),
                    $this->hms($row['namaz']['johor']),
                    $this->hms($row['namaz']['maghrib']),
                    $this->hms($row['namaz']['total']),
                    $this->hms($row['toilet_seconds']),
                    $this->hms($row['door_open_claimed_seconds']),
                    $row['door_open_status'],
                    $this->hms($row['door_open_seconds']),
                    $this->hms($row['manual_seconds']),
                    $this->hms($row['manual_pending_seconds']),
                    $this->hms($row['total_seconds']),
                    $row['keystrokes'],
                    $row['clicks'],
                    $row['screenshots'],
                    $row['status'],
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportMonthly(Request $request): StreamedResponse
    {
        $data = $this->monthlyData($request);
        $rows = $data['selectedUser']
            ? collect([$data['summary']])
            : $data['team'];
        $formula = $this->formulaLabel($data['mode'], $data['includeAway']);

        $filename = 'monthly-time-report-'.$data['month']->format('Y-m').'.csv';

        return response()->streamDownload(function () use ($rows, $formula): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Staff', 'Email', 'Month', 'Exact working', 'Idle', 'Outside office', 'Asor Namaz', 'Johor Namaz',
                'Maghrib Namaz', 'Total Namaz', 'Toilet Break', 'Door-open accepted', 'Door-open pending',
                'Manual approved', 'Manual pending', 'Total ('.$formula.')', 'Keystrokes', 'Clicks', 'Screenshots',
            ]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['user']->name,
                    $row['user']->email,
                    $row['month']->format('Y-m'),
                    $this->hms($row['active_seconds']),
                    $this->hms($row['idle_seconds']),
                    $this->hms($row['away_seconds']),
                    $this->hms($row['namaz']['asor']),
                    $this->hms($row['namaz']['johor']),
                    $this->hms($row['namaz']['maghrib']),
                    $this->hms($row['namaz']['total']),
                    $this->hms($row['toilet_seconds']),
                    $this->hms($row['door_open_seconds']),
                    $this->hms($row['door_open_pending_seconds']),
                    $this->hms($row['manual_seconds']),
                    $this->hms($row['manual_pending_seconds']),
                    $this->hms($row['total_seconds']),
                    $row['keystrokes'],
                    $row['clicks'],
                    $row['screenshots'],
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array<string, mixed>
     */
    private function reportData(Request $request): array
    {
        [$mode, $includeAway] = $this->totalSettings($request);

        $date = $request->query('date')
            ? WorkSchedule::local($request->query('date'))->startOfDay()
            : WorkSchedule::now()->startOfDay();
        $userId = $request->integer('user_id');
        $staff = User::query()->whereIn('role', Role::trackedSlugs())->orderBy('name')->get();
        $selectedUser = $userId ? $staff->firstWhere('id', $userId) : null;
        $team = $selectedUser
            ? collect([$this->reports->daily($selectedUser, $date, $mode, $includeAway)])
            : $this->reports->teamDaily($date, true, $mode, $includeAway);

        return [
            'date' => $date,
            'mode' => $mode,
            'modes' => $this->reports->totalModes(),
            'includeAway' => $includeAway,
            'staff' => $staff,
            'selectedUser' => $selectedUser,
            'team' => $team,
            'summary' => $selectedUser ? $team->first() : null,
            'totals' => $this->reports->teamTotals($team),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function monthlyData(Request $request): array
    {
        [$mode, $includeAway] = $this->totalSettings($request);

        $month = $this->reports->localMonth($request->query('month'));
        $userId = $request->integer('user_id');
        $staff = User::query()->whereIn('role', Role::trackedSlugs())->orderBy('name')->get();
        $selectedUser = $userId ? $staff->firstWhere('id', $userId) : null;
        $team = $selectedUser
            ? collect([$this->reports->monthly($selectedUser, $month, $mode, $includeAway)])
            : $this->reports->teamMonthly($month, $mode, $includeAway);

        $doorOpenings = DoorOpening::query()
            ->with(['user', 'reviewer'])
            ->whereDate('claimed_on', '>=', $month->toDateString())
            ->whereDate('claimed_on', '<', $month->addMonth()->toDateString())
            ->when($selectedUser, fn ($query) => $query->where('user_id', $selectedUser->id))
            ->orderBy('claimed_on')
            ->get();

        return [
            'month' => $month,
            'mode' => $mode,
            'modes' => $this->reports->totalModes(),
            'includeAway' => $includeAway,
            'staff' => $staff,
            'selectedUser' => $selectedUser,
            'team' => $team,
            'summary' => $selectedUser ? $team->first() : null,
            'doorOpenings' => $doorOpenings,
            'totals' => $this->reports->teamMonthlyTotals($team),
        ];
    }

    /**
     * Resolve the shared total-time formula for both daily and monthly reports.
     * The admin's choice is saved to office settings so staff reports follow it.
     *
     * @return array{0: string, 1: bool}
     */
    private function totalSettings(Request $request): array
    {
        $setting = OfficeSetting::current();
        $requestedMode = $request->query('mode');
        $mode = $this->reports->normaliseMode(
            $requestedMode !== null ? (string) $requestedMode : $setting->total_time_mode
        );

        if ($requestedMode !== null && $setting->total_time_mode !== $mode) {
            $setting->total_time_mode = $mode;
            $setting->save();
        }

        $requestedIncludeAway = $request->query('include_away');
        $includeAway = $requestedIncludeAway !== null
            ? $request->boolean('include_away')
            : (bool) $setting->total_time_include_away;

        if ($requestedIncludeAway !== null && (bool) $setting->total_time_include_away !== $includeAway) {
            $setting->total_time_include_away = $includeAway;
            $setting->save();
        }

        return [$mode, $includeAway];
    }

    private function formulaLabel(string $mode, bool $includeAway): string
    {
        $formula = $this->reports->totalModes()[$mode] ?? $mode;

        if ($includeAway) {
            $formula .= ' + outside office time';
        }

        return $formula.' + accepted door-open time';
    }

    private function reviewDoorOpening(Request $request, DoorOpening $doorOpening, string $status): RedirectResponse
    {
        $doorOpening->forceFill([
            'status' => $status,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ])->save();

        return back()->with(
            'success',
            "Door-open claim for {$doorOpening->user->name} on {$doorOpening->claimed_on->format('d M Y')} was {$status}."
        );
    }

    private function hms(int $seconds): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
