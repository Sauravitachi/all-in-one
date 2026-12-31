<?php

namespace App\Models;

use App\Services\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A role belongs to one company, or is shared (no company) by every company that has its module.
 */
class Role extends \Spatie\Permission\Models\Role
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = ['name', 'guard_name', 'user_creatable_roles', 'is_admin','allowed_ips'];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'user_creatable_roles' => 'array',
        'is_admin' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('company', function (Builder $query): void {
            if ($tenant = Tenancy::tenant()) {
                $query->forCompany($tenant->company);
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Roles that people of this company can have.
     */
    public function scopeForCompany(Builder $query, ?Company $company, bool $withPlatform = false): void
    {
        $modules = [...($company ? [Tenancy::CORE, ...($company->modules ?? [])] : []), ...($withPlatform ? [Tenancy::PLATFORM] : [])];

        $query->where(fn (Builder $q) => $q
            ->where('roles.company_id', $company->id ?? 0)
            ->orWhere(fn (Builder $q) => $q->whereNull('roles.company_id')->where(fn (Builder $q) => $q
                ->whereIn('roles.module', $modules)
                ->when($company, fn (Builder $q) => $q->orWhereNull('roles.module')))));
    }

    /**
     * Shared roles are looked after by the platform owner.
     */
    public function isEditableBy(User $user): bool
    {
        return $user->isPlatformOwner() || ($this->company_id && $this->company_id === $user->company_id);
    }
}
