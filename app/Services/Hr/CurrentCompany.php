<?php

namespace App\Services\Hr;

use App\Models\Company;
use App\Models\Hr\Employee;
use App\Models\User;
use App\Services\Tenancy;
use Closure;

/**
 * Which company the signed-in user is working in.
 * The platform owner can switch; everyone else is fixed to the company their login belongs to.
 */
class CurrentCompany
{
    public const SESSION_KEY = 'hr_company_id';

    /** Request attribute: the company whose public website is being used. */
    public const WEBSITE = 'website_company_id';

    private static array $running = [];

    /**
     * Do some work for one company, whoever is signed in. For scheduled and queued work, and company setup.
     */
    public static function runFor(?int $companyId, Closure $callback): mixed
    {
        self::enter($companyId);

        try {
            return $callback();
        } finally {
            self::leave();
        }
    }

    public static function enter(?int $companyId): void
    {
        self::$running[] = $companyId;
    }

    public static function leave(): void
    {
        array_pop(self::$running);
    }

    public static function id(): ?int
    {
        if (self::$running) {
            return end(self::$running);
        }

        $user = Tenancy::user();

        if (! $user) {
            return request()->attributes->get(self::WEBSITE);
        }

        $key = "hr_company:{$user->id}";
        $attributes = request()->attributes;

        if (! $attributes->has($key)) {
            $attributes->set($key, self::resolve($user));
        }

        return $attributes->get($key);
    }

    public static function get(): ?Company
    {
        return Company::find(self::id() ?? 0);
    }

    /**
     * Work in the given company for the rest of this request.
     */
    public static function use(int $companyId): void
    {
        request()->attributes->set('hr_company:'.auth()->id(), $companyId);
    }

    /**
     * The signed-in user's own employee record, whichever company is selected.
     */
    public static function employeeOf(User $user): ?Employee
    {
        return Employee::withoutGlobalScope('company')->where('user_id', $user->id)->whereNull('left_on')->first();
    }

    private static function resolve(User $user): ?int
    {
        if (! $user->isPlatformOwner()) {
            return $user->company_id;
        }

        $selected = request()->hasSession() ? request()->session()->get(self::SESSION_KEY) : null;

        if ($selected && Company::whereKey($selected)->exists()) {
            return (int) $selected;
        }

        return $user->company_id ?? Company::min('id');
    }
}
