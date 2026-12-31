<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private array $own = ['hr_employee:manage_self', 'hr_attendance:manage_self', 'hr_leave:manage_self'];

    public function up(): void
    {
        Schema::table('hr_employees', function (Blueprint $table) {
            // The HR person in charge of this employee
            $table->foreignId('hr_id')->nullable()->after('manager_id')->constrained('hr_employees');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $basic = ['admin_panel', 'notification_self:list', 'user_preferences'];
        $all = ['hr_setup:manage', 'hr_employee:manage', 'hr_attendance:manage', 'hr_leave:manage'];

        foreach ([...$basic, ...$all, ...$this->own] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $roles = [];
        foreach (['HR Manager' => [...$basic, ...$all], 'HR Executive' => [...$basic, ...$this->own]] as $name => $permissions) {
            $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            $role->givePermissionTo($permissions);
            $roles[] = (string) $role->id;
        }

        $superAdmin = Role::where('name', 'Super Admin')->first();
        $superAdmin?->givePermissionTo($this->own);

        // The Users page only offers the roles on this list
        if ($superAdmin && Schema::hasColumn('roles', 'user_creatable_roles')) {
            $allowed = json_decode(DB::table('roles')->where('id', $superAdmin->id)->value('user_creatable_roles') ?? '[]', true) ?: [];
            DB::table('roles')->where('id', $superAdmin->id)
                ->update(['user_creatable_roles' => json_encode(array_values(array_unique([...$allowed, ...$roles])))]);
        }
    }

    /**
     * The roles stay, because people may already have them.
     */
    public function down(): void
    {
        Permission::whereIn('name', $this->own)->get()->each->delete();

        Schema::table('hr_employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('hr_id');
        });
    }
};
