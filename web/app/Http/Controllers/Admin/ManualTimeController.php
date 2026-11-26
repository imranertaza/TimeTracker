<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ManualTime;
use App\Models\Role;
use App\Models\User;
use App\Services\ManualTimeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ManualTimeController extends Controller
{
    public function __construct(private readonly ManualTimeService $manualTimes)
    {
    }

    public function index(Request $request): View
    {
        abort_unless($request->user()->hasPermission('manual_time.view_all'), 403);

        $staff = $this->trackedStaff();
        $status = (string) $request->query('status');
        $date = (string) $request->query('date');
        $userId = $request->integer('user_id');

        $entries = ManualTime::query()
            ->with(['user', 'creator', 'reviewer'])
            ->when($date !== '', fn ($query) => $query->whereDate('work_date', $date))
            ->when($userId > 0, fn ($query) => $query->where('user_id', $userId))
            ->when(in_array($status, [
                ManualTime::STATUS_PENDING,
                ManualTime::STATUS_APPROVED,
                ManualTime::STATUS_REJECTED,
            ], true), fn ($query) => $query->where('status', $status))
            ->orderByDesc('work_date')
            ->orderByDesc('start_time')
            ->paginate(25)
            ->withQueryString();

        return view('admin.manual-time.index', [
            'entries' => $entries,
            'staff' => $staff,
            'status' => $status,
            'date' => $date,
            'userId' => $userId,
            'canApprove' => $request->user()->hasPermission('manual_time.approve'),
            'canEdit' => $request->user()->hasPermission('manual_time.edit_any'),
            'canAdd' => $request->user()->hasPermission('manual_time.add_others'),
            'canPermit' => $request->user()->hasPermission('manual_time.permit'),
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless($request->user()->hasPermission('manual_time.add_others'), 403);

        return view('admin.manual-time.create', [
            'entry' => new ManualTime([
                'work_date' => now()->timezone(\App\Support\WorkSchedule::timezone())->toDateString(),
                'start_time' => '09:00',
                'end_time' => '10:00',
            ]),
            'staff' => $this->trackedStaff(),
            'canApprove' => $request->user()->hasPermission('manual_time.approve'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('manual_time.add_others'), 403);

        $data = $this->manualTimes->validated($request, true);
        $target = User::query()->findOrFail($data['user_id']);

        $this->manualTimes->save(
            $target,
            $data,
            $request->user(),
            null,
            $request->boolean('approved'),
        );

        return redirect()->route('admin.manual-time.index')->with('success', 'Manual time created for '.$target->name.'.');
    }

    public function edit(Request $request, ManualTime $manualTime): View
    {
        abort_unless($request->user()->hasPermission('manual_time.edit_any'), 403);
        abort_if($manualTime->isApproved(), 403, 'Unapprove this manual time before editing it.');

        return view('admin.manual-time.edit', [
            'entry' => $manualTime,
            'staff' => $this->trackedStaff(),
            'canApprove' => $request->user()->hasPermission('manual_time.approve'),
        ]);
    }

    public function update(Request $request, ManualTime $manualTime): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('manual_time.edit_any'), 403);
        abort_if($manualTime->isApproved(), 403, 'Unapprove this manual time before editing it.');

        $data = $this->manualTimes->validated($request, true);
        $target = User::query()->findOrFail($data['user_id']);

        $this->manualTimes->save(
            $target,
            $data,
            $request->user(),
            $manualTime,
            $request->boolean('approved'),
        );

        return redirect()->route('admin.manual-time.index')->with('success', 'Manual time updated.');
    }

    public function approve(Request $request, ManualTime $manualTime): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('manual_time.approve'), 403);

        $this->manualTimes->approve($manualTime, $request->user());

        return back()->with('success', 'Manual time for '.$manualTime->user->name.' approved. It is now included in the total.');
    }

    public function unapprove(Request $request, ManualTime $manualTime): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('manual_time.approve'), 403);

        $this->manualTimes->unapprove($manualTime, $request->user());

        return back()->with('success', 'Manual time for '.$manualTime->user->name.' unapproved. It is no longer included in the total.');
    }

    public function reject(Request $request, ManualTime $manualTime): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('manual_time.approve'), 403);

        $this->manualTimes->reject($manualTime, $request->user());

        return back()->with('success', 'Manual time for '.$manualTime->user->name.' rejected.');
    }

    public function destroy(Request $request, ManualTime $manualTime): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('manual_time.edit_any'), 403);
        abort_if($manualTime->isApproved(), 403, 'Unapprove this manual time before deleting it.');

        $manualTime->delete();

        return back()->with('success', 'Manual time deleted.');
    }

    public function updateAccess(Request $request, User $staff): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('manual_time.permit'), 403);

        $data = $request->validate([
            'access' => ['required', Rule::in(['follow', 'allow', 'block'])],
        ]);

        $staff->forceFill([
            'manual_time_allowed' => match ($data['access']) {
                'allow' => true,
                'block' => false,
                default => null,
            },
        ])->save();

        return back()->with('success', 'Manual time access updated for '.$staff->name.'.');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, User>
     */
    private function trackedStaff()
    {
        return User::query()
            ->whereIn('role', Role::trackedSlugs())
            ->orderBy('name')
            ->get();
    }
}
