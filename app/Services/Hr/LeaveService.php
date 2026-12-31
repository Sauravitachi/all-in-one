<?php

namespace App\Services\Hr;

use App\Constants\Permission;
use App\Models\Hr\Employee;
use App\Models\Hr\Holiday;
use App\Models\Hr\Leave;
use App\Models\Hr\LeaveType;
use App\Models\User;
use App\Notifications\LeaveNotification;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class LeaveService
{
    public function __construct(protected AttendanceService $attendance) {}

    /**
     * @param  array{leave_type_id: int, starts_on: string, ends_on: string, is_half_day?: bool, reason: string}  $data
     */
    public function apply(Employee $employee, array $data): Leave
    {
        $leave = DB::transaction(function () use ($employee, $data): Leave {
            $employee = Employee::with(['shift', 'company'])->lockForUpdate()->findOrFail($employee->id);
            $type = LeaveType::findOrFail($data['leave_type_id']);
            ['starts_on' => $start, 'ends_on' => $end] = $data;
            $half = (bool) ($data['is_half_day'] ?? false);

            if (! $employee->isEmployedOn($start) || ! $employee->isEmployedOn($end)) {
                throw new HrException('These dates are outside your employment.');
            }
            if (substr($start, 0, 4) !== substr($end, 0, 4)) {
                throw new HrException('This leave runs into the next year. Send one request for each year.');
            }
            if ($half && $start !== $end) {
                throw new HrException('A half day must start and end on the same date.');
            }
            if ($employee->leaves()->whereIn('status', ['pending', 'approved'])->where('starts_on', '<=', $end)->where('ends_on', '>=', $start)->exists()) {
                throw new HrException('You already have a leave request for some of these dates.');
            }

            $days = $this->workingDays($employee, $start, $end) * ($half ? 0.5 : 1);

            if ($days == 0) {
                throw new HrException('These dates are all holidays or weekly offs, so no leave is needed.');
            }

            $left = $this->remaining($employee, $type, (int) substr($start, 0, 4));

            if ($left !== null && $days > $left) {
                throw new HrException("This needs {$days} days, but only {$left} days of {$type->name} are left.");
            }

            return Leave::create([
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'starts_on' => $start,
                'ends_on' => $end,
                'is_half_day' => $half,
                'days' => $days,
                'reason' => $data['reason'],
                'status' => 'pending',
            ]);
        });

        Notification::sendNow($this->approvers($leave), new LeaveNotification($leave));

        return $leave;
    }

    public function decide(Leave $leave, User $by, bool $approve, ?string $note = null): Leave
    {
        abort_unless($this->canDecide($by, $leave), 403);

        return $this->close($leave, ['pending'], [
            'status' => $approve ? 'approved' : 'rejected',
            'decided_by' => $by->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);
    }

    /**
     * Employees can withdraw a request until the leave begins. HR can cancel at any time.
     */
    public function cancel(Leave $leave, User $by): Leave
    {
        $isOwn = $leave->employee->user_id === $by->id;
        $isHr = EmployeeAccess::allows($by, EmployeeAccess::LEAVE, $leave->employee) && (! $isOwn || $by->can(Permission::COMPANY_ADMIN->value));
        abort_unless($isOwn || $isHr, 403);

        if (! $isHr && $leave->status === 'approved' && $leave->starts_on <= $this->attendance->today($leave->employee)) {
            throw new HrException('This leave has already started. Ask HR to cancel it.');
        }

        return $this->close($leave, ['pending', 'approved'], ['status' => 'cancelled'], notify: ! $isOwn);
    }

    /**
     * Managers decide for their team, HR for the company. Nobody approves their own leave
     * except a company admin, who may have no one above them.
     */
    public function canDecide(User $user, Leave $leave): bool
    {
        if ($leave->employee->user_id === $user->id) {
            return $user->can(Permission::COMPANY_ADMIN->value);
        }

        return EmployeeAccess::allows($user, EmployeeAccess::LEAVE, $leave->employee)
            || ($leave->employee->manager?->user_id === $user->id && ! $leave->employee->manager->left_on);
    }

    /**
     * Days left this year, counting pending requests as used. Null means no limit.
     */
    public function remaining(Employee $employee, LeaveType $type, int $year): ?float
    {
        if ($type->days_per_year === null) {
            return null;
        }

        return $type->days_per_year - (float) $employee->leaves()
            ->where('leave_type_id', $type->id)
            ->whereIn('status', ['pending', 'approved'])
            ->whereBetween('starts_on', ["$year-01-01", "$year-12-31"])
            ->sum('days');
    }

    private function workingDays(Employee $employee, string $start, string $end): int
    {
        $holidays = Holiday::whereBetween('date', [$start, $end])->pluck('date')->flip();

        return collect(CarbonPeriod::create($start, $end))
            ->map->toDateString()
            ->reject(fn (string $date): bool => $holidays->has($date) || $this->attendance->isWeeklyOff($employee, $date))
            ->count();
    }

    private function close(Leave $leave, array $from, array $changes, bool $notify = true): Leave
    {
        $leave = DB::transaction(function () use ($leave, $from, $changes): Leave {
            $leave = Leave::lockForUpdate()->findOrFail($leave->id);

            if (! in_array($leave->status, $from, true)) {
                throw new HrException("This request is already {$leave->status}.");
            }

            $leave->update($changes);

            return $leave;
        });

        if ($notify) {
            $leave->employee->user?->notifyNow(new LeaveNotification($leave));
        }

        return $leave;
    }

    /**
     * The person's manager, else the HR person in charge of them, else the company's HR.
     */
    private function approvers(Leave $leave): Collection
    {
        $manager = $leave->employee->manager;

        if ($manager?->user && ! $manager->left_on) {
            return collect([$manager->user]);
        }

        $hr = $leave->employee->hr;

        if ($hr?->user && EmployeeAccess::allows($hr->user, EmployeeAccess::LEAVE, $leave->employee) && ! $hr->left_on) {
            return collect([$hr->user]);
        }

        $staff = Employee::whereNull('left_on')->whereNotNull('user_id')->pluck('user_id');

        return User::permission([Permission::HR_LEAVE_MANAGE->value, Permission::COMPANY_ADMIN->value])
            ->where('company_id', $leave->company_id)
            ->whereKeyNot($leave->employee->user_id ?? 0)
            ->get()
            ->filter(fn (User $user): bool => $staff->contains($user->id) || $user->can(Permission::COMPANY_ADMIN->value))
            ->values();
    }
}
