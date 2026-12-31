<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Role;
use App\Models\Scam;
use App\Models\ScamLead;
use App\Models\ScamSource;
use App\Models\ScamStatus;
use App\Models\ScamType;
use App\Models\User;
use App\Services\CompanySetup;
use App\Services\Hr\CurrentCompany;
use App\Traits\Models\BelongsToCompany;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

/*
 * The migrations do not create every CRM table, so this runs on a MySQL copy of the real structure without data:
 * DB_CONNECTION=mysql DB_DATABASE=aio_test_1 vendor/bin/pest tests/Feature/CrmTenantTest.php
 */
uses(DatabaseTransactions::class);

beforeEach(function () {
    if (! str_starts_with((string) DB::getDatabaseName(), 'aio_test')) {
        $this->markTestSkipped('Needs a MySQL test database named aio_test...');
    }

    foreach (App\Constants\Permission::cases() as $permission) {
        Permission::findOrCreate($permission->value);
    }
    $super = Spatie\Permission\Models\Role::findOrCreate('Super Admin');
    $super->givePermissionTo(Permission::all());
    DB::table('roles')->where('id', $super->id)->update(['module' => 'platform']);

    // On the real system the HR migration gives these
    Role::withoutGlobalScopes()->whereNull('company_id')->where('name', 'Company Admin')->sole()
        ->givePermissionTo('hr_employee:manage', 'role:list', 'role:create');

    $this->home = Company::create(['name' => 'Velantrio', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms', 'crm', 'legacy']]);
    $this->freight = Company::create(['name' => 'Freightline', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms', 'crm']]);
    $this->zen = Company::create(['name' => 'Zenhook', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms', 'crm']]);

    foreach (['home' => 'v', 'freight' => 'f', 'zen' => 'z'] as $key => $letter) {
        $company = $this->$key;
        app(CompanySetup::class)->prepare($company);
        $role = fn (string $name) => Role::withoutGlobalScopes()->where('company_id', $company->id)->where('name', $name)->sole();

        $this->{$letter.'Admin'} = crmUser($letter.'admin', $company, Role::withoutGlobalScopes()->whereNull('company_id')->where('name', 'Company Admin')->sole());
        $this->{$letter.'Sales'} = crmUser($letter.'sales', $company, $role('Sales Executive'));
        $this->{$letter.'Scam'} = CurrentCompany::runFor($company->id, function () use ($letter) {
            // The same phone number everywhere: it must not count as a duplicate of another company's customer
            $customer = Customer::create(['first_name' => 'Client', 'last_name' => strtoupper($letter), 'phone_number' => '9811111111', 'email' => 'client@example.com']);

            return Scam::create(['customer_id' => $customer->id, 'scam_type_id' => ScamType::default(['id'])->id]);
        });
    }
    $this->owner = crmUser('owner', $this->home, Role::withoutGlobalScopes()->where('name', 'Super Admin')->sole());
});

function crmUser(string $username, Company $company, Role $role): User
{
    $user = User::factory()->create(['company_id' => $company->id, 'name' => ucfirst($username), 'username' => $username, 'phone_number' => fake()->unique()->numerify('98########'), 'status' => true]);

    return $user->assignRole($role->id);
}

function rows($test, string $route, array $query = []): array
{
    return $test->withHeader('X-Requested-With', 'XMLHttpRequest')->getJson(route($route, ['draw' => 1, 'length' => 100, ...$query]))->assertOk()->json('data');
}

test('every model belongs to a company or is shared on purpose', function () {
    $shared = [
        // the system itself, or already limited through a person, call or conversation
        'Admin', 'Company', 'Permission', 'Role', 'User', 'Setting', 'State', 'Call', 'CallParticipant', 'CallSignal',
        'Conversation', 'ConversationParticipant', 'Message', 'UserPreference', 'UserSalesTarget', 'Otp',
        // no table in the database: only reachable by the original company
        'AutoScamAssignRecord', 'CronLog', 'Escalation', 'EscalationChat', 'FreezeLog', 'MissedAutoScamAssignRecord', 'ScamAutoAssignScam', 'WhatsappMessageLog',
    ];

    foreach ([...glob(app_path('Models/*.php')), ...glob(app_path('Models/Hr/*.php'))] as $file) {
        $name = basename($file, '.php');
        if (in_array($name, $shared, true)) {
            continue;
        }
        $class = str_contains($file, 'Hr') ? "App\\Models\\Hr\\$name" : "App\\Models\\$name";
        expect([$name, in_array(BelongsToCompany::class, class_uses_recursive($class), true)])->toBe([$name, true]);

        $table = (new $class)->getTable();
        if (Schema::hasTable($table)) {
            expect([$table, Schema::hasColumn($table, 'company_id')])->toBe([$table, true]);
        }
    }
});

test('each company sees only its own customers and leads', function () {
    foreach (['v', 'f', 'z'] as $letter) {
        $this->actingAs($this->{$letter.'Admin'});
        expect(array_column(rows($this, 'admin.customers.index'), 'id'))->toBe([$this->{$letter.'Scam'}->customer_id]);
        expect(array_column(rows($this, 'admin.scams.index'), 'id'))->toBe([$this->{$letter.'Scam'}->id]);
        expect($this->{$letter.'Scam'}->fresh()->is_duplicate)->toBeFalsy();
        expect(ScamStatus::count())->toBe(13)->and(ScamSource::count())->toBe(7);
    }
    // A salesperson sees only leads given to them
    expect(rows($this->actingAs($this->fSales), 'admin.scams.index'))->toBe([]);
});

test('typing another company\'s address finds nothing and changes nothing', function () {
    $this->actingAs($this->fAdmin);
    $scam = $this->zScam;
    $status = ScamStatus::withoutGlobalScope('company')->where('company_id', $this->zen->id)->first();
    $type = ScamType::withoutGlobalScope('company')->where('company_id', $this->zen->id)->first();
    $before = [DB::table('scams')->find($scam->id), DB::table('customers')->find($scam->customer_id)];

    foreach ([['get', 'admin.scams.show', $scam], ['delete', 'admin.scams.destroy', $scam], ['post', 'admin.scams.assign-user', $scam], ['post', 'admin.scams.change-status', $scam],
        ['post', 'admin.scams.update-remark', $scam], ['post', 'admin.scams.upload-scam-files', $scam], ['get', 'admin.customers.show', $scam->customer_id], ['get', 'admin.customers.edit', $scam->customer_id],
        ['delete', 'admin.customers.destroy', $scam->customer_id], ['get', 'admin.scam-statuses.edit', $status], ['delete', 'admin.scam-statuses.destroy', $status], ['get', 'admin.scam-types.edit', $type]] as [$method, $route, $id]) {
        expect([$route, $this->json($method, route($route, $id))->status()])->toBe([$route, 404]);
    }

    expect([DB::table('scams')->find($scam->id), DB::table('customers')->find($scam->customer_id)])->toEqual($before);
});

test('another company\'s records cannot be used in a form', function () {
    $this->actingAs($this->fAdmin);
    $foreign = fn (string $model) => $model::withoutGlobalScope('company')->where('company_id', $this->zen->id)->value('id');

    $this->postJson(route('admin.scams.store'), ['customer_id' => $this->zScam->customer_id])->assertJsonValidationErrors('customer_id');
    $this->postJson(route('admin.scams.store'), ['customer_id' => $this->fScam->customer_id, 'scam_type_id' => $foreign(ScamType::class)])->assertJsonValidationErrors('scam_type_id');
    $this->postJson(route('admin.scams.assign-user', $this->fScam), ['type' => 'sales', 'assignee_id' => $this->zSales->id])->assertJsonValidationErrors('assignee_id');
    $this->postJson(route('admin.scams.change-status', $this->fScam), ['type' => 'sales', 'status_id' => $foreign(ScamStatus::class)])->assertJsonValidationErrors('status_id');
    $this->postJson(route('admin.scams.bulk-assign-users'), ['scams' => [$this->fScam->id], 'sales_assignee_id' => $this->zSales->id])->assertJsonValidationErrors('sales_assignee_id');

    // Lists of ids: other companies' records are skipped
    $this->postJson(route('admin.scams.bulk-assign-users'), ['scams' => [$this->zScam->id, $this->fScam->id], 'sales_assignee_id' => $this->fSales->id]);
    $this->postJson(route('admin.scams.bulk-recycle'), ['scams' => [$this->zScam->id]]);
    expect(DB::table('scams')->where('id', $this->zScam->id)->first(['sales_assignee_id', 'recycled_at']))->toEqual((object) ['sales_assignee_id' => null, 'recycled_at' => null]);
    expect(DB::table('scams')->where('id', $this->fScam->id)->value('sales_assignee_id'))->toBe($this->fSales->id);
});

test('a company works with its leads from start to finish', function () {
    $this->actingAs($this->fAdmin);
    // Zenhook has this phone number too, which is fine
    $this->postJson(route('admin.customers.store'), ['first_name' => 'New', 'last_name' => 'Shipper', 'country_code' => 'in', 'phone_number' => '9822222222'])->assertOk();
    $customer = Customer::where('phone_number', '9822222222')->sole();
    $this->postJson(route('admin.scams.store'), ['customer_id' => $customer->id, 'scam_type_id' => ScamType::value('id'), 'scam_source_id' => ScamSource::value('id')])->assertOk();
    $scam = Scam::where('customer_id', $customer->id)->sole();
    expect($scam->company_id)->toBe($this->freight->id);

    $this->postJson(route('admin.scams.assign-user', $scam), ['type' => 'sales', 'assignee_id' => $this->fSales->id])->assertOk();
    $this->actingAs($this->fSales->fresh());
    expect(array_column(rows($this, 'admin.scams.index'), 'id'))->toBe([$scam->id]);
    $this->get(route('admin.scams.show', $scam))->assertOk()->assertSee('Shipper');
    $this->postJson(route('admin.scams.change-status', $scam), ['type' => 'sales', 'status_id' => ScamStatus::where('slug', 'opened')->value('id')])->assertOk();
    expect($scam->fresh()->salesStatus->slug)->toBe('opened');

    foreach (['scams', 'customers', 'scam_activities', 'scam_status_records', 'scam_assignee_records'] as $table) {
        expect([$table, DB::table($table)->whereNull('company_id')->count()])->toBe([$table, 0]);
    }
});

test('CRM pages open for a company, and its own extras stay with the original company', function () {
    $this->actingAs($this->fAdmin);
    foreach (['home', 'customers.index', 'customers.create', 'scams.index', 'scams.create', 'scam-leads.index', 'scam-leads.create', 'scam-types.index', 'scam-statuses.index', 'scam-statuses.create', 'scam-sources.index',
        'customer-enquiry-statuses.index', 'scam-registration-amounts.index', 'reports.user-case-report', 'reports.scam-status-transition-report', 'settings.business', 'hr.employees.index', 'roles.create'] as $page) {
        expect([$page, $this->get(route("admin.$page"))->status()])->toBe([$page, 200]);
    }
    foreach (['lawyer.index', 'vltrading.index', 'lawyers.index', 'chat-sessions.index', 'settings.chatbot.leads', 'escalations.index'] as $page) {
        expect([$page, $this->get(route("admin.$page"))->status()])->toBe([$page, 403]);
    }
});

test('the website\'s leads go to the original company, even when someone else is signed in elsewhere', function () {
    $this->postJson('/api/scam/lead', ['name' => 'Web Visitor', 'phone_number' => '9833333333'])->assertSuccessful();

    expect(DB::table('scam_leads')->where('phone_number', '9833333333')->value('company_id'))->toBe($this->home->id);
    $this->actingAs($this->fAdmin);
    expect(ScamLead::count())->toBe(0);
});

test('without a company nothing can be read or added', function () {
    expect(Customer::count())->toBe(0)->and(Scam::count())->toBe(0);
    expect(fn () => ScamSource::create(['slug' => 'x', 'title' => 'X']))->toThrow(LogicException::class);
});

test('the owner works in one company at a time', function () {
    $this->actingAs($this->owner);
    expect(array_column(rows($this, 'admin.scams.index'), 'id'))->toBe([$this->vScam->id]);
    $this->post(route('admin.hr.companies.switch', $this->freight))->assertRedirect();
    $this->app['auth']->forgetGuards();
    $this->actingAs($this->owner->fresh());
    expect(array_column(rows($this, 'admin.scams.index'), 'id'))->toBe([$this->fScam->id]);
    $this->withoutHeader('X-Requested-With')->get(route('admin.scams.index'))->assertSee('Freightline')->assertSee('Fsales')->assertDontSee('Zsales');
});

test('business settings and queued work stay in their company', function () {
    $service = App\Services\SettingService::getInstance();
    foreach ([[$this->freight, '09:00'], [$this->zen, '10:00']] as [$company, $time]) {
        CurrentCompany::runFor($company->id, fn () => $service->set('office_start_time', $time, 'business'));
    }
    expect(CurrentCompany::runFor($this->freight->id, fn () => setting('office_start_time')))->toBe('09:00')
        ->and(CurrentCompany::runFor($this->zen->id, fn () => setting('office_start_time')))->toBe('10:00')
        ->and(CurrentCompany::runFor($this->home->id, fn () => setting('office_start_time')))->toBeNull();

    config(['queue.default' => 'database']);
    CurrentCompany::runFor($this->zen->id, function () {
        dispatch(static function () {
            cache()->put('seen', Scam::pluck('id')->all());
        });
    });
    $this->artisan('queue:work --once')->run();
    expect(DB::table('failed_jobs')->value('exception'))->toBeNull();
    expect(cache('seen'))->toBe([$this->zScam->id])->and(CurrentCompany::id())->toBeNull();
});

test('setting a company up again adds nothing twice', function () {
    $count = fn () => [DB::table('scam_statuses')->count(), DB::table('roles')->count(), DB::table('scam_types')->count()];
    $before = $count();
    app(CompanySetup::class)->prepare($this->freight);
    expect($count())->toBe($before);
});
