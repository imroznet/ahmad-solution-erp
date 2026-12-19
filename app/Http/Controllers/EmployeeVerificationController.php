<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeVerificationControl;
use App\Quotations\QuotationPdfRenderer;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The page an ID-card QR code opens. No login. The code is the only key,
 * the lookup is rate limited and audited, and the code itself is never
 * written to the audit log. Which fields appear is the owner's choice on
 * the verification visibility screen.
 */
class EmployeeVerificationController extends Controller
{
    public function show(string $code, AuditLogger $audit, QuotationPdfRenderer $letterhead): View
    {
        $employee = $this->find($code);

        if ($employee === null) {
            $audit->record('employee_verification_rejected');

            return view('verification.employee', [
                'employee' => null,
                'control' => EmployeeVerificationControl::current(),
                'company' => $letterhead->letterhead(),
                'logo' => $letterhead->logoDataUri(),
            ]);
        }

        $audit->record('employee_verification_viewed', $employee, newValues: [
            'employee_code' => $employee->employee_code,
            'status' => $employee->verificationStatus(),
        ]);

        return view('verification.employee', [
            'employee' => $employee,
            'control' => EmployeeVerificationControl::current(),
            'company' => $letterhead->letterhead(),
            'logo' => $letterhead->logoDataUri(),
        ]);
    }

    /**
     * The photo is served only through this route, only while the photo
     * switch is on. There is no public disk URL for it.
     */
    public function photo(string $code): StreamedResponse
    {
        $employee = $this->find($code);
        $control = EmployeeVerificationControl::current();

        abort_unless($employee instanceof Employee && $control->shows('show_photo'), 404);

        $path = $employee->photo_path;
        abort_unless(is_string($path) && str_starts_with($path, 'employee-photos/') && ! str_contains($path, '..'), 404);
        abort_unless(Storage::disk('local')->exists($path), 404);

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };

        return Storage::disk('local')->response($path, 'employee-photo', [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function find(string $code): ?Employee
    {
        $normalized = strtolower($code);

        if (preg_match('/^[a-f0-9]{32}$/', $normalized) !== 1) {
            return null;
        }

        return Employee::query()->where('verification_code', $normalized)->first();
    }
}
