<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * One employee record. The verification code is the public identity printed
 * as a QR code on the ID card; the employee code is the human ID number.
 * Deleting keeps the record and stops the verification link from working.
 */
#[Fillable([
    'employee_code',
    'full_name',
    'designation',
    'department',
    'photo_path',
    'blood_group',
    'phone',
    'email',
    'joining_date',
    'id_valid_until',
    'emergency_contact_name',
    'emergency_contact_phone',
    'status',
    'verification_code',
    'created_by',
    'updated_by',
])]
class Employee extends Model
{
    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_LEFT = 'left';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'joining_date' => 'date',
            'id_valid_until' => 'date',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function statusLabel(): string
    {
        return $this->status === self::STATUS_LEFT ? 'Left' : 'Active';
    }

    /**
     * What the public verification page reports for this employee.
     * Leaving the company outranks an expired ID card.
     *
     * @return 'valid'|'expired'|'left'
     */
    public function verificationStatus(): string
    {
        if ($this->status === self::STATUS_LEFT) {
            return 'left';
        }

        return $this->idExpired() ? 'expired' : 'valid';
    }

    public function verificationStatusLabel(): string
    {
        return match ($this->verificationStatus()) {
            'left' => 'No longer with the company',
            'expired' => 'Expired',
            default => 'Valid',
        };
    }

    public function idExpired(): bool
    {
        $validUntil = $this->getAttribute('id_valid_until');

        if (! $validUntil instanceof Carbon) {
            return false;
        }

        $today = now()->timezone((string) config('app.timezone'))->startOfDay();

        return $validUntil->copy()->startOfDay()->lt($today);
    }

    public function verificationUrl(): string
    {
        return route('employees.verify', ['code' => $this->stringAttribute('verification_code')]);
    }

    public function stringAttribute(string $key): string
    {
        $value = $this->getAttribute($key);

        return is_string($value) ? $value : '';
    }

    /**
     * A random code in the same form as a document verification code.
     * It is not derived from the employee code or the record id.
     */
    public static function newVerificationCode(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * The next free AS-#### employee code, counting deleted records so a
     * code printed on an old ID card is never suggested again.
     */
    public static function suggestedCode(): string
    {
        $prefix = (string) config('asl.employees.code_prefix', 'AS');
        $highest = 0;

        self::withTrashed()
            ->where('employee_code', 'like', $prefix.'-%')
            ->pluck('employee_code')
            ->each(function (mixed $code) use ($prefix, &$highest): void {
                if (is_string($code) && preg_match('/^'.preg_quote($prefix, '/').'-([0-9]+)$/', $code, $matches) === 1) {
                    $highest = max($highest, (int) $matches[1]);
                }
            });

        return sprintf('%s-%04d', $prefix, $highest + 1);
    }
}
