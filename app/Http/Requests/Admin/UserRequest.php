<?php

namespace App\Http\Requests\Admin;

use App\Models\Company;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserRequest extends \App\Foundation\FormRequest
{
    /**
     * The company the login is in, or is being added to. Only the platform owner can choose it.
     */
    public function company(): ?Company
    {
        if ($user = $this->editedUser()) {
            return $user->company;
        }

        return $this->user()->isPlatformOwner() ? Company::find($this->integer('company_id')) : $this->user()->company;
    }

    private function editedUser(): ?User
    {
        $user = $this->route('user');

        return $user instanceof User ? $user : null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(Request $request, UserService $service): array
    {

        $userId = $this->route('user');

        $allowedRoleIds = $service->assignableRoles($request->user(), $this->company(), $this->editedUser())->modelKeys();

        $rules = [
            'name' => ['required', 'string', 'max:200'],
            'username' => ['required', 'string', 'max:40', Rule::unique('users')->ignore($userId)],
            'email' => ['required', 'string', 'max:200', 'email', Rule::unique('users')->ignore($userId)],
            'country_code' => ['nullable', 'string', $this->countryValidationRules()],
            'phone_number' => ['required', 'numeric', 'digits_between:10,14'],
            'role' => [
                'required',
                'integer',
                Rule::in($allowedRoleIds),
            ],
            'quote' => ['nullable', 'string', 'max:500'],

        ];

        if (! $userId) {
            if ($request->user()->isPlatformOwner()) {
                $rules['company_id'] = ['required', 'integer', Rule::exists('companies', 'id')];
            }
            $rules['password'] = ['required', 'string', 'min:8'];
            $rules['confirm_password'] = ['required', 'string', 'same:password'];
        }

        return $rules;
    }
}
