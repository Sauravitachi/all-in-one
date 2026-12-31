<?php

namespace App\Models;

use App\Foundation\Model;
use App\Services\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Company extends Model
{
    protected $fillable = ['name', 'timezone', 'is_active', 'modules'];

    protected $attributes = ['is_active' => true];

    protected $casts = ['is_active' => 'boolean', 'modules' => 'array'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function hasModule(string $module): bool
    {
        return $module === Tenancy::CORE || ($module !== Tenancy::PLATFORM && in_array($module, $this->modules ?? [], true));
    }

    /**
     * The company that has the original ScamFree website and its extras.
     */
    public function scopeWithCases(Builder $query): void
    {
        $query->whereJsonContains('modules', Tenancy::LEGACY);
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }
}
