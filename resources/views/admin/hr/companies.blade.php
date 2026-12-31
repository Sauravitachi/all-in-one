@use(App\Services\Tenancy)
@use(Diglactic\Breadcrumbs\Breadcrumbs)

@extends('admin.layouts.app', [
    'pageTitle' => 'Companies',
    'breadcrumbs' => Breadcrumbs::render('admin.companies'),
])

@section('content')
    @include('admin.hr._errors')
    <div class="row g-3">
        <div class="col-lg-4">
            <form class="card" method="POST" action="{{ route('admin.hr.companies.store') }}">
                @csrf
                <div class="card-header"><h3 class="card-title">Add a company</h3></div>
                <div class="card-body">
                    <x-admin.input name="name" label="Name" maxlength="150" required />
                    <x-admin.input name="timezone" label="Time zone" value="Asia/Kolkata" required />
                    <div class="form-label">Modules</div>
                    @foreach ($modules as $key => $label)
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="modules[]" value="{{ $key }}" checked>
                            <span class="form-check-label">{{ $label }}</span>
                        </label>
                    @endforeach
                    <small class="form-hint">Chat, calls, meetings, users and roles are always included.</small>
                </div>
                <div class="card-footer text-end"><button class="btn btn-primary">Add company</button></div>
            </form>
        </div>
        <div class="col-lg-8">
            @forelse ($companies as $company)
                <div class="card mb-3">
                    <form method="POST" action="{{ route('admin.hr.companies.update', $company) }}" id="company-{{ $company->id }}">
                        @csrf
                        @method('PUT')
                        <div class="card-body">
                            <div class="d-flex flex-wrap gap-2 mb-3">
                                <input class="form-control w-auto flex-fill" name="name" value="{{ $company->name }}" maxlength="150" required aria-label="Name">
                                <input class="form-control w-auto" name="timezone" value="{{ $company->timezone }}" required aria-label="Time zone">
                            </div>
                            <div class="d-flex flex-wrap gap-3 align-items-center">
                                <input type="hidden" name="is_active" value="0">
                                <label class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" name="is_active" value="1" @checked($company->is_active)>
                                    <span class="form-check-label">Active (people can sign in)</span>
                                </label>
                                @foreach ($modules as $key => $label)
                                    <label class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" name="modules[]" value="{{ $key }}" @checked($company->hasModule($key))>
                                        <span class="form-check-label">{{ $label }}</span>
                                    </label>
                                @endforeach
                                @if ($company->hasModule(Tenancy::LEGACY))
                                    <span class="badge bg-blue-lt">ScamFree website</span>
                                @endif
                            </div>
                        </div>
                    </form>
                    <div class="card-footer d-flex flex-wrap gap-2 align-items-center">
                        <a class="me-auto" href="{{ route('admin.users.index', ['filter_company' => $company->id]) }}">{{ $company->active_users_count }} active of {{ $company->users_count }} logins</a>
                        <a class="btn" href="{{ route('admin.users.create', ['company_id' => $company->id]) }}">Add login</a>
                        @if ($company->id === $currentId)
                            <span class="badge bg-green-lt">Working here</span>
                        @else
                            <form method="POST" action="{{ route('admin.hr.companies.switch', $company) }}">
                                @csrf
                                <button class="btn">Work in this company</button>
                            </form>
                        @endif
                        <button class="btn btn-primary" form="company-{{ $company->id }}">Save</button>
                    </div>
                </div>
            @empty
                <div class="card card-body text-secondary">No companies yet. Add your first one.</div>
            @endforelse
        </div>
    </div>
@endsection
