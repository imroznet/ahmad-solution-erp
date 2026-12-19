<x-layouts.app :title="$employee->full_name">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-xl font-semibold">{{ $employee->full_name }}</h1>
            <p class="mt-1 text-sm text-muted">{{ $employee->employee_code }} · {{ $employee->designation }}@if ($employee->department) · {{ $employee->department }}@endif</p>
        </div>
        <div class="flex gap-2">
            @if ($currentUser?->hasPermission('employees.update'))
                <a href="{{ route('employees.edit', $employee) }}" class="rounded border border-line bg-white px-3 py-2 text-sm font-medium hover:bg-canvas">Edit</a>
            @endif
            <a href="{{ route('employees.index') }}" class="rounded border border-line bg-white px-3 py-2 text-sm hover:bg-canvas">All employees</a>
        </div>
    </div>

    <div class="mt-6 grid gap-4 lg:grid-cols-3">
        <div class="rounded border border-line bg-white p-4 lg:col-span-2">
            <div class="flex flex-wrap gap-4">
                @if ($employee->photo_path)
                    <img src="{{ route('employees.photo', $employee) }}" alt="Photo of {{ $employee->full_name }}" class="h-32 w-32 rounded border border-line object-cover">
                @endif
                <dl class="grid flex-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-muted">Status</dt>
                        <dd>
                            <span @class([
                                'rounded px-1.5 py-0.5 text-xs font-medium',
                                'bg-brand/10 text-brand' => $employee->verificationStatus() === 'valid',
                                'bg-amber-50 text-amber-800' => $employee->verificationStatus() === 'expired',
                                'bg-red-50 text-red-800' => $employee->verificationStatus() === 'left',
                            ])>{{ $employee->verificationStatusLabel() }}</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-muted">Blood group</dt>
                        <dd>{{ $employee->blood_group ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted">Phone</dt>
                        <dd>{{ $employee->phone ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted">Email</dt>
                        <dd>{{ $employee->email ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted">Joining date</dt>
                        <dd>{{ $employee->joining_date?->format('d M Y') ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted">ID valid until</dt>
                        <dd>{{ $employee->id_valid_until?->format('d M Y') ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted">Emergency contact</dt>
                        <dd>{{ trim(($employee->emergency_contact_name ?? '').' '.($employee->emergency_contact_phone ?? '')) ?: '—' }}</dd>
                    </div>
                </dl>
            </div>

            @if ($currentUser?->hasPermission('employees.update') || $currentUser?->hasPermission('employees.delete'))
                <div class="mt-6 flex flex-wrap gap-2 border-t border-line pt-4">
                    @if ($currentUser?->hasPermission('employees.update'))
                        @if ($employee->status === 'active')
                            <form method="POST" action="{{ route('employees.mark-left', $employee) }}" onsubmit="return confirm('Mark this employee as left? The verification page will report that they are no longer with the company.')">
                                @csrf
                                <button type="submit" class="rounded border border-line bg-white px-3 py-2 text-sm font-medium hover:bg-canvas">Mark as left</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('employees.reactivate', $employee) }}">
                                @csrf
                                <button type="submit" class="rounded border border-line bg-white px-3 py-2 text-sm font-medium hover:bg-canvas">Reactivate</button>
                            </form>
                        @endif
                        <form method="POST" action="{{ route('employees.regenerate-code', $employee) }}" onsubmit="return confirm('Assign a new verification code? The QR code already printed on the ID card will stop working and the new QR must be printed.')">
                            @csrf
                            <button type="submit" class="rounded border border-line bg-white px-3 py-2 text-sm font-medium hover:bg-canvas">Regenerate verification code</button>
                        </form>
                    @endif
                    @if ($currentUser?->hasPermission('employees.delete'))
                        <form method="POST" action="{{ route('employees.destroy', $employee) }}" onsubmit="return confirm('Delete this employee record? The record is kept, but the verification link will stop working.')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="rounded border border-red-200 bg-white px-3 py-2 text-sm font-medium text-red-800 hover:bg-red-50">Delete</button>
                        </form>
                    @endif
                </div>
            @endif
        </div>

        <div class="rounded border border-line bg-white p-4">
            <h2 class="text-sm font-semibold">ID card verification QR</h2>
            <p class="mt-1 text-sm text-muted">Place this QR code on the ID card. Scanning it opens the public verification page.</p>
            <img src="{{ $qrPreview }}" alt="Verification QR code for {{ $employee->full_name }}" class="mx-auto mt-4 h-44 w-44">
            <p class="mt-3 break-all text-center font-mono text-xs">{{ $employee->verification_code }}</p>
            <div class="mt-4">
                <label for="verification-url" class="block text-sm font-medium">Verification link</label>
                <div class="mt-1 flex gap-2">
                    <input id="verification-url" readonly value="{{ $verificationUrl }}" class="min-w-0 flex-1 rounded border border-line bg-canvas px-3 py-2 text-sm" onclick="this.select()">
                    <button type="button" class="shrink-0 rounded border border-line bg-white px-3 py-2 text-sm font-medium hover:bg-canvas" onclick="navigator.clipboard.writeText(document.getElementById('verification-url').value); this.textContent = 'Copied';">Copy</button>
                </div>
            </div>
            <a href="{{ route('employees.qr', $employee) }}" class="mt-4 block rounded bg-brand px-3 py-2 text-center text-sm font-medium text-white hover:bg-brand-dark">Download QR PNG</a>
            <p class="mt-2 text-xs text-muted">High-resolution PNG with a white quiet zone, ready to place on the printed ID card.</p>
        </div>
    </div>
</x-layouts.app>
