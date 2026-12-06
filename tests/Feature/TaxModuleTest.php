<?php

namespace Tests\Feature;

use App\Documents\DocumentStatus;
use App\Models\AitRecord;
use App\Models\AuditLog;
use App\Models\CommercialInvoice;
use App\Models\CompanyAddress;
use App\Models\CompanyProfile;
use App\Models\DeliveryChallan;
use App\Models\FinancialYear;
use App\Models\MushakInvoice;
use App\Models\MushakInvoiceLine;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\QuotationRevision;
use App\Models\Role;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\VdsRecord;
use App\Quotations\QuotationStatus;
use App\Support\Decimal;
use App\Tax\MushakWriter;
use App\Tax\TaxModuleInstaller;
use App\Tax\TaxModuleSql;
use App\Tax\TaxPdfRenderer;
use App\Tax\TaxRuleException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TaxModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-06 10:00:00', 'Asia/Dhaka'));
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

    public function test_rules_do_not_overlap_or_rewrite_an_approved_version_or_supply_a_rate(): void
    {
        $accounts = $this->userWithRole('accounts-manager');
        $this->actingAs($accounts)->post('/tax/rules', $this->rulePayload())->assertRedirect();
        $rule = TaxRule::query()->firstOrFail();
        $this->assertSame('draft', $rule->approval_status);
        $this->assertNull($rule->documented_rate);

        $this->actingAs($accounts)->post(route('tax.rules.approve', $rule))->assertRedirect();
        $rule->refresh();
        $this->assertSame('approved', $rule->approval_status);

        $this->actingAs($accounts)->post('/tax/rules', $this->rulePayload([
            'effective_from' => '2026-06-01',
        ]))->assertRedirect();
        $overlap = TaxRule::query()->where('approval_status', 'draft')->firstOrFail();
        $this->actingAs($accounts)->post(route('tax.rules.approve', $overlap))->assertSessionHasErrors('effective_from');

        $this->actingAs($accounts)->put(route('tax.rules.update', $overlap), $this->rulePayload([
            'rule_code' => 'VAT-OUTPUT',
            'effective_from' => '2026-07-01',
            'effective_to' => '',
            'documented_rate' => '15',
            'rate_kind' => 'percentage',
        ]))->assertRedirect();
        $this->actingAs($accounts)->post(route('tax.rules.approve', $overlap))->assertRedirect();
        $rule->refresh();
        $overlap->refresh();
        $this->assertNull($rule->documented_rate);
        $this->assertSame('2026-06-30', $rule->dateString('effective_to'));
        $this->assertSame('15.0000', $overlap->documented_rate);
        $this->assertSame(2, (int) $overlap->version);

        $this->actingAs($accounts)->get(route('tax.rules.show', $rule).'?on_date=2025-12-01&classification=')
            ->assertOk()
            ->assertSee('No active approved rule matches');
        $this->actingAs($accounts)->get(route('tax.rules.show', $overlap).'?on_date=2026-08-01')
            ->assertOk()
            ->assertSee('not applied as a VAT percentage');
    }

    public function test_mushak_calculates_from_a_typed_rate_and_leaves_the_commercial_invoice_unchanged(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party(['bin' => '000000000-0000']);
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $before = $invoice->only(['number', 'total', 'tax_treatment', 'party_legal_name']);
        $parties = Party::query()->count();
        $this->company('123456789-0001');

        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->firstOrFail();
        $this->assertNull($mushak->number);
        $this->assertNull($mushak->lines()->firstOrFail()->vat_rate_percent);
        $this->assertSame('invoice', $mushak->buyer_source);

        $lineId = (int) $mushak->lines()->firstOrFail()->id;
        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, $lineId, [
            'vat_rate' => '15',
            'adjustment_amount' => '0.50',
            'adjustment_reason' => 'Poisha difference',
        ]))->assertRedirect();
        $mushak->refresh();
        $line = $mushak->lines()->firstOrFail();
        $this->assertSame('15.0000', $line->vat_rate_percent);
        $this->assertSame('225.0000', $line->vat_amount);
        $this->assertSame('1725.5000', $line->final_amount);
        $this->assertTrue($mushak->amountsReconcile());
        $this->assertSame($parties, Party::query()->count());

        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, $lineId, [
            'driver' => 'reverse',
            'final_amount' => '1725.50',
            'vat_rate' => '15',
            'adjustment_amount' => '0.50',
            'adjustment_reason' => 'Poisha difference',
            'calculation_precision' => 4,
            'rounding_method' => 'half_even',
        ]))->assertRedirect();
        $line->refresh();
        $this->assertSame('15.0000', $line->vat_rate_percent);
        $this->assertSame('0.5000', $line->adjustment_amount);
        $this->assertSame('1725.5000', $line->final_amount);
        $expectedBase = Decimal::of('1725.00')->multipliedBy(100)->dividedBy(Decimal::of(115), 4);
        $this->assertSame(0, Decimal::of($line->decimalAttribute('base_amount'))->compare($expectedBase));

        $this->actingAs($accountant)->post(route('mushak.issue', $mushak))->assertRedirect();
        $mushak->refresh();
        $invoice->refresh();
        $this->assertSame('M63-2026-0001', $mushak->number);
        $this->assertSame('123456789-0001', $mushak->seller_bin);
        $this->assertSame('review_required', $mushak->tax_review_status);
        $this->assertSame($before, $invoice->only(['number', 'total', 'tax_treatment', 'party_legal_name']));
        $this->assertDatabaseHas('audit_logs', ['event' => 'mushak_issued']);

        CompanyProfile::query()->update(['legal_name' => 'Later Name Ltd.', 'bin' => '999999999-9999']);
        $customer->update(['legal_name' => 'Renamed Buyer Ltd.']);
        $html = view('tax.mushak.pdf', ['invoice' => $mushak->fresh(), 'lines' => $mushak->lines])->render();
        $this->assertStringContainsString('Issued Letterhead Ltd.', $html);
        $this->assertStringContainsString('123456789-0001', $html);
        $this->assertStringNotContainsString('Later Name Ltd.', $html);
        $this->assertStringNotContainsString('SECRET-NOTE', $html);
        $this->assertStringNotContainsString('Supplementary calculation', $html);
        $this->assertStringNotContainsString('Source tax on this supply', $html);
        $this->assertStringNotContainsString('Rounding / decimal adjustment', $html);
        $this->assertStringContainsString('Amounts in the table are BDT.', $html);
        $this->assertStringContainsString('Authorised person', $html);
        // The official form's total row, and the rate without stored-scale zeros.
        $this->assertStringContainsString('Total', $html);
        $this->assertStringContainsString('1725.00', $html);
        $this->assertStringContainsString('15%', $html);
        $this->assertStringNotContainsString('15.0000%', $html);

        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, $lineId))->assertForbidden();
        $this->expectException(\LogicException::class);
        $mushak->buyer_name = 'Changed after issue';
        $mushak->save();
    }

    public function test_mushak_list_shows_the_linked_commercial_invoice_number(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $invoice = $this->issuedInvoice($sales, $manager, $customer);

        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();

        $this->actingAs($accountant)->get(route('mushak.index'))
            ->assertOk()
            ->assertSee('Invoice')
            ->assertSee($invoice->number);
    }

    public function test_mushak_prefills_each_line_vat_rate_from_the_quotation_and_leaves_it_editable(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $this->company('123456789-0001');
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '15',
            'tax_rate_percent' => '5',
        ]);
        $invoice = $this->issuedInvoice($sales, $manager, $customer, $quotation);

        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->where('commercial_invoice_id', $invoice->id)->firstOrFail();
        $line = $mushak->lines()->firstOrFail();
        $this->assertSame('15.0000', $line->vat_rate_percent);
        $this->assertSame($accountant->id, (int) $line->rate_entered_by);

        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, (int) $line->id, [
            'vat_rate' => '10',
        ]))->assertRedirect();
        $line->refresh();
        $this->assertSame('10.0000', $line->vat_rate_percent);
    }

    public function test_mushak_pdf_download_is_a_private_pdf_and_is_audited(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party(['bin' => '000000000-0000']);
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $this->company('123456789-0001');
        $mushak = $this->issuedMushak($accountant, $invoice);

        $this->actingAsGuest()->get(route('mushak.pdf', $mushak))->assertRedirect(route('login'));
        $pdf = $this->actingAs($accountant)->get(route('mushak.pdf', $mushak));
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $this->assertDatabaseHas('audit_logs', ['event' => 'mushak_pdf_downloaded']);
    }

    public function test_a_draft_mushak_does_not_block_voiding_its_commercial_invoice(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party(['bin' => '000000000-0000']);
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $this->company('123456789-0001');

        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $draft = MushakInvoice::query()->firstOrFail();
        $this->assertSame('draft', $draft->status);

        $this->actingAs($manager)->post(route('invoices.void', $invoice), ['void_reason' => 'Wrong amount'])->assertRedirect();
        $this->assertSame(DocumentStatus::VOIDED, $invoice->fresh()?->status);
        $this->assertSame('draft', $draft->fresh()?->status);
    }

    public function test_an_issued_mushak_blocks_voiding_its_commercial_invoice_until_the_mushak_is_voided(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $accountsManager = $this->userWithRole('accounts-manager');
        $customer = $this->party(['bin' => '000000000-0000']);
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $this->company('123456789-0001');

        $mushak = $this->issuedMushak($accountant, $invoice);
        $this->assertSame('issued', $mushak->status);

        $this->actingAs($manager)->from(route('invoices.show', $invoice))
            ->post(route('invoices.void', $invoice), ['void_reason' => 'Wrong amount'])
            ->assertSessionHasErrors('commercial_invoice_id');
        $this->assertSame(DocumentStatus::ISSUED, $invoice->fresh()?->status);
        $this->assertSame('issued', $mushak->fresh()?->status);

        $this->actingAs($accountsManager)->post(route('mushak.void', $mushak), ['void_reason' => 'Wrong VAT rate'])->assertRedirect();
        $this->assertSame('void', $mushak->fresh()?->status);
        $this->assertSame('Wrong VAT rate', $mushak->fresh()?->void_reason);

        $this->actingAs($manager)->post(route('invoices.void', $invoice), ['void_reason' => 'Wrong amount'])->assertRedirect();
        $this->assertSame(DocumentStatus::VOIDED, $invoice->fresh()?->status);
        $this->assertSame('void', $mushak->fresh()?->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'mushak_voided']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'commercial_invoice_voided']);

        $this->actingAs($manager)->post(route('invoices.void', $invoice), ['void_reason' => 'Again'])->assertSessionHasErrors('invoice');
    }

    public function test_a_mushak_update_after_issue_is_rejected_even_with_a_stale_draft_model(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party(['bin' => '000000000-0000']);
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $this->company('123456789-0001');
        $mushak = $this->issuedMushak($accountant, $invoice);

        // Keep the pre-issue model in memory: its status still reads draft.
        $stale = $mushak->replicate();
        $stale->id = $mushak->id;
        $stale->status = 'draft';
        $stale->exists = true;
        $lineId = (int) $mushak->lines()->firstOrFail()->id;

        try {
            app(MushakWriter::class)->update($accountant, $stale, $this->mushakPayload($mushak, $lineId, [
                'vat_rate' => '10',
            ]));
            $this->fail('A stale draft update must not save over an issued Mushak.');
        } catch (TaxRuleException $exception) {
            $this->assertSame('Only a draft Mushak 6.3 can be edited.', $exception->getMessage());
        }

        $this->assertSame('15.0000', $mushak->fresh()?->lines()->firstOrFail()->vat_rate_percent);
        $this->assertSame(1, MushakInvoice::query()->where('status', 'issued')->count());

        // Voiding twice is also rejected by the locked recheck in void().
        app(MushakWriter::class)->void($accountant, $mushak->fresh() ?? $mushak, 'Wrong VAT rate');

        try {
            app(MushakWriter::class)->void($accountant, $mushak, 'Again');
            $this->fail('A voided Mushak must not be voided again.');
        } catch (TaxRuleException $exception) {
            $this->assertSame('Only an issued Mushak 6.3 can be voided.', $exception->getMessage());
        }
    }

    public function test_mushak_calculate_endpoint_is_the_same_calculator_as_submit(): void
    {
        [$sales, $manager, $accountant] = $this->team();

        $this->actingAs($sales)->postJson(route('mushak.calculate'), [
            'base_amount' => '1500.00', 'vat_rate' => '15', 'adjustment_amount' => '0',
            'driver' => 'forward', 'calculation_precision' => 2, 'rounding_method' => 'half_up',
        ])->assertForbidden();

        $payload = [
            'base_amount' => '1500.00', 'vat_rate' => '15', 'adjustment_amount' => '0.50',
            'final_amount' => '', 'driver' => 'forward', 'calculation_precision' => 2, 'rounding_method' => 'half_up',
        ];
        $this->actingAs($accountant)->postJson(route('mushak.calculate'), $payload)->assertOk()->assertJson([
            'base_amount' => '1500.00', 'vat_rate' => '15', 'vat_amount' => '225.00',
            'adjustment_amount' => '0.50', 'final_amount' => '1725.50', 'residual_applied' => false, 'driver' => 'forward',
        ]);

        // Editing the final amount reverses: the rate and adjustment stay,
        // the base and VAT are derived, and the final amount is kept exactly.
        $this->actingAs($accountant)->postJson(route('mushak.calculate'), array_merge($payload, [
            'driver' => 'reverse', 'final_amount' => '1725.50', 'calculation_precision' => 4, 'rounding_method' => 'half_even',
        ]))->assertOk()->assertJson([
            'base_amount' => '1500.0000', 'vat_rate' => '15', 'vat_amount' => '225.0000',
            'adjustment_amount' => '0.5000', 'final_amount' => '1725.5000', 'residual_applied' => false, 'driver' => 'reverse',
        ]);

        // A blank rate calculates nothing; an explicit zero calculates zero VAT.
        $this->actingAs($accountant)->postJson(route('mushak.calculate'), array_merge($payload, [
            'vat_rate' => '', 'adjustment_amount' => '0',
        ]))->assertOk()->assertJson([
            'base_amount' => '1500.00', 'vat_rate' => null, 'vat_amount' => null, 'final_amount' => null,
        ]);
        $this->actingAs($accountant)->postJson(route('mushak.calculate'), array_merge($payload, [
            'vat_rate' => '0',
        ]))->assertOk()->assertJson([
            'vat_amount' => '0.00', 'final_amount' => '1500.50',
        ]);

        // Changing the adjustment changes only the final amount.
        $this->actingAs($accountant)->postJson(route('mushak.calculate'), array_merge($payload, [
            'adjustment_amount' => '-0.25',
        ]))->assertOk()->assertJson([
            'base_amount' => '1500.00', 'vat_amount' => '225.00', 'final_amount' => '1724.75',
        ]);

        // Rounding boundary at precision 2: 100.05 at 10% is 10.005 VAT.
        $boundary = array_merge($payload, ['base_amount' => '100.05', 'vat_rate' => '10', 'adjustment_amount' => '0']);
        $this->actingAs($accountant)->postJson(route('mushak.calculate'), $boundary)->assertOk()->assertJson([
            'vat_amount' => '10.01', 'final_amount' => '110.06',
        ]);
        $this->actingAs($accountant)->postJson(route('mushak.calculate'), array_merge($boundary, [
            'rounding_method' => 'half_even',
        ]))->assertOk()->assertJson([
            'vat_amount' => '10.00', 'final_amount' => '110.05',
        ]);

        // Reversing without a rate is rejected, not treated as zero.
        $this->actingAs($accountant)->postJson(route('mushak.calculate'), array_merge($payload, [
            'driver' => 'reverse', 'final_amount' => '1725.50', 'vat_rate' => '',
        ]))->assertStatus(422)->assertJsonPath('field', 'vat_rate');
    }

    public function test_supplementary_duty_does_not_change_the_vat_driver_base_or_vat(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party(['bin' => '000000000-0000']);
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $this->company('123456789-0001');

        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->firstOrFail();
        $lineId = (int) $mushak->lines()->firstOrFail()->id;
        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, $lineId, [
            'vat_rate' => '15', 'adjustment_amount' => '0.50', 'adjustment_reason' => 'Poisha difference',
        ]))->assertRedirect();

        // The live form itself carries the calculator, the calculated VAT
        // column, and the driver the submit will use.
        $this->actingAs($accountant)->get(route('mushak.edit', $mushak))->assertOk()
            ->assertSee('mushakForm()', false)
            ->assertSee('Calculated VAT', false)
            ->assertSee(route('mushak.calculate'), false);

        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, $lineId, [
            'vat_rate' => '15', 'adjustment_amount' => '0.50', 'adjustment_reason' => 'Poisha difference',
            'supplementary_duty_amount' => '100.00',
        ]))->assertRedirect();
        $line = $mushak->lines()->firstOrFail();
        $this->assertSame('1500.0000', $line->base_amount);
        $this->assertSame('225.0000', $line->vat_amount);
        $this->assertSame('1725.5000', $line->final_amount);
        $this->assertSame('100.0000', $line->supplementary_duty_amount);
        $this->assertSame('forward', $line->calculation_snapshot['driver']);
    }

    public function test_issue_is_blocked_without_a_company_bin_or_a_typed_rate_and_vds_stays_separate(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $this->company(null);
        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->firstOrFail();
        $lineId = (int) $mushak->lines()->firstOrFail()->id;

        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, $lineId, [
            'buyer_source' => 'manual',
            'buyer_name' => 'One Off Buyer',
            'buyer_address' => 'House 4, Dhaka',
            'vat_rate' => '',
        ]))->assertRedirect();
        $this->assertSame(1, Party::query()->count());
        $this->actingAs($accountant)->post(route('mushak.issue', $mushak))->assertSessionHasErrors('vat_rate');

        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, $lineId, [
            'buyer_source' => 'manual',
            'buyer_name' => 'One Off Buyer',
            'vat_rate' => '0',
        ]))->assertRedirect();
        $this->actingAs($accountant)->post(route('mushak.issue', $mushak))->assertSessionHasErrors('seller_bin');
        $this->assertNull($mushak->fresh()?->number);

        CompanyProfile::query()->update(['bin' => '123456789-0001']);
        $this->actingAs($accountant)->post(route('mushak.issue', $mushak))->assertRedirect();
        $vat = $mushak->fresh()?->total_vat;

        $this->actingAs($accountant)->post('/tax/vds', [
            'direction' => 'withheld_from_us',
            'record_date' => '2026-11-06',
            'counterparty_name' => 'Padma Engineering Ltd.',
            'taxable_basis' => '1500.00',
            'deducted_amount' => '75.00',
            'mushak_invoice_id' => $mushak->id,
            'internal_notes' => 'SECRET-NOTE',
        ])->assertRedirect();
        $vds = VdsRecord::query()->firstOrFail();
        $this->actingAs($accountant)->post(route('deductions.record', ['kind' => 'vds', 'record' => $vds->id]))->assertRedirect();
        $this->assertSame('unverified', $vds->fresh()?->certificate_form);
        $this->assertSame($vat, $mushak->fresh()?->total_vat);

        $this->actingAs($accountant)->post('/tax/ait', [
            'direction' => 'deducted_by_us',
            'record_date' => '2026-11-06',
            'counterparty_name' => 'Supplier Ltd.',
            'taxable_basis' => '500.00',
            'deducted_amount' => '25.00',
        ])->assertRedirect();
        $this->assertSame(1, AitRecord::query()->count());
        $pdf = $this->actingAs($accountant)->get(route('deductions.pdf', ['kind' => 'vds', 'record' => $vds->id]));
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'vds_pdf_downloaded']);
        $html = view('tax.deductions.pdf', ['kind' => 'vds', 'title' => 'VDS', 'record' => $vds->fresh()])->render();
        $this->assertStringNotContainsString('SECRET-NOTE', $html);
        $this->assertStringContainsString('not output VAT', $html);
    }

    public function test_issuing_a_mushak_snapshots_the_signature_and_seal(): void
    {
        Storage::fake('local');
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $this->company('123456789-0001');
        $invoice = $this->issuedInvoice($sales, $manager, $customer);

        $admin = $this->userWithRole('administrator');
        $this->actingAs($admin)->put('/company/profile', [
            'legal_name' => 'Issued Letterhead Ltd.',
            'financial_year_starts_on' => '2025-07-01',
            'financial_year_ends_on' => '2026-06-30',
            'currency_code' => 'BDT',
            'signature' => UploadedFile::fake()->image('signature.png', 40, 20),
            'seal' => UploadedFile::fake()->image('seal.png', 40, 40),
        ])->assertRedirect(route('company.show'));

        $mushak = $this->issuedMushak($accountant, $invoice);
        $snapshot = $mushak->getAttribute('seller_snapshot');
        $this->assertIsArray($snapshot);
        $this->assertMatchesRegularExpression('#^company-signature-snapshots/[a-f0-9]{64}\\.png$#', (string) ($snapshot['signature']['path'] ?? ''));
        $this->assertMatchesRegularExpression('#^company-seal-snapshots/[a-f0-9]{64}\\.png$#', (string) ($snapshot['seal']['path'] ?? ''));

        $viewData = app(TaxPdfRenderer::class)->mushakViewData($mushak->fresh() ?? $mushak);
        $this->assertStringStartsWith('data:image/png;base64,', (string) $viewData['signatureSealDataUri']);
        $issuedSignatureSeal = $viewData['signatureSealDataUri'];

        // Replacing the profile images does not rewrite the issued Mushak.
        $this->actingAs($admin)->put('/company/profile', [
            'legal_name' => 'Issued Letterhead Ltd.',
            'financial_year_starts_on' => '2025-07-01',
            'financial_year_ends_on' => '2026-06-30',
            'currency_code' => 'BDT',
            'signature' => UploadedFile::fake()->image('signature.png', 60, 30),
            'seal' => UploadedFile::fake()->image('seal.png', 60, 60),
        ])->assertRedirect(route('company.show'));

        $after = $mushak->fresh() ?? $mushak;
        $this->assertSame($snapshot, $after->getAttribute('seller_snapshot'));
        $viewData = app(TaxPdfRenderer::class)->mushakViewData($after);
        $this->assertSame($issuedSignatureSeal, $viewData['signatureSealDataUri']);
    }

    public function test_permissions_hide_tax_documents_and_custom_grants_survive_the_installer(): void
    {
        [$sales, $manager] = [$this->userWithRole('sales-executive'), $this->userWithRole('sales-manager')];
        $documents = $this->userWithRole('document-manager');
        $accountant = $this->userWithRole('accountant');
        $customer = $this->party();
        $invoice = $this->issuedInvoice($sales, $manager, $customer);
        $this->company('123456789-0001');
        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->firstOrFail();

        $this->actingAsGuest()->get('/tax/mushak')->assertRedirect(route('login'));
        $this->actingAs($documents)->get('/tax/mushak')->assertForbidden();
        $this->actingAs($documents)->get('/tax/rules')->assertForbidden();
        $this->actingAs($documents)->get('/tax/vds')->assertForbidden();
        $this->actingAs($sales)->post(route('mushak.void', $mushak), ['void_reason' => 'No'])->assertForbidden();
        $this->actingAs($sales)->get(route('mushak.show', $mushak))->assertOk();
        $this->actingAs($sales)->get('/tax/mushak/999999')->assertNotFound();

        $role = Role::query()->where('slug', 'sales-executive')->firstOrFail();
        $role->permissions()->detach(Permission::query()->whereIn('slug', [
            'parties.view',
            'customers.view',
            'customers.manage',
        ])->pluck('id'));
        $sales->unsetRelation('roles');
        $this->actingAs($sales)->get(route('mushak.show', $mushak))->assertNotFound();
        $this->actingAs($sales)->get(route('mushak.pdf', $mushak))->assertNotFound();

        $viewer = Role::query()->where('slug', 'viewer')->firstOrFail();
        $audit = Permission::query()->where('slug', 'audit.view')->firstOrFail();
        $viewer->permissions()->sync([$audit->id]);
        $salesRole = Role::query()->where('slug', 'sales-executive')->firstOrFail();
        $salesRole->permissions()->detach(Permission::query()->where('slug', 'mushak.view')->firstOrFail());
        app(TaxModuleInstaller::class)->install();
        $viewer->unsetRelation('permissions');
        $salesRole->unsetRelation('permissions');
        $this->assertSame(['audit.view'], $viewer->permissions()->orderBy('slug')->pluck('slug')->all());
        $this->assertTrue($salesRole->permissions->contains('slug', 'mushak.view'));
        $this->assertFalse($salesRole->permissions->contains('slug', 'mushak.void'));
        $this->assertFalse($salesRole->permissions->contains('slug', 'vds.view'));
        $this->assertSame(1, AuditLog::query()->where('event', 'mushak_prepared')->count());
    }

    public function test_tax_upgrade_sql_matches_the_committed_file(): void
    {
        $committed = file_get_contents(base_path('deploy/upgrade-tax-module.sql'));
        $this->assertIsString($committed);
        $this->assertSame(TaxModuleSql::upgrade(), $committed);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `mushak_invoices`', $committed);
        $this->assertStringContainsString('tax_rules.view', $committed);
        $this->assertStringNotContainsString('15.0000', $committed);
    }

    /**
     * @return array{0: User, 1: User, 2: User}
     */
    private function team(): array
    {
        return [
            $this->userWithRole('sales-executive'),
            $this->userWithRole('sales-manager'),
            $this->userWithRole('accountant'),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function rulePayload(array $overrides = []): array
    {
        return array_merge([
            'tax_type' => 'output_vat',
            'rule_code' => 'VAT-OUTPUT',
            'supply_classification' => '',
            'rate_kind' => 'not_a_rate',
            'price_treatment' => 'unspecified',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-06-30',
            'legal_instrument' => 'Value Added Tax and Supplementary Duty Rules, 2016',
            'section_reference' => 'Rule 40',
            'source_url' => 'https://dknvat.gov.bd/assets/document/form/form_175068235417Xz9DmBrT9uc6V.pdf',
        ], $overrides);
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
            'document_date' => '2026-11-06',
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

    public function test_an_included_quotation_uses_the_grossed_up_base_as_the_mushak_base(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $this->company('123456789-0001');
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '15',
            'tax_rate_percent' => '5',
            'lines' => [[
                'description' => 'Network survey',
                'unit' => 'job',
                'quantity' => '1',
                'unit_price' => '1000.00',
            ]],
        ]);
        $revision = $quotation->currentRevision;
        $this->assertInstanceOf(QuotationRevision::class, $revision);
        $this->assertSame('included', $revision->tax_treatment);
        $this->assertSame('1000.00', $revision->subtotal);
        $this->assertSame('1053.00', $revision->grossed_base);
        $this->assertSame('157.95', $revision->vat_amount);
        $this->assertSame('52.65', $revision->tax_amount);
        $this->assertSame('1210.95', $revision->total);
        $this->assertSame('1158.30', $revision->net_payable);

        $invoice = $this->issuedInvoice($sales, $manager, $customer, $quotation);
        $invoiceLine = $invoice->lines()->firstOrFail();
        $this->assertSame('1000.00', $invoiceLine->decimalAttribute('line_total'));

        // The Mushak starts from the grossed-up base, not the line sum,
        // so its VAT matches the quotation VAT without a manual edit.
        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->where('commercial_invoice_id', $invoice->id)->firstOrFail();
        $line = $mushak->lines()->firstOrFail();
        $this->assertSame(0, Decimal::of($line->decimalAttribute('base_amount'))->compare(Decimal::of('1053.00')));
        $this->assertSame(0, Decimal::of($line->decimalAttribute('base_amount'))->compare(Decimal::of($revision->grossed_base)));
        $this->assertSame(0, Decimal::of($line->decimalAttribute('source_line_total'))->compare(Decimal::of('1000.00')));

        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $this->mushakPayload($mushak, (int) $line->id, [
            'base_amount' => '1053.00',
            'vat_rate' => '15',
            'adjustment_amount' => '0',
        ]))->assertRedirect();
        $mushak->refresh();
        $line->refresh();
        $this->assertSame(0, Decimal::of($line->decimalAttribute('base_amount'))->compare(Decimal::of('1053.00')));
        $this->assertSame(0, Decimal::of($line->decimalAttribute('vat_amount'))->compare(Decimal::of('157.95')));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_vat'))->compare(Decimal::of($revision->vat_amount)));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_final'))->compare(Decimal::of('1210.95')));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_final'))->compare(Decimal::of($revision->total)));
        $this->assertSame('52.65', $revision->fresh()?->tax_amount);
    }

    public function test_a_grossed_up_quotation_spreads_the_gross_up_proportionally_across_the_mushak_lines(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $this->company('123456789-0001');
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '10',
            'tax_rate_percent' => '5',
            'lines' => [
                [
                    'description' => 'Small part',
                    'unit' => 'pcs',
                    'quantity' => '1',
                    'unit_price' => '100.00',
                ],
                [
                    'description' => 'Large part',
                    'unit' => 'pcs',
                    'quantity' => '1',
                    'unit_price' => '1000.00',
                ],
            ],
        ]);
        $revision = $quotation->currentRevision;
        $this->assertInstanceOf(QuotationRevision::class, $revision);
        // Base 1100.00, G = 1100 / 0.95 = 1158.00, VAT 115.80, Tax 57.90.
        $this->assertSame('1100.00', $revision->subtotal);
        $this->assertSame('1158.00', $revision->grossed_base);
        $this->assertSame('115.80', $revision->vat_amount);
        $this->assertSame('57.90', $revision->tax_amount);

        // Challan and invoice carrying both lines.
        $quotation->loadMissing('currentRevision.lines');
        $quotationLines = $quotation->currentRevision?->lines ?? collect();
        $this->assertCount(2, $quotationLines);
        $this->actingAs($sales)->post('/challans', [
            'quotation_id' => $quotation->id,
            'challan_date' => '2026-11-06',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => $quotationLines->map(fn ($line): array => [
                'quotation_line_id' => $line->id,
                'quantity' => '1',
            ])->all(),
        ])->assertRedirect();
        $challan = DeliveryChallan::query()->firstOrFail();
        $this->actingAs($sales)->post(route('challans.issue', $challan))->assertRedirect();
        $challan->loadMissing('lines');
        $this->assertCount(2, $challan->lines);
        $this->actingAs($sales)->post('/invoices', [
            'quotation_id' => $quotation->id,
            'invoice_date' => '2026-11-06',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => $challan->lines->map(fn ($line): array => [
                'delivery_challan_line_id' => $line->id,
                'quantity' => '1',
            ])->all(),
        ])->assertRedirect();
        $invoice = CommercialInvoice::query()->firstOrFail();
        $this->actingAs($sales)->post(route('invoices.issue', $invoice))->assertRedirect();
        $invoice->loadMissing('lines');
        $this->assertCount(2, $invoice->lines);

        // The 58.00 gross-up is spread proportionally: the small line
        // carries 100 x 1158 / 1100 = 105.2727 and the large line
        // 1000 x 1158 / 1100 = 1052.7273, so the spread base is 1158.00.
        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->where('commercial_invoice_id', $invoice->id)->firstOrFail();
        $mushak->loadMissing('lines');
        $this->assertCount(2, $mushak->lines);
        $small = $mushak->lines->firstWhere('description', 'Small part');
        $large = $mushak->lines->firstWhere('description', 'Large part');
        $this->assertNotNull($small);
        $this->assertNotNull($large);
        $this->assertSame(0, Decimal::of($small->decimalAttribute('base_amount'))->compare(Decimal::of('105.2727')));
        $this->assertSame(0, Decimal::of($large->decimalAttribute('base_amount'))->compare(Decimal::of('1052.7273')));
        $totalBase = Decimal::zero();
        foreach ($mushak->lines as $line) {
            $totalBase = $totalBase->plus(Decimal::of($line->decimalAttribute('base_amount')));
        }
        $this->assertSame(0, $totalBase->compare(Decimal::of('1158.00')));

        // Submit both lines at the quotation VAT rate; the VAT must match.
        $payload = $this->mushakPayload($mushak, (int) $small->id, [
            'base_amount' => '105.2727',
            'vat_rate' => '10',
            'adjustment_amount' => '0',
        ]);
        $payload['lines'][0]['description'] = 'Small part';
        $payload['lines'][] = [
            'id' => $large->id,
            'description' => 'Large part',
            'base_amount' => '1052.7273',
            'vat_rate' => '10',
            'adjustment_amount' => '0',
            'adjustment_reason' => '',
            'supplementary_duty_amount' => '',
            'final_amount' => '',
            'driver' => 'forward',
        ];
        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $payload)->assertRedirect();
        $mushak->refresh();
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('subtotal_base'))->compare(Decimal::of('1158.00')));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('subtotal_base'))->compare(Decimal::of($revision->grossed_base)));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_vat'))->compare(Decimal::of('115.80')));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_vat'))->compare(Decimal::of($revision->vat_amount)));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_final'))->compare(Decimal::of('1273.80')));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_final'))->compare(Decimal::of($revision->total)));
    }

    public function test_a_mushak_unit_value_is_the_grossed_up_base_divided_by_quantity(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $this->company('123456789-0001');
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '10',
            'tax_rate_percent' => '5',
            'lines' => [
                [
                    'description' => 'Widget',
                    'unit' => 'pcs',
                    'quantity' => '2',
                    'unit_price' => '500.00',
                ],
                [
                    'description' => 'Gadget',
                    'unit' => 'pcs',
                    'quantity' => '1',
                    'unit_price' => '100.00',
                ],
            ],
        ]);
        $revision = $quotation->currentRevision;
        $this->assertInstanceOf(QuotationRevision::class, $revision);
        // Base 1100.00, G = 1100 / 0.95 = 1158.00, VAT 115.80, Tax 57.90.
        $this->assertSame('1100.00', $revision->subtotal);
        $this->assertSame('1158.00', $revision->grossed_base);
        $this->assertSame('115.80', $revision->vat_amount);
        $this->assertSame('57.90', $revision->tax_amount);

        // Challan and invoice carrying both lines, at full quantity.
        $quotation->loadMissing('currentRevision.lines');
        $quotationLines = $quotation->currentRevision?->lines ?? collect();
        $this->assertCount(2, $quotationLines);
        $this->actingAs($sales)->post('/challans', [
            'quotation_id' => $quotation->id,
            'challan_date' => '2026-11-06',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => $quotationLines->map(fn ($line): array => [
                'quotation_line_id' => $line->id,
                'quantity' => $line->decimalAttribute('quantity'),
            ])->all(),
        ])->assertRedirect();
        $challan = DeliveryChallan::query()->firstOrFail();
        $this->actingAs($sales)->post(route('challans.issue', $challan))->assertRedirect();
        $challan->loadMissing('lines');
        $this->assertCount(2, $challan->lines);
        $this->actingAs($sales)->post('/invoices', [
            'quotation_id' => $quotation->id,
            'invoice_date' => '2026-11-06',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => $challan->lines->map(fn ($line): array => [
                'delivery_challan_line_id' => $line->id,
                'quantity' => $line->decimalAttribute('quantity'),
            ])->all(),
        ])->assertRedirect();
        $invoice = CommercialInvoice::query()->firstOrFail();
        $this->actingAs($sales)->post(route('invoices.issue', $invoice))->assertRedirect();
        $invoice->loadMissing('lines');
        $this->assertCount(2, $invoice->lines);

        // The 58.00 gross-up is spread proportionally: Widget carries
        // 1000 x 1158 / 1100 = 1052.7273 and Gadget 100 x 1158 / 1100
        // = 105.2727.
        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->where('commercial_invoice_id', $invoice->id)->firstOrFail();
        $mushak->loadMissing('lines');
        $this->assertCount(2, $mushak->lines);
        $widget = $mushak->lines->firstWhere('description', 'Widget');
        $gadget = $mushak->lines->firstWhere('description', 'Gadget');
        $this->assertNotNull($widget);
        $this->assertNotNull($gadget);
        $this->assertSame(0, Decimal::of($widget->decimalAttribute('base_amount'))->compare(Decimal::of('1052.7273')));
        $this->assertSame(0, Decimal::of($gadget->decimalAttribute('base_amount'))->compare(Decimal::of('105.2727')));

        // source_unit_price is the audit snapshot of the source
        // document's unit price and is unchanged by the gross-up.
        $this->assertSame('500.00', $widget->decimalAttribute('source_unit_price'));
        $this->assertSame('100.00', $gadget->decimalAttribute('source_unit_price'));

        // The unit value on the PDF is the grossed-up base divided by
        // the quantity, so unit x qty equals the total value — not
        // the original unit price. Widget is the multi-quantity case:
        // 1052.7273 / 2 = 526.36 to poisha.
        $this->assertSame('526.36', $widget->grossedUnitValue());
        $this->assertSame('105.27', $gadget->grossedUnitValue());
        $this->assertNotSame($widget->decimalAttribute('source_unit_price'), $widget->grossedUnitValue());
        $this->assertNotSame($gadget->decimalAttribute('source_unit_price'), $gadget->grossedUnitValue());
    }

    public function test_a_mushak_unit_value_is_blank_when_the_quantity_is_zero(): void
    {
        $line = new MushakInvoiceLine(['base_amount' => '100.00', 'quantity' => '0']);
        $this->assertNull($line->grossedUnitValue());

        $priced = new MushakInvoiceLine(['base_amount' => '100.00', 'quantity' => '4']);
        $this->assertSame('25.00', $priced->grossedUnitValue());
    }

    public function test_a_proportional_gross_up_keeps_the_mushak_totals_exact_to_the_poisha(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $this->company('123456789-0001');

        // The NICCA invoice CI-2026-0005 lines: base 175,674.00,
        // grossed-up base 184,920.00, VAT 18,492.00, tax 9,246.00,
        // total 203,412.00. The naive proportional VATs sum to
        // 18,492.01, one poisha over the quotation VAT.
        $lines = [
            ['Vacuum Cleaner – Wet & Dry 30 L - Total', '1', '15200.00'],
            ['Grinding 4’’- 900W – 12000 RPM with Disk box - Total', '1', '3550.00'],
            ['Bolt Cutter 18’’ - Total', '1', '1300.00'],
            ['Drainage / Mat Pump 2HP 2 Inch Delivery - ACI', '1', '17500.00'],
            ['Oil Can Pumper - Harden', '1', '320.00'],
            ['Grease Gun - Welloo', '1', '1320.00'],
            ['Gear Oil - W80-148', '2', '1400.00'],
            ['Grease', '1', '500.00'],
            ['Multi Plug (3pin 5bit 5 meter)- Click', '2', '1250.00'],
            ['Jute – Cotton Fabric', '10', '40.00'],
            ['Racket Belt - 3T 10 Meter', '1', '2350.00'],
            ['Hose Pipe', '30', '75.00'],
            ['Chemical Spill Kit - 25 Liter', '2', '7500.00'],
            ['WD-40® MULTI-USE PRODUCT - 277 ml', '3', '730.00'],
            ['Large Shovel', '1', '500.00'],
            ['Pipe Range – 12’’ - Tolsen', '1', '800.00'],
            ['Big Size Dustbin - 240 Liter - RFL', '4', '8000.00'],
            ['PVC Pallet 1100*1100 mm', '10', '1050.00'],
            ['Heavy Duty - Safety Belt', '2', '3000.00'],
            ['Heavy Duty - Safety Helmet', '9', '1100.00'],
            ['Heavy Duty - Safety Shoes', '3', '2800.00'],
            ['Chemical Resistant Gloves', '4', '180.00'],
            ['Chemical Safety Goggles', '4', '270.00'],
            ['Chemical Resistant Apron', '4', '900.00'],
            ['Respiratory Protection Mask', '4', '300.00'],
            ['First Aid Box with Necessary 15 Types of Items', '2', '3200.00'],
            ['Plastic Drum', '8', '1300.00'],
            ['Solo Microwave Oven | SMW20MDSOLP | 20 L', '1', '12494.00'],
            ['Delivery Charge & Service Charge', '1', '4500.00'],
        ];
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '10',
            'tax_rate_percent' => '5',
            'lines' => array_map(fn ($line): array => [
                'description' => $line[0],
                'unit' => 'pcs',
                'quantity' => $line[1],
                'unit_price' => $line[2],
            ], $lines),
        ]);
        $revision = $quotation->currentRevision;
        $this->assertInstanceOf(QuotationRevision::class, $revision);
        $this->assertSame('175674.00', $revision->subtotal);
        $this->assertSame('184920.00', $revision->grossed_base);
        $this->assertSame('18492.00', $revision->vat_amount);
        $this->assertSame('9246.00', $revision->tax_amount);
        $this->assertSame('203412.00', $revision->total);

        // Challan and invoice carrying all 29 lines.
        $quotation->loadMissing('currentRevision.lines');
        $quotationLines = $quotation->currentRevision?->lines ?? collect();
        $this->assertCount(29, $quotationLines);
        $this->actingAs($sales)->post('/challans', [
            'quotation_id' => $quotation->id,
            'challan_date' => '2026-11-06',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => $quotationLines->map(fn ($line): array => [
                'quotation_line_id' => $line->id,
                'quantity' => $line->decimalAttribute('quantity'),
            ])->all(),
        ])->assertRedirect();
        $challan = DeliveryChallan::query()->firstOrFail();
        $this->actingAs($sales)->post(route('challans.issue', $challan))->assertRedirect();
        $challan->loadMissing('lines');
        $this->assertCount(29, $challan->lines);
        $this->actingAs($sales)->post('/invoices', [
            'quotation_id' => $quotation->id,
            'invoice_date' => '2026-11-06',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => $challan->lines->map(fn ($line): array => [
                'delivery_challan_line_id' => $line->id,
                'quantity' => $line->decimalAttribute('quantity'),
            ])->all(),
        ])->assertRedirect();
        $invoice = CommercialInvoice::query()->firstOrFail();
        $this->actingAs($sales)->post(route('invoices.issue', $invoice))->assertRedirect();
        $invoice->loadMissing('lines');
        $this->assertCount(29, $invoice->lines);

        // The gross-up is spread proportionally: the Dustbin line is
        // 32000 x 184920 / 175674 = 33684.2105, not 41246.00, and the
        // oven line is 12494 x 184920 / 175674 = 13151.5789.
        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();
        $mushak = MushakInvoice::query()->where('commercial_invoice_id', $invoice->id)->firstOrFail();
        $mushak->loadMissing('lines');
        $this->assertCount(29, $mushak->lines);
        $dustbin = $mushak->lines->firstWhere('description', 'Big Size Dustbin - 240 Liter - RFL');
        $oven = $mushak->lines->firstWhere('description', 'Solo Microwave Oven | SMW20MDSOLP | 20 L');
        $this->assertNotNull($dustbin);
        $this->assertNotNull($oven);
        $this->assertSame(0, Decimal::of($dustbin->decimalAttribute('base_amount'))->compare(Decimal::of('33684.2105')));
        $this->assertSame(0, Decimal::of($oven->decimalAttribute('base_amount'))->compare(Decimal::of('13151.5789')));
        $totalBase = Decimal::zero();
        foreach ($mushak->lines as $line) {
            $totalBase = $totalBase->plus(Decimal::of($line->decimalAttribute('base_amount')));
        }
        $this->assertSame(0, $totalBase->compare(Decimal::of('184920.00')));

        // Submit all 29 lines at the quotation VAT rate. The rounded
        // line VATs sum to 18,492.01, so the save must correct the
        // largest line by one poisha for the totals to match.
        $first = $mushak->lines->firstOrFail();
        $payload = $this->mushakPayload($mushak, (int) $first->id, [
            'base_amount' => $first->decimalAttribute('base_amount'),
            'vat_rate' => '10',
            'adjustment_amount' => '0',
        ]);
        $payload['lines'][0]['description'] = $first->stringAttribute('description');
        foreach ($mushak->lines->skip(1) as $line) {
            $payload['lines'][] = [
                'id' => $line->id,
                'description' => $line->stringAttribute('description'),
                'base_amount' => $line->decimalAttribute('base_amount'),
                'vat_rate' => '10',
                'adjustment_amount' => '0',
                'adjustment_reason' => '',
                'supplementary_duty_amount' => '',
                'final_amount' => '',
                'driver' => 'forward',
            ];
        }
        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $payload)->assertRedirect();
        $mushak->refresh();
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('subtotal_base'))->compare(Decimal::of('184920.00')));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('subtotal_base'))->compare(Decimal::of($revision->grossed_base)));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_vat'))->compare(Decimal::of('18492.00')));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_vat'))->compare(Decimal::of($revision->vat_amount)));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_final'))->compare(Decimal::of('203412.00')));
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_final'))->compare(Decimal::of($revision->total)));

        // The largest line carries both residuals: its base was raised
        // by 0.02 (the 2dp rounding drift) and its VAT lowered by 0.01.
        $mushak->load('lines');
        $dustbin = $mushak->lines->firstWhere('description', 'Big Size Dustbin - 240 Liter - RFL');
        $this->assertNotNull($dustbin);
        $this->assertTrue((bool) $dustbin->getAttribute('residual_applied'));
        $this->assertSame(0, Decimal::of($dustbin->decimalAttribute('base_amount'))->compare(Decimal::of('33684.23')));
        $this->assertSame(0, Decimal::of($dustbin->decimalAttribute('vat_amount'))->compare(Decimal::of('3368.41')));
    }

    public function test_a_base_residual_that_would_make_a_line_negative_is_skipped(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $this->company('123456789-0001');
        $mushak = $this->mushakFromTinyLines($sales, $manager, $accountant, $customer, [
            ['Tiny part A', '1', '0.01'],
            ['Tiny part B', '1', '0.01'],
            ['Tiny part C', '1', '0.01'],
            ['Tiny part D', '1', '0.01'],
            ['Tiny part E', '1', '0.01'],
            ['Tiny part F', '1', '0.01'],
        ]);
        $mushak->loadMissing('lines');
        $this->assertCount(6, $mushak->lines);

        // Five submitted bases of 0.015 round half-up to 0.02 and one
        // of 0.005 rounds to 0.01, so the stored total (0.11) sits
        // 0.03 above the submitted total (0.08) and the base drift is
        // -0.03, a whole number of poisha. Putting it on the largest
        // line (0.02) would make that line -0.01, so the correction
        // must be skipped and no amount may go negative. The rate is
        // zero so the VAT correction stays out of the way.
        $submittedBases = ['0.015', '0.015', '0.015', '0.015', '0.015', '0.005'];
        $payload = $this->mushakPayload($mushak, (int) $mushak->lines->firstOrFail()->id, [
            'base_amount' => $submittedBases[0],
            'vat_rate' => '0',
            'adjustment_amount' => '0',
        ]);
        $payload['lines'] = [];
        foreach ($mushak->lines->values() as $position => $line) {
            $payload['lines'][] = [
                'id' => $line->id,
                'description' => $line->stringAttribute('description'),
                'base_amount' => $submittedBases[$position],
                'vat_rate' => '0',
                'adjustment_amount' => '0',
                'adjustment_reason' => '',
                'supplementary_duty_amount' => '',
                'final_amount' => '',
                'driver' => 'forward',
            ];
        }
        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $payload)->assertRedirect();
        $mushak->refresh();
        $mushak->load('lines');
        $expectedBases = ['0.02', '0.02', '0.02', '0.02', '0.02', '0.01'];
        foreach ($mushak->lines->values() as $position => $line) {
            $this->assertSame(0, Decimal::of($line->decimalAttribute('base_amount'))->compare(Decimal::of($expectedBases[$position])));
            $this->assertFalse((bool) $line->getAttribute('residual_applied'));
            $this->assertFalse(Decimal::of($line->decimalAttribute('base_amount'))->isNegative());
            $this->assertFalse(Decimal::of($line->decimalAttribute('vat_amount'))->isNegative());
            $this->assertFalse(Decimal::of($line->decimalAttribute('final_amount'))->isNegative());
        }
        // The drift is left uncorrected: the stored base total is the
        // rounded 0.11, not the submitted 0.08.
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('subtotal_base'))->compare(Decimal::of('0.11')));
    }

    public function test_a_vat_residual_that_would_make_a_line_negative_is_skipped(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $this->company('123456789-0001');
        $mushak = $this->mushakFromTinyLines($sales, $manager, $accountant, $customer, [
            ['Tiny part A', '1', '0.05'],
            ['Tiny part B', '1', '0.05'],
            ['Tiny part C', '1', '0.05'],
            ['Tiny part D', '1', '0.05'],
        ]);
        $mushak->loadMissing('lines');
        $this->assertCount(4, $mushak->lines);

        // Each base 0.05 is already at 2dp, so there is no base drift.
        // Each line VAT rounds 0.005 half-up to 0.01, so the VAT total
        // (0.04) sits 0.02 above the exact VAT (0.02) and the VAT drift
        // is -0.02. Putting it on the largest line (VAT 0.01) would
        // make that VAT -0.01, so the correction must be skipped.
        $first = $mushak->lines->firstOrFail();
        $payload = $this->mushakPayload($mushak, (int) $first->id, [
            'base_amount' => '0.05',
            'vat_rate' => '10',
            'adjustment_amount' => '0',
        ]);
        $payload['lines'][0]['description'] = $first->stringAttribute('description');
        foreach ($mushak->lines->skip(1) as $line) {
            $payload['lines'][] = [
                'id' => $line->id,
                'description' => $line->stringAttribute('description'),
                'base_amount' => '0.05',
                'vat_rate' => '10',
                'adjustment_amount' => '0',
                'adjustment_reason' => '',
                'supplementary_duty_amount' => '',
                'final_amount' => '',
                'driver' => 'forward',
            ];
        }
        $this->actingAs($accountant)->put(route('mushak.update', $mushak), $payload)->assertRedirect();
        $mushak->refresh();
        $mushak->load('lines');
        foreach ($mushak->lines as $line) {
            $this->assertSame(0, Decimal::of($line->decimalAttribute('vat_amount'))->compare(Decimal::of('0.01')));
            $this->assertFalse((bool) $line->getAttribute('residual_applied'));
            $this->assertFalse(Decimal::of($line->decimalAttribute('base_amount'))->isNegative());
            $this->assertFalse(Decimal::of($line->decimalAttribute('vat_amount'))->isNegative());
            $this->assertFalse(Decimal::of($line->decimalAttribute('final_amount'))->isNegative());
        }
        // The drift is left uncorrected: the stored VAT total is the
        // rounded 0.04, not the exact 0.02.
        $this->assertSame(0, Decimal::of($mushak->decimalAttribute('total_vat'))->compare(Decimal::of('0.04')));
    }

    /**
     * A draft Mushak 6.3 built from the given tiny lines, with no
     * gross-up: the quotation carries no VAT rate, so the Mushak
     * starts from the plain invoice totals and the update payload
     * sets the bases and rates under test.
     *
     * @param  array<int, array{0: string, 1: string, 2: string}>  $lines
     */
    private function mushakFromTinyLines(User $sales, User $manager, User $accountant, Party $customer, array $lines): MushakInvoice
    {
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, [
            'lines' => array_map(fn ($line): array => [
                'description' => $line[0],
                'unit' => 'pcs',
                'quantity' => $line[1],
                'unit_price' => $line[2],
            ], $lines),
        ]);
        $quotation->loadMissing('currentRevision.lines');
        $quotationLines = $quotation->currentRevision?->lines ?? collect();
        $this->assertCount(count($lines), $quotationLines);
        $this->actingAs($sales)->post('/challans', [
            'quotation_id' => $quotation->id,
            'challan_date' => '2026-11-06',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => $quotationLines->map(fn ($line): array => [
                'quotation_line_id' => $line->id,
                'quantity' => $line->decimalAttribute('quantity'),
            ])->all(),
        ])->assertRedirect();
        $challan = DeliveryChallan::query()->firstOrFail();
        $this->actingAs($sales)->post(route('challans.issue', $challan))->assertRedirect();
        $challan->loadMissing('lines');
        $this->assertCount(count($lines), $challan->lines);
        $this->actingAs($sales)->post('/invoices', [
            'quotation_id' => $quotation->id,
            'invoice_date' => '2026-11-06',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => $challan->lines->map(fn ($line): array => [
                'delivery_challan_line_id' => $line->id,
                'quantity' => $line->decimalAttribute('quantity'),
            ])->all(),
        ])->assertRedirect();
        $invoice = CommercialInvoice::query()->firstOrFail();
        $this->actingAs($sales)->post(route('invoices.issue', $invoice))->assertRedirect();
        $invoice->loadMissing('lines');
        $this->assertCount(count($lines), $invoice->lines);
        $this->actingAs($accountant)->post('/tax/mushak', ['commercial_invoice_id' => $invoice->id])->assertRedirect();

        return MushakInvoice::query()->where('commercial_invoice_id', $invoice->id)->firstOrFail();
    }

    public function test_a_manual_quotation_number_is_shown_on_the_linked_invoice(): void
    {
        [$sales, $manager, $accountant] = $this->team();
        $customer = $this->party();
        $this->grantQuotationNumberPermission($sales);
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, ['number' => 'CUSTOM-001']);
        $this->assertSame('CUSTOM-001', $quotation->stringAttribute('number'));

        // The invoice reads the number from the quotation, so the manual
        // number is what the linked document shows.
        $invoice = $this->issuedInvoice($sales, $manager, $customer, $quotation);
        $invoice->loadMissing('quotation');
        $this->assertSame('CUSTOM-001', $invoice->quotation?->stringAttribute('number'));
    }

    private function grantQuotationNumberPermission(User $user): void
    {
        $permission = Permission::query()->where('slug', 'quotations.edit_number')->firstOrFail();
        $role = $user->roles()->firstOrFail();
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user->unsetRelation('roles');
    }

    private function issuedInvoice(User $sales, User $manager, Party $customer, ?Quotation $quotation = null): CommercialInvoice
    {
        $quotation ??= $this->acceptedQuotation($sales, $manager, $customer);
        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation))->assertRedirect();
        $challan = DeliveryChallan::query()->firstOrFail();
        $this->actingAs($sales)->post(route('challans.issue', $challan))->assertRedirect();
        $this->actingAs($sales)->post('/invoices', [
            'quotation_id' => $quotation->id,
            'invoice_date' => '2026-11-06',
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

    /**
     * @param  array<string, mixed>  $extra
     */
    private function acceptedQuotation(User $sales, User $manager, Party $customer, array $extra = []): Quotation
    {
        $this->actingAs($sales)->post('/quotations', array_merge([
            'party_id' => $customer->id,
            'quotation_date' => '2026-11-01',
            'valid_until' => '2026-12-01',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => [[
                'description' => 'Network survey',
                'unit' => 'job',
                'quantity' => '2',
                'unit_price' => '1500.00',
            ]],
        ], $extra))->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $this->actingAs($sales)->post(route('quotations.submit', $quotation))->assertRedirect();
        $this->actingAs($manager)->post(route('quotations.approve', $quotation))->assertRedirect();
        $this->actingAs($sales)->post(route('quotations.send', $quotation), [
            'recipient_label' => 'Nadia Rahman',
        ])->assertRedirect();
        $this->actingAs($sales)->post(route('quotations.respond', $quotation), [
            'decision' => 'accepted',
            'respondent_name' => 'Nadia Rahman',
            'confirmed' => '1',
        ])->assertRedirect();
        $this->assertSame(QuotationStatus::ACCEPTED, $quotation->fresh()?->status);

        return $quotation->fresh() ?? $quotation;
    }

    /**
     * @return array<string, mixed>
     */
    private function challanPayload(Quotation $quotation): array
    {
        $quotation->loadMissing('currentRevision.lines');
        $line = $quotation->currentRevision?->lines->first();
        $this->assertInstanceOf(QuotationLine::class, $line);

        return [
            'quotation_id' => $quotation->id,
            'challan_date' => '2026-11-06',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => [[
                'quotation_line_id' => $line->id,
                'quantity' => '1',
            ]],
        ];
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
        ], $overrides));
        $party->roles()->create(['role' => 'customer']);

        return $party;
    }
}
