@extends('layouts.app')

@section('title', 'Manual time')
@section('subtitle', 'Review, approve and edit manual time for every staff member')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">Manual time</h2>
            <p class="page-description">Only approved manual time is added to daily and monthly totals. Approved entries are locked until they are unapproved.</p>
        </div>
        <div class="toolbar">
            <a class="button button-secondary" href="{{ route('admin.reports.index', ['date' => $date ?: null]) }}">Daily report</a>
            @if($canAdd)
                <a class="button" href="{{ route('admin.manual-time.create') }}">+ Add manual time</a>
            @endif
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-pad">
            <form class="toolbar" method="GET" action="{{ route('admin.manual-time.index') }}">
                <div>
                    <label class="tiny muted strong" for="date" style="display:block;margin-bottom:5px">Date</label>
                    <input class="input input-sm" id="date" type="date" name="date" value="{{ $date }}">
                </div>
                <div>
                    <label class="tiny muted strong" for="user_id" style="display:block;margin-bottom:5px">Staff member</label>
                    <select class="input input-sm" id="user_id" name="user_id">
                        <option value="">All staff</option>
                        @foreach($staff as $member)
                            <option value="{{ $member->id }}" @selected($userId === $member->id)>{{ $member->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="tiny muted strong" for="status" style="display:block;margin-bottom:5px">Status</label>
                    <select class="input input-sm" id="status" name="status">
                        <option value="">All statuses</option>
                        <option value="pending" @selected($status === 'pending')>Pending</option>
                        <option value="approved" @selected($status === 'approved')>Approved</option>
                        <option value="rejected" @selected($status === 'rejected')>Rejected</option>
                    </select>
                </div>
                <div style="align-self:flex-end">
                    <button class="button button-sm" type="submit">Filter</button>
                    <a class="button button-secondary button-sm" href="{{ route('admin.manual-time.index') }}">Reset</a>
                </div>
            </form>
        </div>
    </div>

    @if($canPermit)
        <div class="card mb-3">
            <div class="card-head">
                <div>
                    <h3 class="card-title">Who can add manual time</h3>
                    <div class="card-subtitle">Allow or block an individual staff member, or let them follow their role permission.</div>
                </div>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Staff</th><th>Role</th><th>Current access</th><th></th></tr></thead>
                    <tbody>
                    @foreach($staff as $member)
                        <tr>
                            <td>
                                <div class="person">
                                    <span class="avatar avatar-sm">{{ strtoupper(substr($member->name, 0, 2)) }}</span>
                                    <div><div class="person-name">{{ $member->name }}</div><div class="person-meta">{{ $member->email }}</div></div>
                                </div>
                            </td>
                            <td><span class="badge badge-muted">{{ $member->role }}</span></td>
                            <td>
                                @if($member->manual_time_allowed === true)
                                    <span class="badge badge-success">Allowed</span>
                                @elseif($member->manual_time_allowed === false)
                                    <span class="badge badge-danger">Blocked</span>
                                @else
                                    <span class="badge badge-muted">Role default ({{ $member->canAddManualTime() ? 'allowed' : 'blocked' }})</span>
                                @endif
                            </td>
                            <td class="text-right">
                                <form class="toolbar" method="POST" action="{{ route('admin.manual-time.access', $member) }}" style="justify-content:flex-end">
                                    @csrf
                                    <select class="input input-sm" name="access">
                                        <option value="follow">Follow role</option>
                                        <option value="allow" @selected($member->manual_time_allowed === true)>Allow</option>
                                        <option value="block" @selected($member->manual_time_allowed === false)>Block</option>
                                    </select>
                                    <button class="button button-secondary button-sm" type="submit">Save</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <div class="card">
        <div class="card-head">
            <div>
                <h3 class="card-title">{{ $entries->total() }} manual time entr{{ $entries->total() === 1 ? 'y' : 'ies' }}</h3>
                <div class="card-subtitle">Pending and rejected entries can be edited. Approved entries are locked.</div>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Date</th>
                    <th>Staff</th>
                    <th>Start</th>
                    <th>End</th>
                    <th>Duration</th>
                    <th>Note</th>
                    <th>Status</th>
                    <th>Reviewed by</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @forelse($entries as $entry)
                    <tr>
                        <td class="num">{{ $entry->work_date->format('d M Y') }}</td>
                        <td>
                            <div class="person">
                                <span class="avatar avatar-sm">{{ strtoupper(substr($entry->user->name, 0, 2)) }}</span>
                                <div><div class="person-name">{{ $entry->user->name }}</div><div class="person-meta">{{ $entry->user->email }}</div></div>
                            </div>
                        </td>
                        <td class="num">{{ $entry->startLabel() }}</td>
                        <td class="num">{{ $entry->endLabel() }}</td>
                        <td class="num strong">{{ \App\Support\Format::duration($entry->duration_seconds) }}</td>
                        <td class="small">{{ $entry->note ?: '—' }}</td>
                        <td>
                            <span class="badge {{ $entry->isApproved() ? 'badge-success' : ($entry->isRejected() ? 'badge-danger' : 'badge-warning') }}">
                                {{ ucfirst($entry->status) }}
                            </span>
                        </td>
                        <td class="small muted">
                            {{ $entry->reviewer?->name ?? '—' }}
                            @if($entry->reviewed_at)
                                <div class="tiny muted">{{ \App\Support\Format::dateTime($entry->reviewed_at) }}</div>
                            @endif
                        </td>
                        <td class="text-right">
                            @if($canApprove)
                                @if($entry->isApproved())
                                    <form method="POST" action="{{ route('admin.manual-time.unapprove', $entry) }}" style="display:inline">
                                        @csrf
                                        <button class="button button-secondary button-sm" type="submit">Unapprove</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('admin.manual-time.approve', $entry) }}" style="display:inline">
                                        @csrf
                                        <button class="button button-sm" type="submit">Approve</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.manual-time.reject', $entry) }}" style="display:inline">
                                        @csrf
                                        <button class="button button-secondary button-sm" type="submit">Reject</button>
                                    </form>
                                @endif
                            @endif
                            @if($canEdit && $entry->isEditable())
                                <a class="button button-secondary button-sm" href="{{ route('admin.manual-time.edit', $entry) }}">Edit</a>
                                <form method="POST" action="{{ route('admin.manual-time.destroy', $entry) }}" style="display:inline" onsubmit="return confirm('Delete this manual time?')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="button button-danger button-sm" type="submit">Delete</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9"><div class="empty">No manual time entries match these filters.</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($entries->hasPages())
            <div class="card-pad">{{ $entries->links() }}</div>
        @endif
    </div>
@endsection
