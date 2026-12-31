<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * What a company may use. One place decides it for both permissions and pages.
 *
 * Anything not listed here counts as "legacy": the extra parts of the original ScamFree system, such as
 * its website leads and chatbot. Only one company has those, so a new page or permission stays closed
 * to other companies until it is listed.
 */
class Tenancy
{
    public const CORE = 'core';

    public const HRMS = 'hrms';

    public const CRM = 'crm';

    public const LEGACY = 'legacy';

    public const PLATFORM = 'platform';

    /** Modules the platform owner can switch on for a company. */
    public const SELECTABLE = [self::CRM => 'CRM', self::HRMS => 'HRMS'];

    private const PERMISSIONS = [
        self::PLATFORM => [
            'company:manage', 'permission:*', 'login_as_user', 'login_settings',
            'pulse_monitor', 'phpinfo', 'laravel_info', 'telescope',
        ],
        self::HRMS => ['hr_*'],
        self::CRM => [
            'customer:*', 'customer_enquiry*', 'scam:*', 'scam_*', 'status_unassigned_scam:list', 'delete_scam_status_file', 'show_scam_source',
            'sales_*', 'drafting_*', 'service_*', 'last_*', 'view_scam_*', 'view_recyecled_*', 'update_locked_*', 'report:*', 'dashboard:*', 'business_settings',
        ],
        self::CORE => [
            'admin_panel', 'company:admin', 'role:*', 'user:*', 'user_preferences', 'notification:list', 'notification_self:list',
            'view_all_users_activities', 'view_self_users_activities', 'update_all_users_details', 'change_all_users_password', 'bypass_disabled_login',
        ],
    ];

    private const ROUTES = [
        self::PLATFORM => ['admin.hr.companies.*', 'admin.permissions.*', 'admin.server.*', 'admin.settings.login'],
        self::HRMS => ['admin.hr.*'],
        self::LEGACY => ['admin.scams.all-scam-escalations'],
        self::CRM => [
            'admin.customers.*', 'admin.scams.*', 'admin.scam-leads.*', 'admin.customer-enquiries.*', 'admin.customer-enquiry-statuses.*',
            'admin.scam-types.*', 'admin.scam-statuses.*', 'admin.scam-sources.*', 'admin.scam-registration-amounts.*', 'admin.states.select-search',
            'admin.reports.*', 'admin.upload-file', 'admin.settings.business', 'admin.settings.update-business.settings',
            'admin.users.force-release-freeze', 'admin.users.set-target', 'admin.users.assignee-status',
        ],
        self::CORE => [
            'admin.home', 'admin.chat', 'admin.calls.*', 'admin.meetings.*', 'admin.company.*', 'admin.roles.*', 'admin.users.*',
            'admin.profile.*', 'admin.account-settings.*', 'admin.notifications.*', 'admin.preferences.*', 'admin.user-activities.*', 'admin.office.*',
        ],
    ];

    private static bool $resolving = false;

    /**
     * The signed-in staff member. Null while they are being loaded, because loading them is itself a user query.
     */
    public static function user(): ?User
    {
        if (self::$resolving) {
            return null;
        }

        self::$resolving = true;

        try {
            $user = Auth::user();
        } finally {
            self::$resolving = false;
        }

        return $user instanceof User ? $user : null;
    }

    /**
     * The signed-in person, if they are limited to one company.
     */
    public static function tenant(): ?User
    {
        $user = self::user();

        return $user && ! $user->isPlatformOwner() ? $user : null;
    }

    public static function permissionModule(string $permission): string
    {
        return self::find(self::PERMISSIONS, $permission);
    }

    public static function routeModule(string $route): string
    {
        return self::find(self::ROUTES, $route);
    }

    public static function allows(User $user, string $module): bool
    {
        return $user->isPlatformOwner() || (bool) $user->company?->hasModule($module);
    }

    private static function find(array $map, string $name): string
    {
        foreach ($map as $module => $patterns) {
            if (Str::is($patterns, $name)) {
                return $module;
            }
        }

        return self::LEGACY;
    }
}
