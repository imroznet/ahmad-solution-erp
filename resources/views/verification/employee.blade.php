<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $employee === null ? 'Employee could not be verified' : 'Employee verification' }} — {{ $company['legal_name'] }}</title>
    <style>
        body { margin: 0; font-family: "Segoe UI", Roboto, Arial, sans-serif; background: #f4f6f5; color: #17211c; }
        main { max-width: 26rem; margin: 6vh auto; padding: 1.5rem; background: #fff; border: 1px solid #d5ddd8; border-top: 4px solid #0b592f; }
        .company { display: flex; align-items: center; gap: 0.75rem; margin-bottom: 1rem; }
        .company img { height: 44px; width: auto; }
        .company .badge { display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 4px; background: #0b592f; color: #fff; font-weight: 600; font-size: 0.875rem; }
        .company .name { font-weight: 600; }
        .company .sub { color: #5d6b64; font-size: 0.8rem; }
        h1 { font-size: 1.25rem; margin: 0 0 0.75rem; }
        p { margin: 0 0 0.75rem; line-height: 1.5; }
        .photo { display: block; width: 8rem; height: 8rem; object-fit: cover; border: 1px solid #d5ddd8; margin: 0 auto 1rem; }
        .status { margin: 0 0 1rem; padding: 0.75rem 1rem; font-weight: 700; text-align: center; }
        .status-valid { background: #e6f2ea; color: #0b592f; border: 1px solid #0b592f; }
        .status-expired { background: #fdf3e0; color: #8a5a00; border: 1px solid #d9a441; }
        .status-left { background: #fbe9e9; color: #8a1f1f; border: 1px solid #c05050; }
        .employee-name { font-size: 1.25rem; font-weight: 600; text-align: center; margin: 0 0 1rem; }
        dl { margin: 0; }
        dt { margin-top: 0.75rem; color: #5d6b64; font-size: 0.8rem; }
        dd { margin: 0; font-size: 1rem; }
        .note { margin-top: 1.25rem; color: #5d6b64; font-size: 0.8rem; }
    </style>
</head>
<body>
    <main>
        <div class="company">
            @if ($logo)
                <img src="{{ $logo }}" alt="">
            @else
                <span class="badge">AS</span>
            @endif
            <span>
                <span class="name">{{ $company['legal_name'] }}</span>
                <span class="sub" style="display:block">Employee verification</span>
            </span>
        </div>

        @if ($employee === null)
            <h1>This employee could not be verified</h1>
            <p>The code does not match an employee record stored by {{ $company['legal_name'] }}.</p>
        @else
            @if ($control->shows('show_photo') && $employee->photo_path)
                <img class="photo" src="{{ route('employees.verify.photo', ['code' => $employee->verification_code]) }}" alt="Photo of {{ $employee->full_name }}">
            @endif

            <p class="status status-{{ $employee->verificationStatus() }}">{{ $employee->verificationStatusLabel() }}</p>

            <p class="employee-name">{{ $employee->full_name }}</p>

            <dl>
                @if ($control->shows('show_designation') && $employee->designation)
                    <dt>Designation</dt>
                    <dd>{{ $employee->designation }}</dd>
                @endif
                @if ($control->shows('show_department') && $employee->department)
                    <dt>Department</dt>
                    <dd>{{ $employee->department }}</dd>
                @endif
                @if ($control->shows('show_employee_code') && $employee->employee_code)
                    <dt>Employee ID</dt>
                    <dd>{{ $employee->employee_code }}</dd>
                @endif
                @if ($control->shows('show_blood_group') && $employee->blood_group)
                    <dt>Blood group</dt>
                    <dd>{{ $employee->blood_group }}</dd>
                @endif
                @if ($control->shows('show_phone') && $employee->phone)
                    <dt>Phone</dt>
                    <dd>{{ $employee->phone }}</dd>
                @endif
                @if ($control->shows('show_email') && $employee->email)
                    <dt>Email</dt>
                    <dd>{{ $employee->email }}</dd>
                @endif
                @if ($control->shows('show_joining_date') && $employee->joining_date)
                    <dt>Joining date</dt>
                    <dd>{{ $employee->joining_date->format('d M Y') }}</dd>
                @endif
                @if ($control->shows('show_id_valid_until') && $employee->id_valid_until)
                    <dt>ID valid until</dt>
                    <dd>{{ $employee->id_valid_until->format('d M Y') }}</dd>
                @endif
                @if ($control->shows('show_emergency_contact') && ($employee->emergency_contact_name || $employee->emergency_contact_phone))
                    <dt>Emergency contact</dt>
                    <dd>{{ trim($employee->emergency_contact_name.' '.$employee->emergency_contact_phone) }}</dd>
                @endif
            </dl>

            <p class="note">This page is generated from the employee record stored by {{ $company['legal_name'] }}. If the person in front of you does not match, do not accept the ID card.</p>
        @endif
    </main>
</body>
</html>
