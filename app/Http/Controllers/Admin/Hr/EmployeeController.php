<?php

namespace App\Http\Controllers\Admin\Hr;

use App\Constants\Permission;
use App\Models\Company;
use App\Models\Hr\Department;
use App\Models\Hr\Designation;
use App\Models\Hr\Employee;
use App\Models\Hr\Shift;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\Hr\CurrentCompany;
use App\Services\Hr\EmployeeAccess;
use App\Services\Hr\HrException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\View\View;

class EmployeeController extends \App\Foundation\Controller
{
    public function __construct(protected ActivityLogService $activityLogService) {}

    public static function middleware(): array
    {
        return [
            permit(EmployeeAccess::EMPLOYEES),
            permit(Permission::COMPANY_ADMIN, only: ['import']),
        ];
    }

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search'));
        $status = $request->query('status') === 'left' ? 'left' : 'active';

        $employees = EmployeeAccess::query($request->user(), EmployeeAccess::EMPLOYEES)
            ->with(['department', 'designation', 'shift', 'manager', 'hr', 'user'])
            ->when($status === 'left', fn ($q) => $q->whereNotNull('left_on'), fn ($q) => $q->whereNull('left_on'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%$search%")->orWhere('code', 'like', "%$search%")->orWhere('phone', 'like', "%$search%")))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return view('admin.hr.employees', [
            'company' => CurrentCompany::get(),
            'employees' => $employees,
            'search' => $search,
            'status' => $status,
            'isOwnOnly' => ! $this->seesAll($request),
            'hrPeople' => $this->hrPeople(),
            'logins' => $this->canLink($request) ? $this->freeLogins() : collect(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.hr.employee-form', $this->formData($request, new Employee));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        // Someone who only sees their own employees is in charge of the ones they add
        if (! $this->seesAll($request)) {
            $data['hr_id'] = CurrentCompany::employeeOf($request->user())?->id ?? abort(403, 'Your login is not linked to an employee record. Ask HR to add you.');
        }

        $employee = $this->add($data, $data['user_id'] ?? null);
        $this->activityLogService->created('employee', $employee);
        $this->flashToast('success', "{$employee->name} added.");

        return redirect()->route('admin.hr.employees.index');
    }

    /**
     * Add existing staff logins as employees.
     */
    public function import(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'users' => ['required', 'array', 'max:200'],
            'users.*' => ['integer', 'distinct', $this->ownLogin(), Rule::unique('hr_employees', 'user_id')],
            'joined_on' => ['required', 'date_format:Y-m-d'],
            'hr_id' => $this->hrRule(),
        ]);

        DB::transaction(function () use ($data): void {
            foreach (User::where('company_id', CurrentCompany::id())->whereIn('id', $data['users'])->orderBy('name')->get() as $user) {
                $this->add([
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone_number,
                    'joined_on' => $data['joined_on'],
                    'hr_id' => $data['hr_id'] ?? null,
                ], $user->id);
            }
        });

        $count = count($data['users']);
        $this->activityLogService->created("$count employees from staff logins");
        $this->flashToast('success', "$count employees added. Check their joining dates and shifts.");

        return redirect()->route('admin.hr.employees.index');
    }

    public function edit(Request $request, Employee $employee): View
    {
        $this->authorizeAccess($request, $employee);

        return view('admin.hr.employee-form', $this->formData($request, $employee));
    }

    public function update(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizeAccess($request, $employee);

        $data = $this->validated($request, $employee);
        $data['code'] ??= $employee->code;
        $employee->fill($data);

        if ($this->canLink($request)) {
            $employee->user_id = $data['user_id'] ?? null;
        }
        if ($this->seesAll($request)) {
            $employee->hr_id = $data['hr_id'] ?? null;
        }

        $employee->save();
        $this->activityLogService->updated('employee', $employee);
        $this->flashToast('success', 'Employee updated.');

        return redirect()->route('admin.hr.employees.index');
    }

    /**
     * Mark someone as left. Their records stay, and their login is switched off.
     */
    public function leave(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizeAccess($request, $employee);

        $data = $request->validate([
            'left_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$employee->joined_on, 'before_or_equal:'.now($employee->company->timezone)->toDateString()],
        ]);
        $user = $employee->user;

        if ($user?->is($request->user())) {
            throw new HrException('You cannot mark yourself as left.');
        }
        if ($user?->can(Permission::COMPANY_ADMIN->value) && ! $this->canLink($request)) {
            throw new HrException('Only a company admin can do this for another company admin.');
        }

        DB::transaction(function () use ($employee, $user, $data): void {
            $employee->left_on = $data['left_on'];
            $employee->save();
            $employee->leaves()->where('status', 'pending')->update(['status' => 'cancelled']);
            $user?->update(['status' => false]);
        });

        $this->activityLogService->updated('employee: marked as left', $employee);
        $this->flashToast('success', "{$employee->name} is marked as left".($user ? ' and can no longer sign in.' : '.'));

        return redirect()->route('admin.hr.employees.index');
    }

