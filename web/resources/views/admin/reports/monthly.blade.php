@extends('layouts.app')

@section('title', 'Monthly reports')
@section('subtitle', $month->format('F Y') . ' · Bangladesh time')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">Monthly time report</h2>
            <p class="page-description">Exact working, idle, outside-office, namaz, toilet and daily door-open time for every staff member. Choose the formula used to generate the monthly total, decide whether outside-office time is accepted, and review door-open claims.</p>
        </div>
        <div class="toolbar">
            @if(auth()->user()->hasPermission('manual_time.view_all'))
                <a class="button button-secondary" href="{{ route('admin.manual-time.index') }}">Manual time</a>
            @endif
            <a class="button button-secondary" href="{{ route('admin.reports.index', ['date' => $month->format('Y-m-d'), 'mode' => $mode, 'include_away' => $includeAway ? 1 : 0]) }}">Daily report</a>
            <a class="button button-secondary" href="{{ route('admin.reports.monthly.export', request()->query()) }}">Export CSV</a>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-pad">
            <form class="toolbar" method="GET" action="{{ route('admin.reports.monthly') }}">
                <div>
                    <label class="tiny muted strong" for="month" style="display:block;margin-bottom:5px">Report month</label>
                    <input class="input input-sm" id="month" type="month" name="month" value="{{ $month->format('Y-m') }}">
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
                    <button class="button button-sm" type="submit">Generate monthly report</button>
                </div>
            </form>
        </div>
    </div>

    <div class="grid grid-9 mb-3">
        <div class="card stat-card tone-green">
            <div class="stat-label">Exact working</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['active_seconds']) }}</div>
            <div class="stat-note">Keyboard / mouse active time</div>
        </div>
        <div class="card stat-card tone-orange">
            <div class="stat-label">Idle</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['idle_seconds']) }}</div>
            <div class="stat-note">From the idle timer</div>
        </div>
        <div class="card stat-card tone-blue">
            <div class="stat-label">Outside office</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['away_seconds']) }}</div>
            <div class="stat-note">{{ $includeAway ? 'Accepted in the total' : 'Not added to the total' }}</div>
        </div>
        <div class="card stat-card tone-purple">
            <div class="stat-label">Namaz total</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['namaz_seconds']) }}</div>
            <div class="stat-note">Asor + Johor + Maghrib</div>
        </div>
        <div class="card stat-card tone-blue">
            <div class="stat-label">Toilet total</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['toilet_seconds']) }}</div>
            <div class="stat-note">All staff this month</div>
        </div>
        <div class="card stat-card tone-green">
            <div class="stat-label">Door-open accepted</div>
            <div class="stat-value">{{ \App\Support\Format::duration($totals['door_open_seconds']) }}</div>
            <div class="stat-note">{{ \App\Support\Format::duration($totals['door_open_pending_seconds']) }} pending review</div>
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
            <div class="stat-label">Screenshots</div>
            <div class="stat-value">{{ $totals['screenshots'] }}</div>
            <div class="stat-note">{{ $totals['staff'] }} staff member(s)</div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-head">
            <div>
                <h3 class="card-title">{{ $selectedUser ? $selectedUser->name : 'All staff' }} · {{ $month->format('F Y') }}</h3>
                <div class="card-subtitle">Total formula: {{ $modes[$mode] }}{{ $includeAway ? ' + outside office time' : '' }} + accepted door-open time + approved manual time</div>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Staff</th>
                    <th>Exact working</th>
                    <th>Idle</th>
                    <th>Outside office</th>
                    <th>Asor</th>
                    <th>Johor</th>
                    <th>Maghrib</th>
                    <th>Namaz total</th>
                    <th>Toilet</th>
                    <th>Door open</th>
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
                        <td class="num strong">{{ \App\Support\Format::duration($row['active_seconds']) }}</td>
                        <td class="num tone-orange">{{ \App\Support\Format::duration($row['idle_seconds']) }}</td>
                        <td class="num tone-blue">{{ \App\Support\Format::duration($row['away_seconds']) }}</td>
                        <td class="num tone-purple">{{ \App\Support\Format::duration($row['namaz']['asor']) }}</td>
                        <td class="num tone-purple">{{ \App\Support\Format::duration($row['namaz']['johor']) }}</td>
                        <td class="num tone-purple">{{ \App\Support\Format::duration($row['namaz']['maghrib']) }}</td>
                        <td class="num">{{ \App\Support\Format::duration($row['namaz']['total']) }}</td>
                        <td class="num tone-blue">{{ \App\Support\Format::duration($row['toilet_seconds']) }}</td>
                        <td class="num">
                            <span class="strong">{{ \App\Support\Format::duration($row['door_open_seconds']) }}</span>
                            @if($row['door_open_pending_seconds'] > 0)
                                <div class="tiny muted">{{ \App\Support\Format::duration($row['door_open_pending_seconds']) }} pending</div>
                            @elseif($row['door_open_rejected_seconds'] > 0)
                                <div class="tiny muted">{{ \App\Support\Format::duration($row['door_open_rejected_seconds']) }} rejected</div>
                            @endif
                        </td>
                        <td class="num">
                            <span class="strong">{{ \App\Support\Format::duration($row['manual_seconds']) }}</span>
                            @if($row['manual_pending_seconds'] > 0)
                                <div class="tiny muted">{{ \App\Support\Format::duration($row['manual_pending_seconds']) }} pending</div>
                            @elseif($row['manual_rejected_seconds'] > 0)
                                <div class="tiny muted">{{ \App\Support\Format::duration($row['manual_rejected_seconds']) }} rejected</div>
                            @endif
                        </td>
                        <td class="num strong">{{ \App\Support\Format::duration($row['total_seconds']) }}</td>
                        <td class="num small">{{ number_format($row['keystrokes']) }} / {{ number_format($row['clicks']) }}</td>
                        <td class="num">{{ $row['screenshots'] }}</td>
                        <td class="text-right">
                            <a class="button button-secondary button-sm" href="{{ route('admin.reports.monthly', ['month' => $month->format('Y-m'), 'user_id' => $row['user']->id, 'mode' => $mode, 'include_away' => $includeAway ? 1 : 0]) }}">View</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="15"><div class="empty">No staff accounts yet.</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($selectedUser && $summary)
        <div class="card">
            <div class="card-head">
                <div>
                    <h3 class="card-title">Daily breakdown · {{ $selectedUser->name }}</h3>
                    <div class="card-subtitle">{{ $month->format('F Y') }} · {{ $modes[$mode] }}{{ $includeAway ? ' + outside office time' : '' }}</div>
                </div>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Date</th><th>Exact working</th><th>Idle</th><th>Outside office</th><th>Namaz</th><th>Toilet</th><th>Door open</th><th>Manual</th><th>Total</th></tr></thead>
                    <tbody>
                    @foreach($summary['days'] as $day)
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
    @endif

    @if($doorOpenings->isNotEmpty())
        <div class="card mt-3">
            <div class="card-head">
                <div>
                    <h3 class="card-title">Door-open claims · {{ $month->format('F Y') }}</h3>
                    <div class="card-subtitle">Only accepted door-open time is added to the monthly total</div>
                </div>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Date</th><th>Staff</th><th>Claimed at</th><th>Bonus</th><th>Status</th><th>Reviewed by</th><th></th></tr></thead>
                    <tbody>
                    @foreach($doorOpenings as $opening)
                        <tr>
                            <td class="num">{{ $opening->claimed_on->format('d M Y') }}</td>
                            <td class="strong">{{ $opening->user->name }}</td>
                            <td class="num">{{ \App\Support\Format::time($opening->claimed_at) }}</td>
                            <td class="num">{{ \App\Support\Format::duration($opening->bonus_seconds) }}</td>
                            <td>
                                <span class="badge {{ $opening->isAccepted() ? 'badge-success' : ($opening->isRejected() ? 'badge-danger' : 'badge-warning') }}">{{ ucfirst($opening->status) }}</span>
                            </td>
                            <td class="small muted">{{ $opening->reviewer?->name ?? '—' }}</td>
                            <td class="text-right">
                                @if($opening->isPending())
                                    <form method="POST" action="{{ route('admin.reports.door-openings.accept', $opening) }}" style="display:inline">
                                        @csrf
                                        <button class="button button-sm" type="submit">Accept</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.reports.door-openings.reject', $opening) }}" style="display:inline">
                                        @csrf
                                        <button class="button button-secondary button-sm" type="submit">Reject</button>
                                    </form>
                                @else
                                    <span class="tiny muted">{{ \App\Support\Format::dateTime($opening->reviewed_at) }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@endsection
