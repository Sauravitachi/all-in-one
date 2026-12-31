<?php

namespace App\Providers;

use App\Services\Hr\CurrentCompany;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton('customer.auth', function ($app) {
            return new \App\Services\Customer\AuthService();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Queued work runs without a signed-in person, so each job remembers the company it was made in
        Queue::createPayloadUsing(fn (): array => ['company_id' => CurrentCompany::id()]);
        Queue::before(fn ($event) => CurrentCompany::enter($event->job->payload()['company_id'] ?? null));
        Queue::after(fn () => CurrentCompany::leave());
        Queue::exceptionOccurred(fn () => CurrentCompany::leave());

        date_default_timezone_set('Asia/Kolkata');
        // Chat updates do not pass through the admin routes, so the company check must follow them
        \Livewire\Livewire::addPersistentMiddleware([\App\Http\Middleware\EnsureCompanyAccess::class]);
        \App\Models\ScamRegistration::observe(\App\Observers\ScamRegistrationObserver::class);
        \App\Models\ScamLead::observe(\App\Observers\ScamLeadObserver::class);
        \App\Models\LawyerLead::observe(\App\Observers\ScamLeadObserver::class);
        \App\Models\VltradingLead::observe(\App\Observers\ScamLeadObserver::class);
    }
}
