<?php

namespace Tests\Feature;

use App\Documents\DocumentPdfRenderer;
use App\Documents\PdfDownloadName;
use App\Models\AitRecord;
use App\Models\AuditLog;
use App\Models\CommercialInvoice;
use App\Models\DeliveryChallan;
use App\Models\DocumentVerification;
use App\Models\MushakInvoice;
use App\Models\Party;
use App\Models\Quotation;
use App\Models\QuotationRevision;
use App\Models\VdsRecord;
use App\Quotations\QuotationPdfRenderer;
use App\Tax\MushakSample;
use App\Tax\TaxPdfRenderer;
use App\Verification\QrCodeImage;
use App\Verification\VerificationCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_code_is_assigned_once_and_the_public_page_does_not_require_a_login(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $customer = $this->party();
        $this->actingAs($sales)->post('/quotations', [
            'party_id' => $customer->id,
            'quotation_date' => '2026-11-01',
            'valid_until' => '2026-12-01',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => [[
                'description' => 'Network survey',
                'unit' => 'job',
                'quantity' => '1',
                'unit_price' => '1000.00',
            ]],
        ])->assertRedirect();

        $quotation = Quotation::query()->firstOrFail();
        $revision = $quotation->currentRevision;
        $this->assertInstanceOf(QuotationRevision::class, $revision);
        $code = $this->codeFor('quotation_revision', (int) $revision->getKey());
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $code);
        $this->assertNotSame((string) $revision->getKey(), $code);

        $revision->terms = 'Payment in 30 days';
        $revision->save();
        app(VerificationCodes::class)->assign($revision);
        $this->assertSame($code, $this->codeFor('quotation_revision', (int) $revision->getKey()));
        $this->assertSame(1, DocumentVerification::query()->where('document_type', 'quotation_revision')->count());

        auth()->logout();
        $page = $this->get(route('documents.verify', ['code' => strtoupper($code)]));
        $page->assertOk();
        $page->assertSee('Quotation');
        $page->assertSee($quotation->number.'-R1');
        $page->assertSee('01 Nov 2026');
        $page->assertSee('Padma Engineering Ltd.');
        $page->assertSee('Draft');
        $page->assertSee('1,000.00');
        $page->assertDontSee('SECRET-NOTE');
        $page->assertHeader('Referrer-Policy', 'no-referrer');
        $page->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $previous = session()->previousUrl();
        $this->assertIsString($previous);
        $this->assertStringContainsString('/verify/[redacted]', $previous);
        $this->assertStringNotContainsString($code, $previous);
        $this->assertStringNotContainsString(strtoupper($code), $previous);

        $viewed = DocumentVerification::query()->get();
        $audit = AuditLog::query()->where('event', 'document_verification_viewed')->sole();
        $this->assertStringNotContainsString($code, (string) $audit->url);
        $this->assertStringNotContainsString($code, json_encode($audit, JSON_THROW_ON_ERROR));
        $this->assertCount(1, $viewed);

        $unknown = $this->get('/verify/'.str_repeat('b', 32));
        $unknown->assertOk();
        $unknown->assertSee('This document could not be verified');
        $unknown->assertDontSee('Padma Engineering Ltd.');
        $unknown->assertDontSee($quotation->number);
        $rejected = AuditLog::query()->where('event', 'document_verification_rejected')->sole();
        $this->assertStringNotContainsString(str_repeat('b', 32), (string) $rejected->url);
    }

    public function test_a_void_document_verifies_and_every_pdf_carries_the_code(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $customer = $this->party();
        $this->actingAs($sales)->post('/quotations', [
            'party_id' => $customer->id,
            'quotation_date' => '2026-11-01',
            'valid_until' => '2026-12-01',
            'lines' => [[
                'description' => 'Network survey',
                'unit' => 'job',
                'quantity' => '1',
                'unit_price' => '1000.00',
            ]],
        ])->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $revision = $quotation->currentRevision;
        $this->assertInstanceOf(QuotationRevision::class, $revision);

        $challan = DeliveryChallan::query()->create([
            'quotation_id' => $quotation->id,
            'quotation_revision_id' => $revision->id,
            'status' => 'draft',
            'challan_date' => '2026-11-21',
            'party_legal_name' => 'Padma Engineering Ltd.',
            'party_kind' => 'company',
            'internal_notes' => 'SECRET-NOTE',
            'created_by' => $sales->id,
        ]);
        $snapshot = ['legal_name' => 'Issued Letterhead Ltd.', 'address_lines' => ['12 Green Road']];
        $challan->company_snapshot = $snapshot;
        $challan->status = 'voided';
        $challan->number = 'DC-2026-0099';
        $challan->save();
        $challan->refresh();
        $code = $this->codeFor('delivery_challan', (int) $challan->getKey());
        app(VerificationCodes::class)->assign($challan);
        $challan->refresh();
        $this->assertSame($snapshot, $challan->company_snapshot);
        $this->assertSame($code, $this->codeFor('delivery_challan', (int) $challan->getKey()));

        auth()->logout();
        $page = $this->get(route('documents.verify', ['code' => $code]));
        $page->assertOk();
        $page->assertSee('Delivery challan');
        $page->assertSee('DC-2026-0099');
        $page->assertSee('Void');
        $page->assertSee('Padma Engineering Ltd.');
        $page->assertSee('No money total');
        $page->assertDontSee('SECRET-NOTE');
        $page->assertDontSee('could not be verified');

        $invoice = CommercialInvoice::query()->create([
            'quotation_id' => $quotation->id,
            'quotation_revision_id' => $revision->id,
            'status' => 'issued',
            'invoice_date' => '2026-11-21',
            'party_legal_name' => 'Padma Engineering Ltd.',
            'party_kind' => 'company',
            'internal_notes' => 'SECRET-NOTE',
            'tax_notice' => 'This is a commercial invoice.',
            'tax_treatment' => 'excluded',
            'subtotal' => '1000.00',
            'total' => '1000.00',
            'number' => 'CI-2026-0004',
            'company_snapshot' => $snapshot,
            'created_by' => $sales->id,
        ]);
        $mushak = MushakInvoice::query()->create([
            'commercial_invoice_id' => $invoice->id,
            'quotation_id' => $quotation->id,
            'status' => 'draft',
            'buyer_source' => 'invoice',
            'document_date' => '2026-11-21',
            'destination' => 'Dhaka',
            'calculation_precision' => 2,
            'rounding_method' => 'half_up',
            'buyer_name' => 'Padma Engineering Ltd.',
            'internal_notes' => 'SECRET-NOTE',
            'subtotal_base' => '1000.0000',
            'total_vat' => '150.0000',
            'total_final' => '1150.0000',
            'created_by' => $sales->id,
        ]);
        $vds = VdsRecord::query()->create([
            'direction' => 'withheld_from_us',
            'status' => 'recorded',
            'counterparty_name' => 'Padma Engineering Ltd.',
            'taxable_basis' => '1000.0000',
            'deducted_amount' => '50.0000',
            'record_date' => '2026-11-21',
            'internal_notes' => 'SECRET-NOTE',
            'created_by' => $sales->id,
        ]);
        $ait = AitRecord::query()->create([
            'direction' => 'deducted_by_us',
            'status' => 'draft',
            'counterparty_name' => 'Supplier Ltd.',
            'taxable_basis' => '500.0000',
            'deducted_amount' => '25.0000',
            'record_date' => '2026-11-21',
            'internal_notes' => 'SECRET-NOTE',
            'created_by' => $sales->id,
        ]);

        $this->assertPdfMark(
            view('quotations.pdf', app(QuotationPdfRenderer::class)->viewData($quotation, $revision->load('lines')))->render(),
            $this->codeFor('quotation_revision', (int) $revision->getKey()),
        );
        $this->assertPdfMark(
            view('challans.pdf', app(DocumentPdfRenderer::class)->challanData($challan))->render(),
            $code,
        );
        $this->assertPdfMark(
            view('invoices.pdf', app(DocumentPdfRenderer::class)->invoiceData($invoice))->render(),
            $this->codeFor('commercial_invoice', (int) $invoice->getKey()),
        );
        $this->assertPdfMark(
            view('tax.mushak.pdf', app(TaxPdfRenderer::class)->mushakViewData($mushak))->render(),
            $this->codeFor('mushak_invoice', (int) $mushak->getKey()),
        );
        $this->assertPdfMark(
            view('tax.deductions.pdf', app(TaxPdfRenderer::class)->deductionViewData('vds', $vds))->render(),
            $this->codeFor('vds_record', (int) $vds->getKey()),
        );
        $this->assertPdfMark(
            view('tax.deductions.pdf', app(TaxPdfRenderer::class)->deductionViewData('ait', $ait))->render(),
            $this->codeFor('ait_record', (int) $ait->getKey()),
        );

        $quotationPdf = app(QuotationPdfRenderer::class)->download($quotation, $revision);
        $quotationPdf->headers->set('Content-Disposition', $quotationPdf->headers->get('Content-Disposition') ?? '');
        $this->assertStringStartsWith('%PDF', (string) $quotationPdf->getContent());
        $quotationName = 'Quotation '.$quotation->number.'-R1.pdf';
        $this->assertSame(
            'attachment; filename="'.$quotationName.'"',
            (string) $quotationPdf->headers->get('Content-Disposition'),
        );
        $inline = app(QuotationPdfRenderer::class)->download($quotation, $revision, inline: true);
        $this->assertSame(
            'inline; filename="'.$quotationName.'"',
            (string) $inline->headers->get('Content-Disposition'),
        );
        $quotationUrl = route('quotations.pdf', [
            'quotation' => $quotation,
            'revision' => $revision->revision_number,
            'downloadName' => $quotationName,
        ]);
        $this->assertSame($quotationName, rawurldecode(basename((string) parse_url($quotationUrl, PHP_URL_PATH))));
        $quotationDownload = $this->actingAs($sales)->get($quotationUrl);
        $quotationDownload->assertOk();
        $this->assertSame(
            'attachment; filename="'.$quotationName.'"',
            (string) $quotationDownload->headers->get('Content-Disposition'),
        );
        $this->actingAs($sales)->get(route('quotations.pdf', [$quotation, $revision->revision_number]))->assertOk();

        $challanName = 'Delivery Challan DC-2026-0099.pdf';
        $challanUrl = route('challans.pdf', ['challan' => $challan, 'downloadName' => $challanName]);
        $this->assertSame($challanName, rawurldecode(basename((string) parse_url($challanUrl, PHP_URL_PATH))));
        $challanPdf = $this->actingAs($sales)->get($challanUrl);
        $challanPdf->assertOk();
        $this->assertSame(
            'attachment; filename="'.$challanName.'"',
            (string) $challanPdf->headers->get('Content-Disposition'),
        );
        $this->actingAs($sales)->get(route('challans.pdf', $challan))->assertOk();

        $draft = DeliveryChallan::query()->create([
            'quotation_id' => $quotation->id,
            'quotation_revision_id' => $revision->id,
            'status' => 'draft',
            'challan_date' => '2026-11-22',
            'party_legal_name' => 'Padma Engineering Ltd.',
            'party_kind' => 'company',
            'created_by' => $sales->id,
        ]);
        $draftPdf = $this->actingAs($sales)->get(route('challans.pdf', $draft));
        $draftPdf->assertOk();
        $this->assertSame(
            'attachment; filename="challan-draft-'.$draft->getKey().'.pdf"',
            (string) $draftPdf->headers->get('Content-Disposition'),
        );
        $this->assertStringNotContainsString('Draft.pdf', (string) $draftPdf->headers->get('Content-Disposition'));

        $vdsName = 'VDS '.$vds->getKey().'.pdf';
        $vdsPdf = app(TaxPdfRenderer::class)->deduction('vds', $vds);
        $this->assertSame(
            'attachment; filename="'.$vdsName.'"',
            (string) $vdsPdf->headers->get('Content-Disposition'),
        );
        $vdsUrl = route('deductions.pdf', ['kind' => 'vds', 'record' => $vds->id, 'downloadName' => $vdsName]);
        $this->assertSame($vdsName, rawurldecode(basename((string) parse_url($vdsUrl, PHP_URL_PATH))));
        $aitName = 'AIT '.$ait->getKey().'.pdf';
        $aitPdf = app(TaxPdfRenderer::class)->deduction('ait', $ait);
        $this->assertSame(
            'attachment; filename="'.$aitName.'"',
            (string) $aitPdf->headers->get('Content-Disposition'),
        );
        $aitUrl = route('deductions.pdf', ['kind' => 'ait', 'record' => $ait->id, 'downloadName' => $aitName]);
        $this->assertSame($aitName, rawurldecode(basename((string) parse_url($aitUrl, PHP_URL_PATH))));
        $this->assertStringNotContainsString('VDS VDS', $vdsName);
        $this->assertStringNotContainsString('AIT AIT', $aitName);
        $accountant = $this->userWithRole('accountant');
        $vdsDownload = $this->actingAs($accountant)->get($vdsUrl);
        $vdsDownload->assertOk();
        $this->assertSame('attachment; filename="'.$vdsName.'"', (string) $vdsDownload->headers->get('Content-Disposition'));
        $this->actingAs($accountant)->get(route('deductions.pdf', ['kind' => 'vds', 'record' => $vds->id]))->assertOk();
        $aitDownload = $this->actingAs($accountant)->get($aitUrl);
        $aitDownload->assertOk();
        $this->assertSame('attachment; filename="'.$aitName.'"', (string) $aitDownload->headers->get('Content-Disposition'));
        $this->actingAs($accountant)->get(route('deductions.pdf', ['kind' => 'ait', 'record' => $ait->id]))->assertOk();
        $invoiceName = 'Commercial Invoice CI-2026-0004.pdf';
        $invoiceUrl = route('invoices.pdf', ['invoice' => $invoice, 'downloadName' => $invoiceName]);
        $this->assertSame($invoiceName, rawurldecode(basename((string) parse_url($invoiceUrl, PHP_URL_PATH))));
        $invoicePdf = $this->actingAs($sales)->get($invoiceUrl);
        $invoicePdf->assertOk();
        $this->assertSame('attachment; filename="'.$invoiceName.'"', (string) $invoicePdf->headers->get('Content-Disposition'));
        $this->actingAs($sales)->get(route('invoices.pdf', $invoice))->assertOk();

        $mushakName = 'mushak-draft-'.$mushak->getKey().'.pdf';
        $mushakUrl = route('mushak.pdf', ['mushak' => $mushak, 'downloadName' => $mushakName]);
        $this->assertSame($mushakName, rawurldecode(basename((string) parse_url($mushakUrl, PHP_URL_PATH))));
        $mushakPdf = $this->actingAs($sales)->get($mushakUrl);
        $mushakPdf->assertOk();
        $this->assertSame('attachment; filename="'.$mushakName.'"', (string) $mushakPdf->headers->get('Content-Disposition'));
        $this->actingAs($sales)->get(route('mushak.pdf', $mushak))->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $mushakPdf->getContent());

        $kept = $code;
        app(VerificationCodes::class)->backfill();
        $this->assertSame($kept, $this->codeFor('delivery_challan', (int) $challan->getKey()));
        DocumentVerification::query()->where('document_type', 'delivery_challan')->where('document_id', $challan->getKey())->delete();
        app(VerificationCodes::class)->backfill();
        $restored = $this->codeFor('delivery_challan', (int) $challan->getKey());
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $restored);
        app(VerificationCodes::class)->backfill();
        $this->assertSame($restored, $this->codeFor('delivery_challan', (int) $challan->getKey()));
    }

    public function test_every_pdf_places_a_double_rule_under_the_header(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $customer = $this->party();
        $this->actingAs($sales)->post('/quotations', [
            'party_id' => $customer->id,
            'quotation_date' => '2026-11-01',
            'valid_until' => '2026-12-01',
            'lines' => [[
                'description' => 'Network survey',
                'unit' => 'job',
                'quantity' => '1',
                'unit_price' => '1000.00',
            ]],
        ])->assertRedirect();
        $quotation = Quotation::query()->firstOrFail();
        $revision = $quotation->currentRevision;
        $this->assertInstanceOf(QuotationRevision::class, $revision);
        $challan = DeliveryChallan::query()->create([
            'quotation_id' => $quotation->id,
            'quotation_revision_id' => $revision->id,
            'status' => 'draft',
            'challan_date' => '2026-11-21',
            'party_legal_name' => 'Padma Engineering Ltd.',
            'party_kind' => 'company',
            'created_by' => $sales->id,
        ]);
        $invoice = CommercialInvoice::query()->create([
            'quotation_id' => $quotation->id,
            'quotation_revision_id' => $revision->id,
            'status' => 'issued',
            'invoice_date' => '2026-11-21',
            'party_legal_name' => 'Padma Engineering Ltd.',
            'party_kind' => 'company',
            'tax_notice' => 'This is a commercial invoice.',
            'tax_treatment' => 'excluded',
            'subtotal' => '1000.00',
            'total' => '1000.00',
            'number' => 'CI-2026-0004',
            'company_snapshot' => ['legal_name' => 'Issued Letterhead Ltd.', 'address_lines' => ['12 Green Road']],
            'created_by' => $sales->id,
        ]);
        $mushak = MushakInvoice::query()->create([
            'commercial_invoice_id' => $invoice->id,
            'quotation_id' => $quotation->id,
            'status' => 'draft',
            'buyer_source' => 'invoice',
            'document_date' => '2026-11-21',
            'destination' => 'Dhaka',
            'calculation_precision' => 2,
            'rounding_method' => 'half_up',
            'buyer_name' => 'Padma Engineering Ltd.',
            'subtotal_base' => '1000.0000',
            'total_vat' => '150.0000',
            'total_final' => '1150.0000',
            'created_by' => $sales->id,
        ]);
        $vds = VdsRecord::query()->create([
            'direction' => 'withheld_from_us',
            'status' => 'recorded',
            'counterparty_name' => 'Padma Engineering Ltd.',
            'taxable_basis' => '1000.0000',
            'deducted_amount' => '50.0000',
            'record_date' => '2026-11-21',
            'created_by' => $sales->id,
        ]);
        $ait = AitRecord::query()->create([
            'direction' => 'deducted_by_us',
            'status' => 'draft',
            'counterparty_name' => 'Supplier Ltd.',
            'taxable_basis' => '500.0000',
            'deducted_amount' => '25.0000',
            'record_date' => '2026-11-21',
            'created_by' => $sales->id,
        ]);

        $this->assertHeaderRule(
            view('quotations.pdf', app(QuotationPdfRenderer::class)->viewData($quotation, $revision->load('lines')))->render(),
            'QUOTATION',
            '<h2>Customer</h2>',
        );
        $this->assertHeaderRule(
            view('challans.pdf', app(DocumentPdfRenderer::class)->challanData($challan))->render(),
            'Delivery challan',
            'Padma Engineering Ltd.',
        );
        $this->assertHeaderRule(
            view('invoices.pdf', app(DocumentPdfRenderer::class)->invoiceData($invoice))->render(),
            'Commercial invoice',
            'Padma Engineering Ltd.',
        );
        $mushakHtml = view('tax.mushak.pdf', app(TaxPdfRenderer::class)->mushakViewData($mushak))->render();
        $this->assertHeaderRule($mushakHtml, 'MUSAK-6.3', 'Buyer name:');
        $this->assertLessThan((int) strpos($mushakHtml, 'table class="form"'), (int) strpos($mushakHtml, 'border-top: 1px solid #007BFF'));
        $this->assertHeaderRule(
            view('tax.deductions.pdf', app(TaxPdfRenderer::class)->deductionViewData('vds', $vds))->render(),
            'Internal VDS record',
            'This is not an NBR certificate',
        );
        $this->assertHeaderRule(
            view('tax.deductions.pdf', app(TaxPdfRenderer::class)->deductionViewData('ait', $ait))->render(),
            'Internal AIT record',
            'This is not an NBR certificate',
        );
    }

    public function test_the_letterhead_puts_the_name_beside_the_logo_and_the_mushak_note_is_gone(): void
    {
        $company = [
            'legal_name' => 'Ahmad Solution Ltd.',
            'trading_name' => null,
            'address' => ['Registered Office: 12 Green Road'],
            'address_layout' => 'labelled',
            'phone' => '01711000001',
            'email' => 'info@ahmad.com.bd',
            'website' => 'https://ahmad.com.bd',
            'tin' => '123456789',
            'bin' => '000000000-0000',
        ];
        $logo = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        $withLogo = view('pdf.letterhead', ['company' => $company, 'logo' => $logo])->render();
        $this->assertStringContainsString('height: 28px; width: auto', $withLogo);
        $this->assertStringContainsString('letterhead-name', $withLogo);
        $this->assertLessThan(
            (int) strpos($withLogo, 'letterhead-name'),
            (int) strpos($withLogo, 'height: 28px; width: auto'),
        );
        $this->assertLessThan(
            (int) strpos($withLogo, 'Registered Office: 12 Green Road'),
            (int) strpos($withLogo, 'letterhead-name'),
        );
        $this->assertStringContainsString('01711000001', $withLogo);
        $this->assertStringContainsString('TIN 123456789', $withLogo);
        $this->assertStringContainsString('BIN 000000000-0000', $withLogo);
        $this->assertStringNotContainsString('width: 28px', $withLogo);

        $withoutLogo = view('pdf.letterhead', ['company' => $company, 'logo' => null])->render();
        $this->assertStringContainsString('<p class="letterhead-name">Ahmad Solution Ltd.</p>', $withoutLogo);
        $this->assertStringNotContainsString('<img', $withoutLogo);
        $this->assertStringContainsString('Registered Office: 12 Green Road', $withoutLogo);

        $source = (string) file_get_contents(resource_path('views/tax/mushak/pdf.blade.php'));
        $this->assertStringNotContainsString('Source tax on this supply', $source);
        $this->assertStringNotContainsString('Supplementary calculation', $source);
        $this->assertStringNotContainsString('supplementary note below', $source);
        $html = view('tax.mushak.pdf', app(MushakSample::class)->viewData())->render();
        $this->assertStringContainsString('Amounts in the table are BDT.', $html);
        $this->assertStringContainsString('Authorised person', $html);
        $this->assertStringContainsString('MUSAK-6.3', $html);
        $this->assertStringNotContainsString('Supplementary calculation', $html);
        $base = (string) file_get_contents(resource_path('views/pdf/base.blade.php'));
        $this->assertStringContainsString('margin: 10mm', $base);
        $this->assertStringContainsString('font-size: 28px', $base);
        $this->assertStringContainsString('line-height: 28px', $base);
        $this->assertStringContainsString('font-size: 10px', $base);
        $this->assertStringContainsString('font-size: 8px', $base);
    }

    private function assertHeaderRule(string $html, string $before, string $after): void
    {
        $rule = 'border-top: 1px solid #007BFF; margin: 0; padding: 0; line-height: 0; font-size: 0; height: 0;"></div><div style="border-top: 1px solid #000000; margin: 0; padding: 0; line-height: 0; font-size: 0; height: 0;';
        $this->assertSame(1, substr_count($html, $rule));
        $beforeAt = strpos($html, $before);
        $ruleAt = strpos($html, $rule);
        $afterAt = strpos($html, $after);
        $this->assertNotFalse($beforeAt);
        $this->assertNotFalse($ruleAt);
        $this->assertNotFalse($afterAt);
        $this->assertLessThan($ruleAt, $beforeAt);
        $this->assertLessThan($afterAt, $ruleAt);
    }

    public function test_download_names_keep_a_number_and_do_not_use_draft_pdf(): void
    {
        $this->assertSame('Delivery Challan DC-2026-0001.pdf', PdfDownloadName::numbered('DC-2026-0001', 'challan', 4, 'issued'));
        $this->assertSame('Commercial Invoice CI-2026-0001.pdf', PdfDownloadName::numbered('CI-2026-0001', 'invoice', 4, 'issued'));
        $this->assertSame('Mushak 6.3 M63-2026-0001.pdf', PdfDownloadName::numbered('M63-2026-0001', 'mushak', 4, 'issued'));
        $this->assertSame('challan-draft-4.pdf', PdfDownloadName::numbered('', 'challan', 4, 'draft'));
        $this->assertSame('invoice-draft-4.pdf', PdfDownloadName::numbered('', 'invoice', 4, 'draft'));
        $this->assertSame('mushak-draft-4.pdf', PdfDownloadName::numbered('', 'mushak', 4, 'draft'));
        $this->assertSame('challan-draft-4.pdf', PdfDownloadName::numbered('Draft', 'challan', 4, 'draft'));
        $this->assertSame('Quotation QT-2026-0001-R2.pdf', PdfDownloadName::quotation('QT-2026-0001', 2, 9, 'draft'));
        $this->assertSame('quotation-draft-9-R2.pdf', PdfDownloadName::quotation('', 2, 9, 'draft'));
        $this->assertSame('VDS 3.pdf', PdfDownloadName::numbered('3', 'vds', 3, 'recorded'));
        $this->assertSame('AIT 3.pdf', PdfDownloadName::numbered('3', 'ait', 3, 'draft'));
        $this->assertSame('VDS-3.pdf', PdfDownloadName::numbered('VDS-3', 'vds', 3, 'recorded'));
        $this->assertSame('AIT-3.pdf', PdfDownloadName::numbered('AIT-3', 'ait', 3, 'recorded'));
        $this->assertStringNotContainsString('VDS VDS', PdfDownloadName::numbered('VDS-3', 'vds', 3, 'recorded'));
        $this->assertStringNotContainsString('AIT AIT', PdfDownloadName::numbered('AIT-3', 'ait', 3, 'recorded'));
        $this->assertSame('attachment; filename="Delivery Challan DC-2026-0001.pdf"', PdfDownloadName::disposition('Delivery Challan DC-2026-0001.pdf', false));
        $this->assertSame('inline; filename="Quotation QT-2026-0001-R1.pdf"', PdfDownloadName::disposition('Quotation QT-2026-0001-R1.pdf', true));
    }

    public function test_the_qr_png_is_encoded_without_gd(): void
    {
        $source = (string) file_get_contents(app_path('Verification/QrCodeImage.php'));
        $this->assertStringNotContainsString('PngWriter', $source);
        $this->assertStringNotContainsString('imagepng', $source);
        $this->assertStringNotContainsString('imagecreatetruecolor', $source);

        $uri = app(QrCodeImage::class)->pngDataUri('https://ahmad.com.bd/erp/verify/0123456789abcdef0123456789abcdef');
        $this->assertStringStartsWith('data:image/png;base64,', $uri);
        $png = base64_decode(substr($uri, strlen('data:image/png;base64,')), true);
        $this->assertIsString($png);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        $this->assertSame(8, ord($png[24]));
        $this->assertSame(0, ord($png[25]));

        $compressed = '';
        $offset = 8;
        while ($offset + 8 <= strlen($png)) {
            $unpacked = unpack('N', substr($png, $offset, 4));
            $this->assertIsArray($unpacked);
            $length = $unpacked[1];
            $type = substr($png, $offset + 4, 4);
            if ($type === 'IDAT') {
                $compressed .= substr($png, $offset + 8, $length);
            }
            if ($type === 'IEND') {
                break;
            }
            $offset += 12 + $length;
        }

        $raw = gzuncompress($compressed);
        $this->assertIsString($raw);
        $this->assertStringContainsString("\x00", $raw);
        $this->assertStringContainsString("\xff", $raw);
    }

    private function assertPdfMark(string $html, string $code): void
    {
        $this->assertStringContainsString($code, $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('This is a system-generated document. Verify it at', $html);
        $this->assertStringContainsString('/verify/'.$code, $html);
        $this->assertStringNotContainsString('SECRET-NOTE', $html);
        $png = base64_decode((string) preg_replace('/^.*data:image\/png;base64,([^"\']+).*$/s', '$1', $html), true);
        $this->assertIsString($png);
        $this->assertStringStartsWith("\x89PNG", $png);
    }

    private function codeFor(string $type, int $id): string
    {
        $code = DocumentVerification::query()
            ->where('document_type', $type)
            ->where('document_id', $id)
            ->value('code');
        $this->assertIsString($code);

        return $code;
    }

    private function party(): Party
    {
        $party = Party::query()->create([
            'legal_name' => 'Padma Engineering Ltd.',
            'party_kind' => 'company',
            'status' => 'active',
            'currency_code' => 'BDT',
        ]);
        $party->roles()->create(['role' => 'customer']);

        return $party;
    }
}
