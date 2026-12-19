<?php

namespace Tests\Feature;

use App\Employees\EmployeeModuleSql;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeVerificationControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EmployeeVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_employees_upgrade_sql_matches_the_committed_file(): void
    {
        $committed = file_get_contents(base_path('deploy/upgrade-employees-module.sql'));

        $this->assertIsString($committed);
        $this->assertSame($committed, EmployeeModuleSql::upgrade());
    }

    public function test_employees_are_managed_only_with_the_new_permissions(): void
    {
        $viewer = $this->userWithRole('viewer');
        $sales = $this->userWithRole('sales-executive');
        $admin = $this->userWithRole('administrator');
        $employee = $this->employee();

        foreach ([$viewer, $sales] as $user) {
            $this->actingAs($user)->get(route('employees.index'))->assertForbidden();
            $this->actingAs($user)->get(route('employees.create'))->assertForbidden();
            $this->actingAs($user)->post(route('employees.store'), $this->payload())->assertForbidden();
            $this->actingAs($user)->get(route('employees.show', $employee))->assertForbidden();
            $this->actingAs($user)->get(route('employees.edit', $employee))->assertForbidden();
            $this->actingAs($user)->put(route('employees.update', $employee), $this->payload())->assertForbidden();
            $this->actingAs($user)->delete(route('employees.destroy', $employee))->assertForbidden();
            $this->actingAs($user)->post(route('employees.mark-left', $employee))->assertForbidden();
            $this->actingAs($user)->post(route('employees.regenerate-code', $employee))->assertForbidden();
            $this->actingAs($user)->get(route('employees.qr', $employee))->assertForbidden();
            $this->actingAs($user)->get(route('employees.photo', $employee))->assertForbidden();
            $this->actingAs($user)->get(route('employees.visibility.edit'))->assertForbidden();
            $this->actingAs($user)->put(route('employees.visibility.update'), $this->visibilityPayload())->assertForbidden();
        }

        $this->actingAs($admin)->get(route('employees.index'))->assertOk()->assertSee('Test Employee');
        $this->actingAs($admin)->get(route('employees.create'))->assertOk();
        $this->actingAs($admin)->get(route('employees.show', $employee))->assertOk();
        $this->actingAs($admin)->get(route('employees.visibility.edit'))->assertOk();

        auth()->logout();
        $this->get(route('employees.index'))->assertRedirect(route('login'));
    }

    public function test_creating_an_employee_assigns_codes_and_the_employee_code_is_unique(): void
    {
        $admin = $this->userWithRole('administrator');

        $this->actingAs($admin)->get(route('employees.create'))->assertOk()->assertSee('AS-0001');

        $this->actingAs($admin)->post(route('employees.store'), $this->payload())
            ->assertRedirect();

        $employee = Employee::query()->sole();
        $this->assertSame('AS-0001', $employee->employee_code);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $employee->verification_code);
        $this->assertSame(Employee::STATUS_ACTIVE, $employee->status);

        $this->actingAs($admin)->get(route('employees.create'))->assertOk()->assertSee('AS-0002');

        $this->actingAs($admin)->post(route('employees.store'), $this->payload([
            'full_name' => 'Second Employee',
        ]))->assertSessionHasErrors('employee_code');
        $this->assertSame(1, Employee::query()->count());

        $other = $this->employee(['employee_code' => 'AS-0009', 'full_name' => 'Other Employee']);
        $this->actingAs($admin)->put(route('employees.update', $other), $this->payload([
            'employee_code' => 'AS-0001',
            'full_name' => 'Other Employee',
        ]))->assertSessionHasErrors('employee_code');
    }

    public function test_the_public_page_shows_the_default_fields_without_a_login(): void
    {
        $employee = $this->employee();

        $page = $this->get(route('employees.verify', ['code' => strtoupper($employee->verification_code)]));

        $page->assertOk();
        $page->assertSee('Test Employee');
        $page->assertSee('Valid');
        $page->assertSee('Service Engineer');
        $page->assertSee('Engineering');
        $page->assertSee('AS-0001');
        $page->assertSee('B+');
        $page->assertSee('ID valid until');
        $page->assertDontSee('01711000002');
        $page->assertDontSee('employee@example.com');
        $page->assertDontSee('Joining date');
        $page->assertDontSee('Emergency Person');
        $page->assertDontSee('01711000003');
        $page->assertHeader('Referrer-Policy', 'no-referrer');
        $page->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $audit = AuditLog::query()->where('event', 'employee_verification_viewed')->sole();
        $this->assertStringNotContainsString($employee->verification_code, (string) $audit->url);
        $this->assertStringNotContainsString($employee->verification_code, json_encode($audit, JSON_THROW_ON_ERROR));
    }

    public function test_visibility_switches_decide_what_the_public_page_shows(): void
    {
        $admin = $this->userWithRole('administrator');
        $employee = $this->employee();

        $this->actingAs($admin)->put(route('employees.visibility.update'), $this->visibilityPayload([
            'show_designation' => '0',
            'show_department' => '0',
            'show_employee_code' => '0',
            'show_blood_group' => '0',
            'show_phone' => '1',
            'show_email' => '1',
            'show_joining_date' => '1',
            'show_id_valid_until' => '0',
            'show_emergency_contact' => '1',
        ]))->assertRedirect(route('employees.visibility.edit'));

        auth()->logout();
        $page = $this->get(route('employees.verify', ['code' => $employee->verification_code]));

        $page->assertOk();
        $page->assertSee('Test Employee');
        $page->assertSee('Valid');
        $page->assertDontSee('Service Engineer');
        $page->assertDontSee('Engineering');
        $page->assertDontSee('AS-0001');
        $page->assertDontSee('B+');
        $page->assertDontSee('ID valid until');
        $page->assertSee('01711000002');
        $page->assertSee('employee@example.com');
        $page->assertSee('Joining date');
        $page->assertSee('Emergency Person');
        $page->assertSee('01711000003');
    }

    public function test_the_public_page_reports_expired_left_and_unknown_codes(): void
    {
        $expired = $this->employee([
            'employee_code' => 'AS-0002',
            'full_name' => 'Expired Employee',
            'id_valid_until' => now()->subDay()->toDateString(),
        ]);
        $left = $this->employee([
            'employee_code' => 'AS-0003',
            'full_name' => 'Left Employee',
            'status' => Employee::STATUS_LEFT,
            'id_valid_until' => now()->subDay()->toDateString(),
        ]);

        $this->get(route('employees.verify', ['code' => $expired->verification_code]))
            ->assertOk()
            ->assertSee('Expired Employee')
            ->assertSee('Expired')
            ->assertDontSee('No longer with the company');

        $this->get(route('employees.verify', ['code' => $left->verification_code]))
            ->assertOk()
            ->assertSee('Left Employee')
            ->assertSee('No longer with the company');

        $unknown = $this->get('/verify/employee/'.str_repeat('b', 32));
        $unknown->assertOk();
        $unknown->assertSee('This employee could not be verified');
        $unknown->assertDontSee('Expired Employee');
        $unknown->assertDontSee('Left Employee');

        $this->get('/verify/employee/notacode')
            ->assertOk()
            ->assertSee('This employee could not be verified');

        $rejected = AuditLog::query()->where('event', 'employee_verification_rejected')->get();
        $this->assertCount(2, $rejected);
        foreach ($rejected as $row) {
            $this->assertStringNotContainsString(str_repeat('b', 32), (string) $row->url);
        }
    }

    public function test_marking_left_and_reactivating_changes_the_public_status(): void
    {
        $admin = $this->userWithRole('administrator');
        $employee = $this->employee();

        $this->actingAs($admin)->post(route('employees.mark-left', $employee))->assertRedirect();
        $this->assertSame(Employee::STATUS_LEFT, $employee->refresh()->status);

        auth()->logout();
        $this->get(route('employees.verify', ['code' => $employee->verification_code]))
            ->assertSee('No longer with the company');

        $this->actingAs($admin)->post(route('employees.reactivate', $employee))->assertRedirect();
        $this->assertSame(Employee::STATUS_ACTIVE, $employee->refresh()->status);

        auth()->logout();
        $this->get(route('employees.verify', ['code' => $employee->verification_code]))
            ->assertSee('Valid')
            ->assertDontSee('No longer with the company');
    }

    public function test_regenerating_the_code_stops_the_old_link(): void
    {
        $admin = $this->userWithRole('administrator');
        $employee = $this->employee();
        $oldCode = $employee->verification_code;

        $this->actingAs($admin)->post(route('employees.regenerate-code', $employee))->assertRedirect();

        $employee->refresh();
        $this->assertNotSame($oldCode, $employee->verification_code);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $employee->verification_code);

        auth()->logout();
        $this->get(route('employees.verify', ['code' => $oldCode]))
            ->assertSee('This employee could not be verified');
        $this->get(route('employees.verify', ['code' => $employee->verification_code]))
            ->assertSee('Test Employee');
    }

    public function test_deleting_an_employee_stops_the_verification_link(): void
    {
        $admin = $this->userWithRole('administrator');
        $employee = $this->employee();

        $this->actingAs($admin)->delete(route('employees.destroy', $employee))
            ->assertRedirect(route('employees.index'));

        $this->assertSoftDeleted($employee);

        auth()->logout();
        $this->get(route('employees.verify', ['code' => $employee->verification_code]))
            ->assertSee('This employee could not be verified');
    }

    public function test_the_photo_is_private_and_served_only_while_the_switch_is_on(): void
    {
        Storage::fake('local');
        $admin = $this->userWithRole('administrator');

        $this->actingAs($admin)->post(route('employees.store'), $this->payload([
            'photo' => UploadedFile::fake()->image('portrait.jpg', 120, 120),
        ]))->assertRedirect();

        $employee = Employee::query()->sole();
        $this->assertIsString($employee->photo_path);
        $this->assertStringStartsWith('employee-photos/'.$employee->getKey().'/', $employee->photo_path);
        Storage::disk('local')->assertExists($employee->photo_path);

        $this->actingAs($admin)->get(route('employees.photo', $employee))->assertOk();

        auth()->logout();
        $this->get(route('employees.verify', ['code' => $employee->verification_code]))
            ->assertSee(route('employees.verify.photo', ['code' => $employee->verification_code]), false);
        $this->get(route('employees.verify.photo', ['code' => $employee->verification_code]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $control = EmployeeVerificationControl::current();
        $control->show_photo = false;
        $control->save();

        $this->get(route('employees.verify', ['code' => $employee->verification_code]))
            ->assertDontSee(route('employees.verify.photo', ['code' => $employee->verification_code]), false);
        $this->get(route('employees.verify.photo', ['code' => $employee->verification_code]))
            ->assertNotFound();
        $this->get(route('employees.verify.photo', ['code' => str_repeat('c', 32)]))
            ->assertNotFound();
    }

    public function test_a_non_image_photo_is_refused(): void
    {
        Storage::fake('local');
        $admin = $this->userWithRole('administrator');

        $this->actingAs($admin)->post(route('employees.store'), $this->payload([
            'photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'),
        ]))->assertSessionHasErrors('photo');

        $this->assertSame(0, Employee::query()->count());
    }

    public function test_the_qr_download_is_a_high_resolution_png(): void
    {
        $admin = $this->userWithRole('administrator');
        $employee = $this->employee();

        $response = $this->actingAs($admin)->get(route('employees.qr', $employee));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/png');
        $this->assertSame(
            'attachment; filename="Employee AS-0001 QR.png"',
            (string) $response->headers->get('Content-Disposition'),
        );

        $png = (string) $response->getContent();
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        $width = unpack('N', substr($png, 16, 4));
        $this->assertIsArray($width);
        $this->assertGreaterThanOrEqual(1000, $width[1]);
    }

    public function test_the_employee_list_searches_and_filters_by_status(): void
    {
        $admin = $this->userWithRole('administrator');
        $this->employee();
        $this->employee([
            'employee_code' => 'AS-0002',
            'full_name' => 'Departed Person',
            'status' => Employee::STATUS_LEFT,
        ]);

        $this->actingAs($admin)->get(route('employees.index', ['search' => 'Departed']))
            ->assertOk()
            ->assertSee('Departed Person')
            ->assertDontSee('Test Employee');

        $this->actingAs($admin)->get(route('employees.index', ['status' => 'active']))
            ->assertOk()
            ->assertSee('Test Employee')
            ->assertDontSee('Departed Person');

        $this->actingAs($admin)->get(route('employees.index', ['status' => 'left']))
            ->assertOk()
            ->assertSee('Departed Person')
            ->assertDontSee('Test Employee');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function employee(array $overrides = []): Employee
    {
        return Employee::query()->create(array_merge([
            'employee_code' => 'AS-0001',
            'full_name' => 'Test Employee',
            'designation' => 'Service Engineer',
            'department' => 'Engineering',
            'blood_group' => 'B+',
            'phone' => '01711000002',
            'email' => 'employee@example.com',
            'joining_date' => '2026-01-05',
            'id_valid_until' => now()->addYear()->toDateString(),
            'emergency_contact_name' => 'Emergency Person',
            'emergency_contact_phone' => '01711000003',
            'status' => Employee::STATUS_ACTIVE,
            'verification_code' => Employee::newVerificationCode(),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'employee_code' => 'AS-0001',
            'full_name' => 'Test Employee',
            'designation' => 'Service Engineer',
            'department' => 'Engineering',
            'blood_group' => 'B+',
            'phone' => '01711000002',
            'email' => 'employee@example.com',
            'joining_date' => '2026-01-05',
            'id_valid_until' => now()->addYear()->toDateString(),
            'emergency_contact_name' => 'Emergency Person',
            'emergency_contact_phone' => '01711000003',
        ], $overrides);
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function visibilityPayload(array $overrides = []): array
    {
        $payload = [];

        foreach (EmployeeVerificationControl::FIELDS as $field => $definition) {
            $payload[$field] = $definition['default'] ? '1' : '0';
        }

        return array_merge($payload, $overrides);
    }
}
