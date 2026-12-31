<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\User;
use App\Services\Hr\CurrentCompany;
use App\Services\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets people in only while their company is active, and only to pages of the modules it has.
 */
class EnsureCompanyAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Tenancy::user();

        if (! $user) {
            return $next($request);
        }

        if (! $user->hasActiveCompany()) {
            Auth::logout();
            $request->hasSession() && $request->session()->invalidate();

            return redirect()->route('admin.auth.login');
        }

        abort_unless(
            Tenancy::allows($user, Tenancy::routeModule((string) $request->route()?->getName())),
            403,
            'This page is not part of your company\'s account.'
        );

        // The owner sees the name of the company they are working in
        $this->showBrand($user->isPlatformOwner() ? CurrentCompany::get() : $user->company);

        return $next($request);
    }

    private function showBrand(?Company $company): void
    {
        if ($company) {
            config(['settings.brand_name' => $company->name, 'settings.brand_logo' => $company->logo_url]);
        }
    }
}
