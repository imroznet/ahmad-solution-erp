<x-layouts.app title="Employees">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-xl font-semibold">Employees</h1>
            <p class="mt-1 max-w-3xl text-sm text-muted">Each employee record carries a verification QR code for the ID card. Scanning it opens the public verification page. Which fields that page shows is chosen on the verification visibility screen.</p>
        </div>
        <div class="flex gap-2">
            @if ($currentUser?->hasPermission('employees.visibility.manage'))
                <a href="{{ route('employees.visibility.edit') }}" class="rounded border border-line bg-white px-3 py-2 text-sm font-medium hover:bg-canvas">Verification visibility</a>
            @endif
            @if ($currentUser?->hasPermission('employees.create'))
                <a href="{{ route('employees.create') }}" class="rounded bg-brand px-3 py-2 text-sm font-medium text-white hover:bg-brand-dark">New employee</a>
            @endif
        </div>
    </div>

    <form method="GET" action="{{ route('employees.index') }}" class="mt-4 grid gap-3 rounded border border-line bg-white p-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="sm:col-span-2">
            <label for="search" class="block text-sm font-medium">Search</label>
            <input id="search" name="search" value="{{ $search }}" placeholder="Name, employee ID, or designation" class="mt-1 w-full rounded border border-line px-3 py-2 text-sm">
        </div>
        <div>
            <label for="status" class="block text-sm font-medium">Status</label>
            <select id="status" name="status" class="mt-1 w-full rounded border border-line bg-white px-3 py-2 text-sm">
                @foreach (['all' => 'All', 'active' => 'Active', 'left' => 'Left'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex items-end">
            <button type="submit" class="rounded border border-line bg-white px-3 py-2 text-sm">Apply</button>
        </div>
    </form>

    <div class="mt-4 overflow-x-auto rounded border border-line bg-white">
        <table class="min-w-full text-sm">
            <thead class="border-b border-line text-left text-muted">
                <tr>
                    <th class="px-3 py-2 font-medium">Employee ID</th>
                    <th class="px-3 py-2 font-medium">Name</th>
                    <th class="px-3 py-2 font-medium">Designation</th>
                    <th class="px-3 py-2 font-medium">Department</th>
                    <th class="px-3 py-2 font-medium">ID valid until</th>
                    <th class="px-3 py-2 font-medium">Status</th>
                    <th class="px-3 py-2 font-medium"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($employees as $employee)
                    <tr class="border-b border-line last:border-0">
                        <td class="px-3 py-2">{{ $employee->employee_code }}</td>
                        <td class="px-3 py-2">
                            <a href="{{ route('employees.show', $employee) }}" class="font-medium text-brand hover:text-brand-dark">{{ $employee->full_name }}</a>
                        </td>
                        <td class="px-3 py-2">{{ $employee->designation }}</td>
                        <td class="px-3 py-2">{{ $employee->department ?: '—' }}</td>
                        <td class="px-3 py-2">{{ $employee->id_valid_until?->format('d M Y') ?? '—' }}</td>
                        <td class="px-3 py-2">
                            <span @class([
                                'rounded px-1.5 py-0.5 text-xs font-medium',
                                'bg-brand/10 text-brand' => $employee->verificationStatus() === 'valid',
                                'bg-amber-50 text-amber-800' => $employee->verificationStatus() === 'expired',
                                'bg-red-50 text-red-800' => $employee->verificationStatus() === 'left',
                            ])>{{ $employee->verificationStatusLabel() }}</span>
                        </td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            <a href="{{ route('employees.show', $employee) }}" class="font-medium text-brand hover:text-brand-dark">View</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-3 py-6 text-muted">No employees match these filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $employees->links() }}</div>
</x-layouts.app>
