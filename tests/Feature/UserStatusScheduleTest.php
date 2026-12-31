<?php

use App\Constants\Role as RoleName;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function staffUser(string $username, bool $status = true): User
{
    $company = App\Models\Company::firstOrCreate(['name' => 'Cases'], ['timezone' => 'Asia/Kolkata', 'modules' => ['legacy']]);

    return User::factory()->create(['company_id' => $company->id, 'username' => $username, 'phone_number' => fake()->unique()->numerify('98########'), 'status' => $status]);
}

test('the morning job switches on only users the evening job switched off', function () {
    $working = staffUser('working');
    $left = staffUser('left');
    $left->update(['status' => false]);

    $this->artisan('users:update-status inactive')->assertSuccessful();
    expect($working->fresh()->status)->toBeFalse();

    // A second evening run must not lose track of anyone
    $this->artisan('users:update-status inactive')->assertSuccessful();
    $this->artisan('users:update-status active')->assertSuccessful();

    expect($working->fresh()->status)->toBeTrue()
        ->and($working->fresh()->auto_deactivated_at)->toBeNull()
        ->and($left->fresh()->status)->toBeFalse();
});

test('a user switched off by an admin overnight stays off in the morning', function () {
    $admin = staffUser('boss');
    foreach (App\Constants\Permission::cases() as $permission) {
        Permission::findOrCreate($permission->value);
    }
    $admin->assignRole(Role::findOrCreate(RoleName::SUPER_ADMIN->value)->givePermissionTo('admin_panel', 'user:update'));
    $user = staffUser('left');

    $this->artisan('users:update-status inactive')->assertSuccessful();
    expect($admin->fresh()->status)->toBeTrue();

    $this->actingAs($admin)->postJson(route('admin.users.change-status', $user), ['status' => 0])->assertOk();
    $this->artisan('users:update-status active')->assertSuccessful();

    expect($user->fresh()->status)->toBeFalse();
});

test('the evening job leaves other companies alone', function () {
    $company = App\Models\Company::create(['name' => 'Freightline', 'timezone' => 'Asia/Kolkata', 'modules' => ['hrms']]);
    $user = User::factory()->create(['company_id' => $company->id, 'username' => 'night', 'phone_number' => '9800000001', 'status' => true]);

    $this->artisan('users:update-status inactive')->assertSuccessful();

    expect($user->fresh()->status)->toBeTrue();
});
