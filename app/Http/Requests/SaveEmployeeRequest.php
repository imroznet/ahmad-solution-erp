<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveEmployeeRequest extends FormRequest
{
    /**
     * @var list<string>
     */
    public const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        return $this->route('employee') instanceof Employee
            ? $user->hasPermission('employees.update')
            : $user->hasPermission('employees.create');
    }

    protected function prepareForValidation(): void
    {
        $values = [];

        foreach ([
            'employee_code',
            'full_name',
            'designation',
            'department',
            'blood_group',
            'phone',
            'email',
            'joining_date',
            'id_valid_until',
            'emergency_contact_name',
            'emergency_contact_phone',
        ] as $field) {
            $value = $this->input($field);
            $value = is_string($value) ? trim($value) : $value;
            $values[$field] = $value === '' ? null : $value;
        }

        $this->merge($values);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $photoMax = (int) config('asl.employees.photo_max_kilobytes', 2048);
        $photoMimes = config('asl.employees.photo_mimes', ['image/jpeg', 'image/png']);
        $photoMimes = is_array($photoMimes) ? array_values(array_filter($photoMimes, 'is_string')) : [];

        return [
            'employee_code' => [
                'required',
                'string',
                'max:20',
                Rule::unique(Employee::class, 'employee_code')->ignore($this->route('employee')),
            ],
            'full_name' => ['required', 'string', 'max:120'],
            'designation' => ['required', 'string', 'max:120'],
            'department' => ['nullable', 'string', 'max:120'],
            'blood_group' => ['nullable', 'string', Rule::in(self::BLOOD_GROUPS)],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:120'],
            'joining_date' => ['nullable', 'date'],
            'id_valid_until' => ['nullable', 'date'],
            'emergency_contact_name' => ['nullable', 'string', 'max:120'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'photo' => [
                'nullable',
                'file',
                'image',
                'mimetypes:'.implode(',', $photoMimes),
                'max:'.$photoMax,
            ],
            'remove_photo' => ['sometimes', 'boolean'],
        ];
    }
}
