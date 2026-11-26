@php
    $dateValue = old('work_date', $entry->work_date ? $entry->work_date->format('Y-m-d') : '');
    $startValue = old('start_time', $entry->start_time ? substr($entry->start_time, 0, 5) : '');
    $endValue = old('end_time', $entry->end_time ? substr($entry->end_time, 0, 5) : '');
@endphp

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
