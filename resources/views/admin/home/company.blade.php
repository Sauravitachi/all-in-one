@use(App\Constants\Permission)
@use(App\Services\Tenancy)

@extends('admin.layouts.app', ['pageTitle' => $company->name])

@php
    $me = auth()->user();
    $links = array_filter([
        Tenancy::allows($me, Tenancy::HRMS) ? ['My HR', 'Attendance and leave', 'ti ti-id-badge-2', route('admin.hr.my.index')] : null,
        ['Chat', 'Message and call your team', 'ti ti-message', route('admin.chat')],
        ['Meetings', 'Arrange and join meetings', 'ti ti-calendar-event', route('admin.meetings.index')],
        $me->can(Permission::USER_LIST->value) ? ['Users', $company->users()->where('status', true)->count() . ' active logins', 'ti ti-users', route('admin.users.index')] : null,
        $me->can(Permission::COMPANY_ADMIN->value) ? ['Company Settings', 'Name, logo and time zone', 'ti ti-building-cog', route('admin.company.edit')] : null,
    ]);
@endphp

@section('content')
    <h2 class="mb-3">Welcome, {{ $me->name }}</h2>
    <div class="row g-3">
        @foreach ($links as [$title, $text, $icon, $url])
            <div class="col-sm-6 col-lg-4">
                <a class="card card-link" href="{{ $url }}">
                    <div class="card-body d-flex align-items-center gap-3">
                        <i class="{{ $icon }} fs-1 text-primary"></i>
                        <div>
                            <div class="fw-bold">{{ $title }}</div>
                            <div class="text-secondary">{{ $text }}</div>
                        </div>
                    </div>
                </a>
            </div>
        @endforeach
    </div>
@endsection
