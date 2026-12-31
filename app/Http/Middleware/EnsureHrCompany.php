<?php

namespace App\Http\Middleware;

use App\Services\Hr\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureHrCompany
{
    public function handle(Request $request, Closure $next): Response
    {
        if (CurrentCompany::id()) {
            return $next($request);
        }

        abort_unless($request->user()->isPlatformOwner(), 403);

        return redirect()->route('admin.hr.companies.index')->with('toast', ['type' => 'warning', 'message' => 'Add a company first.']);
    }
}
