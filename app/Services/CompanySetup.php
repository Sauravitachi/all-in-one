<?php

namespace App\Services;

use App\Constants\Permission;
use App\Models\Company;
use App\Models\CustomerEnquiryStatus;
use App\Models\Permission as PermissionModel;
use App\Models\Role;
use App\Models\ScamSource;
use App\Models\ScamStatus;
use App\Models\ScamType;
use App\Services\Hr\CurrentCompany;
use Illuminate\Support\Facades\DB;

/**
 * Gives a new company a CRM it can use straight away. The company can change all of it later.
 */
class CompanySetup
{
    private const STAGES = [
        'sales' => ['sales_assigned' => 'Assigned', 'opened' => 'Opened', 'ringing' => 'Ringing', 'call_back' => 'Call Back', 'interested' => 'Interested',
            'not_interested' => 'Not Interested', 'not_available' => 'Not Available', 'hold' => 'Hold', 'registered' => 'Registered'],
        'drafting' => ['drafting_assigned' => 'Assigned', 'work_in_progress' => 'In Progress', 'waiting_for_documents' => 'Waiting for Documents', 'closed' => 'Closed'],
    ];

    private const ENQUIRY_STAGES = [
        'sales' => ['sales_in_progress' => 'In Progress', 'sales_call_back' => 'Call Back Later', 'sales_ringing' => 'Ringing / No Response', 'sales_not_interested' => 'Not Interested', 'sales_resolved' => 'Resolved'],
        'drafting' => ['drafting_in_progress' => 'In Progress', 'drafting_docs_pending' => 'Documents Pending from Client', 'drafting_call_back' => 'Call Back Scheduled', 'drafting_resolved' => 'Resolved'],
    ];

    private const SOURCES = ['website' => 'Website', 'whatsapp' => 'WhatsApp', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'phone_call' => 'Phone Call', 'referral' => 'Referral', 'excel_sheet_import' => 'Excel Import'];

    private const STAFF = ['admin_panel', 'notification_self:list', 'user_preferences', 'scam:list', 'scam_type_filter', 'sales_status_filter', 'customer_enquiry_status:list'];

    public function prepare(Company $company): void
    {
        if (! $company->hasModule(Tenancy::CRM)) {
            return;
        }

        DB::transaction(fn () => CurrentCompany::runFor($company->id, function () use ($company): void {
            // Never touch lists the company already has
            if (! ScamStatus::exists()) {
                $this->addLists();
            }

            $this->addRoles($company);
        }));
    }

    private function addLists(): void
    {
        foreach (self::STAGES as $type => $stages) {
            foreach (array_keys($stages) as $i => $slug) {
                ScamStatus::create(['type' => $type, 'index' => $i + 1, 'slug' => $slug, 'title' => $stages[$slug]]);
            }
        }
        foreach (self::ENQUIRY_STAGES as $type => $stages) {
            foreach ($stages as $slug => $title) {
                CustomerEnquiryStatus::create(['type' => $type, 'slug' => $slug, 'title' => $title, ...(str_ends_with($slug, '_resolved') ? ['consider_resolved' => true] : [])]);
            }
        }
        foreach (self::SOURCES as $slug => $title) {
            ScamSource::create(['slug' => $slug, 'title' => $title]);
        }

        ScamType::create(['slug' => 'general_enquiry', 'title' => 'General Enquiry', 'is_default' => true]);
    }

    private function addRoles(Company $company): void
    {
        $crm = PermissionModel::pluck('name')->filter(fn (string $name) => Tenancy::permissionModule($name) === Tenancy::CRM && $name !== Permission::BUSINESS_SETTINGS->value);

        $roles = [
            'Manager' => ['admin_panel', 'notification_self:list', 'user_preferences', ...$crm],
            'Sales Executive' => [...self::STAFF, 'sales_management_self', 'customer_enquiry:list', 'last_sales_assigned_at_filter'],
            'Delivery Executive' => [...self::STAFF, 'drafting_management_self', 'drafting_status_filter', 'last_drafting_assigned_at_filter'],
        ];

        foreach ($roles as $name => $permissions) {
            if (Role::withoutGlobalScopes()->where('company_id', $company->id)->where('name', $name)->exists()) {
                continue;
            }

            $role = new Role(['name' => $name]);
            $role->company_id = $company->id;
            $role->save();
            $role->givePermissionTo(PermissionModel::whereIn('name', $permissions)->get());
        }
    }
}
