<?php

namespace Tests\Feature;

use App\Models\Party;
use App\Models\Permission;
use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\QuotationRevision;
use App\Models\Role;
use App\Models\User;
use App\Quotations\QuotationModuleInstaller;
use App\Quotations\QuotationModuleSql;
use App\Quotations\QuotationStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QuotationModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Freeze time inside the quotation validity window. The payload
        // uses valid_until 2026-12-01, and respond() marks the quotation
        // expired (and refuses the acceptance) once the real date passes
        // it, which silently breaks the challan setup in the
        // referenced-line tests. DeliveryDocumentTest and DocumentRevertTest
        // freeze to the same date.
        Carbon::setTestNow(Carbon::parse('2026-11-04 10:00:00', 'Asia/Dhaka'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_guests_and_unrelated_roles_cannot_open_quotations(): void
    {
        $this->get('/quotations')->assertRedirect(route('login'));

        $viewer = $this->userWithRole('viewer');
        $documents = $this->userWithRole('document-manager');
        $party = $this->party();
        $sales = $this->userWithRole('sales-executive');
        $this->actingAs($sales)->post('/quotations', $this->payload($party))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();

        $this->actingAs($viewer)->get('/quotations')->assertForbidden();
        $this->actingAs($documents)->get('/quotations')->assertForbidden();
        $this->actingAs($documents)->get(route('quotations.show', $quotation))->assertForbidden();
        $this->actingAs($documents)->post('/quotations', $this->payload($party))->assertForbidden();
        $this->actingAs($viewer)->get('/')->assertOk()->assertDontSee('Open quotations');
    }

    public function test_draft_lines_can_be_reordered_and_inserted_above_or_below(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $customer = $this->party();
        $lines = [
            ['description' => 'First product', 'unit' => 'pcs', 'quantity' => '1', 'unit_price' => '100.00'],
            ['description' => 'Second product', 'unit' => 'pcs', 'quantity' => '2', 'unit_price' => '200.00'],
        ];
        $this->actingAs($sales)->post('/quotations', $this->payload($customer, ['lines' => $lines]))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();

        $this->actingAs($sales)->get(route('quotations.edit', $quotation))
            ->assertOk()
            ->assertSee('+ Add above')
            ->assertSee('+ Add below')
            ->assertSee('↑ Up')
            ->assertSee('↓ Down');

        // Saving the lines in a new order, as the move and insert controls
        // submit them, stores that order as the line positions.
        $reordered = [
            $lines[1],
            ['description' => 'Inserted product', 'unit' => 'pcs', 'quantity' => '1', 'unit_price' => '50.00'],
            $lines[0],
        ];
        $this->actingAs($sales)->put(route('quotations.update', $quotation), $this->payload($customer, ['lines' => $reordered]))->assertRedirect();

        $stored = $quotation->currentRevision()->firstOrFail()->lines()->get()
            ->map(fn (QuotationLine $line): array => [$line->position, $line->description])
            ->all();
        $this->assertSame([[1, 'Second product'], [2, 'Inserted product'], [3, 'First product']], $stored);
    }

    public function test_a_quotation_is_created_only_for_an_active_customer_and_keeps_its_snapshot(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $supplier = $this->party('supplier', ['legal_name' => 'Only Supplier Ltd.']);
        $inactive = $this->party('customer', ['legal_name' => 'Quiet Customer', 'status' => 'inactive']);
        $customer = $this->party();
        $customer->contacts()->create([
            'name' => 'Nadia Rahman',
            'designation' => 'Manager',
            'email' => 'nadia@padma.example',
            'phone' => '01711000002',
            'is_primary' => true,
            'is_active' => true,
        ]);
        $customer->addresses()->create([
            'address_type' => 'billing',
            'address_line_1' => '12 Green Road',
            'district' => 'Dhaka',
            'country' => 'Bangladesh',
            'is_default_billing' => true,
            'is_default_shipping' => true,
            'is_active' => true,
        ]);

        $this->actingAs($sales)->post('/quotations', $this->payload($supplier))->assertSessionHasErrors('party_id');
        $this->actingAs($sales)->post('/quotations', $this->payload($inactive))->assertSessionHasErrors('party_id');
        $this->actingAs($sales)->post('/quotations', $this->payload($customer, [
            'lines' => [[
                'description' => 'Network survey',
                'unit' => 'job',
                'quantity' => '1.0005',
                'unit_price' => '10.00',
            ]],
        ]))->assertRedirect();

        $quotation = Quotation::query()->firstOrFail();
        $revision = $quotation->currentRevision()->firstOrFail();

        $this->assertSame('customer', $quotation->party_role);
        $this->assertSame($customer->id, $quotation->party_id);
        $this->assertSame(QuotationStatus::DRAFT, $quotation->status);
        $this->assertSame('Padma Engineering Ltd.', $revision->party_legal_name);
        $this->assertSame('Nadia Rahman', $revision->contact_name);
        $this->assertSame('012345678901', $revision->party_tin);
        $this->assertSame('10.01', $revision->total);
        $this->assertSame('excluded', $revision->tax_treatment);
        $this->assertStringContainsString('Tax is excluded', (string) $revision->tax_notice);
        $this->assertSame(1, $revision->lines()->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'quotation_created']);

        $customer->update(['legal_name' => 'Padma Engineering Limited']);
        $this->assertSame('Padma Engineering Ltd.', $revision->fresh()?->party_legal_name);

        $this->actingAs($sales)->put(route('quotations.update', $quotation), $this->payload($customer))->assertRedirect();
        $this->assertSame('Padma Engineering Limited', $revision->fresh()?->party_legal_name);
        $this->assertSame($revision->id, $quotation->fresh()?->current_revision_id);
    }

    public function test_sales_cannot_see_a_quotation_without_customer_access_and_filters_stay_bounded(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $accounts = $this->userWithRole('accountant');
        $customer = $this->party();

        foreach (range(1, 16) as $number) {
            $this->actingAs($sales)->post('/quotations', $this->payload($customer, [
                'customer_notes' => sprintf('Quote %02d', $number),
                'lines' => [[
                    'description' => sprintf('Line %02d', $number),
                    'unit' => 'job',
                    'quantity' => '1',
                    'unit_price' => sprintf('%d.00', $number),
                ]],
            ]))->assertRedirect();
        }

        $first = Quotation::query()->orderBy('id')->firstOrFail();
        $last = Quotation::query()->orderByDesc('id')->firstOrFail();

        $this->actingAs($sales)->get('/quotations?page=2')
            ->assertOk()
            ->assertSee($first->number)
            ->assertDontSee($last->number);

        $this->actingAs($sales)->get('/quotations?number='.$last->number)
            ->assertOk()
            ->assertSee($last->number)
            ->assertDontSee($first->number);

        $this->actingAs($sales)->get('/quotations?customer='.urlencode('Padma'))
            ->assertOk()
            ->assertSee($last->number);

        $this->actingAs($sales)->get('/quotations?customer='.urlencode('%'))
            ->assertOk()
            ->assertDontSee($last->number);

        $role = Role::query()->where('slug', 'accountant')->firstOrFail();
        $role->permissions()->detach(Permission::query()->whereIn('slug', [
            'parties.view',
            'customers.view',
            'customers.manage',
        ])->pluck('id'));
        $accounts->unsetRelation('roles');

        $this->actingAs($accounts)->get('/quotations')->assertOk()->assertDontSee($last->number);
        $this->actingAs($accounts)->get(route('quotations.show', $last))->assertNotFound();
        $this->actingAs($sales)->get(route('quotations.show', $last))->assertOk()->assertSee('SECRET-NOTE');
    }

    public function test_installer_adds_quotation_grants_without_changing_other_custom_grants(): void
    {
        $this->seedAccess();
        $viewer = Role::query()->where('slug', 'viewer')->firstOrFail();
        $audit = Permission::query()->where('slug', 'audit.view')->firstOrFail();
        $viewer->permissions()->sync([$audit->id]);

        $sales = Role::query()->where('slug', 'sales-executive')->firstOrFail();
        $customers = Permission::query()->where('slug', 'customers.view')->firstOrFail();
        $sales->permissions()->detach($customers->id);
        $sales->permissions()->detach(Permission::query()->where('slug', 'quotations.view')->firstOrFail());

        app(QuotationModuleInstaller::class)->install();

        $viewer->unsetRelation('permissions');
        $sales->unsetRelation('permissions');

        $this->assertSame(['audit.view'], $viewer->permissions()->orderBy('slug')->pluck('slug')->all());
        $this->assertFalse($sales->permissions->contains('slug', 'customers.view'));
        $this->assertTrue($sales->permissions->contains('slug', 'quotations.view'));
        $this->assertFalse($sales->permissions->contains('slug', 'quotations.approve'));
        $this->assertFalse($sales->permissions->contains('slug', 'quotations.approve_own'));
        $this->assertFalse($sales->permissions->contains('slug', 'suppliers.view'));
        $super = Role::query()->where('slug', 'super-administrator')->firstOrFail();
        $this->assertTrue($super->permissions->contains('slug', 'quotations.approve_own'));
    }

    public function test_quotations_upgrade_sql_matches_the_committed_file(): void
    {
        $committed = file_get_contents(base_path('deploy/upgrade-quotations-module.sql'));

        $this->assertIsString($committed);
        $this->assertSame($committed, QuotationModuleSql::upgrade());
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `quotations`', $committed);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `quotation_revisions`', $committed);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `quotation_lines`', $committed);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `quotation_share_tokens`', $committed);
        $this->assertStringContainsString('quotations.view', $committed);
        $this->assertStringContainsString('WHERE NOT EXISTS', $committed);
        $this->assertStringContainsString('NO_BACKSLASH_ESCAPES', $committed);
        $this->assertStringNotContainsString('DELETE FROM', $committed);
        $this->assertStringNotContainsString('DROP TABLE', $committed);
        $this->assertStringNotContainsString('INSERT INTO `users`', $committed);
    }

    public function test_a_quotation_row_cannot_be_hard_deleted(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $customer = $this->party();
        $this->actingAs($sales)->post('/quotations', $this->payload($customer))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();

        $this->assertFalse($quotation->delete());
        $this->assertNotNull(Quotation::query()->find($quotation->id));
        $this->assertFalse($quotation->currentRevision?->delete());
        $this->assertInstanceOf(QuotationRevision::class, QuotationRevision::query()->find($quotation->current_revision_id));
    }

    public function test_a_manual_quotation_number_is_used_when_the_user_may_edit_it(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $this->grantQuotationNumberPermission($sales);
        $customer = $this->party();

        $this->actingAs($sales)->post('/quotations', $this->payload($customer, ['number' => 'CUSTOM-001']))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $this->assertSame('CUSTOM-001', $quotation->stringAttribute('number'));

        // The automatic sequence was not consumed by the manual number.
        $this->actingAs($sales)->post('/quotations', $this->payload($customer))->assertRedirect();
        $second = Quotation::query()->orderBy('id')->get()->last();
        $this->assertNotNull($second);
        $this->assertSame('QT-2026-0001', $second->stringAttribute('number'));
    }

    public function test_a_blank_manual_number_keeps_the_automatic_number(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $this->grantQuotationNumberPermission($sales);
        $customer = $this->party();

        $this->actingAs($sales)->post('/quotations', $this->payload($customer, ['number' => '']))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $this->assertSame('QT-2026-0001', $quotation->stringAttribute('number'));
    }

    public function test_a_manual_number_is_ignored_without_the_permission(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $customer = $this->party();

        $this->actingAs($sales)->post('/quotations', $this->payload($customer, ['number' => 'CUSTOM-001']))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $this->assertSame('QT-2026-0001', $quotation->stringAttribute('number'));
    }

    public function test_a_duplicate_manual_number_is_rejected(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $this->grantQuotationNumberPermission($sales);
        $customer = $this->party();

        $this->actingAs($sales)->post('/quotations', $this->payload($customer, ['number' => 'CUSTOM-001']))->assertRedirect();
        $this->actingAs($sales)->post('/quotations', $this->payload($customer, ['number' => 'CUSTOM-001']))->assertSessionHasErrors('number');
        $this->assertSame(1, Quotation::query()->count());
    }

    public function test_a_draft_number_can_be_changed_by_a_user_who_may_edit_it(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $this->grantQuotationNumberPermission($sales);
        $customer = $this->party();
        $this->actingAs($sales)->post('/quotations', $this->payload($customer))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $this->assertSame('QT-2026-0001', $quotation->stringAttribute('number'));

        $this->actingAs($sales)->put(route('quotations.update', $quotation), $this->payload($customer, ['number' => 'REVISED-77']))->assertRedirect();
        $this->assertSame('REVISED-77', $quotation->fresh()?->stringAttribute('number'));
    }

    public function test_a_draft_number_is_unchanged_without_the_permission(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $customer = $this->party();
        $this->actingAs($sales)->post('/quotations', $this->payload($customer))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();

        $this->actingAs($sales)->put(route('quotations.update', $quotation), $this->payload($customer, ['number' => 'REVISED-77']))->assertRedirect();
        $this->assertSame('QT-2026-0001', $quotation->fresh()?->stringAttribute('number'));
    }

    public function test_changing_a_number_to_one_already_in_use_is_rejected(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $this->grantQuotationNumberPermission($sales);
        $customer = $this->party();
        $this->actingAs($sales)->post('/quotations', $this->payload($customer, ['number' => 'CUSTOM-001']))->assertRedirect();
        $this->actingAs($sales)->post('/quotations', $this->payload($customer))->assertRedirect();
        $second = Quotation::query()->orderBy('id')->get()->last();
        $this->assertNotNull($second);

        $this->actingAs($sales)->put(route('quotations.update', $second), $this->payload($customer, ['number' => 'CUSTOM-001']))->assertSessionHasErrors('number');
        $this->assertSame('QT-2026-0001', $second->fresh()?->stringAttribute('number'));
    }

    public function test_a_draft_with_a_challan_referenced_line_can_be_saved_when_only_the_number_changes(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $manager = $this->userWithRole('sales-manager');
        $this->grantQuotationNumberPermission($sales);
        $customer = $this->party();

        $this->actingAs($sales)->post('/quotations', $this->payload($customer))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $quotation = $this->accept($sales, $manager, $quotation);

        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation))->assertRedirect();

        $lineId = $quotation->currentRevision()->firstOrFail()->lines()->firstOrFail()->id;

        DB::table('quotations')->where('id', $quotation->id)->update(['status' => QuotationStatus::DRAFT]);
        DB::table('quotation_revisions')->where('quotation_id', $quotation->id)->update(['status' => QuotationStatus::DRAFT]);

        $this->actingAs($sales)->put(route('quotations.update', $quotation), $this->payload($customer, ['number' => 'REVISED-77']))->assertRedirect();

        $this->assertSame('REVISED-77', $quotation->fresh()?->stringAttribute('number'));
        $this->assertSame($lineId, $quotation->fresh()?->currentRevision()->firstOrFail()->lines()->firstOrFail()->id);
    }

    public function test_removing_a_line_used_by_a_delivery_challan_is_rejected(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $manager = $this->userWithRole('sales-manager');
        $customer = $this->party();

        $this->actingAs($sales)->post('/quotations', $this->payload($customer))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $quotation = $this->accept($sales, $manager, $quotation);

        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation))->assertRedirect();

        $lineId = $quotation->currentRevision()->firstOrFail()->lines()->firstOrFail()->id;

        // The guard below only fires if the challan line actually exists;
        // assert that first so a failed challan creation cannot masquerade
        // as a passing guard.
        $this->assertDatabaseHas('delivery_challan_lines', ['quotation_line_id' => $lineId]);

        DB::table('quotations')->where('id', $quotation->id)->update(['status' => QuotationStatus::DRAFT]);
        DB::table('quotation_revisions')->where('quotation_id', $quotation->id)->update(['status' => QuotationStatus::DRAFT]);

        $this->actingAs($sales)->put(route('quotations.update', $quotation), $this->payload($customer, [
            'lines' => [[
                'description' => 'Different service',
                'unit' => 'job',
                'quantity' => '1',
                'unit_price' => '100.00',
            ]],
        ]))->assertSessionHasErrors('lines');

        $this->assertNotNull(QuotationLine::query()->find($lineId));
    }

    private function accept(User $sales, User $manager, Quotation $quotation): Quotation
    {
        if ($quotation->status === QuotationStatus::DRAFT) {
            $this->actingAs($sales)->post(route('quotations.submit', $quotation))->assertRedirect();
            $this->actingAs($manager)->post(route('quotations.approve', $quotation))->assertRedirect();
            $this->actingAs($sales)->post(route('quotations.send', $quotation), [
                'recipient_label' => 'Nadia Rahman',
            ])->assertRedirect();
        }

        $this->actingAs($sales)->post(route('quotations.respond', $quotation), [
            'decision' => 'accepted',
            'respondent_name' => 'Nadia Rahman',
            'confirmed' => '1',
        ])->assertRedirect();

        return $quotation->fresh() ?? $quotation;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function challanPayload(Quotation $quotation, string $quantity = '2', array $extra = []): array
    {
        $quotation->loadMissing('currentRevision.lines');
        $line = $quotation->currentRevision?->lines->first();
        $this->assertInstanceOf(QuotationLine::class, $line);

        return array_merge([
            'quotation_id' => $quotation->id,
            'challan_date' => '2026-11-04',
            'customer_notes' => 'Leave at reception.',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => [[
                'quotation_line_id' => $line->id,
                'quantity' => $quantity,
            ]],
        ], $extra);
    }

    private function grantQuotationNumberPermission(User $user): void
    {
        $permission = Permission::query()->where('slug', 'quotations.edit_number')->firstOrFail();
        $role = $user->roles()->firstOrFail();
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user->unsetRelation('roles');
    }

    private function party(string $role = 'customer', array $overrides = []): Party
    {
        $party = Party::query()->create(array_merge([
            'legal_name' => 'Padma Engineering Ltd.',
            'party_kind' => 'company',
            'status' => 'active',
            'currency_code' => 'BDT',
            'tin' => '012345678901',
            'email' => 'accounts@padma.example',
            'phone' => '01711000001',
        ], $overrides));
        $party->roles()->create(['role' => $role]);

        return $party;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Party $party, array $overrides = []): array
    {
        return array_merge([
            'party_id' => $party->id,
            'quotation_date' => '2026-11-01',
            'valid_until' => '2026-12-01',
            'terms' => 'Payment within 15 days.',
            'customer_notes' => 'Site visit included.',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => [[
                'description' => 'Network survey',
                'unit' => 'job',
                'quantity' => '2',
                'unit_price' => '1500.50',
            ]],
        ], $overrides);
    }
}
