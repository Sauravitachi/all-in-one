<?php

namespace App\Services\Hr;

use App\Constants\Permission;
use App\Models\Hr\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whose records someone may work with.
 *
 * The full permission covers everyone in the company. The "self" permission covers a person's
 * own employees: those they are the HR in charge of, and those who report to them.
 */
class EmployeeAccess
{
    public const EMPLOYEES = [Permission::HR_EMPLOYEE_MANAGE, Permission::HR_EMPLOYEE_MANAGE_SELF];

    public const ATTENDANCE = [Permission::HR_ATTENDANCE_MANAGE, Permission::HR_ATTENDANCE_MANAGE_SELF];

    public const LEAVE = [Permission::HR_LEAVE_MANAGE, Permission::HR_LEAVE_MANAGE_SELF];

    /** @param  array{Permission, Permission}  $area */
    public static function hasAll(User $user, array $area): bool
    {
        return $user->can($area[0]->value);
    }

    /** @param  array{Permission, Permission}  $area */
    public static function query(User $user, array $area): Builder
    {
        $query = Employee::query();

        if (self::hasAll($user, $area)) {
            return $query;
        }

        $own = $user->can($area[1]->value) ? CurrentCompany::employeeOf($user) : null;

        // Nobody is one of their own employees, whatever the record says
        return $own
            ? $query->whereKeyNot($own->id)->where(fn (Builder $q) => $q->where('hr_id', $own->id)->orWhere('manager_id', $own->id))
            : $query->whereRaw('1 = 0');
    }

    /** @param  array{Permission, Permission}  $area */
    public static function allows(User $user, array $area, Employee $employee): bool
    {
        return self::query($user, $area)->whereKey($employee->id)->exists();
    }
}
