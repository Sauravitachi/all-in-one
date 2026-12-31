<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Links every login and role to a company, so that several companies can use the system separately.
 */
return new class extends Migration
{
    private array $companyAdmin = [
        'admin_panel', 'company:admin', 'notification_self:list', 'user_preferences',
        'user:list', 'user:create', 'user:update', 'user:delete', 'update_all_users_details', 'change_all_users_password', 'view_all_users_activities',
        'role:list', 'role:create', 'role:update', 'role:delete',
        'hr_setup:manage', 'hr_employee:manage', 'hr_attendance:manage', 'hr_leave:manage',
    ];

    public function up(): void
    {
        $this->addMissingColumns();

        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('is_active')->default(true);
            $table->json('modules')->nullable();
            $table->string('logo_path')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->constrained('companies');
        });

        Schema::table('roles', function (Blueprint $table) {
            // Empty means the role is shared by every company that has the module
            $table->foreignId('company_id')->nullable()->constrained('companies');
            $table->string('module', 30)->nullable();
        });

        // Two companies may both have, say, a "Dispatcher" role
        if (Schema::hasIndex('roles', ['name', 'guard_name'], 'unique')) {
            Schema::table('roles', fn (Blueprint $table) => $table->dropUnique(['name', 'guard_name']));
        }
        Schema::table('roles', fn (Blueprint $table) => $table->unique(['company_id', 'name', 'guard_name']));

        $this->assignExistingRecords();
        $this->addCompanyAdmin();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * The live database has these columns, but no migration ever created them, so a new installation would not work.
     */
    private function addMissingColumns(): void
    {
        $missing = fn (string $table, string $column): bool => ! Schema::hasColumn($table, $column);

        Schema::table('roles', function (Blueprint $table) use ($missing) {
            $missing('roles', 'priority') && $table->integer('priority')->default(1);
            $missing('roles', 'is_admin') && $table->boolean('is_admin')->default(false);
            $missing('roles', 'user_creatable_roles') && $table->json('user_creatable_roles')->nullable();
        });
        Schema::table('permissions', function (Blueprint $table) use ($missing) {
            $missing('permissions', 'label') && $table->string('label')->nullable();
        });
    }

    /**
     * Everything that exists today belongs to the first company, which also keeps the existing case CRM.
     */
    private function assignExistingRecords(): void
    {
        if (DB::table('users')->exists() && ! DB::table('companies')->exists()) {
            DB::table('companies')->insert(['name' => 'My Company', 'timezone' => 'Asia/Kolkata', 'created_at' => now(), 'updated_at' => now()]);
        }

        $home = DB::table('companies')->min('id');

        DB::table('companies')->update(['modules' => json_encode(['hrms'])]);
        DB::table('companies')->where('id', $home)->update(['modules' => json_encode(['hrms', 'legacy'])]);

        foreach (DB::table('hr_employees')->whereNotNull('user_id')->get(['user_id', 'company_id']) as $employee) {
            DB::table('users')->where('id', $employee->user_id)->update(['company_id' => $employee->company_id]);
        }
        DB::table('users')->whereNull('company_id')->update(['company_id' => $home]);

        DB::table('roles')->where('name', 'Super Admin')->update(['module' => 'platform']);
        DB::table('roles')->whereIn('name', ['HR Manager', 'HR Executive'])->update(['module' => 'hrms']);
        DB::table('roles')->whereNull('module')->where('name', '!=', 'Company Admin')->update(['company_id' => $home]);
    }

    private function addCompanyAdmin(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ($this->companyAdmin as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::whereNull('company_id')->where('name', 'Company Admin')->first() ?? new Role(['name' => 'Company Admin', 'guard_name' => 'web']);
        $role->module = 'core';
        $role->save();
        $role->givePermissionTo($this->companyAdmin);

        Role::where('name', 'Super Admin')->first()?->givePermissionTo('company:admin');
    }

    /**
     * Only possible while no two companies have a role with the same name.
     */
    public function down(): void
    {
        Permission::where('name', 'company:admin')->first()?->delete();

        Schema::table('roles', function (Blueprint $table) {
            $table->dropForeign(['company_id']);
            $table->dropUnique(['company_id', 'name', 'guard_name']);
            $table->dropColumn(['company_id', 'module']);
            $table->unique(['name', 'guard_name']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('company_id'));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['is_active', 'modules', 'logo_path']));
    }
};
