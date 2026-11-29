<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HealthAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_check_reveals_nothing_sensitive(): void
    {
        $response = $this->getJson('/health');

        $response->assertOk()->assertExactJson(['status' => 'ok']);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $plain = $this->get('/up');
        $plain->assertOk();
        $plain->assertSee('Service is available.');
        $plain->assertDontSee('SQLSTATE');
        $plain->assertDontSee('APP_KEY');
        $plain->assertDontSee('stack');
    }

    public function test_health_route_does_not_start_a_session(): void
    {
        $middleware = collect(app('router')->getRoutes()->getByName('health')->gatherMiddleware())
            ->map(fn ($name) => is_string($name) ? $name : '')
            ->implode(' ');

        $this->assertStringNotContainsString(StartSession::class, $middleware);
        $this->assertStringNotContainsString('StartSession', $middleware);
    }

    public function test_guest_is_sent_to_sign_in_and_registration_does_not_exist(): void
    {
        $this->get('/')->assertRedirect(route('login'));
        $this->get('/register')->assertNotFound();
    }

    public function test_login_page_includes_a_csrf_field_and_security_headers(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertSee('name="_token"', false);
        $response->assertSee('Ahmad Solution Ltd.');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    }

    public function test_the_guest_layout_shows_the_company_logo_and_the_display_name(): void
    {
        $login = $this->get('/login');
        $login->assertOk();
        $login->assertSee('AHMAD SOLUTION LTD', false);
        $login->assertSee('Business management');
        $login->assertSee('>AS<', false);
        $login->assertSee('Sign in — '.config('asl.company.legal_name'), false);
        $login->assertDontSee('h-11 w-auto', false);

        $reset = $this->get('/forgot-password');
        $reset->assertOk();
        $reset->assertSee('AHMAD SOLUTION LTD', false);
        $reset->assertSee('Reset password — '.config('asl.company.legal_name'), false);
        $reset->assertSee('>AS<', false);

        Storage::fake('local');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $this->assertIsString($png);
        Storage::disk('local')->put('company-logo/mark.png', $png);
        CompanyProfile::query()->create([
            'legal_name' => 'Ahmad Solution Ltd.',
            'financial_year_starts_on' => '2025-07-01',
            'financial_year_ends_on' => '2026-06-30',
            'currency_code' => 'BDT',
            'logo_path' => 'company-logo/mark.png',
        ]);

        $withLogo = $this->get('/login');
        $withLogo->assertOk();
        $withLogo->assertSee('src="data:image/png;base64,'.base64_encode($png).'"', false);
        $withLogo->assertSee('class="h-11 w-auto"', false);
        $withLogo->assertSee('AHMAD SOLUTION LTD', false);
        $withLogo->assertSee('Business management');
        $withLogo->assertDontSee('>AS<', false);
        $withLogo->assertSee('Sign in — '.config('asl.company.legal_name'), false);
        $this->assertSame('Ahmad Solution Ltd.', config('asl.company.legal_name'));
    }

    public function test_private_storage_is_not_publicly_routed(): void
    {
        $this->get('/storage/secret.pdf')->assertNotFound();
    }

    public function test_environment_example_contains_placeholders_only(): void
    {
        $contents = (string) file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression('/^APP_KEY=$/m', $contents);
        $this->assertMatchesRegularExpression('/^DB_PASSWORD=$/m', $contents);
        $this->assertMatchesRegularExpression('/^DB_DATABASE=ahmadcom_asl_erp$/m', $contents);
        $this->assertMatchesRegularExpression('/^DB_USERNAME=ahmadcom_asl_user$/m', $contents);
        $this->assertDoesNotMatchRegularExpression('/^MAIL_PASSWORD=.+$/m', $contents);
        $this->assertStringNotContainsString('Correct-Horse', $contents);
    }

    public function test_inactive_session_is_signed_out(): void
    {
        $user = $this->userWithRole('viewer', ['is_active' => false]);

        $this->actingAs($user)->get('/')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_system_status_hides_credentials(): void
    {
        $admin = $this->userWithRole('administrator');

        $response = $this->actingAs($admin)->get('/system');

        $response->assertOk();
        $response->assertSee('intl');
        $response->assertSee('bcmath');
        $response->assertSee('connected');
        $response->assertDontSee(':memory:');
        $response->assertDontSee('DB_PASSWORD');
        $response->assertDontSee((string) config('app.key'));
    }

    public function test_viewer_cannot_open_system_status(): void
    {
        $viewer = $this->userWithRole('viewer');

        $this->actingAs($viewer)->get('/system')->assertForbidden();
    }

    public function test_user_factory_can_be_created(): void
    {
        $this->seedAccess();
        $this->assertInstanceOf(User::class, User::factory()->create());
    }
}