    public function rejoin(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizeAccess($request, $employee);

        $employee->left_on = null;
        $employee->save();
        $this->activityLogService->updated('employee: rejoined', $employee);
        $this->flashToast('success', "{$employee->name} is active again.".($employee->user ? ' Switch their login back on from the Users page.' : ''));

        return redirect()->route('admin.hr.employees.index');
    }

    private function add(array $data, ?int $userId): Employee
    {
        return DB::transaction(function () use ($data, $userId): Employee {
            // Lock the company so two people added together cannot get the same code
            Company::lockForUpdate()->find(CurrentCompany::id());

            $employee = new Employee($data);
            $employee->code = $data['code'] ?? $this->nextCode();
            $employee->user_id = $userId;
            $employee->hr_id = $data['hr_id'] ?? null;
            $employee->save();

            return $employee;
        });
    }

    private function nextCode(): string
    {
        $number = Employee::count();

        do {
            $code = sprintf('EMP%04d', ++$number);
        } while (Employee::where('code', $code)->exists());

        return $code;
    }

    private function authorizeAccess(Request $request, Employee $employee): void
    {
        abort_unless(EmployeeAccess::allows($request->user(), EmployeeAccess::EMPLOYEES, $employee), 404);
    }

    private function seesAll(Request $request): bool
    {
        return EmployeeAccess::hasAll($request->user(), EmployeeAccess::EMPLOYEES);
    }

    /**
     * Employees whose role lets them look after other employees.
     */
    private function hrPeople(): Collection
    {
        return Employee::with('user')->whereNull('left_on')->whereNotNull('user_id')->orderBy('name')->get()
            ->filter(fn (Employee $e): bool => $e->user->canAny(array_column(EmployeeAccess::EMPLOYEES, 'value')))
            ->pluck('name', 'id');
    }

    private function hrRule(?Employee $employee = null): array
    {
        return ['nullable', 'integer', Rule::in($this->hrPeople()->keys()->push($employee?->hr_id)->filter()), Rule::notIn(array_filter([$employee?->id]))];
    }

    private function canLink(Request $request): bool
    {
        return $request->user()->can(Permission::COMPANY_ADMIN->value);
    }

    /**
     * An employee can only have a login of the same company.
     */
    private function ownLogin(): Exists
    {
        return Rule::exists('users', 'id')->where('company_id', CurrentCompany::id());
    }

    private function freeLogins(?Employee $employee = null)
    {
        $linked = Employee::withoutGlobalScope('company')->whereNotNull('user_id')
            ->when($employee?->user_id, fn ($q, $id) => $q->where('user_id', '!=', $id))
            ->select('user_id');

        return User::where('company_id', CurrentCompany::id())->whereNotIn('id', $linked)->orderBy('name')->get(['id', 'name', 'username']);
    }

    private function formData(Request $request, Employee $employee): array
    {
        return [
            'employee' => $employee,
            'departments' => Department::orderBy('name')->pluck('name', 'id'),
            'designations' => Designation::orderBy('name')->pluck('name', 'id'),
            'shifts' => Shift::orderBy('name')->pluck('name', 'id'),
            'managers' => Employee::whereNull('left_on')->whereKeyNot($employee->id ?? 0)->orderBy('name')->pluck('name', 'id'),
            // Someone already in charge stays selectable, even if their role has changed since
            'hrPeople' => $this->seesAll($request)
                ? $this->hrPeople()->union($employee->hr ? [$employee->hr_id => $employee->hr->name] : [])->forget($employee->id ?? 0)
                : null,
            'logins' => $this->canLink($request) ? $this->freeLogins($employee)->mapWithKeys(fn (User $u) => [$u->id => "{$u->name} ({$u->username})"]) : null,
        ];
    }

    private function validated(Request $request, ?Employee $employee = null): array
    {
        $companyId = CurrentCompany::id();
        $own = fn (string $table) => ['nullable', 'integer', Rule::exists($table, 'id')->where('company_id', $companyId)];

        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:30', Rule::unique('hr_employees')->where('company_id', $companyId)->ignore($employee)],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'department_id' => $own('hr_departments'),
            'designation_id' => $own('hr_designations'),
            'shift_id' => $own('hr_shifts'),
            'manager_id' => [...$own('hr_employees'), Rule::notIn([$employee?->id])],
            'joined_on' => ['required', 'date_format:Y-m-d', ...($employee?->left_on ? ['before_or_equal:'.$employee->left_on] : [])],
        ];

        if ($this->seesAll($request)) {
            $rules['hr_id'] = $this->hrRule($employee);
        }
        if ($this->canLink($request)) {
            $rules['user_id'] = ['nullable', 'integer', $this->ownLogin(), Rule::unique('hr_employees', 'user_id')->ignore($employee)];
        }

        return $request->validate($rules, ['user_id.unique' => 'This login already belongs to another employee.']);
    }
}
