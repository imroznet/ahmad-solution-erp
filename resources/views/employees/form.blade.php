<x-layouts.app :title="$employee ? 'Edit employee' : 'New employee'">
    <h1 class="text-xl font-semibold">{{ $employee ? 'Edit employee' : 'New employee' }}</h1>
    <p class="mt-1 max-w-3xl text-sm text-muted">The employee ID is printed on the ID card. The verification QR code is assigned automatically and does not change when this record is edited.</p>

    <form method="POST" enctype="multipart/form-data" action="{{ $employee ? route('employees.update', $employee) : route('employees.store') }}" class="mt-6 max-w-3xl space-y-4">
        @csrf
        @if ($employee) @method('PUT') @endif

        @if ($errors->any())
            <div role="alert" class="rounded border border-red-200 bg-white px-3 py-2 text-sm text-red-800">
                <p class="font-medium">The employee could not be saved.</p>
                <ul class="mt-1 list-disc pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="employee_code" class="block text-sm font-medium">Employee ID</label>
                <input id="employee_code" name="employee_code" required value="{{ old('employee_code', $suggestedCode) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
            </div>
            <div>
                <label for="full_name" class="block text-sm font-medium">Full name</label>
                <input id="full_name" name="full_name" required value="{{ old('full_name', $employee?->full_name) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
            </div>
            <div>
                <label for="designation" class="block text-sm font-medium">Designation</label>
                <input id="designation" name="designation" required value="{{ old('designation', $employee?->designation) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
            </div>
            <div>
                <label for="department" class="block text-sm font-medium">Department</label>
                <input id="department" name="department" value="{{ old('department', $employee?->department) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
            </div>
            <div>
                <label for="blood_group" class="block text-sm font-medium">Blood group</label>
                <select id="blood_group" name="blood_group" class="mt-1 w-full rounded border border-line bg-white px-3 py-2 text-sm">
                    <option value="">Not recorded</option>
                    @foreach ($bloodGroups as $group)
                        <option value="{{ $group }}" @selected(old('blood_group', $employee?->blood_group) === $group)>{{ $group }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="photo" class="block text-sm font-medium">Photo</label>
                <input id="photo" name="photo" type="file" accept="image/jpeg,image/png" class="mt-1 w-full rounded border border-line bg-white px-3 py-2 text-sm">
                <p class="mt-1 text-xs text-muted">JPG or PNG, up to {{ (int) config('asl.employees.photo_max_kilobytes', 2048) }} KB. Stored privately; the public page shows it only while the photo switch is on.</p>
                @if ($employee?->photo_path)
                    <label class="mt-2 flex items-center gap-2 text-sm">
                        <input type="checkbox" name="remove_photo" value="1">
                        Remove the stored photo
                    </label>
                @endif
            </div>
            <div>
                <label for="phone" class="block text-sm font-medium">Phone</label>
                <input id="phone" name="phone" value="{{ old('phone', $employee?->phone) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
            </div>
            <div>
                <label for="email" class="block text-sm font-medium">Email</label>
                <input id="email" name="email" type="email" value="{{ old('email', $employee?->email) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
            </div>
            <div>
                <label for="joining_date" class="block text-sm font-medium">Joining date</label>
                <input id="joining_date" name="joining_date" type="date" value="{{ old('joining_date', $employee?->joining_date?->format('Y-m-d')) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
            </div>
            <div>
                <label for="id_valid_until" class="block text-sm font-medium">ID valid until</label>
                <input id="id_valid_until" name="id_valid_until" type="date" value="{{ old('id_valid_until', $employee?->id_valid_until?->format('Y-m-d')) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
                <p class="mt-1 text-xs text-muted">After this date the verification page reports the ID card as expired.</p>
            </div>
            <div>
                <label for="emergency_contact_name" class="block text-sm font-medium">Emergency contact name</label>
                <input id="emergency_contact_name" name="emergency_contact_name" value="{{ old('emergency_contact_name', $employee?->emergency_contact_name) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
            </div>
            <div>
                <label for="emergency_contact_phone" class="block text-sm font-medium">Emergency contact phone</label>
                <input id="emergency_contact_phone" name="emergency_contact_phone" value="{{ old('emergency_contact_phone', $employee?->emergency_contact_phone) }}" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
            </div>
        </div>

        <div class="flex gap-2">
            <button type="submit" class="rounded bg-brand px-3 py-2 text-sm font-medium text-white hover:bg-brand-dark">{{ $employee ? 'Save changes' : 'Save employee' }}</button>
            <a href="{{ $employee ? route('employees.show', $employee) : route('employees.index') }}" class="rounded border border-line bg-white px-3 py-2 text-sm">Cancel</a>
        </div>
    </form>
</x-layouts.app>
