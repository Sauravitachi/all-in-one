<?php

namespace App\Http\Controllers\Admin\Hr;

use App\Models\Hr\Department;
use App\Services\ActivityLogService;
use App\Services\Hr\AttendanceService;
use App\Services\Hr\CurrentCompany;
use App\Services\Hr\EmployeeAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AttendanceController extends \App\Foundation\Controller
{
    public function __construct(protected AttendanceService $service, protected ActivityLogService $activityLogService) {}

    public static function middleware(): array
    {
        return [permit(EmployeeAccess::ATTENDANCE)];
    }

    public function index(Request $request): View
    {
        $filters = $request->validate(['month' => ['nullable', 'date_format:Y-m'], 'department_id' => ['nullable', 'integer']]);
        $company = CurrentCompany::get();
        $month = $filters['month'] ?? now($company->timezone)->format('Y-m');
        $first = CarbonImmutable::createFromFormat('!Y-m', $month);

        $allowed = fn () => EmployeeAccess::query($request->user(), EmployeeAccess::ATTENDANCE);

        $employees = $allowed()->where('joined_on', '<=', $first->endOfMonth()->toDateString())
            ->where(fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>=', $first->toDateString()))
            ->when($filters['department_id'] ?? null, fn ($q, $id) => $q->where('department_id', $id))
            ->orderBy('name')
            ->paginate(50)
            ->withQueryString();

        return view('admin.hr.attendance', [
            'company' => $company,
            'month' => $month,
            'departmentId' => $filters['department_id'] ?? null,
            'departments' => Department::orderBy('name')->pluck('name', 'id'),
            'employees' => $employees,
            'rows' => $this->service->register($employees->getCollection(), $month),
            'people' => $allowed()->whereNull('left_on')->orderBy('name')->pluck('name', 'id'),
            'today' => now($company->timezone)->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', 'in:present,half_day,absent'],
            'checked_in' => ['nullable', 'date_format:H:i'],
            'checked_out' => ['nullable', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $employee = EmployeeAccess::query($request->user(), EmployeeAccess::ATTENDANCE)->findOrFail($data['employee_id']);
        $attendance = $this->service->mark($employee, $data, $request->user());
        $this->activityLogService->updated("attendance of {$employee->name} on {$data['date']} to {$data['status']}", $attendance);
        $this->flashToast('success', "Attendance saved for {$employee->name}.");

        return redirect()->route('admin.hr.attendance.index', ['month' => substr($data['date'], 0, 7)]);
    }
}
