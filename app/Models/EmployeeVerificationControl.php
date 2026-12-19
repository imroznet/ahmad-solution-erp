<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which employee fields the public verification page shows. One row, like
 * the public site controls. The employee name and the verification status
 * are always shown and have no switch here.
 */
class EmployeeVerificationControl extends Model
{
    /**
     * Switch name, public-page label, and the default before anyone saves.
     * Contact details stay off until the owner turns them on.
     *
     * @var array<string, array{label: string, default: bool}>
     */
    public const FIELDS = [
        'show_photo' => ['label' => 'Photo', 'default' => true],
        'show_designation' => ['label' => 'Designation', 'default' => true],
        'show_department' => ['label' => 'Department', 'default' => true],
        'show_employee_code' => ['label' => 'Employee ID', 'default' => true],
        'show_blood_group' => ['label' => 'Blood group', 'default' => true],
        'show_phone' => ['label' => 'Phone', 'default' => false],
        'show_email' => ['label' => 'Email', 'default' => false],
        'show_joining_date' => ['label' => 'Joining date', 'default' => false],
        'show_id_valid_until' => ['label' => 'ID valid until', 'default' => true],
        'show_emergency_contact' => ['label' => 'Emergency contact', 'default' => false],
    ];

    protected $fillable = [
        'show_photo',
        'show_designation',
        'show_department',
        'show_employee_code',
        'show_blood_group',
        'show_phone',
        'show_email',
        'show_joining_date',
        'show_id_valid_until',
        'show_emergency_contact',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        $casts = [];

        foreach (array_keys(self::FIELDS) as $field) {
            $casts[$field] = 'boolean';
        }

        return $casts;
    }

    /**
     * The stored row, or the defaults when the row has not been created yet.
     * Reading never writes.
     */
    public static function current(): self
    {
        $control = self::query()->find(1);

        if ($control instanceof self) {
            return $control;
        }

        $defaults = [];

        foreach (self::FIELDS as $field => $definition) {
            $defaults[$field] = $definition['default'];
        }

        return new self($defaults);
    }

    public function shows(string $field): bool
    {
        return $this->getAttribute($field) === true;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
