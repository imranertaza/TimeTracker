<?php

namespace App\Http\Controllers;

use App\Models\ManualTime;
use App\Services\ManualTimeService;
use App\Support\WorkSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ManualTimeController extends Controller
{
    public function __construct(private readonly ManualTimeService $manualTimes)
    {
    }

    public function index(Request $request): View
    {
        $user = $request->user();

        $entries = $user->manualTimes()
            ->with('reviewer')
            ->orderByDesc('work_date')
            ->orderByDesc('start_time')
            ->paginate(20);

        return view('manual-time.index', [
            'entries' => $entries,
            'canAdd' => $user->canAddManualTime(),
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless($request->user()->canAddManualTime(), 403, 'You do not have permission to add manual time.');

        return view('manual-time.create', [
            'entry' => new ManualTime([
                'work_date' => WorkSchedule::now()->toDateString(),
                'start_time' => '09:00',
                'end_time' => '10:00',
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->canAddManualTime(), 403, 'You do not have permission to add manual time.');

        $data = $this->manualTimes->validated($request);
        $this->manualTimes->save($user, $data, $user);

        return redirect()->route('manual-time.index')->with('success', 'Manual time submitted. It will be added to your total once approved.');
    }

    public function edit(Request $request, ManualTime $manualTime): View
    {
        abort_unless($manualTime->isEditableBy($request->user()), 403, 'This manual time cannot be edited.');

        return view('manual-time.edit', [
            'entry' => $manualTime,
        ]);
    }

    public function update(Request $request, ManualTime $manualTime): RedirectResponse
    {
        abort_unless($manualTime->isEditableBy($request->user()), 403, 'This manual time cannot be edited.');

        $data = $this->manualTimes->validated($request);
        $this->manualTimes->save($manualTime->user, $data, $request->user(), $manualTime);

        return redirect()->route('manual-time.index')->with('success', 'Manual time updated.');
    }

    public function destroy(Request $request, ManualTime $manualTime): RedirectResponse
    {
        abort_unless($manualTime->isEditableBy($request->user()), 403, 'This manual time cannot be deleted.');

        $manualTime->delete();

        return redirect()->route('manual-time.index')->with('success', 'Manual time deleted.');
    }
}
