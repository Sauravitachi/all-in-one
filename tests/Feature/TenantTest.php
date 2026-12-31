<?php

use App\Livewire\ChatWindow;
use App\Models\Call;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Services\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');

    foreach (App\Constants\Permission::cases() as $permission) {
        Permission::findOrCreate($permission->value);
    }
    $super = Spatie\Permission\Models\Role::findOrCreate('Super Admin');
    $super->givePermissionTo(Permission::all());
    DB::table('roles')->where('id', $super->id)->update(['module' => 'platform']);
    App\Models\Setting::updateOrCreate(['key' => 'panel_login'], ['value' => 1, 'tag' => 'login']);

    $this->velantrio = Company::create(['name' => 'Velantrio', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms', 'crm', 'legacy']]);
    $this->freight = Company::create(['name' => 'Freightline', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms']]);
    $this->zen = Company::create(['name' => 'Zenhook', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms']]);

    $this->cases = companyRole($this->velantrio, 'Admin', ['admin_panel', 'scam:list', 'scam:update', 'customer:list', 'user:list', 'user:update', 'user:delete', 'change_all_users_password', 'dashboard:user_stats']);
    $this->driver = companyRole($this->freight, 'Driver', ['admin_panel']);
    $this->zenStaff = companyRole($this->zen, 'Staff', ['admin_panel']);
    $this->admin = Role::where('name', 'Company Admin')->sole();

    $this->owner = person('owner', $this->velantrio, Role::where('name', 'Super Admin')->sole());
    $this->manager = person('manager', $this->velantrio, $this->cases);
    $this->fAdmin = person('fadmin', $this->freight, $this->admin);
    $this->fDriver = person('fdriver', $this->freight, $this->driver);
    $this->zAdmin = person('zadmin', $this->zen, $this->admin);
    $this->zPerson = person('zperson', $this->zen, $this->zenStaff);
});

function companyRole(?Company $company, string $name, array $permissions): Role
{
    $role = new Role(['name' => $name]);
    $role->company_id = $company?->id;
    $role->save();

    return $role->givePermissionTo($permissions);
}

function person(string $username, ?Company $company, Role $role): User
{
    $user = User::factory()->create(['company_id' => $company?->id, 'name' => ucfirst($username), 'username' => $username, 'phone_number' => fake()->unique()->numerify('98########'), 'status' => true]);

    return $user->assignRole($role->id);
}

function userForm(Role $role, array $extra = []): array
{
    return ['name' => 'New Person', 'username' => 'newperson', 'email' => 'new@example.com', 'phone_number' => '9812345678', 'password' => 'secret-123', 'confirm_password' => 'secret-123', 'role' => $role->id, ...$extra];
}

function listed($test, string $route, array $query = []): array
{
    return $test->withHeader('X-Requested-With', 'XMLHttpRequest')->getJson(route($route, ['draw' => 1, 'length' => 100, ...$query]))->assertOk()->json('data');
}

test('each company lists only its own people', function () {
    expect(array_column(listed($this->actingAs($this->fAdmin), 'admin.users.index'), 'username'))->toEqualCanonicalizing(['fadmin', 'fdriver']);
    expect(array_column(listed($this->actingAs($this->zAdmin), 'admin.users.index'), 'username'))->toEqualCanonicalizing(['zadmin', 'zperson']);
    expect(array_column(listed($this->actingAs($this->manager), 'admin.users.index'), 'username'))->toEqualCanonicalizing(['owner', 'manager']);
    expect(listed($this->actingAs($this->owner), 'admin.users.index'))->toHaveCount(6);
    expect(listed($this, 'admin.users.index', ['filter_company' => $this->zen->id]))->toHaveCount(2);

    // Filters with "or" inside must not open the list up
    expect(listed($this->actingAs($this->fAdmin), 'admin.users.index', ['filter_logged_in' => 0]))->toHaveCount(2);
    expect(listed($this, 'admin.users.index', ['filter_role' => $this->zenStaff->id]))->toBe([]);
});

test('typing another company\'s address finds nothing', function () {
    $this->actingAs($this->fAdmin);

    foreach ([$this->zPerson, $this->owner] as $target) {
        $this->get(route('admin.users.show', $target))->assertNotFound();
        $this->get(route('admin.users.edit', $target))->assertNotFound();
        $this->putJson(route('admin.users.update', $target), userForm($this->driver))->assertNotFound();
        $this->postJson(route('admin.users.change-status', $target), ['status' => 0])->assertNotFound();
        $this->postJson(route('admin.users.change-password', $target), ['super' => 1, 'new_password' => 'hacked-123', 'confirm_new_password' => 'hacked-123'])->assertNotFound();
        $this->deleteJson(route('admin.users.destroy', $target))->assertNotFound();
    }

    foreach (['show', 'edit'] as $page) {
        $this->get(route("admin.roles.$page", $this->zenStaff))->assertNotFound();
    }
    $this->putJson(route('admin.roles.update', $this->zenStaff), ['name' => 'X'])->assertNotFound();
    $this->deleteJson(route('admin.roles.destroy', $this->zenStaff))->assertNotFound();

    expect($this->zPerson->fresh()->status)->toBeTrue();
});

test('people chat, call and meet only inside their company', function () {
    $chat = Livewire::actingAs($this->fDriver)->test(ChatWindow::class)->assertSee('Fadmin')->assertDontSee('Zadmin')->assertDontSee('Owner');
    $chat->call('selectUser', $this->zPerson->id)->call('sendMessage', 'Hello')->assertReturned(false);
    expect(DB::table('messages')->count())->toBe(0);
    $chat->call('selectUser', $this->fAdmin->id)->call('sendMessage', 'Hello')->assertReturned(true);

    // The owner sees every company in the lists, but talks only inside their own
    Livewire::actingAs($this->owner)->test(ChatWindow::class)->assertSee('Manager')->assertDontSee('Fadmin');

    foreach ([[$this->fDriver, $this->zPerson], [$this->owner, $this->fDriver]] as [$from, $to]) {
        $this->actingAs($from)->postJson(route('admin.calls.store'), ['user_id' => $to->id, 'type' => 'voice'])->assertUnprocessable();
        $this->postJson(route('admin.meetings.store'), ['title' => 'X', 'type' => 'video', 'scheduled_at' => now()->addHour()->toIso8601String(), 'duration_minutes' => 30, 'participants' => [$to->id]])->assertUnprocessable();
        $this->get(route('admin.meetings.index'))->assertOk()->assertDontSee($to->name);
    }
    expect(Call::count())->toBe(0);

    $this->actingAs($this->fDriver)->postJson(route('admin.calls.store'), ['user_id' => $this->fAdmin->id, 'type' => 'voice'])->assertOk();
    $this->actingAs($this->zPerson)->get(route('admin.calls.room', Call::sole()))->assertStatus(404);
});

test('a company admin adds people to their own company, whatever they send', function () {
    $this->actingAs($this->fAdmin)->get(route('admin.users.create'))->assertOk()->assertSee('Driver')->assertSee('HR Manager')->assertDontSee('Super Admin')->assertDontSee('Zenhook');
    $this->postJson(route('admin.users.store'), userForm($this->driver, ['company_id' => $this->zen->id]))->assertOk();

    $user = User::where('username', 'newperson')->sole();
    expect($user->company_id)->toBe($this->freight->id)->and($user->roles->sole()->id)->toBe($this->driver->id);
    $this->get(route('admin.users.edit', $user))->assertOk();
    $this->putJson(route('admin.users.update', $user), userForm($this->admin, ['name' => 'Renamed']))->assertOk();
    expect($user->fresh()->name)->toBe('Renamed')->and($user->fresh()->isCompanyAdmin())->toBeTrue();

    foreach ([$this->zenStaff, $this->cases, Role::withoutGlobalScopes()->where('name', 'Super Admin')->sole()] as $role) {
        $this->postJson(route('admin.users.store'), userForm($role, ['username' => 'other', 'email' => 'o@example.com']))->assertJsonValidationErrors('role');
        $this->putJson(route('admin.users.update', $user), userForm($role))->assertJsonValidationErrors('role');
    }
});

test('a company makes its own roles, limited to what it has', function () {
    $this->actingAs($this->fAdmin)->get(route('admin.roles.create'))->assertOk()->assertSee('hr_leave:manage')->assertDontSee('scam:list')->assertDontSee('company:manage')->assertDontSee('login_as_user');

    // The same name as Zenhook's role is fine; a shared role's name is not
    $this->postJson(route('admin.roles.store'), ['name' => 'Staff', 'permissions' => ['admin_panel', 'hr_leave:manage'], 'company_id' => $this->zen->id])->assertOk();
    $role = Role::where('name', 'Staff')->where('company_id', $this->freight->id)->sole();
    expect($role->permissions->pluck('name')->all())->toEqualCanonicalizing(['admin_panel', 'hr_leave:manage']);
    foreach (['Staff', 'Super Admin', 'Company Admin'] as $name) {
        $this->postJson(route('admin.roles.store'), ['name' => $name])->assertJsonValidationErrors('name');
    }
    foreach (['scam:list', 'company:manage', 'permission:update', 'telescope'] as $permission) {
        $this->postJson(route('admin.roles.store'), ['name' => 'Sneaky', 'permissions' => [$permission]])->assertJsonValidationErrors('permissions.0');
    }
    $this->postJson(route('admin.roles.store'), ['name' => 'Sneaky', 'user_creatable_roles' => [$this->zenStaff->id]])->assertJsonValidationErrors('user_creatable_roles.0');

    $this->putJson(route('admin.roles.update', $role), ['name' => 'Staff 2', 'permissions' => ['admin_panel']])->assertOk();
    $this->get(route('admin.roles.show', $role))->assertOk();
    $this->get(route('admin.roles.edit', $role))->assertOk();

    // Shared roles can be used but not changed
    $this->get(route('admin.roles.edit', $this->admin))->assertForbidden();
    $this->putJson(route('admin.roles.update', $this->admin), ['name' => 'Company Admin', 'permissions' => []])->assertForbidden();
    $this->deleteJson(route('admin.roles.destroy', $this->admin))->assertForbidden();

    expect(array_column(listed($this, 'admin.roles.index'), 'name'))->toEqualCanonicalizing(['Company Admin', 'HR Manager', 'HR Executive', 'Driver', 'Staff 2']);
});

test('a role cannot give what the company does not have', function () {
    $this->driver->givePermissionTo(Permission::all());
    $driver = User::find($this->fDriver->id);

    expect($driver->can('scam:list'))->toBeFalse()
        ->and($driver->can('company:manage'))->toBeFalse()
        ->and($driver->can('telescope'))->toBeFalse()
        ->and($driver->can('hr_employee:manage'))->toBeTrue()
        ->and($driver->isPlatformOwner())->toBeFalse();

    // Nor does a company role named like the owner's
    $fake = companyRole($this->freight, 'Super Admin', ['admin_panel']);
    expect(person('fake', $this->freight, $fake)->isPlatformOwner())->toBeFalse();
});

test('every page of another module is closed to a company, even with every permission', function () {
    $this->driver->givePermissionTo(Permission::all());
    $this->actingAs(User::find($this->fDriver->id));
    $checked = 0;

    foreach (Route::getRoutes() as $route) {
        $name = (string) $route->getName();
        if (! str_starts_with($name, 'admin.') || str_starts_with($name, 'admin.auth.')) {
            continue;
        }
        if (in_array(Tenancy::routeModule($name), [Tenancy::CRM, Tenancy::LEGACY, Tenancy::PLATFORM], true)) {
            $method = $route->methods()[0];
            $url = '/'.preg_replace('/\{[^}]+\}/', '1', str_replace('{type}', 'sales', $route->uri()));
            expect([$name, $this->json($method, $url)->status()])->toBe([$name, 403]);
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(100);
    foreach (['admin.scams.index', 'admin.customers.index', 'admin.reports.user-case-report', 'admin.settings.business', 'admin.hr.companies.index', 'admin.permissions.index', 'admin.server.phpinfo'] as $name) {
        $this->get(route($name))->assertForbidden();
    }
    $this->getJson('/api/scam-status-report')->assertForbidden();
});

test('the company pages open and show the company\'s own name', function () {
    foreach ([$this->fAdmin, $this->fDriver] as $user) {
        $this->actingAs($user)->get(route('admin.home'))->assertOk()->assertSee('Freightline')->assertDontSee('Manage Sales')->assertDontSee('Zenhook');
        foreach (['admin.chat', 'admin.meetings.index', 'admin.hr.my.index', 'admin.profile.index', 'admin.account-settings.index'] as $page) {
            $this->get(route($page))->assertOk();
        }
    }
    $this->actingAs($this->fAdmin);
    foreach (['admin.users.index', 'admin.roles.index', 'admin.user-activities.index', 'admin.hr.employees.index', 'admin.hr.setup.index', 'admin.company.edit', 'admin.preferences.index'] as $page) {
        $this->get(route($page))->assertOk();
    }
});

test('activity shows only the company\'s own people', function () {
    $this->actingAs($this->zAdmin)->get(route('admin.users.index'));
    $this->actingAs($this->fAdmin)->get(route('admin.roles.index'));

    $rows = listed($this, 'admin.user-activities.index');
    expect($rows)->not->toBeEmpty()->and(array_unique(array_column($rows, 'causer_id')))->toBe([$this->fAdmin->id]);
    expect(listed($this, 'admin.user-activities.index', ['filter_user_id' => $this->zAdmin->id]))->toBe([]);
});

test('employees can only be linked to logins of the same company', function () {
    $this->actingAs($this->fAdmin)->get(route('admin.hr.employees.index'))->assertOk()->assertSee('Fdriver')->assertDontSee('Zperson');
    $this->post(route('admin.hr.employees.import'), ['users' => [$this->zPerson->id], 'joined_on' => '2026-12-01'])->assertSessionHasErrors('users.0');
    $this->post(route('admin.hr.employees.store'), ['name' => 'X', 'joined_on' => '2026-12-01', 'user_id' => $this->zPerson->id])->assertSessionHasErrors('user_id');
    $this->post(route('admin.hr.employees.import'), ['users' => [$this->fDriver->id], 'joined_on' => '2026-12-01'])->assertSessionHasNoErrors();

    expect(DB::table('hr_employees')->get(['user_id', 'company_id'])->map(fn ($e) => (array) $e)->all())->toBe([['user_id' => $this->fDriver->id, 'company_id' => $this->freight->id]]);
    $this->actingAs($this->zAdmin)->get(route('admin.hr.employees.index'))->assertDontSee('Fdriver');
});

test('a company without HRMS does not see it', function () {
    $this->freight->update(['modules' => []]);

    $this->actingAs(User::find($this->fAdmin->id))->get(route('admin.home'))->assertOk()->assertDontSee('HRMS');
    $this->get(route('admin.hr.my.index'))->assertForbidden();
    $this->get(route('admin.hr.employees.index'))->assertForbidden();
    expect(array_column(listed($this, 'admin.roles.index'), 'name'))->not->toContain('HR Manager');
});

test('switching a company off signs its people out at once and only them', function () {
    $signIn = fn (User $user) => $this->postJson(route('admin.auth.handle-login'), ['identifier' => $user->username, 'password' => 'password']);

    $signIn($this->fDriver)->assertOk();
    $this->get(route('admin.home'))->assertOk();
    $this->freight->update(['is_active' => false]);
    $this->app['auth']->forgetGuards();
    $this->get(route('admin.home'))->assertRedirect(route('admin.auth.login'));
    $this->assertGuest();
    $signIn($this->fDriver)->assertUnprocessable()->assertJsonFragment(['Your company\'s account is not active.']);
    $signIn($this->zPerson)->assertOk();
});

test('the owner manages companies, and company admins cannot', function () {
    $this->actingAs($this->owner)->get(route('admin.hr.companies.index'))->assertOk()->assertSee('Zenhook')->assertSee('ScamFree website');
    $this->post(route('admin.hr.companies.store'), ['name' => 'Third', 'timezone' => 'Asia/Kolkata', 'modules' => ['legacy']])->assertSessionHasErrors('modules.0');
    $this->post(route('admin.hr.companies.store'), ['name' => 'Third', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms']])->assertSessionHasNoErrors();
    $third = Company::where('name', 'Third')->sole();
    expect($third->is_active)->toBeTrue()->and($third->modules)->toBe(['hrms']);

    $this->get(route('admin.users.create', ['company_id' => $third->id]))->assertOk()->assertSee('Company Admin')->assertDontSee('Driver');
    $this->postJson(route('admin.users.store'), userForm($this->driver, ['company_id' => $third->id]))->assertJsonValidationErrors('role');
    $this->postJson(route('admin.users.store'), userForm($this->admin))->assertUnprocessable();
    $this->postJson(route('admin.users.store'), userForm($this->admin, ['company_id' => $third->id]))->assertOk();
    expect(User::where('username', 'newperson')->sole()->company_id)->toBe($third->id);

    // Saving keeps the case CRM where it is, and can switch a company off
    $this->put(route('admin.hr.companies.update', $this->velantrio), ['name' => 'Velantrio', 'timezone' => 'Asia/Kolkata', 'is_active' => 1])->assertSessionHasNoErrors();
    expect($this->velantrio->fresh()->modules)->toBe(['legacy']);
    $this->put(route('admin.hr.companies.update', $third), ['name' => 'Third', 'timezone' => 'Asia/Kolkata', 'is_active' => 0, 'modules' => ['hrms']])->assertSessionHasNoErrors();
    expect($third->fresh()->is_active)->toBeFalse();

    foreach (['admin.home', 'admin.users.index', 'admin.roles.index', 'admin.roles.create', 'admin.company.edit'] as $page) {
        $this->get(route($page))->assertOk();
    }
    $this->get(route('admin.users.edit', $this->fAdmin))->assertOk()->assertSee('Freightline');

    $this->actingAs($this->fAdmin)->post(route('admin.hr.companies.store'), ['name' => 'Mine', 'timezone' => 'Asia/Kolkata'])->assertForbidden();
    $this->post(route('admin.hr.companies.switch', $this->zen))->assertForbidden();
});

test('nobody below them can take over an owner or a company admin', function () {
    $password = ['super' => 1, 'new_password' => 'hacked-123', 'confirm_new_password' => 'hacked-123'];

    // This manager may change every password in their company, where the owner's login also is
    $this->actingAs($this->manager);
    $this->postJson(route('admin.users.change-password', $this->owner), $password)->assertForbidden();
    $this->postJson(route('admin.users.change-status', $this->owner), ['status' => 0])->assertForbidden();
    $this->putJson(route('admin.users.update', $this->owner), userForm($this->cases))->assertUnprocessable();
    $this->deleteJson(route('admin.users.destroy', $this->owner))->assertForbidden();

    // Someone without the right cannot change another person's password with their own
    $this->actingAs($this->fDriver)->postJson(route('admin.users.change-password', $this->fAdmin), ['current_password' => 'password', 'new_password' => 'hacked-123', 'confirm_new_password' => 'hacked-123']);
    expect(Hash::check('password', $this->fAdmin->fresh()->password))->toBeTrue();
    $this->postJson(route('admin.users.change-status', $this->fAdmin), ['status' => 0])->assertForbidden();

    $this->actingAs($this->fAdmin)->postJson(route('admin.users.change-password', $this->fDriver), $password)->assertOk();
});

test('a company changes its own name and logo', function () {
    $save = fn (array $extra = []) => $this->actingAs($this->fAdmin)->put(route('admin.company.update'), ['name' => 'Freightline Ltd', 'timezone' => 'Asia/Kolkata', ...$extra]);

    $save(['logo' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])->assertSessionHasErrors('logo');
    $save(['name' => 'Zenhook'])->assertSessionHasErrors('name');
    $save(['logo' => UploadedFile::fake()->image('logo.png'), 'modules' => ['legacy'], 'is_active' => 0])->assertSessionHasNoErrors();
    $company = $this->freight->fresh();
    expect([$company->name, $company->modules, $company->is_active])->toBe(['Freightline Ltd', ['hrms'], true]);
    Storage::disk('public')->assertExists($company->logo_path);
    $this->app['auth']->forgetGuards();
    $this->actingAs(User::find($this->fDriver->id))->get(route('admin.home'))->assertSee($company->logo_url);
    $this->get(route('admin.company.edit'))->assertForbidden();

    $save(['remove_logo' => 1]);
    Storage::disk('public')->assertMissing($company->logo_path);
    expect($this->zen->fresh()->name)->toBe('Zenhook');
});

test('a login cannot move to another company', function () {
    expect(fn () => $this->fDriver->forceFill(['company_id' => $this->zen->id])->save())->toThrow(LogicException::class);
});
