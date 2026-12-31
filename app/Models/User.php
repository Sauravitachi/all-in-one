<?php

namespace App\Models;

use App\Constants\Permission as PermissionConstant;
use App\Contracts\UserDetailTextContract;
use App\Contracts\WhatsappProfileContract;
use App\Services\HelperService;
use App\Services\Hr\CurrentCompany;
use App\Services\Tenancy;
use App\Traits\Models\HasPhoneNumber;
use App\Traits\ModelSupport;
use BackedEnum;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Rinvex\Country\CountryLoader;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\Traits\HasRoles;
use App\Models\ScamRegistration;

class User extends Authenticatable implements UserDetailTextContract
{
    use HasFactory, Notifiable;
    use HasPhoneNumber;
    use HasRoles {
        hasPermissionTo as protected isGrantedPermissionTo;
    }
    use ModelSupport;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'country_code',
        'phone_number',
        'password',
        'status',
        'last_pinged_at',
        'freeze_disabled_until',
        'login_at',
        'quote',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */

    protected $hidden = [
        'password',
        'remember_token',
    ];

    public const USER_LOGIN_THRESHOLD = 30; // in seconds

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'last_pinged_at' => 'datetime',
            'freeze_disabled_until' => 'datetime',
            'login_at' => 'datetime',
            'auto_deactivated_at' => 'datetime',
        ];
    }

    /**
     * Get the route key for the model.
     *
     * @return string
     */
    public function getRouteKeyName()
    {
        return $this->primaryKey;
    }

    /**
     * The "booted" method is called when the model is booted.
     */
    protected static function booted()
    {
        // People only ever see logins of their own company. The platform owner sees all.
        static::addGlobalScope('company', function (Builder $query): void {
            if ($tenant = Tenancy::tenant()) {
                $tenant->company_id
                    ? $query->where('users.company_id', $tenant->company_id)
                    : $query->whereKey($tenant->id);
            }
        });

        static::creating(function (User $user) {
            if ($tenant = Tenancy::tenant()) {
                $user->company_id = $tenant->company_id;
            }
        });

        static::updating(function (User $user) {
            throw_if($user->isDirty('company_id') && $user->getOriginal('company_id'), LogicException::class, 'A login cannot move to another company.');
        });

        static::saving(function (User $user) {

            if ($user->isDirty('password') && Hash::needsRehash($user->password)) {
                $user->password = Hash::make($user->password);
            }

            if ($user->isDirty('country_code') && $user->country_code) {
                $user->dial_code = CountryLoader::country($user->country_code)?->getCallingCode();
            }

            // A person changed the status, so the morning job must leave it alone
            if ($user->isDirty('status')) {
                $user->auto_deactivated_at = null;
            }

        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Platform owners run the system for all companies. Only they can hold or give the Super Admin role.
     */
    public function isPlatformOwner(): bool
    {
        // A company's own role never counts, whatever it is called
        return $this->roles->contains(fn ($role): bool => $role->name === \App\Constants\Role::SUPER_ADMIN->value && ! $role->company_id);
    }

    public function isCompanyAdmin(): bool
    {
        return $this->can(PermissionConstant::COMPANY_ADMIN->value);
    }

    public function hasActiveCompany(): bool
    {
        return $this->isPlatformOwner() || (bool) $this->company?->is_active;
    }

    /**
     * Whether this person may change the given login. Owners and company admins can only be changed by their equals.
     */
    public function canManageLogin(User $user): bool
    {
        if ($this->is($user) || $this->isPlatformOwner()) {
            return true;
        }

        return $this->company_id
            && $this->company_id === $user->company_id
            && ! $user->isPlatformOwner()
            && ($this->isCompanyAdmin() || ! $user->isCompanyAdmin());
    }

    /**
     * Every permission check ends here: a role cannot give what the person's company does not have.
     *
     * @param  string|int|\Spatie\Permission\Contracts\Permission|BackedEnum  $permission
     */
    public function hasPermissionTo($permission, $guardName = null): bool
    {
        if (! $this->isGrantedPermissionTo($permission, $guardName)) {
            return false;
        }

        return Tenancy::allows($this, Tenancy::permissionModule($this->filterPermission($permission, $guardName)->name));
    }

    /**
     * People this person can chat with, call and meet: active or not, but always in the same company.
     */
    public static function scopeColleaguesOf(Builder $query, User $user): void
    {
        $query->where('users.company_id', $user->company_id)->whereKeyNot($user->id);
    }

    /**
     * Staff of the company being worked in.
     */
    public static function scopeWhereCaseStaff(Builder $query): void
    {
        $query->where('users.company_id', CurrentCompany::id() ?? 0);
    }

    public static function scopeWhereIdOrUsername(Builder $query, string $idOrUsername): void
    {
        $query->where('id', $idOrUsername)->orwhere('username', $idOrUsername);
    }

    public static function scopeWhereLoggedIn(Builder $query): void
    {
        $time = now()->subSeconds(User::USER_LOGIN_THRESHOLD);

        $query->whereNotNull('login_at')
            ->where('last_pinged_at', '>', $time);
    }

    public static function scopeWhereNotLoggedIn(Builder $query): void
    {
        $time = now()->subSeconds(User::USER_LOGIN_THRESHOLD);

        $query->whereNull('login_at')->orWhereNull('last_pinged_at')->orWhere('last_pinged_at', '<', $time);
    }

    public static function scopeWhereSales(Builder $query): void
    {
        $query->whereCaseStaff()->permission([PermissionConstant::SALES_MANAGEMENT, PermissionConstant::SALES_MANAGEMENT_SELF]);
    }

    public static function scopeWhereDrafting(Builder $query): void
    {
        $query->whereCaseStaff()->permission([PermissionConstant::DRAFTING_MANAGEMENT, PermissionConstant::DRAFTING_MANAGEMENT_SELF]);
    }

    public static function scopeWhereService(Builder $query): void
    {
        $query->whereCaseStaff()->permission([PermissionConstant::SERVICE_MANAGEMENT, PermissionConstant::SERVICE_MANAGEMENT_SELF]);
    }

    public function getRoleString(): ?string
    {
        $type = $this->userType();

        return in_array($type, ['sales', 'drafting']) ? $type : null;
    }

    public static function getByUsername(string $username, array|string $columns = ['*']): ?User
    {
        return User::where('username', $username)->first($columns);
    }


    public function getNameWithUsernameAttribute(): string
    {
        if (! $this->hasAllAttributes('name', 'username')) {
            $this->refresh();
        }
        return "$this->name ($this->username)";
    }

    public function getUserDetailText(): ?string
    {
        return $this->getNameWithUsernameAttribute();
    }

    public function getFullNameAttribute(): ?string
    {
        return $this->name;
    }

    public function getUsernameWithRoleNameAttribute(): string
    {
        if (! $this->hasAllAttributes('username')) {
            $this->refresh();
        }
        if (! isset($this->role->name)) {
            $this->load('roles:id,name');
        }
        $role = $this->roles?->first()?->name ?? 'Member';
        return "$this->username ($role)";
    }

    /**
     * Check if all given attributes are set and not null on the model.
     */
    public function hasAllAttributes(string ...$attributes): bool
    {
        foreach ($attributes as $attribute) {
            if (!array_key_exists($attribute, $this->attributes) || is_null($this->attributes[$attribute])) {
                return false;
            }
        }
        return true;
    }

    public function getWhatsappNameAttribute(): ?string
    {
        $userName = trim($this->name ?? '');
        if (empty($userName)) {
            $userName = 'User';
        }

        return $userName;
    }

    public function getFullPhoneNumberAttribute(): string
    {
        $dialCode = $this->dial_code ? '+'.ltrim($this->dial_code, '+') : '';

        return trim("{$dialCode} {$this->phone_number}");
    }

    // public function getCountryWithEmojiAttribute(): ?string
    // {
    //     if ($this->country_code) {
    //         try {
    //             $country = country($this->country_code);

    //             return $country->getEmoji().' '.$country->getName();
    //         } catch (Exception $e) {
    //             return null;
    //         }
    //     }

    //     return null;
    // }

    public function userType(): string
    {
        return userType($this->roles->first());
    }

    public function isFreezeForceReleased(): bool
    {
        return $this->freeze_disabled_until && ($this->freeze_disabled_until > now());
    }

    public function isLoggedIn(): bool
    {
        return $this->login_at && ($this->last_pinged_at > now()->subSeconds(User::USER_LOGIN_THRESHOLD));
    }

    public function hasTodayActivity(): bool
    {
        if (! $this->lastActivity?->created_at) {
            return false;
        }

        $activityTime = $this->lastActivity->created_at;
        $officeTimings = once(fn () => HelperService::getInstance()->getOfficeTiming());

        if ($officeTimings === null) {
            return false;
        }

        return $activityTime->between($officeTimings[0], $officeTimings[1]);
    }

    public function getHasTodayActivityAttribute(): bool
    {
        return $this->hasTodayActivity();
    }

    /**
     * Get the role with  high priority
     */
    public function getPrimaryRoleAttribute(): ?SpatieRole
    {
        return $this->roles->sortBy('id')->first() ?? null;
    }

    public function getProfileAvatarAttribute(): string
    {
        return Storage::url($this->avatar);
    }

    public function getPreferencesMapAttribute(): Collection
    {
        return $this->preferences->mapWithKeys(fn (UserPreference $item): array => [$item->key->value => $item->value]);
    }

    /**
     * Get all scams where the user is the sales assignee.
     */
    public function salesAssignedScams(): HasMany
    {
        return $this->hasMany(Scam::class, 'sales_assignee_id');
    }

    /**
     * Get all scams where the user is the drafting assignee.
     */
    public function draftingAssignedScams(): HasMany
    {
        return $this->hasMany(Scam::class, 'drafting_assignee_id');
    }

    /**
     * Get all scams where the user is the service assignee.
     */
    public function serviceAssignedScams(): HasMany
    {
        return $this->hasMany(Scam::class, 'service_assignee_id');
    }

    /**
     * Get all the activities of the user
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(Activity::class, 'causer');
    }

    /**
     * Get the latest activity of the user
     */
    public function lastActivity(): MorphOne
    {
        return $this->morphOne(Activity::class, 'causer')->latestOfMany();
    }

    /**
     * Get the profile picture model instance
     */
    public function profilePicture(): BelongsTo
    {
        return $this->belongsTo(UploadedFile::class, 'profile_picture_id');
    }

    /**
     * Get all preferences of the user
     */
    public function preferences(): HasMany
    {
        return $this->hasMany(UserPreference::class);
    }

    /**
     * Get scam status freezes of the user
     */
    public function scamStatusFreezes(): HasMany
    {
        return $this->hasMany(UserScamStatusFreeze::class);
    }

    /**
     * Get customer enquiry freeze of the user
     */
    public function customerEnquiryFreezes(): HasOne
    {
        return $this->hasOne(CustomerEnquiryFreeze::class);
    }

    /**
     * Get sales targets for the user
     */
    public function salesTargets(): HasMany
    {
        return $this->hasMany(UserSalesTarget::class);
    }

    /**
     * Get the current active sales target
     */
    public function getCurrentTargetAttribute(): ?UserSalesTarget
    {
        return $this->salesTargets()
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>=', now())
            ->first();
    }

    /**
     * Get actual sales amount for a given period
     */
    public function getActualSalesAmount($startsAt, $endsAt): float
    {
        $role = $this->getRoleString();
        $column = "{$role}_assignee_id";

        if (!in_array($role, ['sales', 'drafting'])) {
            return 0;
        }

        return (float) ScamRegistration::whereHas('scam', function ($query) use ($column) {
            $query->where($column, $this->id);
        })
        ->whereBetween('caused_at', [$startsAt, $endsAt])
        ->with('scamRegistrationAmount')
        ->get()
        ->sum(function ($registration) {
            return $registration->scamRegistrationAmount?->amount ?? 0;
        });
    }
}
