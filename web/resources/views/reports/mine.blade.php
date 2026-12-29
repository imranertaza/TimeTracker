@extends('layouts.app')

@section('title', 'My reports')
@section('subtitle', 'Daily and monthly exact working, idle, namaz, toilet and door-open time')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">My time reports</h2>
            <p class="page-description">Your exact working time, idle time, outside-office time, namaz and toilet breaks, plus the daily door-open bonus you claimed.</p>
        </div>
        <div class="toolbar">
            <a class="button button-secondary" href="{{ route('manual-time.index') }}">My manual time</a>
            <form class="toolbar" method="GET" action="{{ route('reports.mine') }}">
                <input type="hidden" name="month" value="{{ $month->format('Y-m') }}">
                <input class="input input-sm" type="date" name="date" value="{{ $date->format('Y-m-d') }}">
                <button class="button button-secondary button-sm" type="submit">View day</button>
            </form>
            <form class="toolbar" method="GET" action="{{ route('reports.mine') }}">
                <input type="hidden" name="date" value="{{ $date->format('Y-m-d') }}">
                <input class="input input-sm" type="month" name="month" value="{{ $month->format('Y-m') }}">
                <button class="button button-secondary button-sm" type="submit">View month</button>
            </form>
        </div>
    </div>

    <div class="schedule-strip mb-3">
        <div class="schedule-windows">
            @foreach($windows as $index => $window)
                <span class="window-pill {{ $schedule['is_open'] ? 'open' : '' }}">Window {{ $index + 1 }} · {{ $window['start'] }} – {{ $window['end'] }}</span>
            @endforeach
            @foreach($breaks as $rule)
                <span class="window-pill">{{ $rule['label'] }} · {{ $rule['minutes'] }} min</span>
            @endforeach
        </div>
        <span class="badge {{ $schedule['is_open'] ? 'badge-success' : 'badge-muted' }}">
            {{ $schedule['is_open'] ? 'Tracking allowed now' : 'Office closed' }}
        </span>
    </div>

    <div class="card mb-3">
        <div class="card-head">
            <div>
                <h3 class="card-title">Daily report · {{ $date->format('l, d F Y') }}</h3>
                <div class="card-subtitle">Calculated from every synced desktop minute · Total: {{ $modes[$mode] }}{{ $includeAway ? ' + outside office time' : '' }} + accepted door-open time + approved manual time</div>
            </div>
            <a class="button button-secondary button-sm" href="{{ route('dashboard', ['date' => $date->format('Y-m-d')]) }}">Open timesheet</a>
        </div>
        <div class="card-pad">
            <div class="grid grid-9">
                <div class="card stat-card tone-green">
                    <div class="stat-label">Exact working</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($summary['active_seconds']) }}</div>
                    <div class="stat-note">Keyboard / mouse active time</div>
                </div>
                <div class="card stat-card tone-orange">
                    <div class="stat-label">Idle</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($summary['idle_seconds']) }}</div>
                    <div class="stat-note">From the idle timer</div>
                </div>
                <div class="card stat-card tone-blue">
                    <div class="stat-label">Outside office</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($summary['away_seconds']) }}</div>
                    <div class="stat-note">Working away from this PC</div>
                </div>
                <div class="card stat-card tone-purple">
                    <div class="stat-label">Namaz break</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($summary['namaz']['total']) }}</div>
                    <div class="stat-note">Asor + Johor + Maghrib</div>
                </div>
                <div class="card stat-card tone-blue">
                    <div class="stat-label">Toilet break</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($summary['toilet_seconds']) }}</div>
                    <div class="stat-note">Today total</div>
                </div>
                <div class="card stat-card tone-green">
                    <div class="stat-label">Door-open bonus</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($summary['door_open_claimed_seconds']) }}</div>
                    <div class="stat-note">
                        @if($summary['door_open_status'] === 'accepted')
                            Accepted in your total
                        @elseif($summary['door_open_status'] === 'pending')
                            Waiting for admin approval
                        @elseif($summary['door_open_status'] === 'rejected')
                            Rejected by admin
                        @else
                            Not claimed today
                        @endif
                    </div>
                </div>
                <div class="card stat-card tone-blue">
                    <div class="stat-label">Tracked</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($summary['tracked_seconds']) }}</div>
                    <div class="stat-note">Exact working + idle + outside office</div>
                </div>
                <div class="card stat-card tone-purple">
                    <div class="stat-label">Manual time</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($summary['manual_seconds']) }}</div>
                    <div class="stat-note">
                        @if($summary['manual_pending_seconds'] > 0)
                            {{ \App\Support\Format::duration($summary['manual_pending_seconds']) }} waiting for approval
                        @else
                            Approved manual time
                        @endif
                    </div>
                </div>
                <div class="card stat-card tone-blue">
                    <div class="stat-label">Total working time</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($summary['total_seconds']) }}</div>
                    <div class="stat-note">{{ $modes[$mode] }}{{ $includeAway ? ' + outside office' : '' }} + accepted door-open</div>
                </div>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Started</th><th>Ended</th><th>Elapsed</th><th>Status</th><th>Exact working</th><th>Idle</th><th>Outside office</th><th>Breaks</th><th>Shots</th><th></th></tr></thead>
                <tbody>
                @forelse($summary['sessions'] as $session)
                    <tr>
                        <td class="num">{{ \App\Support\Format::timeWithSeconds($session->started_at) }}</td>
                        <td class="num">{{ \App\Support\Format::timeWithSeconds($session->ended_at) }}</td>
                        <td class="num muted">{{ \App\Support\Format::elapsed($session->started_at, $session->ended_at) }}</td>
                        <td>
                            <span class="badge {{ \App\Support\Format::statusClass($session->status) }}">{{ \App\Support\Format::statusLabel($session->status) }}</span>
                            @if($session->away && $session->is_running)<span class="badge badge-warning">Away</span>@endif
                        </td>
                        <td class="num strong">{{ \App\Support\Format::duration($session->active_seconds) }}</td>
                        <td class="num tone-orange">{{ \App\Support\Format::duration($session->idle_seconds) }}</td>
                        <td class="num tone-blue">{{ \App\Support\Format::duration($session->away_seconds) }}</td>
                        <td class="num tone-purple">{{ \App\Support\Format::duration($session->break_seconds) }}</td>
                        <td class="num">{{ $session->screenshots_count }}</td>
                        <td class="text-right"><a class="button button-secondary button-sm" href="{{ route('sessions.show', $session) }}">Details</a></td>
                    </tr>
                @empty
                    <tr><td colspan="10"><div class="empty">No window sessions recorded on this date.</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-head">
            <div>
                <h3 class="card-title">Manual time · {{ $date->format('d M Y') }}</h3>
                <div class="card-subtitle">Only approved manual time is included in the total above</div>
            </div>
            <a class="button button-secondary button-sm" href="{{ route('manual-time.index') }}">Open manual time</a>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Start</th><th>End</th><th>Duration</th><th>Note</th><th>Status</th><th>Reviewed by</th><th></th></tr></thead>
                <tbody>
                @forelse($summary['manual_times'] as $manual)
                    <tr>
                        <td class="num">{{ $manual->startLabel() }}</td>
                        <td class="num">{{ $manual->endLabel() }}</td>
                        <td class="num strong">{{ \App\Support\Format::duration($manual->duration_seconds) }}</td>
                        <td class="small">{{ $manual->note ?: '—' }}</td>
                        <td>
                            <span class="badge {{ $manual->isApproved() ? 'badge-success' : ($manual->isRejected() ? 'badge-danger' : 'badge-warning') }}">{{ ucfirst($manual->status) }}</span>
                        </td>
                        <td class="small muted">{{ $manual->reviewer?->name ?? '—' }}</td>
                        <td class="text-right">
                            @if($manual->isEditable())
                                <a class="button button-secondary button-sm" href="{{ route('manual-time.edit', $manual) }}">Edit</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7"><div class="empty">No manual time on this date.</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <div>
                <h3 class="card-title">Monthly report · {{ $month->format('F Y') }}</h3>
                <div class="card-subtitle">
                    Total formula set by the admin: {{ $modes[$mode] }}
                    · Outside-office time {{ $includeAway ? 'accepted in the total' : 'excluded from the total' }}
                    · Accepted door-open time and approved manual time are included
                </div>
            </div>
        </div>
        <div class="card-pad">
            <div class="grid grid-8">
                <div class="card stat-card tone-green">
                    <div class="stat-label">Exact working</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($monthly['active_seconds']) }}</div>
                    <div class="stat-note">Whole month</div>
                </div>
                <div class="card stat-card tone-orange">
                    <div class="stat-label">Idle</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($monthly['idle_seconds']) }}</div>
                    <div class="stat-note">Whole month</div>
                </div>
                <div class="card stat-card tone-blue">
                    <div class="stat-label">Outside office</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($monthly['away_seconds']) }}</div>
                    <div class="stat-note">{{ $includeAway ? 'Accepted in the total' : 'Not added to the total' }}</div>
                </div>
                <div class="card stat-card tone-purple">
                    <div class="stat-label">Namaz break</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($monthly['namaz']['total']) }}</div>
                    <div class="stat-note">Asor + Johor + Maghrib</div>
                </div>
                <div class="card stat-card tone-blue">
                    <div class="stat-label">Toilet break</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($monthly['toilet_seconds']) }}</div>
                    <div class="stat-note">Whole month</div>
                </div>
                <div class="card stat-card tone-green">
                    <div class="stat-label">Door-open received</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($monthly['door_open_seconds']) }}</div>
                    <div class="stat-note">
                        {{ \App\Support\Format::duration($monthly['door_open_pending_seconds']) }} pending
                        · {{ \App\Support\Format::duration($monthly['door_open_rejected_seconds']) }} rejected
                    </div>
                </div>
                <div class="card stat-card tone-purple">
                    <div class="stat-label">Manual time</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($monthly['manual_seconds']) }}</div>
                    <div class="stat-note">
                        {{ \App\Support\Format::duration($monthly['manual_pending_seconds']) }} pending
                        · {{ \App\Support\Format::duration($monthly['manual_rejected_seconds']) }} rejected
                    </div>
                </div>
                <div class="card stat-card tone-blue">
                    <div class="stat-label">Total working time</div>
                    <div class="stat-value">{{ \App\Support\Format::duration($monthly['total_seconds']) }}</div>
                    <div class="stat-note">{{ $modes[$mode] }}{{ $includeAway ? ' + outside office' : '' }} + accepted door-open</div>
                </div>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Date</th><th>Exact working</th><th>Idle</th><th>Outside office</th><th>Namaz</th><th>Toilet</th><th>Door open</th><th>Manual</th><th>Total</th></tr></thead>
                <tbody>
                @foreach($monthly['days'] as $day)
                    <tr>
                        <td class="num">{{ $day['date']->format('d M Y') }}</td>
                        <td class="num strong">{{ \App\Support\Format::duration($day['active_seconds']) }}</td>
                        <td class="num tone-orange">{{ \App\Support\Format::duration($day['idle_seconds']) }}</td>
                        <td class="num tone-blue">{{ \App\Support\Format::duration($day['away_seconds']) }}</td>
                        <td class="num tone-purple">{{ \App\Support\Format::duration($day['namaz_seconds']) }}</td>
                        <td class="num tone-blue">{{ \App\Support\Format::duration($day['toilet_seconds']) }}</td>
                        <td class="num">
                            @if($day['door_open_status'] === 'none')
                                <span class="tiny muted">—</span>
                            @else
                                <span class="badge {{ $day['door_open_status'] === 'accepted' ? 'badge-success' : ($day['door_open_status'] === 'rejected' ? 'badge-danger' : 'badge-warning') }}">{{ ucfirst($day['door_open_status']) }}</span>
                                <div class="tiny muted">{{ \App\Support\Format::duration($day['door_open_seconds']) }} accepted</div>
                            @endif
                        </td>
                        <td class="num">
                            <span class="strong">{{ \App\Support\Format::duration($day['manual_seconds']) }}</span>
                            @if($day['manual_pending_seconds'] > 0)
                                <div class="tiny muted">{{ \App\Support\Format::duration($day['manual_pending_seconds']) }} pending</div>
                            @endif
                        </td>
                        <td class="num strong">{{ \App\Support\Format::duration($day['total_seconds']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endsection
