<?php

namespace App\Http\Controllers\Admin\Hr;

use App\Constants\Permission;
use App\Models\Company;
use App\Services\ActivityLogService;
use App\Services\CompanySetup;
use App\Services\Hr\CurrentCompany;
use App\Services\Tenancy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CompanyController extends \App\Foundation\Controller
{
    public function __construct(protected ActivityLogService $activityLogService) {}

    public static function middleware(): array
    {
        return [permit(Permission::COMPANY_MANAGE)];
    }

    public function index(): View
    {
        return view('admin.hr.companies', [
            'companies' => Company::withCount(['users', 'users as active_users_count' => fn ($q) => $q->where('status', true)])->orderBy('name')->get(),
            'modules' => Tenancy::SELECTABLE,
            'currentId' => CurrentCompany::id(),
        ]);
    }

    public function store(Request $request, CompanySetup $setup): RedirectResponse
    {
        $company = Company::create($this->validated($request));
        $setup->prepare($company);
        $request->session()->put(CurrentCompany::SESSION_KEY, $company->id);
        $this->activityLogService->created('company', $company);
        $this->flashToast('success', "{$company->name} added. Now add its first login with the Company Admin role.");

        return redirect()->route('admin.users.create', ['company_id' => $company->id]);
    }

    public function update(Request $request, Company $company, CompanySetup $setup): RedirectResponse
    {
        $data = $this->validated($request, $company);

        // The original system's extras cannot be moved, so saving the form never adds or removes it
        if ($company->hasModule(Tenancy::LEGACY)) {
            $data['modules'][] = Tenancy::LEGACY;
        }

        $company->update($data);
        $setup->prepare($company);
        $this->activityLogService->updated('company', $company);
        $this->flashToast('success', 'Company updated.');

        return back();
    }

    public function switch(Request $request, Company $company): RedirectResponse
    {
        $request->session()->put(CurrentCompany::SESSION_KEY, $company->id);
        $this->flashToast('success', "You are now working in {$company->name}.");

        return redirect()->route('admin.home');
    }

    private function validated(Request $request, ?Company $company = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('companies')->ignore($company)],
            'timezone' => ['required', 'timezone:all'],
            'is_active' => ['nullable', 'boolean'],
            'modules' => ['nullable', 'array'],
            'modules.*' => [Rule::in(array_keys(Tenancy::SELECTABLE))],
        ]);

        return [...$data, 'is_active' => $request->boolean('is_active', ! $company), 'modules' => array_values($data['modules'] ?? [])];
    }
}
