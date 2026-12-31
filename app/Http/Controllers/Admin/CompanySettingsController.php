<?php

namespace App\Http\Controllers\Admin;

use App\Constants\Permission;
use App\Models\Company;
use App\Services\ActivityLogService;
use App\Services\Hr\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * A company's own name, logo and time zone.
 */
class CompanySettingsController extends \App\Foundation\Controller
{
    public function __construct(protected ActivityLogService $activityLogService) {}

    public static function middleware(): array
    {
        return [permit(Permission::COMPANY_ADMIN)];
    }

    public function edit(): View
    {
        return view('admin.company.edit', ['company' => $this->company()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $company = $this->company();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('companies')->ignore($company)],
            'timezone' => ['required', 'timezone:all'],
            // No SVG: it can carry scripts
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'remove_logo' => ['nullable', 'boolean'],
        ]);

        $old = $company->logo_path;
        $company->fill(['name' => $data['name'], 'timezone' => $data['timezone']]);

        if ($request->hasFile('logo')) {
            $company->logo_path = $request->file('logo')->store('company-logos', 'public');
        } elseif ($request->boolean('remove_logo')) {
            $company->logo_path = null;
        }

        $company->save();

        if ($old && $old !== $company->logo_path) {
            Storage::disk('public')->delete($old);
        }

        $this->activityLogService->updated('company settings', $company);
        $this->flashToast('success', 'Company settings saved.');

        return back();
    }

    private function company(): Company
    {
        return CurrentCompany::get() ?? abort(404);
    }
}
