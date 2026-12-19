<?php

namespace App\Http\Controllers;

use App\Company\PrivateFileStore;
use App\Http\Requests\SaveEmployeeRequest;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuditLogger;
use App\Verification\QrCodeImage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, [Employee::STATUS_ACTIVE, Employee::STATUS_LEFT, 'all'], true)) {
            $status = 'all';
        }

        $employees = Employee::query();

        if ($search !== '') {
            $employees->where(function ($query) use ($search): void {
                $query->where('full_name', 'like', '%'.$search.'%')
                    ->orWhere('employee_code', 'like', '%'.$search.'%')
                    ->orWhere('designation', 'like', '%'.$search.'%');
            });
        }

        if ($status !== 'all') {
            $employees->where('status', $status);
        }

        return view('employees.index', [
            'employees' => $employees->orderBy('employee_code')->paginate(15)->withQueryString(),
            'search' => $search,
            'status' => $status,
        ]);
    }

    public function create(): View
    {
        return view('employees.form', [
            'employee' => null,
            'suggestedCode' => Employee::suggestedCode(),
            'bloodGroups' => SaveEmployeeRequest::BLOOD_GROUPS,
        ]);
    }

    public function store(SaveEmployeeRequest $request, PrivateFileStore $files, AuditLogger $audit): RedirectResponse
    {
        $actor = $this->actor($request->user());
        $attributes = $request->safe()->except(['photo', 'remove_photo']);
        $photo = $request->file('photo');

        $employee = DB::transaction(function () use ($attributes, $actor, $photo, $files): Employee {
            $employee = $this->createWithVerificationCode($attributes, $actor);

            if ($photo instanceof UploadedFile) {
                $stored = $files->store($photo, 'employee-photos/'.$employee->getKey(), errorKey: 'photo');
                $employee->photo_path = $stored->path;
                $employee->save();
            }

            return $employee;
        });

        $audit->record('employee_created', $employee, newValues: [
            'employee_code' => $employee->employee_code,
            'full_name' => $employee->full_name,
            'designation' => $employee->designation,
        ], actor: $actor);

        return redirect()->route('employees.show', $employee)->with('status', 'Employee saved. The verification QR is ready below.');
    }

    public function show(Employee $employee, QrCodeImage $qr): View
    {
        $url = $employee->verificationUrl();

        return view('employees.show', [
            'employee' => $employee,
            'verificationUrl' => $url,
            'qrPreview' => 'data:image/png;base64,'.base64_encode($qr->png($url, 264, 24)),
        ]);
    }

    public function edit(Employee $employee): View
    {
        return view('employees.form', [
            'employee' => $employee,
            'suggestedCode' => $employee->employee_code,
            'bloodGroups' => SaveEmployeeRequest::BLOOD_GROUPS,
        ]);
    }

    public function update(SaveEmployeeRequest $request, Employee $employee, PrivateFileStore $files, AuditLogger $audit): RedirectResponse
    {
        $actor = $this->actor($request->user());
        $attributes = $request->safe()->except(['photo', 'remove_photo']);
        $photo = $request->file('photo');
        $previousPhoto = $employee->photo_path;

        $changed = DB::transaction(function () use ($employee, $attributes, $actor, $photo, $files, $request): array {
            $employee->fill($attributes);
            $employee->updated_by = $actor->getKey();
            $changed = array_keys($employee->getDirty());

            if ($photo instanceof UploadedFile) {
                $stored = $files->store($photo, 'employee-photos/'.$employee->getKey(), errorKey: 'photo');
                $employee->photo_path = $stored->path;
                $changed[] = 'photo';
            } elseif ($request->boolean('remove_photo') && is_string($employee->photo_path)) {
                $employee->photo_path = null;
                $changed[] = 'photo';
            }

            $employee->save();

            return array_values(array_unique($changed));
        });

        if (is_string($previousPhoto) && $previousPhoto !== '' && $previousPhoto !== $employee->photo_path) {
            $files->delete($previousPhoto);
        }

        $audit->record('employee_updated', $employee, newValues: [
            'employee_code' => $employee->employee_code,
            'full_name' => $employee->full_name,
            'changed' => $changed,
        ], actor: $actor);

        return redirect()->route('employees.show', $employee)->with('status', 'Employee updated.');
    }

    public function destroy(Employee $employee, AuditLogger $audit): RedirectResponse
    {
        $actor = $this->actor(request()->user());
        $values = [
            'employee_code' => $employee->employee_code,
            'full_name' => $employee->full_name,
        ];
        $employee->delete();

        $audit->record('employee_deleted', $employee, oldValues: $values, actor: $actor);

        return redirect()->route('employees.index')->with('status', 'Employee deleted. The record is kept and the verification link no longer works.');
    }

    public function markLeft(Employee $employee, AuditLogger $audit): RedirectResponse
    {
        return $this->changeStatus($employee, Employee::STATUS_LEFT, $audit);
    }

    public function reactivate(Employee $employee, AuditLogger $audit): RedirectResponse
    {
        return $this->changeStatus($employee, Employee::STATUS_ACTIVE, $audit);
    }

    public function regenerateCode(Employee $employee, AuditLogger $audit): RedirectResponse
    {
        $actor = $this->actor(request()->user());

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $employee->verification_code = Employee::newVerificationCode();
                $employee->updated_by = $actor->getKey();
                $employee->save();
                break;
            } catch (UniqueConstraintViolationException) {
                if ($attempt === 4) {
                    throw new \RuntimeException('A verification code could not be assigned.');
                }
            }
        }

        $audit->record('employee_verification_code_regenerated', $employee, newValues: [
            'employee_code' => $employee->employee_code,
            'full_name' => $employee->full_name,
        ], actor: $actor);

        return redirect()->route('employees.show', $employee)
            ->with('status', 'A new verification code was assigned. The old QR link no longer works; print the new QR for the ID card.');
    }

    public function qr(Employee $employee, QrCodeImage $qr): Response
    {
        $png = $qr->png($employee->verificationUrl(), 1000, 100);
        $filename = 'Employee '.$employee->employee_code.' QR.png';

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function photo(Employee $employee): StreamedResponse
    {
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

    private function changeStatus(Employee $employee, string $status, AuditLogger $audit): RedirectResponse
    {
        $actor = $this->actor(request()->user());
        $before = $employee->status;
        $employee->status = $status;
        $employee->updated_by = $actor->getKey();
        $employee->save();

        $audit->record('employee_status_changed', $employee, oldValues: [
            'status' => $before,
        ], newValues: [
            'employee_code' => $employee->employee_code,
            'full_name' => $employee->full_name,
            'status' => $status,
        ], actor: $actor);

        $message = $status === Employee::STATUS_LEFT
            ? 'Employee marked as left. The verification page now reports that they are no longer with the company.'
            : 'Employee reactivated. The verification page reports the ID card status again.';

        return redirect()->route('employees.show', $employee)->with('status', $message);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createWithVerificationCode(array $attributes, User $actor): Employee
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                return Employee::query()->create([
                    ...$attributes,
                    'status' => Employee::STATUS_ACTIVE,
                    'verification_code' => Employee::newVerificationCode(),
                    'created_by' => $actor->getKey(),
                    'updated_by' => $actor->getKey(),
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                // A taken employee code is a form error, not a code collision.
                if (! str_contains($exception->getMessage(), 'verification_code') || $attempt === 4) {
                    throw $exception;
                }
            }
        }

        throw new \RuntimeException('A verification code could not be assigned.');
    }

    private function actor(mixed $user): User
    {
        if (! $user instanceof User) {
            abort(403);
        }

        return $user;
    }
}
