<?php

use App\Models\Company;
use App\Models\Hr\Attendance;
use App\Models\Hr\Department;
use App\Models\Hr\Employee;
use App\Models\Hr\Holiday;
use App\Models\Hr\Leave;
use App\Models\Hr\LeaveType;
use App\Models\Hr\Shift;
use App\Models\User;
use App\Services\Hr\CurrentCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-09 09:35:00'); // a Wednesday, India time

    foreach (App\Constants\Permission::cases() as $permission) {
        Permission::findOrCreate($permission->value);
    }
    Role::findOrCreate('Super Admin')->givePermissionTo(Permission::all());
    Role::create(['name' => 'Staff'])->givePermissionTo('admin_panel');
    Role::create(['name' => 'HR'])->givePermissionTo('admin_panel', 'hr_employee:manage', 'hr_attendance:manage', 'hr_leave:manage', 'hr_setup:manage');

    $this->owner = login('Owner', 'Super Admin');
    $this->acme = Company::create(['name' => 'Acme', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms']]);
    $this->other = Company::create(['name' => 'Other', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms']]);
    $this->owner->forceFill(['company_id' => $this->acme->id])->save();

    inCompany($this, $this->acme, function () {
        $this->day = Shift::create(['name' => 'Day', 'starts_at' => '09:30', 'ends_at' => '18:30', 'grace_minutes' => 10, 'weekly_off' => [0]]);
        $this->night = Shift::create(['name' => 'Night', 'starts_at' => '22:00', 'ends_at' => '07:00', 'grace_minutes' => 10, 'weekly_off' => [0]]);
        $this->casual = LeaveType::create(['name' => 'Casual', 'days_per_year' => 3, 'is_paid' => true]);
        $this->boss = staff('Boss', 'Staff', $this->day);
        $this->asha = staff('Asha', 'Staff', $this->day, $this->boss);
        $this->hr = staff('Hema', 'HR', $this->day);
    });
    inCompany($this, $this->other, fn () => $this->outsider = staff('Outsider', 'HR'));
});

function login(string $name, string $role, ?Company $company = null): User
{
    $user = User::factory()->create(['company_id' => $company?->id, 'name' => $name, 'username' => strtolower($name), 'phone_number' => fake()->unique()->numerify('98########'), 'status' => true]);

    return $user->assignRole($role);
}

function inCompany($test, Company $company, Closure $callback): void
{
    $test->actingAs($test->owner);
    CurrentCompany::use($company->id);
    $callback->call($test);
}

function staff(string $name, string $role, ?Shift $shift = null, ?Employee $manager = null): Employee
{
    $employee = new Employee(['code' => $name, 'name' => $name, 'shift_id' => $shift?->id, 'manager_id' => $manager?->id, 'joined_on' => '2026-12-01']);
    $employee->user_id = login($name, $role, CurrentCompany::get())->id;
    $employee->save();

    return $employee;
}

/** Act as an employee's login, or as a user. */
function by($test, Employee|User $who)
{
    return $test->actingAs($who instanceof User ? $who : User::withoutGlobalScopes()->find($who->user_id));
}

function askLeave($test, Employee $who, string $from, string $to, array $extra = [])
{
    return by($test, $who)->post(route('admin.hr.my.leaves.store'), ['leave_type_id' => $test->casual->id, 'starts_on' => $from, 'ends_on' => $to, 'reason' => 'Family', ...$extra]);
}

function register($test, Employee $who, string $month = '2026-12'): array
{
    return by($test, $who)->get(route('admin.hr.my.index', ['month' => $month]))->assertOk()->viewData('row');
}

test('every HRMS page opens for the owner and HR, and staff only see their own page', function () {
    $pages = ['employees.index', 'employees.create', 'attendance.index', 'leaves.index', 'setup.index'];

    foreach ($pages as $page) {
        by($this, $this->owner)->get(route("admin.hr.$page"))->assertOk();
        by($this, $this->hr)->get(route("admin.hr.$page"))->assertOk();
        by($this, $this->asha)->get(route("admin.hr.$page"))->assertForbidden();
    }

    by($this, $this->owner)->get(route('admin.hr.companies.index'))->assertOk()->assertSee('Acme');
    by($this, $this->hr)->get(route('admin.hr.companies.index'))->assertForbidden();
    by($this, $this->hr)->get(route('admin.hr.employees.edit', $this->asha))->assertOk()->assertSee('Asha');
    by($this, $this->asha)->get(route('admin.hr.my.index'))->assertOk()->assertSee('Check in');
    by($this, $this->owner)->get(route('admin.hr.my.index'))->assertOk()->assertSee('not linked');
});

test('the owner is asked to add a company when there is none, and can then add one', function () {
    DB::table('hr_employees')->update(['manager_id' => null]);
    DB::table('users')->update(['company_id' => null]);
    $this->owner->refresh();
    foreach (['hr_employees', 'hr_shifts', 'hr_leave_types', 'companies'] as $table) {
        DB::table($table)->delete();
    }

    by($this, $this->owner)->get(route('admin.hr.employees.index'))->assertRedirect(route('admin.hr.companies.index'));
    $this->post(route('admin.hr.companies.store'), ['name' => 'New Co', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms']])->assertRedirect(route('admin.users.create', ['company_id' => Company::value('id')]));
    $this->get(route('admin.hr.setup.index'))->assertOk()->assertSee('New Co');
});

test('one company cannot see or change another company\'s records', function () {
    by($this, $this->outsider)->get(route('admin.hr.employees.index'))->assertSee('Outsider')->assertDontSee('Asha');
    $this->get(route('admin.hr.employees.edit', $this->asha->id))->assertNotFound();
    $this->post(route('admin.hr.employees.leave', $this->asha->id), ['left_on' => '2026-12-09'])->assertNotFound();
    $this->put(route('admin.hr.setup.update', ['shifts', $this->day->id]), ['name' => 'Hacked'])->assertNotFound();
    $this->delete(route('admin.hr.setup.destroy', ['shifts', $this->night->id]))->assertNotFound();
    $this->post(route('admin.hr.attendance.store'), ['employee_id' => $this->asha->id, 'date' => '2026-12-08', 'status' => 'absent'])->assertNotFound();
    $this->post(route('admin.hr.companies.switch', $this->acme))->assertForbidden();

    // Another company's shift or manager cannot be attached either
    $this->post(route('admin.hr.employees.store'), ['name' => 'X', 'joined_on' => '2026-12-01', 'shift_id' => $this->day->id])->assertSessionHasErrors('shift_id');
    $this->post(route('admin.hr.employees.store'), ['name' => 'X', 'joined_on' => '2026-12-01', 'manager_id' => $this->boss->id])->assertSessionHasErrors('manager_id');

    askLeave($this, $this->asha, '2026-12-10', '2026-12-10')->assertSessionHasNoErrors();
    $leave = DB::table('hr_leaves')->value('id');
    by($this, $this->outsider)->post(route('admin.hr.leaves.decide', $leave), ['decision' => 'approve'])->assertNotFound();
    expect(DB::table('hr_leaves')->value('status'))->toBe('pending');
});

test('without a company nothing is readable and nothing can be created', function () {
    $this->actingAs(login('Nobody', 'HR'));

    expect(Employee::count())->toBe(0)->and(Shift::count())->toBe(0);
    expect(fn () => Department::create(['name' => 'X']))->toThrow(LogicException::class);
    $this->get(route('admin.hr.employees.index'))->assertRedirect(route('admin.auth.login'));
});

test('the owner can switch company', function () {
    by($this, $this->owner)->get(route('admin.hr.employees.index'))->assertSee('Asha');
    $this->post(route('admin.hr.companies.switch', $this->other))->assertRedirect();
    $this->get(route('admin.hr.employees.index'))->assertSee('Outsider')->assertDontSee('Asha');
});

test('check in and check out record lateness and hours, once a day', function () {
    by($this, $this->asha)->post(route('admin.hr.my.check-in'))->assertSessionHasNoErrors();
    $this->post(route('admin.hr.my.check-in'))->assertSessionHasErrors('hr');
    $this->travelTo('2026-12-09 18:35:00');
    $this->post(route('admin.hr.my.check-out'))->assertSessionHasNoErrors();
    $this->post(route('admin.hr.my.check-out'))->assertSessionHasErrors('hr');
    $this->post(route('admin.hr.my.check-in'))->assertSessionHasErrors('hr');

    $row = DB::table('hr_attendances')->sole();
    expect([$row->date, $row->status, $row->worked_minutes, $row->late_minutes, $row->company_id])->toBe(['2026-12-09', 'present', 540, 0, $this->acme->id]);

    // 45 minutes late, and gone after two hours
    $this->travelTo('2026-12-10 10:15:00');
    $this->post(route('admin.hr.my.check-in'));
    $this->travelTo('2026-12-10 12:15:00');
    $this->post(route('admin.hr.my.check-out'));
    $row = DB::table('hr_attendances')->where('date', '2026-12-10')->sole();
    expect([$row->status, $row->late_minutes])->toBe(['half_day', 45]);
});

test('a night shift belongs to the day it started', function () {
    DB::table('hr_employees')->where('id', $this->asha->id)->update(['shift_id' => $this->night->id]);
    $this->travelTo('2026-12-09 22:05:00');
    by($this, $this->asha)->post(route('admin.hr.my.check-in'));
    $this->travelTo('2026-12-10 07:00:00');
    $this->post(route('admin.hr.my.check-out'));

    // Arriving after midnight is late for yesterday's shift
    $this->travelTo('2026-12-11 00:30:00');
    $this->post(route('admin.hr.my.check-in'));

    $rows = DB::table('hr_attendances')->orderBy('date')->get();
    expect($rows->pluck('date')->all())->toBe(['2026-12-09', '2026-12-10'])
        ->and($rows->pluck('late_minutes')->all())->toBe([0, 150])
        ->and($rows[0]->worked_minutes)->toBe(535);
});

test('the register shows absences, weekly offs, holidays and leave', function () {
    inCompany($this, $this->acme, fn () => Holiday::create(['name' => 'Founders day', 'date' => '2026-12-03']));
    askLeave($this, $this->asha, '2026-12-04', '2026-12-04')->assertSessionHasNoErrors();
    by($this, $this->boss)->post(route('admin.hr.my.team-leaves.decide', DB::table('hr_leaves')->value('id')), ['decision' => 'approve']);
    by($this, $this->hr)->post(route('admin.hr.attendance.store'), ['employee_id' => $this->asha->id, 'date' => '2026-12-02', 'status' => 'present', 'checked_in' => '09:30', 'checked_out' => '18:30'])->assertSessionHasNoErrors();

    $row = register($this, $this->asha);
    $codes = array_map(fn ($day) => $day['code'], array_slice($row['days'], 0, 10));

    expect(array_values($codes))->toBe(['A', 'P', 'H', 'L', 'A', 'WO', 'A', 'A', '', ''])
        ->and($row['totals'])->toBe(['present' => 1, 'leave' => 1, 'absent' => 4, 'late' => 0]);
    expect(implode('', array_column(register($this, $this->asha, '2026-11')['days'], 'code')))->toBe('');
});

test('HR corrections follow the rules', function () {
    $mark = fn (array $data) => by($this, $this->hr)->post(route('admin.hr.attendance.store'), ['employee_id' => $this->asha->id, 'date' => '2026-12-08', 'status' => 'present', ...$data]);

    $mark(['date' => '2026-12-10'])->assertSessionHasErrors('hr');
    $mark(['date' => '2026-11-30'])->assertSessionHasErrors('hr');
    $mark(['checked_out' => '18:00'])->assertSessionHasErrors('hr');
    $mark(['date' => '2026-12-09', 'checked_in' => '09:00', 'checked_out' => '18:00'])->assertSessionHasErrors('hr');
    expect(DB::table('hr_attendances')->count())->toBe(0);

    $mark(['checked_in' => '10:00', 'checked_out' => '18:00'])->assertSessionHasNoErrors();
    $mark(['status' => 'absent'])->assertSessionHasNoErrors();
    $row = DB::table('hr_attendances')->sole();
    expect([$row->status, $row->checked_in_at, $row->worked_minutes, $row->marked_by])->toBe(['absent', null, 0, $this->hr->user_id]);
});

test('leave counts working days and respects the yearly limit', function () {
    // Saturday to Monday around a weekly off is two days
    askLeave($this, $this->asha, '2026-12-12', '2026-12-14')->assertSessionHasNoErrors();
    expect((float) DB::table('hr_leaves')->value('days'))->toBe(2.0);

    askLeave($this, $this->asha, '2026-12-14', '2026-12-15')->assertSessionHasErrors('hr'); // overlaps
    askLeave($this, $this->asha, '2026-12-16', '2026-12-17')->assertSessionHasErrors('hr'); // only one day left
    askLeave($this, $this->asha, '2026-12-20', '2026-12-20')->assertSessionHasErrors('hr'); // a Sunday
    askLeave($this, $this->asha, '2026-12-31', '2027-01-01')->assertSessionHasErrors('hr'); // two years
    askLeave($this, $this->asha, '2026-11-20', '2026-11-20')->assertSessionHasErrors('hr'); // before joining
    askLeave($this, $this->asha, '2026-12-16', '2026-12-17', ['is_half_day' => 1])->assertSessionHasErrors('hr');
    askLeave($this, $this->asha, '2026-12-16', '2026-12-16', ['is_half_day' => 1])->assertSessionHasNoErrors();
    askLeave($this, $this->asha, '2027-01-04', '2027-01-06')->assertSessionHasNoErrors(); // new year, new balance
    expect(DB::table('hr_leaves')->count())->toBe(3);
});

test('managers and HR decide leave, but never their own', function () {
    askLeave($this, $this->asha, '2026-12-10', '2026-12-10');
    $leave = DB::table('hr_leaves')->value('id');
    expect(User::find($this->boss->user_id)->notifications()->count())->toBe(1);

    by($this, $this->asha)->post(route('admin.hr.my.team-leaves.decide', $leave), ['decision' => 'approve'])->assertNotFound();
    by($this, $this->boss)->get(route('admin.hr.my.index'))->assertSee('Asha');
    $this->post(route('admin.hr.my.team-leaves.decide', $leave), ['decision' => 'approve', 'note' => 'Enjoy'])->assertSessionHasNoErrors();
    $this->post(route('admin.hr.my.team-leaves.decide', $leave), ['decision' => 'reject'])->assertSessionHasErrors('hr');
    expect(DB::table('hr_leaves')->value('status'))->toBe('approved')
        ->and(User::find($this->asha->user_id)->notifications()->count())->toBe(1);

    askLeave($this, $this->hr, '2026-12-10', '2026-12-10');
    $own = DB::table('hr_leaves')->max('id');
    $this->post(route('admin.hr.leaves.decide', $own), ['decision' => 'approve'])->assertForbidden();
    by($this, $this->owner)->get(route('admin.hr.leaves.index'))->assertOk()->assertSee('Hema');
    $this->post(route('admin.hr.leaves.decide', $own), ['decision' => 'reject'])->assertSessionHasNoErrors();
    expect(DB::table('hr_leaves')->where('id', $own)->value('status'))->toBe('rejected');
});

test('approved leave blocks check in, and only HR can cancel it once started', function () {
    askLeave($this, $this->asha, '2026-12-09', '2026-12-09');
    $leave = DB::table('hr_leaves')->value('id');
    by($this, $this->hr)->post(route('admin.hr.leaves.decide', $leave), ['decision' => 'approve'])->assertSessionHasNoErrors();

    by($this, $this->asha)->post(route('admin.hr.my.check-in'))->assertSessionHasErrors('hr');
    $this->post(route('admin.hr.my.leaves.cancel', $leave))->assertSessionHasErrors('hr');
    by($this, $this->hr)->post(route('admin.hr.leaves.cancel', $leave))->assertSessionHasNoErrors();
    by($this, $this->asha)->post(route('admin.hr.my.check-in'))->assertSessionHasNoErrors();
});

test('leaving the company switches off the login and keeps the records', function () {
    askLeave($this, $this->asha, '2026-12-15', '2026-12-15');
    by($this, $this->hr)->post(route('admin.hr.employees.leave', $this->hr), ['left_on' => '2026-12-09'])->assertSessionHasErrors('hr');
    $this->post(route('admin.hr.employees.leave', $this->asha), ['left_on' => '2026-12-08'])->assertSessionHasNoErrors();

    $user = User::find($this->asha->user_id);
    expect($user->status)->toBeFalse()->and($user->auto_deactivated_at)->toBeNull();
    expect(DB::table('hr_leaves')->value('status'))->toBe('cancelled');
    $this->get(route('admin.hr.employees.index')); // shows the success message, which has the name in it
    $this->get(route('admin.hr.employees.index'))->assertDontSee('Asha');
    $this->get(route('admin.hr.employees.index', ['status' => 'left']))->assertSee('Asha');
    $this->actingAs($user)->get(route('admin.hr.my.index'))->assertRedirect(route('admin.auth.login'));
});

test('HR staff cannot link logins or switch off a company manager', function () {
    $spare = login('Spare', 'Staff', $this->acme);
    by($this, $this->hr)->post(route('admin.hr.employees.store'), ['name' => 'Spare', 'joined_on' => '2026-12-01', 'user_id' => $spare->id])->assertSessionHasNoErrors();
    expect(DB::table('hr_employees')->where('name', 'Spare')->value('user_id'))->toBeNull();
    $this->post(route('admin.hr.employees.import'), ['users' => [$spare->id], 'joined_on' => '2026-12-01'])->assertForbidden();

    by($this, $this->owner)->post(route('admin.hr.employees.import'), ['users' => [$this->owner->id, $spare->id], 'joined_on' => '2026-12-01'])->assertSessionHasNoErrors();
    $this->post(route('admin.hr.employees.import'), ['users' => [$spare->id], 'joined_on' => '2026-12-01'])->assertSessionHasErrors();
    $owner = DB::table('hr_employees')->where('user_id', $this->owner->id)->sole();
    expect($owner->code)->toStartWith('EMP');

    by($this, $this->hr)->post(route('admin.hr.employees.leave', $owner->id), ['left_on' => '2026-12-09'])->assertSessionHasErrors('hr');
    expect($this->owner->fresh()->status)->toBeTrue();
    // Saving the form as HR must not remove the login
    $this->put(route('admin.hr.employees.update', $this->asha), ['name' => 'Asha K', 'joined_on' => '2026-12-01'])->assertSessionHasNoErrors();
    expect(DB::table('hr_employees')->where('name', 'Asha K')->value('user_id'))->toBe($this->asha->user_id);
});

test('setup lists can be added, changed and deleted unless in use', function () {
    by($this, $this->hr)->post(route('admin.hr.setup.store', 'departments'), ['name' => 'Sales'])->assertSessionHasNoErrors();
    $this->post(route('admin.hr.setup.store', 'departments'), ['name' => 'Sales'])->assertSessionHasErrors('name');
    $this->post(route('admin.hr.setup.store', 'designations'), ['name' => 'Agent'])->assertSessionHasNoErrors();
    $this->post(route('admin.hr.setup.store', 'holidays'), ['name' => 'New Year', 'date' => '2027-01-01'])->assertSessionHasNoErrors();
    $this->post(route('admin.hr.setup.store', 'leave-types'), ['name' => 'Unpaid', 'days_per_year' => '', 'is_paid' => 0])->assertSessionHasNoErrors();
    $this->put(route('admin.hr.setup.update', ['shifts', $this->night->id]), ['name' => 'Night', 'starts_at' => '21:00', 'ends_at' => '06:00', 'grace_minutes' => 5, 'weekly_off' => ['0', '6']])->assertSessionHasNoErrors();
    expect(json_decode(DB::table('hr_shifts')->where('id', $this->night->id)->value('weekly_off')))->toBe([0, 6]);

    $this->get(route('admin.hr.setup.index'))->assertOk()->assertSee('21:00 to 06:00 next day')->assertSee('No limit, unpaid');
    $this->delete(route('admin.hr.setup.destroy', ['shifts', $this->day->id]))->assertSessionHasErrors('hr');
    $this->delete(route('admin.hr.setup.destroy', ['shifts', $this->night->id]))->assertSessionHasNoErrors();
    $this->post('/admin/hr/setup/users', ['name' => 'x'])->assertNotFound();
});

/** An HR Executive with two people of their own: one by assignment, one who reports to them. */
function hrExecutive($test): void
{
    inCompany($test, $test->acme, function () {
        $this->exec = staff('Esha', 'HR Executive', $this->day);
        $this->mine = staff('Mina', 'Staff', $this->day);
        $this->mine->hr_id = $this->exec->id;
        $this->mine->save();
        $this->report = staff('Rohit', 'Staff', $this->day, $this->exec);
    });
}

test('the HR roles are created with the right permissions', function () {
    $names = fn (string $role) => Role::findByName($role)->permissions->pluck('name')->filter(fn ($name) => str_starts_with($name, 'hr_') || $name === 'company:manage')->sort()->values()->all();

    expect($names('HR Manager'))->toBe(['hr_attendance:manage', 'hr_employee:manage', 'hr_leave:manage', 'hr_setup:manage'])
        ->and($names('HR Executive'))->toBe(['hr_attendance:manage_self', 'hr_employee:manage_self', 'hr_leave:manage_self']);

    $manager = null;
    inCompany($this, $this->acme, function () use (&$manager) {
        $manager = staff('Manav', 'HR Manager');
    });
    by($this, $manager)->get(route('admin.hr.employees.index'))->assertOk()->assertSee('Asha')->assertSee('Boss');
    $this->get(route('admin.hr.setup.index'))->assertOk();
    $this->get(route('admin.hr.companies.index'))->assertForbidden();
});

test('an HR Executive sees only their own employees', function () {
    hrExecutive($this);
    by($this, $this->exec);

    $listed = $this->get(route('admin.hr.employees.index'))->assertOk()->assertSee('My employees')->viewData('employees')->pluck('name')->all();
    expect($listed)->toBe(['Mina', 'Rohit']);
    $attendance = $this->get(route('admin.hr.attendance.index'))->assertOk();
    expect($attendance->viewData('rows')->pluck('employee.name')->all())->toBe(['Mina', 'Rohit'])
        ->and($attendance->viewData('people')->values()->all())->toBe(['Mina', 'Rohit']);
    $this->get(route('admin.hr.setup.index'))->assertForbidden();

    // Nor can they reach anyone else, or themselves, by address
    foreach ([$this->asha, $this->exec] as $other) {
        $this->get(route('admin.hr.employees.edit', $other))->assertNotFound();
        $this->put(route('admin.hr.employees.update', $other), ['name' => 'X', 'joined_on' => '2026-12-01'])->assertNotFound();
        $this->post(route('admin.hr.employees.leave', $other), ['left_on' => '2026-12-09'])->assertNotFound();
        $this->post(route('admin.hr.employees.rejoin', $other))->assertNotFound();
        $this->post(route('admin.hr.attendance.store'), ['employee_id' => $other->id, 'date' => '2026-12-08', 'status' => 'present'])->assertNotFound();
    }
    $this->post(route('admin.hr.attendance.store'), ['employee_id' => $this->mine->id, 'date' => '2026-12-08', 'status' => 'present'])->assertSessionHasNoErrors();
});

test('an HR Executive is in charge of people they add, and cannot hand people over', function () {
    hrExecutive($this);
    by($this, $this->exec)->post(route('admin.hr.employees.store'), ['name' => 'Newbie', 'joined_on' => '2026-12-01', 'hr_id' => $this->hr->id])->assertSessionHasNoErrors();
    expect(DB::table('hr_employees')->where('name', 'Newbie')->value('hr_id'))->toBe($this->exec->id);

    $this->put(route('admin.hr.employees.update', $this->mine), ['name' => 'Mina P', 'joined_on' => '2026-12-01', 'hr_id' => $this->hr->id])->assertSessionHasNoErrors();
    expect(DB::table('hr_employees')->where('name', 'Mina P')->value('hr_id'))->toBe($this->exec->id);

    // Full HR can, but only to someone with an HR role
    by($this, $this->hr)->put(route('admin.hr.employees.update', $this->mine), ['name' => 'Mina', 'joined_on' => '2026-12-01', 'hr_id' => $this->boss->id])->assertSessionHasErrors('hr_id');
    $this->put(route('admin.hr.employees.update', $this->mine), ['name' => 'Mina', 'joined_on' => '2026-12-01', 'hr_id' => $this->hr->id])->assertSessionHasNoErrors();
    by($this, $this->exec)->get(route('admin.hr.employees.edit', $this->mine))->assertNotFound();
});

test('an HR Executive handles leave only for their own employees', function () {
    hrExecutive($this);
    askLeave($this, $this->mine, '2026-12-10', '2026-12-10');
    askLeave($this, $this->asha, '2026-12-10', '2026-12-10');
    askLeave($this, $this->exec, '2026-12-10', '2026-12-10');
    [$mine, $asha, $own] = DB::table('hr_leaves')->orderBy('id')->pluck('id')->all();
    expect(User::find($this->exec->user_id)->notifications()->count())->toBe(1);

    $pending = by($this, $this->exec)->get(route('admin.hr.leaves.index'))->assertOk()->viewData('pending');
    expect($pending->pluck('id')->all())->toBe([$mine]);
    foreach ([$asha, $own] as $id) {
        $this->post(route('admin.hr.leaves.decide', $id), ['decision' => 'approve'])->assertNotFound();
        $this->post(route('admin.hr.leaves.cancel', $id))->assertNotFound();
    }
    $this->post(route('admin.hr.leaves.decide', $mine), ['decision' => 'approve'])->assertSessionHasNoErrors();
    expect(DB::table('hr_leaves')->where('id', $mine)->value('status'))->toBe('approved');
});

test('the self permission gives nothing to a login without an employee record', function () {
    $this->actingAs(login('Loose', 'HR Executive', $this->acme));

    expect($this->get(route('admin.hr.employees.index'))->assertOk()->viewData('employees')->count())->toBe(0);
    $this->get(route('admin.hr.employees.edit', $this->asha))->assertNotFound();
    $this->post(route('admin.hr.employees.store'), ['name' => 'X', 'joined_on' => '2026-12-01'])->assertForbidden();
});
