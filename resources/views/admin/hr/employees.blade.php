@use(Diglactic\Breadcrumbs\Breadcrumbs)

@extends('admin.layouts.app', [
    'pageTitle' => ($isOwnOnly ? 'My employees: ' : 'Employees: ') . $company->name,
    'breadcrumbs' => Breadcrumbs::render('admin.hr', 'Employees'),
    'buttons' => [['label' => 'Add employee', 'icon' => 'ti ti-plus', 'url' => route('admin.hr.employees.create')]],
])

@include('admin.layouts.components.select2')

@section('content')
    @include('admin.hr._errors')
    <form class="d-flex flex-wrap gap-2 mb-3" method="GET">
        <input class="form-control w-auto" type="search" name="search" value="{{ $search }}" placeholder="Name, code or phone" aria-label="Search">
        <select class="form-select w-auto" name="status" aria-label="Status">
            <option value="active">Working</option>
            <option value="left" @selected($status === 'left')>Left</option>
        </select>
        <button class="btn">Search</button>
    </form>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover card-table">
                <thead>
                    <tr><th>Code</th><th>Name</th><th>Department</th><th>Designation</th><th>Shift</th><th>Manager</th><th>HR in charge</th><th>Login</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse ($employees as $employee)
                        <tr>
                            <td>{{ $employee->code }}</td>
                            <td>{{ $employee->name }}<div class="text-secondary">{{ $employee->phone }}</div></td>
                            <td>{{ $employee->department?->name ?? '-' }}</td>
                            <td>{{ $employee->designation?->name ?? '-' }}</td>
                            <td>{{ $employee->shift?->name ?? '-' }}</td>
                            <td>{{ $employee->manager?->name ?? '-' }}</td>
                            <td>{{ $employee->hr?->name ?? '-' }}</td>
                            <td>{{ $employee->user?->username ?? 'None' }}</td>
                            <td class="text-nowrap">
                                <a class="btn btn-sm" href="{{ route('admin.hr.employees.edit', $employee) }}">Edit</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-secondary">{{ $isOwnOnly ? 'No employees are assigned to you yet.' : 'No employees found.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($employees->hasPages())
            <div class="card-footer">{{ $employees->links('pagination::bootstrap-5') }}</div>
        @endif
    </div>

    @if ($logins->isNotEmpty())
        <form class="card mt-3" method="POST" action="{{ route('admin.hr.employees.import') }}">
            @csrf
            <div class="card-header"><h3 class="card-title">Add existing staff logins to {{ $company->name }}</h3></div>
            <div class="card-body row g-2">
                <div class="col-md-6">
                    <label class="form-label required" for="users">Staff</label>
                    <select class="form-select select2" id="users" name="users[]" multiple required>
                        @foreach ($logins as $login)
                            <option value="{{ $login->id }}">{{ $login->name }} ({{ $login->username }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <x-admin.select name="hr_id" label="HR in charge" placeholder="None" :options="$hrPeople->all()" />
                </div>
                <div class="col-md-3">
                    <x-admin.input type="date" name="joined_on" label="Joining date" required />
                </div>
                <small class="form-hint">Days without attendance after the joining date count as absent, so use the day you start using HRMS.</small>
            </div>
            <div class="card-footer text-end"><button class="btn btn-primary">Add as employees</button></div>
        </form>
    @endif
@endsection
