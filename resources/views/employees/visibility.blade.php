<x-layouts.app title="Verification visibility">
    <h1 class="text-xl font-semibold">Verification visibility</h1>
    <p class="mt-1 max-w-2xl text-sm text-muted">Choose which employee fields the public verification page shows when an ID-card QR code is scanned. The employee name and the verification status — valid, expired, or no longer with the company — are always shown. Changes apply to every employee at once.</p>

    <form method="POST" action="{{ route('employees.visibility.update') }}" class="mt-6 max-w-2xl space-y-4 rounded border border-line bg-white px-4 py-4">
        @csrf
        @method('PUT')

        @foreach ($fields as $field => $definition)
            <input type="hidden" name="{{ $field }}" value="0">
            <label class="flex items-start gap-3 text-sm">
                <input type="checkbox" name="{{ $field }}" value="1" class="mt-1" @checked(filter_var(old($field, $control->shows($field)), FILTER_VALIDATE_BOOLEAN))>
                <span>
                    <span class="font-medium">{{ $definition['label'] }}</span>
                    <span class="mt-1 block text-muted">{{ $definition['default'] ? 'Shown by default.' : 'Hidden by default.' }}</span>
                </span>
            </label>
            @error($field)
                <p class="text-sm text-red-800">{{ $message }}</p>
            @enderror
        @endforeach

        <div class="flex gap-2 pt-2">
            <button type="submit" class="rounded bg-brand px-3 py-2 text-sm font-medium text-white hover:bg-brand-dark">Save</button>
            <a href="{{ route('employees.index') }}" class="rounded border border-line bg-white px-3 py-2 text-sm">Back to employees</a>
        </div>
    </form>
</x-layouts.app>
