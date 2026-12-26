@extends('layouts.app')

@section('title', 'Roles & permissions')
@section('subtitle', 'Control what managers and custom roles can access')

@section('content')
    <div class="page-head">
        <div>
            <h2 class="page-title">Roles &amp; permissions</h2>
            <p class="page-description">Administrators always have every permission. Create custom roles or change what the manager and staff roles can do.</p>
        </div>
        <a class="button" href="{{ route('admin.roles.create') }}">+ Add role</a>
    </div>

    <div class="card">
        <div class="card-head">
            <div>
                <h3 class="card-title">{{ $roles->count() }} roles</h3>
                <div class="card-subtitle">Assign a role to a user from Staff accounts.</div>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Role</th>
                    <th>Type</th>
                    <th>Tracked in reports</th>
                    <th>Users</th>
                    <th>Permissions</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @foreach($roles as $role)
                    <tr>
                        <td>
                            <div class="person-name">{{ $role->name }}</div>
                            <div class="person-meta">{{ $role->slug }}</div>
                        </td>
                        <td><span class="badge {{ $role->is_system ? 'badge-muted' : 'badge-blue' }}">{{ $role->is_system ? 'System' : 'Custom' }}</span></td>
                        <td>
                            <span class="badge {{ $role->is_tracked ? 'badge-success' : 'badge-muted' }}">{{ $role->is_tracked ? 'Yes' : 'No' }}</span>
                        </td>
                        <td class="num">{{ $role->users_count }}</td>
                        <td class="small">{{ $role->isAdmin() ? 'All permissions' : count($role->permissions ?? []).' permission(s)' }}</td>
                        <td class="text-right">
                            @unless($role->isAdmin())
                                <a class="button button-secondary button-sm" href="{{ route('admin.roles.edit', $role) }}">Edit</a>
                            @endunless
                            @if(! $role->is_system)
                                <form method="POST" action="{{ route('admin.roles.destroy', $role) }}" style="display:inline" onsubmit="return confirm('Delete this role?')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="button button-danger button-sm" type="submit">Delete</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endsection
