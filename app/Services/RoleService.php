<?php

namespace App\Services;

use App\Http\Requests\Admin\RoleRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\EloquentDataTable;

class RoleService extends Service
{
    public function dataTable(User $user): EloquentDataTable
    {
        $query = Role::query()->with('company:id,name');

        $query->select(['id', 'name', 'company_id']);

        $query->withCount('permissions');

        $table = datatables()->eloquent($query);

        $table->addColumn('owner', fn (Role $role): string => $role->company?->name ?? 'Shared by all companies');
        $table->addColumn('is_editable', fn (Role $role): bool => $role->isEditableBy($user));

        return $table;
    }

    public function create(RoleRequest $request): Role
    {
        return DB::transaction(function () use ($request) {
            $permissionNames = $request->validated('permissions', []);
            // Role::create() refuses a name that any other company already uses
            $role = new Role($request->validated());
            $role->company_id = $request->companyId();
            $role->save();
            $role->givePermissionTo($permissionNames);

            return $role;
        });
    }

    public function update(Role $role, RoleRequest $request): Role|bool
    {
        return DB::transaction(function () use ($role, $request) {

            $role->fill($request->validated());
            $role->user_creatable_roles = $request->validated('user_creatable_roles', []);
            $rolePermissionNames = $role->permissions()->select(['name'])->pluck('name')->toArray();
            // Permissions this person cannot see on the form stay as they are
            $hidden = array_diff($rolePermissionNames, Permission::grantableBy($request->user())->pluck('name')->all());
            $permissionNames = array_values(array_unique([...($request->validated('permissions') ?? []), ...$hidden]));

            $hasChanges = false;

            if ($role->isDirty('name', 'is_admin', 'user_creatable_roles')) {
                $role->save();
                $hasChanges = true;
            }

            if (! array_equals($permissionNames, $rolePermissionNames)) {
                $role->syncPermissions($permissionNames);
                $hasChanges = true;
            }

            return $hasChanges ? $role : false;
        });
    }

    /**
     * Roles that can be listed as "may create users with these roles".
     */
    public function choosableRoles(User $user, ?Role $role = null): Collection
    {
        return Role::query()
            ->when($user->isPlatformOwner() && $role?->company, fn ($q) => $q->forCompany($role->company, withPlatform: true))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    public function delete(Role $role): ?bool
    {
        return $role->delete();
    }
}
