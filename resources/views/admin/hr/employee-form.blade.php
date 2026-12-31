@use(Diglactic\Breadcrumbs\Breadcrumbs)

@php($title = $employee->exists ? "Edit {$employee->name}" : 'Add employee')

@extends('admin.layouts.app', [
    'pageTitle' => $title,
    'breadcrumbs' => Breadcrumbs::render('admin.hr', $title),
])

@section('content')
    @include('admin.hr._errors')
    <form class="card" method="POST" action="{{ $employee->exists ? route('admin.hr.employees.update', $employee) : route('admin.hr.employees.store') }}">
        @csrf
        @if ($employee->exists)
            @method('PUT')
        @endif
        <div class="card-body row">
            <div class="col-md-6"><x-admin.input name="name" label="Name" maxlength="150" required :value="old('name', $employee->name)" /></div>
            <div class="col-md-6"><x-admin.input name="code" label="Employee code" maxlength="30" placeholder="Leave empty to create one" :value="old('code', $employee->code)" /></div>
            <div class="col-md-6"><x-admin.input type="email" name="email" label="Email" maxlength="150" :value="old('email', $employee->email)" /></div>
            <div class="col-md-6"><x-admin.input name="phone" label="Phone" maxlength="30" :value="old('phone', $employee->phone)" /></div>
            @foreach (['department_id' => ['Department', $departments], 'designation_id' => ['Designation', $designations], 'shift_id' => ['Shift', $shifts], 'manager_id' => ['Manager', $managers], 'hr_id' => ['HR in charge', $hrPeople], 'user_id' => ['Login', $logins]] as $field => [$label, $options])
                @if ($options !== null)
                    <div class="col-md-6"><x-admin.select :name="$field" :label="$label" placeholder="None" :options="$options->all()" :selected="old($field, $employee->$field)" /></div>
                @endif
            @endforeach
            <div class="col-md-6"><x-admin.input type="date" name="joined_on" label="Joining date" required :value="old('joined_on', $employee->joined_on)" /></div>
        </div>
        <div class="card-footer text-end"><button class="btn btn-primary">{{ $employee->exists ? 'Save' : 'Add employee' }}</button></div>
    </form>

    @if ($employee->exists)
        <div class="card mt-3">
            <div class="card-body">
                @if ($employee->left_on)
                    <form method="POST" action="{{ route('admin.hr.employees.rejoin', $employee) }}">
                        @csrf
                        <p>{{ $employee->name }} left on {{ date('d M Y', strtotime($employee->left_on)) }}.</p>
                        <button class="btn">Mark as working again</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.hr.employees.leave', $employee) }}" onsubmit="return confirm('Mark this person as left?')">
                        @csrf
                        <x-admin.input type="date" name="left_on" label="Last working day" required />
                        <p class="text-secondary">Their login is switched off right away. Attendance and leave records are kept.</p>
                        <button class="btn btn-outline-danger">Mark as left</button>
                    </form>
                @endif
            </div>
        </div>
    @endif
@endsection
