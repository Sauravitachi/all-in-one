<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Services\Hr\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public website forms, chatbot and customer portal belong to the company with the original CRM.
 * A signed-in staff member still works in their own company.
 */
class UseWebsiteCompany
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(CurrentCompany::WEBSITE, Company::withCases()->value('id'));

        return $next($request);
    }
}
