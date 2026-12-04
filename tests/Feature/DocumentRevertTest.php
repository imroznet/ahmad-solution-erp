<?php

namespace Tests\Feature;

use App\Documents\DocumentStatus;
use App\Models\AuditLog;
use App\Models\CommercialInvoice;
use App\Models\CompanyAddress;
use App\Models\CompanyProfile;
use App\Models\DeliveryChallan;
use App\Models\FinancialYear;
use App\Models\Journal;
use App\Models\MushakInvoice;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\QuotationRevision;
use App\Models\Role;
use App\Models\User;
use App\Quotations\QuotationStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DocumentRevertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-04 10:00:00', 'Asia/Dhaka'));
        FinancialYear::query()->create([
            'starts_on' => '2026-07-01',
            'ends_on' => '2027-06-30',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_revert_is_forbidden_for_non_super_administrators(): void
    {
        [$sales, $manager] = $this->team();
        $customer = $this->party();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);

        $this->actingAs($manager)->post(route('quotations.revert', $quotation), ['revert_reason' => 'Wrong price'])
            ->assertForbidden();
        $this->assertSame(QuotationStatus::ACCEPTED, $quotation->fresh()?->status);

        // A user who holds the revert permission but is not a super
        // administrator is still refused, at the request and in the service.
        $admin = $this->userWithRole('administrator');
        $this->grantPermission('administrator', 'quotations.revert');
        $this->grantPermission('administrator', 'challans.revert');
        $admin = User::query()->findOrFail($admin->id);
        $this->actingAs($admin)->post(route('quotations.revert', $quotation), ['revert_reason' => 'Wrong price'])
            ->assertForbidden();

        $challan = $this->issueChallan($sales, $quotation, '1');
        $this->actingAs($admin)->post(route('challans.revert', $challan), ['revert_reason' => 'Wrong van'])
            ->assertForbidden();
        $this->assertSame(QuotationStatus::ACCEPTED, $quotation->fresh()?->status);
        $this->assertSame(DocumentStatus::ISSUED, $challan->fresh()?->status);
    }

    public function test_a_super_administrator_reverts_an_accepted_quotation_to_draft_and_can_delete_it(): void
    {
        $super = $this->superAdmin();
        [$sales, $manager] = $this->team();
        $customer = $this->party();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);
        $revisionId = (int) $quotation->current_revision_id;

        // The Eloquent guard still blocks a plain delete.
        $this->assertFalse($quotation->fresh()?->delete());

        $this->actingAs($super)->post(route('quotations.revert', $quotation), ['revert_reason' => 'Customer asked to reprice'])
            ->assertRedirect();
        $quotation->refresh();
        $this->assertSame(QuotationStatus::DRAFT, $quotation->status);
        $revision = QuotationRevision::query()->findOrFail($revisionId);
        $this->assertSame(QuotationStatus::DRAFT, $revision->status);
        $this->assertSame(0, DB::table('quotation_responses')->where('quotation_revision_id', $revisionId)->count());
        $approval = DB::table('quotation_approvals')->where('quotation_revision_id', $revisionId)->where('action', 'reverted')->first();
        $this->assertNotNull($approval);
        $this->assertSame('Customer asked to reprice', $approval->remarks);
        $this->assertDatabaseHas('audit_logs', ['event' => 'quotation_acceptance_reverted']);
        $this->actingAs($super)->get(route('quotations.show', $quotation))->assertOk()->assertSee('Reverted to draft');

        // The same revision can be edited again afterwards.
        $this->actingAs($super)->put(route('quotations.update', $quotation), $this->payload($customer))->assertRedirect();

        $this->actingAs($super)->delete(route('quotations.destroy', $quotation))->assertRedirect(route('quotations.index'));
        $this->assertDatabaseMissing('quotations', ['id' => $quotation->id]);
        $this->assertSame(0, DB::table('quotation_revisions')->where('quotation_id', $quotation->id)->count());
        $this->assertSame(0, DB::table('quotation_lines')->where('quotation_revision_id', $revisionId)->count());
        $this->assertSame(0, DB::table('document_verifications')->where('document_type', 'quotation_revision')->where('document_id', $revisionId)->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'quotation_deleted']);
    }

    public function test_a_super_administrator_reverts_an_issued_challan_to_draft_and_can_delete_it(): void
    {
        $super = $this->superAdmin();
        [$sales, $manager] = $this->team();
        $customer = $this->party();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);
        $challan = $this->issueChallan($sales, $quotation, '2');
        $number = $challan->number;

        $this->assertFalse($challan->fresh()?->delete());

        $this->actingAs($super)->post(route('challans.revert', $challan), ['revert_reason' => 'Wrong van'])
            ->assertRedirect();
        $challan->refresh();
        $this->assertSame(DocumentStatus::DRAFT, $challan->status);
        $this->assertSame($number, $challan->number);
        $this->assertSame(1, $challan->events()->where('event', 'reverted')->count());
        $this->assertSame('Wrong van', $challan->events()->where('event', 'reverted')->firstOrFail()->remarks);
        $this->assertDatabaseHas('audit_logs', ['event' => 'delivery_challan_reverted']);
        $this->actingAs($super)->get(route('challans.show', $challan))->assertOk()->assertSee('Wrong van');

        $this->actingAs($super)->delete(route('challans.destroy', $challan))->assertRedirect(route('challans.index'));
        $this->assertDatabaseMissing('delivery_challans', ['id' => $challan->id]);
        $this->assertSame(0, DB::table('delivery_challan_lines')->where('delivery_challan_id', $challan->id)->count());
        $this->assertSame(0, DB::table('delivery_challan_events')->where('delivery_challan_id', $challan->id)->count());
        $this->assertSame(0, DB::table('document_verifications')->where('document_type', 'delivery_challan')->where('document_id', $challan->id)->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'delivery_challan_deleted']);
    }

    public function test_a_super_administrator_reverts_an_issued_invoice_to_draft_reversing_its_journal_and_a_draft_mushak_is_deleted_with_it(): void
    {
        $super = $this->superAdmin();
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $number = $invoice->number;
        $journal = Journal::query()->where('source_type', 'commercial_invoice')->where('source_id', $invoice->id)->firstOrFail();

        // A draft Mushak does not block the revert, and is deleted with the invoice.
        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $draftMushak = MushakInvoice::query()->where('commercial_invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame('draft', $draftMushak->status);

        $this->actingAs($super)->post(route('invoices.revert', $invoice), ['revert_reason' => 'Wrong amount'])
            ->assertRedirect();
        $invoice->refresh();
        $this->assertSame(DocumentStatus::DRAFT, $invoice->status);
        $this->assertSame($number, $invoice->number);
        $this->assertSame(1, $invoice->events()->where('event', 'reverted')->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'commercial_invoice_reverted']);
        $reversal = Journal::query()->where('memo', 'Reversal of '.$journal->number)->first();
        $this->assertNotNull($reversal);
        $this->assertSame((int) $journal->id, (int) $reversal->reverses_journal_id);
        $this->actingAs($super)->get(route('invoices.show', $invoice))->assertOk()->assertSee('Wrong amount');

        $this->actingAs($super)->delete(route('invoices.destroy', $invoice))->assertRedirect(route('invoices.index'));
        $this->assertDatabaseMissing('commercial_invoices', ['id' => $invoice->id]);
        $this->assertSame(0, DB::table('commercial_invoice_lines')->where('commercial_invoice_id', $invoice->id)->count());
        $this->assertSame(0, DB::table('commercial_invoice_events')->where('commercial_invoice_id', $invoice->id)->count());
        $this->assertDatabaseMissing('mushak_invoices', ['id' => $draftMushak->id]);
        $this->assertSame(0, DB::table('mushak_invoice_lines')->where('mushak_invoice_id', $draftMushak->id)->count());
        $this->assertSame(0, DB::table('document_verifications')->where('document_type', 'mushak_invoice')->where('document_id', $draftMushak->id)->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'commercial_invoice_deleted']);
    }

    public function test_a_super_administrator_reverts_an_issued_mushak_to_archived_and_unlinks_it(): void
    {
        $super = $this->superAdmin();
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party(['bin' => '000000000-0000']);
        $this->company('123456789-0001');
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $mushak = $this->issuedMushak($accountant, $invoice);
        $journal = Journal::query()->where('source_type', 'mushak_invoice')->where('source_id', $mushak->id)->firstOrFail();
        $invoiceId = (int) $invoice->id;

        $this->actingAs($super)->post(route('mushak.revert', $mushak), ['revert_reason' => 'Wrong VAT rate'])
            ->assertRedirect();
        $mushak->refresh();
        $this->assertSame('archived', $mushak->status);
        $this->assertSame('Archived', $mushak->statusLabel());
        $this->assertNull($mushak->commercial_invoice_id);
        $this->assertSame(0, DB::table('mushak_invoice_lines')->where('mushak_invoice_id', $mushak->id)->whereNotNull('commercial_invoice_line_id')->count());
        $this->assertSame(0, DB::table('mushak_invoice_lines')->where('mushak_invoice_id', $mushak->id)->whereNotNull('quotation_line_id')->count());
        $this->assertSame(0, DB::table('mushak_invoice_lines')->where('mushak_invoice_id', $mushak->id)->whereNotNull('delivery_challan_line_id')->count());
        // The snapshot amounts survive the unlink.
        $this->assertSame('1725.5000', $mushak->decimalAttribute('total_final'));
        $this->assertSame('Network survey', $mushak->lines()->firstOrFail()->description);
        $this->assertSame(1, $mushak->events()->where('event', 'reverted')->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'mushak_archived']);
        $audit = AuditLog::query()->where('event', 'mushak_archived')->firstOrFail();
        $newValues = $audit->getAttribute('new_values');
        $this->assertIsArray($newValues);
        $this->assertSame($invoiceId, $newValues['unlinked_commercial_invoice_id']);
        $reversal = Journal::query()->where('memo', 'Reversal of '.$journal->number)->first();
        $this->assertNotNull($reversal);

        // The invoice is untouched and can now be reverted on its own.
        $this->assertSame(DocumentStatus::ISSUED, $invoice->fresh()?->status);
        $this->actingAs($super)->get(route('mushak.show', $mushak))->assertOk()
            ->assertSee('Archived')
            ->assertSee('The link to the commercial invoice was removed');
        $this->actingAs($super)->post(route('invoices.revert', $invoice), ['revert_reason' => 'Mushak archived'])
            ->assertRedirect();
        $this->assertSame(DocumentStatus::DRAFT, $invoice->fresh()?->status);
    }

    public function test_reverts_are_refused_in_the_wrong_order(): void
    {
        $super = $this->superAdmin();
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party(['bin' => '000000000-0000']);
        $this->company('123456789-0001');
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $challan = DeliveryChallan::query()->firstOrFail();
        $quotation = Quotation::query()->firstOrFail();
        $mushak = $this->issuedMushak($accountant, $invoice);

        $this->actingAs($super)->from(route('invoices.show', $invoice))
            ->post(route('invoices.revert', $invoice), ['revert_reason' => 'Too early'])
            ->assertSessionHasErrors('commercial_invoice_id');
        $this->actingAs($super)->from(route('challans.show', $challan))
            ->post(route('challans.revert', $challan), ['revert_reason' => 'Too early'])
            ->assertSessionHasErrors('challan');
        $this->actingAs($super)->from(route('quotations.show', $quotation))
            ->post(route('quotations.revert', $quotation), ['revert_reason' => 'Too early'])
            ->assertSessionHasErrors('quotation');
        $this->actingAs($super)->delete(route('quotations.destroy', $quotation))
            ->assertSessionHasErrors('quotation');

        // In the right order everything reverts.
        $this->actingAs($super)->post(route('mushak.revert', $mushak), ['revert_reason' => 'Wrong VAT rate'])->assertRedirect();
        $this->actingAs($super)->from(route('quotations.show', $quotation))
            ->post(route('quotations.revert', $quotation), ['revert_reason' => 'Too early'])
            ->assertSessionHasErrors('quotation');
        $this->actingAs($super)->post(route('invoices.revert', $invoice), ['revert_reason' => 'Wrong amount'])->assertRedirect();
        // A reverted invoice is only a draft: it still blocks the challan
        // revert until it is deleted, so the cascade deletes it here.
        $this->actingAs($super)->delete(route('invoices.destroy', $invoice))->assertRedirect();
        $this->actingAs($super)->post(route('challans.revert', $challan), ['revert_reason' => 'Wrong van'])->assertRedirect();
        // Likewise the draft challan still blocks the quotation revert
        // until it is deleted.
        $this->actingAs($super)->delete(route('challans.destroy', $challan))->assertRedirect();
        $this->actingAs($super)->post(route('quotations.revert', $quotation), ['revert_reason' => 'Customer asked to reprice'])->assertRedirect();
        $this->assertSame(QuotationStatus::DRAFT, $quotation->fresh()?->status);
    }

    public function test_a_referenced_quotation_line_cannot_change_after_a_reopen(): void
    {
        $super = $this->superAdmin();
        [$sales, $manager] = $this->team();
        $customer = $this->party();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);
        $challan = $this->issueChallan($sales, $quotation, '1');

        // A voided challan still references the quotation line, so the
        // quotation can be reverted but its line cannot be changed afterwards.
        $this->actingAs($manager)->post(route('challans.void', $challan), ['void_reason' => 'Customer returned it'])->assertRedirect();
        $this->actingAs($super)->post(route('quotations.revert', $quotation), ['revert_reason' => 'Customer asked to reprice'])->assertRedirect();
        $this->assertSame(QuotationStatus::DRAFT, $quotation->fresh()?->status);

        $this->actingAs($super)->put(route('quotations.update', $quotation), $this->payload($customer, [
            'lines' => [[
                'description' => 'Network survey',
                'unit' => 'job',
                'quantity' => '3',
                'unit_price' => '1500.50',
            ]],
        ]))->assertSessionHasErrors('lines');
        $this->assertSame('2.0000', $quotation->fresh()?->currentRevision?->lines()->firstOrFail()->decimalAttribute('quantity'));

        // The quotation cannot be deleted while the voided challan exists.
        $this->actingAs($super)->delete(route('quotations.destroy', $quotation))->assertSessionHasErrors('quotation');
        $this->assertDatabaseHas('quotations', ['id' => $quotation->id]);
    }

    public function test_over_delivery_saves_with_a_warning_on_the_show_page(): void
    {
        [$sales, $manager] = $this->team();
        $customer = $this->party();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);
        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '3'))->assertRedirect();
        $challan = DeliveryChallan::query()->firstOrFail();
        $this->assertSame('3.0000', $challan->lines()->firstOrFail()->decimalAttribute('quantity'));
        $this->actingAs($sales)->post(route('challans.issue', $challan))->assertRedirect();
        $this->actingAs($sales)->get(route('challans.show', $challan))->assertOk()
            ->assertSee('delivers more than the accepted quantity');
    }

    private function superAdmin(): User
    {
        return $this->userWithRole('super-administrator');
    }

    private function grantPermission(string $roleSlug, string $permissionSlug): void
    {
        $role = Role::query()->where('slug', $roleSlug)->firstOrFail();
        $permission = Permission::query()->where('slug', $permissionSlug)->firstOrFail();
        $role->permissions()->syncWithoutDetaching([$permission->getKey()]);
    }

    private function team(): array
    {
        return [
            $this->userWithRole('sales-executive'),
            $this->userWithRole('sales-manager'),
            $this->userWithRole('accountant'),
        ];
    }

    private function acceptedQuotation(User $sales, User $manager, Party $customer, array $overrides = []): Quotation
    {
        return $this->accept($sales, $manager, $this->createQuotation($sales, $customer, $overrides));
    }

    private function createQuotation(User $sales, Party $customer, array $overrides = []): Quotation
    {
        $this->actingAs($sales)->post('/quotations', $this->payload($customer, $overrides))->assertRedirect();

        return Quotation::query()->orderByDesc('id')->firstOrFail();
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

    private function issueChallan(User $sales, Quotation $quotation, string $quantity): DeliveryChallan
    {
        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, $quantity))->assertRedirect();
        $challan = DeliveryChallan::query()->orderByDesc('id')->firstOrFail();
        $this->actingAs($sales)->post(route('challans.issue', $challan))->assertRedirect();

        return $challan->fresh() ?? $challan;
    }

    private function issuedInvoice(User $sales, User $manager, Party $customer, ?Quotation $quotation = null): CommercialInvoice
    {
        $quotation ??= $this->acceptedQuotation($sales, $manager, $customer);
        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '1'))->assertRedirect();
        $challan = DeliveryChallan::query()->firstOrFail();
        $this->actingAs($sales)->post(route('challans.issue', $challan))->assertRedirect();
        $this->actingAs($sales)->post('/invoices', [
            'quotation_id' => $quotation->id,
            'invoice_date' => '2026-11-04',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => [[
                'delivery_challan_line_id' => $challan->lines()->firstOrFail()->id,
                'quantity' => '1',
            ]],
        ])->assertRedirect();
        $invoice = CommercialInvoice::query()->firstOrFail();
        $this->actingAs($sales)->post(route('invoices.issue', $invoice))->assertRedirect();

        return $invoice->fresh() ?? $invoice;
    }

    private function issuedMushak(User $accountant, CommercialInvoice $invoice): MushakInvoice
    {
        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->where('commercial_invoice_id', $invoice->id)->orderByDesc('id')->firstOrFail();
        $lineId = (int) $mushak->lines()->firstOrFail()->id;
        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, $lineId, [
            'vat_rate' => '15',
            'adjustment_amount' => '0.50',
            'adjustment_reason' => 'Poisha difference',
        ]))->assertRedirect();
        $this->actingAs($accountant)->post(route('mushak.issue', $mushak))->assertRedirect();

        return $mushak->fresh() ?? $mushak;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function mushakPayload(MushakInvoice $mushak, int $lineId, array $line = []): array
    {
        return [
            'document_date' => '2026-11-04',
            'destination' => 'Site office, Dhaka',
            'calculation_precision' => $line['calculation_precision'] ?? 2,
            'rounding_method' => $line['rounding_method'] ?? 'half_up',
            'buyer_source' => $line['buyer_source'] ?? 'invoice',
            'buyer_name' => $line['buyer_name'] ?? '',
            'buyer_address' => $line['buyer_address'] ?? '',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => [[
                'id' => $lineId,
                'description' => 'Network survey',
                'base_amount' => $line['base_amount'] ?? '1500.00',
                'vat_rate' => $line['vat_rate'] ?? '15',
                'adjustment_amount' => $line['adjustment_amount'] ?? '0',
                'adjustment_reason' => $line['adjustment_reason'] ?? '',
                'supplementary_duty_amount' => $line['supplementary_duty_amount'] ?? '',
                'final_amount' => $line['final_amount'] ?? '',
                'driver' => $line['driver'] ?? 'forward',
            ]],
        ];
    }

    private function company(?string $bin): void
    {
        $profile = CompanyProfile::query()->create([
            'legal_name' => 'Issued Letterhead Ltd.',
            'bin' => $bin,
            'financial_year_starts_on' => '2025-07-01',
            'financial_year_ends_on' => '2026-06-30',
            'currency_code' => 'BDT',
        ]);
        CompanyAddress::query()->create([
            'company_profile_id' => $profile->id,
            'address_type' => 'registered_office',
            'line_1' => 'House 1, Road 2',
            'district' => 'Dhaka',
            'country' => 'Bangladesh',
            'is_active' => true,
            'show_on_pdf' => true,
        ]);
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function party(array $overrides = []): Party
    {
        $party = Party::query()->create(array_merge([
            'legal_name' => 'Padma Engineering Ltd.',
            'party_kind' => 'company',
            'status' => 'active',
            'currency_code' => 'BDT',
            'email' => 'accounts@padma.example',
            'phone' => '01711000001',
        ], $overrides));
        $party->roles()->create(['role' => 'customer']);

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
