@extends('layouts.app')

@section('title', $role->exists ? 'Edit role' : 'Add role')
@section('subtitle', $role->exists ? 'Change role details and permissions' : 'Create a custom role')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">{{ $role->exists ? 'Edit '.$role->name : 'Add role' }}</h2>
            <p class="page-description">Choose exactly which modules and actions this role can use.</p>
        </div>
        <a class="button button-secondary" href="{{ route('admin.roles.index') }}">Back to roles</a>
    </div>

    @if($role->isAdmin())
        <div class="notice mb-3">
            <span>◉</span>
            <span>The administrator role always has every permission and cannot be limited.</span>
        </div>
    @endif

    <div class="card" style="max-width:900px">
        <div class="card-pad">
            <form method="POST" action="{{ $role->exists ? route('admin.roles.update', $role) : route('admin.roles.store') }}">
                @csrf
                @if($role->exists)
                    @method('PUT')
                @endif

                <div class="form-row">
                    <div class="field">
                        <label for="name">Role name</label>
                        <input class="input" id="name" name="name" type="text" maxlength="80" value="{{ old('name', $role->name) }}" required @disabled($role->isAdmin())>
                        @error('name')<div class="errors">{{ $message }}</div>@enderror
                    </div>
                    <div class="field">
                        <label>Role key</label>
                        <input class="input" type="text" value="{{ $role->exists ? $role->slug : 'Generated from the role name' }}" disabled>
                        <p class="page-description" style="margin-top:6px">The key is fixed after the role is created.</p>
                    </div>
                </div>

                @if(! $role->is_system)
                    <div class="field check">
                        <input type="hidden" name="is_tracked" value="0">
                        <input id="is_tracked" name="is_tracked" type="checkbox" value="1" @checked(old('is_tracked', $role->is_tracked))>
                        <label for="is_tracked" style="margin:0;font-weight:500">Track users on this role in time reports and the desktop tracker</label>
                    </div>
                @else
                    <div class="notice mb-2">
                        <span>◉</span>
                        <span>
                            This is a system role. Its name and tracking setting are fixed, but you can change its permissions.
                            {{ $role->is_tracked ? 'Members appear in time reports.' : 'Members do not appear in time reports.' }}
                        </span>
                    </div>
                @endif

                <div class="divider"></div>
                <h3 class="card-title mb-2">Permissions</h3>

                @php($selected = old('permissions', $role->permissions ?? []))

                @foreach(\App\Support\Permissions::GROUPS as $group => $items)
                    <div class="card mb-2" style="box-shadow:none">
                        <div class="card-head">
                            <div class="card-title" style="font-size:14px">{{ $group }}</div>
                        </div>
                        <div class="card-pad">
                            @foreach($items as $permission => $label)
                                <div class="field check" style="margin-bottom:6px">
                                    <input id="permission-{{ str_replace('.', '-', $permission) }}" name="permissions[]" type="checkbox" value="{{ $permission }}" @checked(in_array($permission, $selected, true)) @disabled($role->isAdmin())>
                                    <label for="permission-{{ str_replace('.', '-', $permission) }}" style="margin:0;font-weight:500">{{ $label }}</label>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
                @error('permissions')<div class="errors">{{ $message }}</div>@enderror
                @error('permissions.*')<div class="errors">{{ $message }}</div>@enderror

                <div class="toolbar">
                    @unless($role->isAdmin())
                        <button class="button" type="submit">{{ $role->exists ? 'Save role' : 'Create role' }}</button>
                    @endunless
                    <a class="button button-secondary" href="{{ route('admin.roles.index') }}">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endsection
