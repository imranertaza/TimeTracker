@extends('layouts.app')

@section('title', 'Add manual time')
@section('subtitle', 'Record a period of work that the tracker missed')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">Add manual time</h2>
            <p class="page-description">Your entry is saved as pending. It is added to your total only after an administrator or manager approves it.</p>
        </div>
        <a class="button button-secondary" href="{{ route('manual-time.index') }}">Back to my manual time</a>
    </div>

    <div class="card" style="max-width:720px">
        <div class="card-pad">
            <form method="POST" action="{{ route('manual-time.store') }}">
                @csrf
                @include('manual-time._fields', ['entry' => $entry])

                <div class="toolbar">
                    <button class="button" type="submit">Submit for approval</button>
                    <a class="button button-secondary" href="{{ route('manual-time.index') }}">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endsection
