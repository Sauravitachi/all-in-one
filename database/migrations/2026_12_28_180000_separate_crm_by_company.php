<?php

use App\Constants\Permission as PermissionName;
use App\Services\Tenancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Gives every CRM record a company, so each company can have its own CRM.
 */
return new class extends Migration
{
    private array $tables = [
        'customers', 'customer_enquiries', 'customer_enquiry_freezes', 'customer_enquiry_statuses', 'customer_enquiry_status_records',
        'scams', 'scam_activities', 'scam_assignee_records', 'scam_files', 'scam_leads', 'scam_registrations', 'scam_registration_amounts',
        'scam_sources', 'scam_statuses', 'scam_status_files', 'scam_status_records', 'scam_status_unassign_records', 'scam_status_update_fields',
        'scam_types', 'status_transitions', 'uploaded_files', 'user_scam_status_freezes',
        'lawyers', 'lawyer_leads', 'problem_types', 'vltrading_leads', 'chat_sessions', 'chat_messages', 'chatbot_leads', 'contact_messages',
        'settings',
    ];

    public function up(): void
    {
        // The company that has the existing CRM keeps everything in it
        $home = DB::table('companies')->whereJsonContains('modules', 'legacy')->value('id');

        foreach ($this->tables as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'company_id')) {
                Schema::table($table, fn (Blueprint $t) => $t->foreignId('company_id')->nullable()->constrained('companies'));

                // Login settings are for the whole system, so they have no company
                DB::table($table)->when($table === 'settings', fn ($q) => $q->whereIn('tag', ['business', 'chatbot']))->update(['company_id' => $home]);
            }
        }

        foreach (DB::table('companies')->whereJsonContains('modules', 'legacy')->get(['id', 'modules']) as $company) {
            $modules = array_values(array_unique([...json_decode($company->modules, true), 'crm']));
            DB::table('companies')->where('id', $company->id)->update(['modules' => json_encode($modules)]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $names = collect(PermissionName::cases())->pluck('value')->filter(fn (string $name) => Tenancy::permissionModule($name) === Tenancy::CRM);
        $names->each(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        Role::whereNull('company_id')->whereIn('name', ['Company Admin', 'Super Admin'])->get()->each->givePermissionTo($names->all());
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            if (Schema::hasTable($table)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropConstrainedForeignId('company_id'));
            }
        }
        foreach (DB::table('companies')->whereNotNull('modules')->get(['id', 'modules']) as $company) {
            DB::table('companies')->where('id', $company->id)->update(['modules' => json_encode(array_values(array_diff(json_decode($company->modules, true), ['crm'])))]);
        }
    }
};
