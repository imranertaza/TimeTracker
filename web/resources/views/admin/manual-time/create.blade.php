@extends('layouts.app')

@section('title', 'Add manual time')
@section('subtitle', 'Create a manual time entry for a staff member')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">Add manual time</h2>
            <p class="page-description">Create an entry for a staff member. It can be saved as pending or approved immediately if you have approval permission.</p>
        </div>
        <a class="button button-secondary" href="{{ route('admin.manual-time.index') }}">Back to manual time</a>
    </div>

    <div class="card" style="max-width:760px">
        <div class="card-pad">
            <form method="POST" action="{{ route('admin.manual-time.store') }}">
                @csrf
                @include('admin.manual-time._fields', ['entry' => $entry, 'staff' => $staff, 'canApprove' => $canApprove])

                <div class="toolbar">
                    <button class="button" type="submit">Save manual time</button>
                    <a class="button button-secondary" href="{{ route('admin.manual-time.index') }}">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endsection
