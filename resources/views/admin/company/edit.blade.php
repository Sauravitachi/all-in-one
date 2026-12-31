@use(Diglactic\Breadcrumbs\Breadcrumbs)

@extends('admin.layouts.app', [
    'pageTitle' => "Company Settings: {$company->name}",
    'breadcrumbs' => Breadcrumbs::render('admin.company.edit'),
])

@section('content')
    @include('admin.hr._errors')
    <div class="row">
        <div class="col-lg-6">
            <form class="card" method="POST" action="{{ route('admin.company.update') }}" enctype="multipart/form-data">
                @csrf
                @method('PUT')
                <div class="card-body">
                    <x-admin.input name="name" label="Company name" :value="$company->name" maxlength="150" required />
                    <x-admin.input name="timezone" label="Time zone" :value="$company->timezone" required />
                    <label class="form-label" for="company-logo">Logo</label>
                    @if ($company->logo_url)
                        <div class="mb-2"><img src="{{ $company->logo_url }}" alt="Current logo" style="max-height: 64px; max-width: 240px"></div>
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="remove_logo" value="1">
                            <span class="form-check-label">Remove this logo</span>
                        </label>
                    @endif
                    <input class="form-control" type="file" name="logo" id="company-logo" accept=".png,.jpg,.jpeg,.webp">
                    <small class="form-hint">PNG, JPG or WebP, up to 2 MB. It shows at the top of the menu.</small>
                </div>
                <div class="card-footer text-end"><button class="btn btn-primary">Save</button></div>
            </form>
        </div>
    </div>
@endsection
