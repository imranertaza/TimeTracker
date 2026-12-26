@extends('layouts.app')

@section('title', 'Edit manual time')
@section('subtitle', 'Update a pending manual time entry')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">Edit manual time</h2>
            <p class="page-description">This entry is not approved. Saving it keeps it in the approval queue unless you tick approve below.</p>
        </div>
        <a class="button button-secondary" href="{{ route('admin.manual-time.index') }}">Back to manual time</a>
    </div>

    <div class="card" style="max-width:760px">
        <div class="card-pad">
            <form method="POST" action="{{ route('admin.manual-time.update', $entry) }}">
                @csrf
                @method('PUT')
                @include('admin.manual-time._fields', ['entry' => $entry, 'staff' => $staff, 'canApprove' => $canApprove])

                <div class="toolbar">
                    <button class="button" type="submit">Save changes</button>
                    <a class="button button-secondary" href="{{ route('admin.manual-time.index') }}">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endsection
