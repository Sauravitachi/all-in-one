<?php

namespace App\Http\Requests\Admin;

use App\Constants\Role as RoleName;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RoleRequest extends \App\Foundation\FormRequest
{
    /**
     * The company the role belongs to. Empty means shared, which only the platform owner can choose.
     */
    public function companyId(): ?int
    {
        if ($role = $this->editedRole()) {
            return $role->company_id;
        }

        return $this->user()->isPlatformOwner() ? ($this->integer('company_id') ?: null) : $this->user()->company_id;
    }

    private function editedRole(): ?Role
    {
        $role = $this->route('role');

        return $role instanceof Role ? $role : null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(Request $request): array
    {
        $user = $request->user();
        $role = $this->editedRole();
        $companyId = $this->companyId();

        // Some rules look at role names, so a company cannot reuse the name of a shared role
        $unique = Rule::unique('roles', 'name')->ignore($role)
            ->when($companyId, fn ($rule) => $rule->where(fn ($q) => $q->where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'))));

        return [
            'name' => [
                'required', 'string', 'max:250', $unique,
                ...($role && ! $role->company_id && $role->name === RoleName::SUPER_ADMIN->value ? [Rule::in([$role->name])] : []),
            ],
            'company_id' => $user->isPlatformOwner() ? ['nullable', 'integer', Rule::exists('companies', 'id')] : ['exclude'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(Permission::grantableBy($user)->pluck('name'))],
            'user_creatable_roles' => ['nullable', 'array'],
            'user_creatable_roles.*' => [Rule::in(Role::pluck('id'))],
            'is_admin' => ['nullable', 'in:0,1'],
        ];
    }
}
