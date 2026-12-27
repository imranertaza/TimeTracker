@extends('layouts.app')

@section('title', 'Daily reports')
@section('subtitle', $date->format('l, d F Y') . ' · Bangladesh time')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">Daily time report</h2>
            <p class="page-description">Active, idle, outside-office, namaz, toilet and daily door-open bonus totals calculated from every synced desktop minute. Choose the formula used to generate the daily total.</p>
        </div>
        <div class="toolbar">
            @if(auth()->user()->hasPermission('manual_time.view_all'))
                <a class="button button-secondary" href="{{ route('admin.manual-time.index', ['date' => $date->format('Y-m-d')]) }}">Manual time</a>
            @endif
            <a class="button button-secondary" href="{{ route('admin.reports.monthly', ['month' => $date->format('Y-m'), 'mode' => $mode, 'include_away' => $includeAway ? 1 : 0]) }}">Monthly report</a>
            <a class="button button-secondary" href="{{ route('admin.reports.export', request()->query()) }}">Export CSV</a>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-pad">
            <form class="toolbar" method="GET" action="{{ route('admin.reports.index') }}">
                <div>
                    <label class="tiny muted strong" for="date" style="display:block;margin-bottom:5px">Report date</label>
                    <input class="input input-sm" id="date" type="date" name="date" value="{{ $date->format('Y-m-d') }}">
                </div>
                <div>
                    <label class="tiny muted strong" for="user_id" style="display:block;margin-bottom:5px">Staff member</label>
                    <select class="input input-sm" id="user_id" name="user_id">
                        <option value="">All staff</option>
                        @foreach($staff as $member)
                            <option value="{{ $member->id }}" @selected($selectedUser?->id === $member->id)>{{ $member->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="tiny muted strong" for="mode" style="display:block;margin-bottom:5px">Total time formula</label>
                    <select class="input input-sm" id="mode" name="mode">
                        @foreach($modes as $value => $label)
                            <option value="{{ $value }}" @selected($mode === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="tiny muted strong" for="include_away" style="display:block;margin-bottom:5px">Outside-office time</label>
                    <label class="field check" style="margin:0;padding:9px 10px;border:1px solid var(--border);border-radius:10px">
                        <input type="hidden" name="include_away" value="0">
                        <input id="include_away" name="include_away" type="checkbox" value="1" @checked($includeAway)>
                        <span style="font-weight:500">Accept and add it to the total</span>
                    </label>
                </div>
                <div style="align-self:flex-end">
                    <button class="button button-sm" type="submit">Generate report</button>
                </div>
            </form>
        </div>
    </div>

    <div class="grid grid-5 mb-3">
        <div class="card stat-card tone-green">
            <div class="stat-label">Exact working</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['active_seconds']) }}</div>
            <div class="stat-note">Productive keyboard / mouse time</div>
        </div>
        <div class="card stat-card tone-orange">
            <div class="stat-label">Idle</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['idle_seconds']) }}</div>
            <div class="stat-note">From the idle timer</div>
        </div>
        <div class="card stat-card tone-blue">
            <div class="stat-label">Outside office</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['away_seconds']) }}</div>
            <div class="stat-note">Away from the PC</div>
        </div>
        <div class="card stat-card tone-purple">
            <div class="stat-label">Namaz total</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['namaz_seconds']) }}</div>
            <div class="stat-note">Asor + Johor + Maghrib</div>
        </div>
        <div class="card stat-card tone-blue">
            <div class="stat-label">Toilet total</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['toilet_seconds']) }}</div>
            <div class="stat-note">All staff today</div>
        </div>
        <div class="card stat-card tone-green">
            <div class="stat-label">Door-open bonus</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['door_open_seconds']) }}</div>
            <div class="stat-note">{{ $totals['door_open_pending'] }} claim(s) waiting for review</div>
        </div>
        <div class="card stat-card tone-purple">
            <div class="stat-label">Manual time</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['manual_seconds']) }}</div>
            <div class="stat-note">{{ $totals['manual_pending'] }} pending · {{ \App\Support\Format::duration($totals['manual_pending_seconds']) }} not yet counted</div>
        </div>
        <div class="card stat-card tone-blue">
            <div class="stat-label">Generated total</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['total_seconds']) }}</div>
            <div class="stat-note">{{ $modes[$mode] }}{{ $includeAway ? ' + outside office' : '' }} + accepted door-open</div>
        </div>
        <div class="card stat-card tone-gray">
            <div class="stat-label">Keyboard / mouse</div>
            <div class="stat-value">{{ number_format($totals['keystrokes']) }}</div>
            <div class="stat-note">{{ number_format($totals['clicks']) }} mouse clicks</div>
        </div>
        <div class="card stat-card tone-gray">
            <div class="stat-label">Screenshots</div>
            <div class="stat-value">{{ $totals['screenshots'] }}</div>
            <div class="stat-note">Random captures</div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-head">
            <div>
                <h3 class="card-title">{{ $selectedUser ? $selectedUser->name : 'All staff' }} · {{ $date->format('d M Y') }}</h3>
                <div class="card-subtitle">{{ $team->count() }} row(s) · times shown in Dhaka time · Total formula: {{ $modes[$mode] }}{{ $includeAway ? ' + outside office time' : '' }} + accepted door-open time + approved manual time</div>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Staff</th>
                    <th>Status</th>
                    <th>Exact working</th>
                    <th>Idle</th>
                    <th>Outside office</th>
                    <th>Tracked</th>
                    <th>Asor</th>
                    <th>Johor</th>
                    <th>Maghrib</th>
                    <th>Namaz total</th>
                    <th>Toilet</th>
                    <th>Door open</th>
                    <th>Door decision</th>
                    <th>Manual time</th>
                    <th>Total ({{ $modes[$mode] }}{{ $includeAway ? ' + outside office' : '' }} + door open)</th>
                    <th>Keys / clicks</th>
                    <th>Shots</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @forelse($team as $row)
                    <tr>
                        <td>
                            <div class="person">
                                <span class="avatar avatar-sm">{{ strtoupper(substr($row['user']->name, 0, 2)) }}</span>
                                <div><div class="person-name">{{ $row['user']->name }}</div><div class="person-meta">{{ $row['user']->email }}</div></div>
                            </div>
                        </td>
                        <td><span class="badge {{ \App\Support\Format::statusClass($row['status']) }}">{{ \App\Support\Format::statusLabel($row['status']) }}</span></td>
                        <td class="num strong">{{ \App\Support\Format::duration($row['active_seconds']) }}</td>
                        <td class="num tone-orange">{{ \App\Support\Format::duration($row['idle_seconds']) }}</td>
                        <td class="num tone-blue">{{ \App\Support\Format::duration($row['away_seconds']) }}</td>
                        <td class="num">{{ \App\Support\Format::duration($row['tracked_seconds']) }}</td>
                        <td class="num tone-purple">{{ \App\Support\Format::duration($row['namaz']['asor']) }}</td>
                        <td class="num tone-purple">{{ \App\Support\Format::duration($row['namaz']['johor']) }}</td>
                        <td class="num tone-purple">{{ \App\Support\Format::duration($row['namaz']['maghrib']) }}</td>
                        <td class="num strong">{{ \App\Support\Format::duration($row['namaz']['total']) }}</td>
                        <td class="num tone-blue">{{ \App\Support\Format::duration($row['toilet_seconds']) }}</td>
                        <td class="num">
                            @if($row['door_opening'])
                                <span class="badge {{ $row['door_opening']->isAccepted() ? 'badge-success' : ($row['door_opening']->isRejected() ? 'badge-danger' : 'badge-warning') }}">
                                    {{ ucfirst($row['door_opening']->status) }}
                                </span>
                                <div class="tiny muted">+{{ \App\Support\Format::duration($row['door_opening']->bonus_seconds) }} · {{ \App\Support\Format::time($row['door_opening']->claimed_at) }}</div>
                            @else
                                <span class="tiny muted">Not claimed</span>
                            @endif
                        </td>
                        <td class="text-right">
                            @if($row['door_opening'] && $row['door_opening']->isPending())
                                <form method="POST" action="{{ route('admin.reports.door-openings.accept', $row['door_opening']) }}" style="display:inline">
                                    @csrf
                                    <button class="button button-sm" type="submit">Accept</button>
                                </form>
                                <form method="POST" action="{{ route('admin.reports.door-openings.reject', $row['door_opening']) }}" style="display:inline">
                                    @csrf
                                    <button class="button button-secondary button-sm" type="submit">Reject</button>
                                </form>
                            @elseif($row['door_opening'])
                                <span class="tiny muted">Reviewed{{ $row['door_opening']->reviewer ? ' by '.$row['door_opening']->reviewer->name : '' }}</span>
                            @else
                                <span class="tiny muted">—</span>
                            @endif
                        </td>
                        <td class="num">
                            <span class="strong">{{ \App\Support\Format::duration($row['manual_seconds']) }}</span>
                            @if($row['manual_pending_seconds'] > 0)
                                <div class="tiny muted">{{ \App\Support\Format::duration($row['manual_pending_seconds']) }} pending</div>
                            @endif
                        </td>
                        <td class="num strong">{{ \App\Support\Format::duration($row['total_seconds']) }}</td>
                        <td class="num small">{{ number_format($row['keystrokes']) }} / {{ number_format($row['clicks']) }}</td>
                        <td class="num">{{ $row['screenshots'] }}</td>
                        <td class="text-right">
                            <a class="button button-secondary button-sm" href="{{ route('admin.reports.index', ['date' => $date->format('Y-m-d'), 'user_id' => $row['user']->id, 'mode' => $mode, 'include_away' => $includeAway ? 1 : 0]) }}">View</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="18"><div class="empty">No staff data for this date.</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($selectedUser && $summary)
        <div class="card">
            <div class="card-head">
                <div>
                    <h3 class="card-title">Window session breakdown · {{ $selectedUser->name }}</h3>
                    <div class="card-subtitle">Every desktop window session for this date</div>
                </div>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Started</th><th>Ended</th><th>Elapsed</th><th>Status</th><th>Exact working</th><th>Idle</th><th>Outside office</th><th>Tracked</th><th>Break</th><th>Shots</th><th></th></tr></thead>
                    <tbody>
                    @forelse($summary['sessions'] as $session)
                        <tr>
                            <td class="num">{{ \App\Support\Format::timeWithSeconds($session->started_at) }}</td>
                            <td class="num">{{ \App\Support\Format::timeWithSeconds($session->ended_at) }}</td>
                            <td class="num muted">{{ \App\Support\Format::elapsed($session->started_at, $session->ended_at) }}</td>
                            <td>
                                <span class="badge {{ \App\Support\Format::statusClass($session->status) }}">{{ \App\Support\Format::statusLabel($session->status) }}</span>
                                @if($session->away && $session->is_running)
                                    <span class="badge badge-warning">Away</span>
                                @endif
                            </td>
                            <td class="num">{{ \App\Support\Format::duration($session->active_seconds) }}</td>
                            <td class="num tone-orange">{{ \App\Support\Format::duration($session->idle_seconds) }}</td>
                            <td class="num tone-blue">{{ \App\Support\Format::duration($session->away_seconds) }}</td>
                            <td class="num">{{ \App\Support\Format::duration($session->tracked_seconds) }}</td>
                            <td class="num tone-purple">{{ \App\Support\Format::duration($session->break_seconds) }}</td>
                            <td class="num">{{ $session->screenshots_count }}</td>
                            <td class="text-right"><a class="button button-secondary button-sm" href="{{ route('sessions.show', $session) }}">Details</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="11"><div class="empty">No window sessions recorded.</div></td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@endsection
