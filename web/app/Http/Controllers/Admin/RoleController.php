<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Support\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RoleController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->hasPermission('roles.manage'), 403);

        return view('admin.roles.index', [
            'roles' => Role::query()->withCount('users')->orderByDesc('is_system')->orderBy('name')->get(),
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless($request->user()->hasPermission('roles.manage'), 403);

        return view('admin.roles.form', [
            'role' => new Role([
                'is_system' => false,
                'is_tracked' => true,
                'permissions' => Permissions::defaultsFor('custom'),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('roles.manage'), 403);

        $data = $this->validateRole($request);
        $slug = Str::slug($data['name']);

        if ($slug === '' || Role::query()->where('slug', $slug)->exists()) {
            return back()->withErrors([
                'name' => 'A role with a similar name already exists. Choose a different name.',
            ])->withInput();
        }

        Role::query()->create([
            'name' => $data['name'],
            'slug' => $slug,
            'is_system' => false,
            'is_tracked' => $request->boolean('is_tracked'),
            'permissions' => $data['permissions'] ?? [],
        ]);

        return redirect()->route('admin.roles.index')->with('success', 'Role created. You can now assign it to a user from Staff accounts.');
    }

    public function edit(Request $request, Role $role): View
    {
        abort_unless($request->user()->hasPermission('roles.manage'), 403);

        return view('admin.roles.form', [
            'role' => $role,
        ]);
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('roles.manage'), 403);
        abort_if($role->isAdmin(), 403, 'The administrator role always has every permission.');

        $data = $this->validateRole($request);

        $role->fill([
            'name' => $data['name'],
            'permissions' => $data['permissions'] ?? [],
        ]);

        if (! $role->is_system) {
            $role->is_tracked = $request->boolean('is_tracked');
        }

        $role->save();

        return redirect()->route('admin.roles.index')->with('success', 'Role permissions updated.');
    }

    public function destroy(Request $request, Role $role): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('roles.manage'), 403);
        abort_if($role->is_system, 403, 'System roles cannot be deleted.');

        if ($role->users()->exists()) {
            return back()->with('error', 'Move the users on this role to another role before deleting it.');
        }

        $role->delete();

        return redirect()->route('admin.roles.index')->with('success', 'Role deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRole(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
            'is_tracked' => ['nullable', 'boolean'],
        ]);
    }
}
