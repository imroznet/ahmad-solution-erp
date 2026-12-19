<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveEmployeeVisibilityRequest;
use App\Models\EmployeeVerificationControl;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class EmployeeVisibilityController extends Controller
{
    public function edit(): View
    {
        return view('employees.visibility', [
            'control' => EmployeeVerificationControl::current(),
            'fields' => EmployeeVerificationControl::FIELDS,
        ]);
    }

    public function update(SaveEmployeeVisibilityRequest $request, AuditLogger $audit): RedirectResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $control = EmployeeVerificationControl::current();

        if (! $control->exists) {
            $control->id = 1;
        }

        $before = [];

        foreach (array_keys(EmployeeVerificationControl::FIELDS) as $field) {
            $before[$field] = $control->shows($field);
        }

        foreach (array_keys(EmployeeVerificationControl::FIELDS) as $field) {
            $control->setAttribute($field, $request->boolean($field));
        }

        $control->updated_by = $actor->getKey();
        $control->save();

        $after = [];

        foreach (array_keys(EmployeeVerificationControl::FIELDS) as $field) {
            $after[$field] = $control->shows($field);
        }

        $audit->record('employee_verification_visibility_updated', $control, $before, $after, actor: $actor);

        return redirect()->route('employees.visibility.edit')
            ->with('status', 'Verification visibility saved. The public page follows these choices now.');
    }
}
