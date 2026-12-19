<?php

namespace App\Http\Requests;

use App\Models\EmployeeVerificationControl;
use Illuminate\Foundation\Http\FormRequest;

class SaveEmployeeVisibilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('employees.visibility.manage') === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [];

        foreach (array_keys(EmployeeVerificationControl::FIELDS) as $field) {
            $rules[$field] = ['required', 'boolean'];
        }

        return $rules;
    }
}
