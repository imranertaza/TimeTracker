@extends('layouts.app')

@section('title', 'My manual time')
@section('subtitle', 'Add and edit your manual time until it is approved')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">My manual time</h2>
            <p class="page-description">Use manual time when the desktop tracker missed a period of real work. Only approved manual time is added to your total.</p>
        </div>
        <div class="toolbar">
            <a class="button button-secondary" href="{{ route('reports.mine') }}">My reports</a>
            @if($canAdd)
                <a class="button" href="{{ route('manual-time.create') }}">+ Add manual time</a>
            @endif
        </div>
    </div>

    @unless($canAdd)
        <div class="notice notice-warn mb-3">
            <span>◉</span>
            <span>Manual time entry is not enabled for your account. Ask an administrator or manager to permit it.</span>
        </div>
    @endunless

    <div class="card">
        <div class="card-head">
            <div>
                <h3 class="card-title">My manual time entries</h3>
                <div class="card-subtitle">Approved entries are locked. Unapprove them first if a change is needed.</div>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Date</th>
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
                        <td class="num">{{ $entry->startLabel() }}</td>
                        <td class="num">{{ $entry->endLabel() }}</td>
                        <td class="num strong">{{ \App\Support\Format::duration($entry->duration_seconds) }}</td>
                        <td class="small">{{ $entry->note ?: '—' }}</td>
                        <td>
                            <span class="badge {{ $entry->isApproved() ? 'badge-success' : ($entry->isRejected() ? 'badge-danger' : 'badge-warning') }}">
                                {{ ucfirst($entry->status) }}
                            </span>
                        </td>
                        <td class="small muted">{{ $entry->reviewer?->name ?? '—' }}</td>
                        <td class="text-right">
                            @if($entry->isEditable())
                                <a class="button button-secondary button-sm" href="{{ route('manual-time.edit', $entry) }}">Edit</a>
                                <form method="POST" action="{{ route('manual-time.destroy', $entry) }}" style="display:inline" onsubmit="return confirm('Delete this manual time?')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="button button-danger button-sm" type="submit">Delete</button>
                                </form>
                            @else
                                <span class="tiny muted">Locked</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8"><div class="empty">No manual time entries yet.</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($entries->hasPages())
            <div class="card-pad">{{ $entries->links() }}</div>
        @endif
    </div>
@endsection
