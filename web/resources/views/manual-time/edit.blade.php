@extends('layouts.app')

@section('title', 'Edit manual time')
@section('subtitle', 'Update a pending manual time entry')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">Edit manual time</h2>
            <p class="page-description">You can edit this entry until it is approved. Saving puts it back in the approval queue.</p>
        </div>
        <a class="button button-secondary" href="{{ route('manual-time.index') }}">Back to my manual time</a>
    </div>

    <div class="card" style="max-width:720px">
        <div class="card-pad">
            <form method="POST" action="{{ route('manual-time.update', $entry) }}">
                @csrf
                @method('PUT')
                @include('manual-time._fields', ['entry' => $entry])

                <div class="toolbar">
                    <button class="button" type="submit">Save changes</button>
                    <a class="button button-secondary" href="{{ route('manual-time.index') }}">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endsection
