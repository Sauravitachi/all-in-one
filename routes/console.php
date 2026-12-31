<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;
use App\Actions\Scams\UnassignScamsWithStatus;
use App\Actions\CustomerEnquiry\UnassignEnquiriesWithStatus;
use App\Models\Company;
use App\Services\Hr\CurrentCompany;
use App\Services\Tenancy;

Schedule::call(function () {
    foreach (Company::where('is_active', true)->whereJsonContains('modules', Tenancy::CRM)->pluck('id') as $companyId) {
        // One company's problem must not stop the others
        rescue(fn () => CurrentCompany::runFor($companyId, function () {
            (new UnassignScamsWithStatus())->handle();
            (new UnassignEnquiriesWithStatus())->handle();
        }));
    }
})->dailyAt('00:00');

Schedule::command('users:update-status inactive')->dailyAt('20:00');
Schedule::command('users:update-status active')->dailyAt('09:30');
