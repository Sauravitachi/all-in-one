<?php

namespace App\Models;

use App\Services\Tenancy;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Permission extends \Spatie\Permission\Models\Permission
{
    public function getLabelAttribute(?string $label): string
    {
        return $label ?: Str::headline(str_replace(':', ' ', $this->name));
    }

    /**
     * What this person may put in a role: a company admin anything their company has, others only what they hold.
     */
    public static function grantableBy(User $user): Collection
    {
        $permissions = static::all();

        if ($user->isPlatformOwner()) {
            return $permissions;
        }

        $isAdmin = $user->isCompanyAdmin();

        return $permissions->filter(fn (Permission $p): bool => $isAdmin
            ? Tenancy::allows($user, Tenancy::permissionModule($p->name))
            : $user->can($p->name))->values();
    }
}
