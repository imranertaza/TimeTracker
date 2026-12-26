@php
    $dateValue = old('work_date', $entry->work_date ? $entry->work_date->format('Y-m-d') : '');
    $startValue = old('start_time', $entry->start_time ? substr($entry->start_time, 0, 5) : '');
    $endValue = old('end_time', $entry->end_time ? substr($entry->end_time, 0, 5) : '');
    $selectedUser = (int) old('user_id', $entry->user_id);
@endphp

<div class="field">
    <label for="user_id">Staff member</label>
    <select class="input" id="user_id" name="user_id" required>
        <option value="">Select a staff member</option>
        @foreach($staff as $member)
            <option value="{{ $member->id }}" @selected($selectedUser === $member->id)>{{ $member->name }} · {{ $member->email }}</option>
        @endforeach
    </select>
    @error('user_id')<div class="errors">{{ $message }}</div>@enderror
</div>

<div class="form-row">
    <div class="field">
        <label for="work_date">Work date</label>
        <input class="input" id="work_date" name="work_date" type="date" value="{{ $dateValue }}" required>
        @error('work_date')<div class="errors">{{ $message }}</div>@enderror
    </div>
    <div class="field">
        <label for="start_time">Start time</label>
        <input class="input" id="start_time" name="start_time" type="time" value="{{ $startValue }}" required>
        @error('start_time')<div class="errors">{{ $message }}</div>@enderror
    </div>
</div>

<div class="form-row">
    <div class="field">
        <label for="end_time">End time</label>
        <input class="input" id="end_time" name="end_time" type="time" value="{{ $endValue }}" required>
        <p class="page-description" style="margin-top:6px">The end time must be later than the start time on the same day.</p>
        @error('end_time')<div class="errors">{{ $message }}</div>@enderror
    </div>
    <div class="field">
        <label for="note">Reason / note</label>
        <input class="input" id="note" name="note" type="text" maxlength="500" value="{{ old('note', $entry->note) }}" placeholder="For example: client meeting away from the PC">
        @error('note')<div class="errors">{{ $message }}</div>@enderror
    </div>
</div>

@if($canApprove)
    <div class="field check">
        <input type="hidden" name="approved" value="0">
        <input id="approved" name="approved" type="checkbox" value="1" @checked(old('approved', $entry->isApproved()))>
        <label for="approved" style="margin:0;font-weight:500">Approve this manual time now and include it in the total</label>
    </div>
@endif
