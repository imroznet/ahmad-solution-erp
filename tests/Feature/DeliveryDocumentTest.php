<?php

namespace Tests\Feature;

use App\Documents\DocumentBalance;
use App\Documents\DocumentNumberAllocator;
use App\Documents\DocumentPdfRenderer;
use App\Documents\DocumentStatus;
use App\Models\AuditLog;
use App\Models\CommercialInvoice;
use App\Models\CommercialInvoiceLine;
use App\Models\CompanyProfile;
use App\Models\DeliveryChallan;
use App\Models\DeliveryChallanEvent;
use App\Models\DeliveryChallanLine;
use App\Models\FinancialYear;
use App\Models\Party;
use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\User;
use App\Quotations\QuotationStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

class DeliveryDocumentTest extends TestCase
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

    public function test_only_an_accepted_quotation_can_start_a_challan_or_invoice(): void
    {
        $sales = $this->userWithRole('sales-executive');
        $manager = $this->userWithRole('sales-manager');
        $customer = $this->party();
        $quotation = $this->createQuotation($sales, $customer);

        foreach ([
            QuotationStatus::DRAFT,
            QuotationStatus::SUBMITTED,
            QuotationStatus::APPROVED,
            QuotationStatus::SENT,
            QuotationStatus::REJECTED,
            QuotationStatus::EXPIRED,
            QuotationStatus::CANCELLED,
        ] as $status) {
            DB::table('quotations')->where('id', $quotation->id)->update(['status' => $status]);
            DB::table('quotation_revisions')->where('quotation_id', $quotation->id)->update(['status' => $status]);
            $quotation->refresh();

            $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation))
                ->assertSessionHasErrors('quotation_id');
            $this->actingAs($sales)->post('/invoices', $this->invoicePayload($quotation, 1))
                ->assertSessionHasErrors('quotation_id');
        }

        $this->assertSame(0, DeliveryChallan::query()->count());
        $accepted = $this->acceptedQuotation($sales, $manager, $customer);
        $this->actingAs($sales)->post('/challans', $this->challanPayload($accepted, '1'))->assertRedirect();
        $this->assertSame(QuotationStatus::ACCEPTED, $accepted->fresh()?->status);
        $this->assertSame($accepted->current_revision_id, DeliveryChallan::query()->firstOrFail()->quotation_revision_id);
    }

    public function test_a_challan_keeps_the_accepted_snapshot_and_over_delivery_is_warned_not_blocked(): void
    {
        [$sales, $manager, $customer] = $this->team();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, [
            'lines' => [[
                'description' => 'Network survey',
                'unit' => 'job',
                'quantity' => '10',
                'unit_price' => '1500.50',
            ]],
        ]);
        $revisionId = (int) $quotation->current_revision_id;
        $customer->update(['legal_name' => 'Renamed Customer Ltd.']);

        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '4', [
            'delivery_location' => 'Site office',
            'vehicle_or_carrier' => 'Covered van',
        ]))->assertRedirect();
        $first = DeliveryChallan::query()->firstOrFail();

        $this->assertNull($first->number);
        $this->assertSame(DocumentStatus::DRAFT, $first->status);
        $this->assertSame($revisionId, (int) $first->quotation_revision_id);
        $this->assertSame('Padma Engineering Ltd.', $first->party_legal_name);
        $this->assertSame('SECRET-NOTE', $first->internal_notes);
        $this->assertSame('4.0000', $first->lines()->firstOrFail()->decimalAttribute('quantity'));

        $this->actingAs($sales)->post(route('challans.issue', $first))->assertRedirect();
        $first->refresh();
        $year = now()->timezone('Asia/Dhaka')->format('Y');
        $this->assertSame('DC-'.$year.'-0001', $first->number);
        $this->assertNotNull($first->company_snapshot);
        $this->assertSame(0, $first->events()->where('event', DeliveryChallanEvent::DISPATCHED)->count());

        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '6'))->assertRedirect();
        $second = DeliveryChallan::query()->orderByDesc('id')->firstOrFail();
        $this->actingAs($sales)->post(route('challans.issue', $second))->assertRedirect();
        $this->assertSame('DC-'.$year.'-0002', $second->fresh()?->number);

        // The accepted quantity is now fully delivered, so the form warns
        // that nothing remains, but a further delivery still saves.
        $this->actingAs($sales)->get(route('challans.create', ['quotation' => $quotation->id]))->assertOk()
            ->assertSee('data-remaining="0"', false)
            ->assertSee('More than the remaining accepted quantity');
        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '0.0001'))->assertRedirect();
        $third = DeliveryChallan::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('0.0001', $third->lines()->firstOrFail()->decimalAttribute('quantity'));
        $this->actingAs($sales)->post(route('challans.issue', $third))->assertRedirect();
        $this->assertSame(DocumentStatus::ISSUED, $third->fresh()?->status);
        $this->assertSame('DC-'.$year.'-0003', $third->fresh()?->number);
        $this->actingAs($sales)->get(route('challans.show', $third))->assertOk()
            ->assertSee('delivers more than the accepted quantity');

        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '1.12345'))->assertSessionHasErrors('lines.0.quantity');
        $this->assertSame(3, DeliveryChallan::query()->where('status', DocumentStatus::ISSUED)->count());
        $this->assertSame(3, (int) DB::table('delivery_challan_number_sequences')->where('year', $year)->value('last_number'));

        $customer->refresh();
        $this->assertSame('Padma Engineering Ltd.', $first->fresh()?->party_legal_name);
        $this->assertSame('Renamed Customer Ltd.', $customer->legal_name);
    }

    public function test_a_second_draft_can_be_issued_above_the_accepted_quantity_with_a_warning(): void
    {
        [$sales, $manager, $customer] = $this->team();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);
        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '2'))->assertRedirect();
        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '2'))->assertRedirect();
        $challans = DeliveryChallan::query()->orderBy('id')->get();
        $this->assertCount(2, $challans);
        $this->assertNull($challans[0]->number);
        $this->assertNull($challans[1]->number);

        $this->actingAs($sales)->post(route('challans.issue', $challans[0]))->assertRedirect();
        $this->actingAs($sales)->from(route('challans.show', $challans[1]))
            ->post(route('challans.issue', $challans[1]))
            ->assertRedirect();

        $this->assertSame(DocumentStatus::ISSUED, $challans[1]->fresh()?->status);
        $year = now()->timezone('Asia/Dhaka')->format('Y');
        $this->assertSame('DC-'.$year.'-0002', $challans[1]->fresh()?->number);
        $this->assertSame(2, (int) DB::table('delivery_challan_number_sequences')->where('year', $year)->value('last_number'));
        $this->actingAs($sales)->get(route('challans.show', $challans[1]))->assertOk()
            ->assertSee('delivers more than the accepted quantity');
    }

    public function test_invoices_follow_issued_challan_lines_and_rounding_cannot_exceed_the_accepted_amount(): void
    {
        [$sales, $manager, $customer] = $this->team();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, [
            'lines' => [[
                'description' => 'Small part',
                'unit' => 'pc',
                'quantity' => '1',
                'unit_price' => '0.01',
            ]],
        ]);
        $line = $quotation->currentRevision?->lines()->firstOrFail();
        $this->assertInstanceOf(QuotationLine::class, $line);
        $this->assertSame('0.01', $line->decimalAttribute('line_total'));

        $firstChallan = $this->issueChallan($sales, $quotation, '0.5');
        $secondChallan = $this->issueChallan($sales, $quotation, '0.5');
        $this->actingAs($sales)->post('/invoices', $this->invoiceFromChallan($quotation, $firstChallan, '0.5'))->assertRedirect();
        $this->actingAs($sales)->post('/invoices', $this->invoiceFromChallan($quotation, $secondChallan, '0.5'))->assertRedirect();
        $invoices = CommercialInvoice::query()->orderBy('id')->get();
        $this->assertSame('0.01', $invoices[0]->lines()->firstOrFail()->decimalAttribute('line_total'));
        $this->assertSame('0.01', $invoices[1]->lines()->firstOrFail()->decimalAttribute('line_total'));

        $this->actingAs($sales)->post(route('invoices.issue', $invoices[0]))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($sales)->post(route('invoices.issue', $invoices[1]))->assertRedirect()->assertSessionHasNoErrors();
        $invoices[0]->refresh();
        $invoices[1]->refresh();
        $year = now()->timezone('Asia/Dhaka')->format('Y');
        $this->assertSame('CI-'.$year.'-0001', $invoices[0]->number);
        $this->assertSame('CI-'.$year.'-0002', $invoices[1]->number);
        $this->assertSame('0.01', $invoices[0]->lines()->firstOrFail()->decimalAttribute('line_total'));
        $this->assertSame('0.00', $invoices[1]->lines()->firstOrFail()->decimalAttribute('line_total'));
        $this->assertSame('0.01', $invoices[0]->decimalAttribute('total'));
        $this->assertSame('0.00', $invoices[1]->decimalAttribute('total'));
        $this->assertSame((int) $firstChallan->lines()->firstOrFail()->id, (int) $invoices[0]->lines()->firstOrFail()->delivery_challan_line_id);
        $this->assertSame((int) $line->getKey(), (int) $invoices[0]->lines()->firstOrFail()->quotation_line_id);
        $this->assertSame($quotation->current_revision_id, $invoices[0]->quotation_revision_id);

        $this->actingAs($sales)->post('/invoices', $this->invoiceFromChallan($quotation, $firstChallan, '0.0001'))
            ->assertSessionHasErrors('lines.0.quantity');
    }

    public function test_a_challan_used_by_an_open_invoice_cannot_be_voided_and_voids_stay_on_record(): void
    {
        [$sales, $manager, $customer] = $this->team();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);
        $challan = $this->issueChallan($sales, $quotation, '2');
        $this->actingAs($sales)->post('/invoices', $this->invoiceFromChallan($quotation, $challan, '1'))->assertRedirect();
        $invoice = CommercialInvoice::query()->firstOrFail();

        $this->actingAs($sales)->post(route('challans.void', $challan), ['void_reason' => 'Wrong van'])->assertForbidden();
        $this->actingAs($manager)->from(route('challans.show', $challan))
            ->post(route('challans.void', $challan), ['void_reason' => 'Wrong van'])
            ->assertSessionHasErrors('challan');
        $this->assertSame(DocumentStatus::ISSUED, $challan->fresh()?->status);

        $this->actingAs($sales)->post(route('invoices.void', $invoice), ['void_reason' => 'Wrong amount'])->assertForbidden();
        $this->actingAs($manager)->post(route('invoices.void', $invoice), ['void_reason' => 'Wrong amount'])->assertRedirect();
        $this->assertSame(DocumentStatus::VOIDED, $invoice->fresh()?->status);
        $this->assertSame(DocumentStatus::ISSUED, $challan->fresh()?->status);
        $this->assertNull($invoice->fresh()?->number);

        $this->actingAs($manager)->post(route('challans.void', $challan), ['void_reason' => 'Customer returned it'])->assertRedirect();
        $this->assertSame(DocumentStatus::VOIDED, $challan->fresh()?->status);
        $this->assertSame('DC-'.now()->timezone('Asia/Dhaka')->format('Y').'-0001', $challan->fresh()?->number);
        $this->assertSame(1, CommercialInvoice::query()->count());
        $this->assertSame(1, DeliveryChallan::query()->count());
        $this->assertFalse($challan->fresh()?->delete());
        $this->assertFalse($invoice->fresh()?->delete());

        $replacement = $this->issueChallan($sales, $quotation, '2');
        $this->assertSame(DocumentStatus::ISSUED, $replacement->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'delivery_challan_voided']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'commercial_invoice_voided']);
    }

    public function test_issued_documents_are_immutable_and_a_pdf_does_not_record_dispatch(): void
    {
        [$sales, $manager, $customer] = $this->team();
        CompanyProfile::query()->create([
            'legal_name' => 'Issued Letterhead Ltd.',
            'financial_year_starts_on' => '2025-07-01',
            'financial_year_ends_on' => '2026-06-30',
            'currency_code' => 'BDT',
        ]);
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);
        $challan = $this->issueChallan($sales, $quotation, '1');
        CompanyProfile::query()->update(['legal_name' => 'Later Letterhead Ltd.']);

        $html = view('challans.pdf', app(DocumentPdfRenderer::class)->challanData($challan->fresh() ?? $challan))->render();
        $this->assertStringContainsString('Issued Letterhead Ltd.', $html);
        $this->assertStringNotContainsString('Later Letterhead Ltd.', $html);
        $this->assertStringNotContainsString('SECRET-NOTE', $html);
        $this->assertStringContainsString('Dispatched: not recorded', $html);
        $this->assertStringContainsString('Acknowledged: not recorded', $html);
        $this->assertStringContainsString('does not record dispatch or receipt', $html);
        $this->assertStringNotContainsString('1500.50', $html);

        $pdf = $this->actingAs($sales)->get(route('challans.pdf', $challan));
        $pdf->assertOk();
        $pdf->assertHeader('Content-Type', 'application/pdf');
        $this->assertMatchesRegularExpression('/private/', (string) $pdf->headers->get('Cache-Control'));
        $this->assertMatchesRegularExpression('/no-store/', (string) $pdf->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $challan->refresh();
        $this->assertNull($challan->dispatched_at);
        $this->assertDatabaseHas('audit_logs', ['event' => 'delivery_challan_pdf_downloaded']);
        $this->actingAsGuest()->get(route('challans.pdf', $challan))->assertRedirect(route('login'));

        $this->actingAs($sales)->post(route('challans.acknowledge', $challan), [
            'acknowledgment_name' => 'Nadia Rahman',
        ])->assertRedirect();
        $this->assertNotNull($challan->fresh()?->acknowledged_at);
        $this->assertNull($challan->fresh()?->dispatched_at);
        $this->actingAs($sales)->post(route('challans.dispatch', $challan), [])->assertRedirect();
        $this->actingAs($sales)->post(route('challans.dispatch', $challan), [])->assertSessionHasErrors('challan');

        $challan->refresh();
        $line = $challan->lines()->firstOrFail();
        try {
            $line->description = 'Changed';
            $line->save();
            $this->fail('An issued challan line was changed.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('cannot be changed', $exception->getMessage());
        }

        $this->assertFalse($line->delete());
        $this->assertFalse($challan->delete());
        $event = $challan->events()->firstOrFail();
        try {
            $event->remarks = 'Changed';
            $event->save();
            $this->fail('An event was changed.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $this->actingAs($sales)->get(route('challans.edit', $challan))->assertForbidden();
        $this->actingAs($sales)->put(route('challans.update', $challan), $this->challanPayload($quotation, '1'))->assertForbidden();
    }

    public function test_draft_edits_keep_every_previous_line(): void
    {
        [$sales, $manager, $customer] = $this->team();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);
        $line = $quotation->currentRevision?->lines()->firstOrFail();
        $this->assertInstanceOf(QuotationLine::class, $line);
        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '2'))->assertRedirect();
        $challan = DeliveryChallan::query()->firstOrFail();
        $this->actingAs($sales)->put(route('challans.update', $challan), $this->challanPayload($quotation, '1'))->assertRedirect();
        $this->actingAs($sales)->put(route('challans.update', $challan), $this->challanPayload($quotation, '1.5'))->assertRedirect();

        $history = DeliveryChallanLine::withoutGlobalScope('current')
            ->where('delivery_challan_id', $challan->getKey())
            ->orderBy('id')
            ->get();
        $this->assertCount(3, $history);
        $this->assertSame(['2.0000', '1.0000', '1.5000'], $history->map(fn (DeliveryChallanLine $row): string => $row->decimalAttribute('quantity'))->all());
        $this->assertNotNull($history[0]->getAttribute('superseded_at'));
        $this->assertNotNull($history[1]->getAttribute('superseded_at'));
        $this->assertNull($history[2]->getAttribute('superseded_at'));
        $this->assertSame((int) $sales->getKey(), (int) $history[0]->getAttribute('superseded_by'));
        $this->assertSame((int) $sales->getKey(), (int) $history[1]->getAttribute('superseded_by'));
        $originalStamp = (string) $history[0]->getRawOriginal('superseded_at');
        $this->assertFalse($history[0]->delete());
        $this->assertFalse($history[2]->delete());

        try {
            $history[0]->setAttribute('quantity', '9.0000');
            $history[0]->save();
            $this->fail('A superseded challan line was changed.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('superseded', $exception->getMessage());
        }

        $history[0]->refresh();
        $this->assertSame('2.0000', $history[0]->decimalAttribute('quantity'));
        $this->assertSame($originalStamp, (string) $history[0]->getRawOriginal('superseded_at'));
        $challan->refresh();
        $this->assertCount(1, $challan->lines);
        $this->assertSame('1.5000', $challan->lines->first()?->decimalAttribute('quantity'));
        $rendered = app(DocumentPdfRenderer::class)->challanData($challan);
        $this->assertCount(1, $rendered['challan']->lines);

        $audits = AuditLog::query()->where('event', 'delivery_challan_updated')->orderBy('id')->get();
        $this->assertCount(2, $audits);
        $firstOld = $audits[0]->getAttribute('old_values');
        $secondNew = $audits[1]->getAttribute('new_values');
        $secondOld = $audits[1]->getAttribute('old_values');
        $this->assertIsArray($firstOld);
        $this->assertIsArray($secondNew);
        $this->assertIsArray($secondOld);
        $this->assertSame('2.0000', $firstOld['lines'][0]['quantity']);
        $this->assertSame((int) $history[0]->getKey(), $firstOld['lines'][0]['id']);
        $this->assertSame([(int) $history[1]->getKey()], $secondNew['superseded_line_ids']);
        $this->assertSame('1.0000', $secondOld['lines'][0]['quantity']);
        $this->assertSame('1.5000', $secondNew['lines'][0]['quantity']);
        $encoded = json_encode($secondOld).json_encode($secondNew);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('SECRET-NOTE', $encoded);

        $this->actingAs($sales)->post(route('challans.issue', $challan))->assertRedirect();
        $this->assertSame('1.5000', app(DocumentBalance::class)->deliveredQuantity((int) $line->getKey(), null));
        $this->assertCount(3, DeliveryChallanLine::withoutGlobalScope('current')->where('delivery_challan_id', $challan->getKey())->get());
        $challan->refresh();
        $this->assertCount(1, $challan->lines);

        $this->actingAs($sales)->post('/invoices', $this->invoiceFromChallan($quotation, $challan, '1.5'))->assertRedirect();
        $invoice = CommercialInvoice::query()->firstOrFail();
        $this->actingAs($sales)->put(route('invoices.update', $invoice), $this->invoiceFromChallan($quotation, $challan, '1'))->assertRedirect();
        $this->actingAs($sales)->put(route('invoices.update', $invoice), $this->invoiceFromChallan($quotation, $challan, '0.5'))->assertRedirect();
        $invoiceLines = CommercialInvoiceLine::withoutGlobalScope('current')
            ->where('commercial_invoice_id', $invoice->getKey())
            ->orderBy('id')
            ->get();
        $this->assertCount(3, $invoiceLines);
        $this->assertSame(
            ['1.5000', '1.0000', '0.5000'],
            $invoiceLines->map(fn (CommercialInvoiceLine $row): string => $row->decimalAttribute('quantity'))->all(),
        );
        $invoice->refresh();
        $this->assertCount(1, $invoice->lines);
        $this->assertSame('0.5000', $invoice->lines->first()?->decimalAttribute('quantity'));
        $this->assertFalse($invoiceLines[0]->delete());
        $invoiceLines[0]->refresh();
        $this->assertSame('1.5000', $invoiceLines[0]->decimalAttribute('quantity'));

        $invoiceAudit = AuditLog::query()->where('event', 'commercial_invoice_updated')->orderByDesc('id')->firstOrFail();
        $invoiceNew = $invoiceAudit->getAttribute('new_values');
        $invoiceOld = $invoiceAudit->getAttribute('old_values');
        $this->assertIsArray($invoiceNew);
        $this->assertIsArray($invoiceOld);
        $this->assertSame('0.5000', $invoiceNew['lines'][0]['quantity']);
        $this->assertSame('1.0000', $invoiceOld['lines'][0]['quantity']);
        $this->assertSame((int) $invoiceLines[1]->getKey(), $invoiceOld['lines'][0]['id']);
        $invoiceEncoded = json_encode($invoiceOld).json_encode($invoiceNew);
        $this->assertIsString($invoiceEncoded);
        $this->assertStringNotContainsString('SECRET-NOTE', $invoiceEncoded);
    }

    public function test_a_rolled_back_number_is_not_consumed_and_drafts_do_not_take_one(): void
    {
        $year = now()->timezone('Asia/Dhaka')->format('Y');
        DB::beginTransaction();
        $first = app(DocumentNumberAllocator::class)->allocate(DocumentNumberAllocator::CHALLAN);
        DB::rollBack();
        $second = app(DocumentNumberAllocator::class)->allocate(DocumentNumberAllocator::INVOICE);

        $this->assertSame('DC-'.$year.'-0001', $first);
        $this->assertSame('CI-'.$year.'-0001', $second);
        $this->assertSame(0, (int) DB::table('delivery_challan_number_sequences')->where('year', $year)->value('last_number'));
        $this->assertSame(1, (int) DB::table('commercial_invoice_number_sequences')->where('year', $year)->value('last_number'));
    }

    public function test_an_invoice_cannot_use_another_quotations_challan(): void
    {
        [$sales, $manager, $customer] = $this->team();
        $first = $this->acceptedQuotation($sales, $manager, $customer);
        $second = $this->acceptedQuotation($sales, $manager, $customer, [
            'lines' => [[
                'description' => 'Other work',
                'unit' => 'job',
                'quantity' => '1',
                'unit_price' => '20.00',
            ]],
        ]);
        $challan = $this->issueChallan($sales, $first, '1');

        $this->actingAs($sales)->post('/invoices', $this->invoiceFromChallan($second, $challan, '1'))
            ->assertSessionHasErrors('lines.0.delivery_challan_line_id');
        $this->assertSame(0, CommercialInvoiceLine::query()->count());
    }

    public function test_a_challan_pdf_numbers_its_lines_in_order(): void
    {
        [$sales, $manager, $customer] = $this->team();
        $quotation = $this->acceptedQuotation($sales, $manager, $customer, [
            'lines' => [
                ['description' => 'Cable pull', 'unit' => 'metre', 'quantity' => '10', 'unit_price' => '20.00'],
                ['description' => 'Switch', 'unit' => 'pcs', 'quantity' => '4', 'unit_price' => '15.00'],
                ['description' => 'Labour', 'unit' => 'job', 'quantity' => '1', 'unit_price' => '100.00'],
            ],
        ]);
        $quotation->load('currentRevision.lines');
        $source = $quotation->currentRevision?->lines;
        $this->assertNotNull($source);
        $this->assertCount(3, $source);

        $this->actingAs($sales)->post('/challans', [
            'quotation_id' => $quotation->id,
            'challan_date' => '2026-11-04',
            'lines' => $source->map(fn (QuotationLine $line): array => [
                'quotation_line_id' => $line->id,
                'quantity' => '1',
            ])->all(),
        ])->assertRedirect();

        $draft = DeliveryChallan::query()->orderByDesc('id')->firstOrFail();
        $draftHtml = view('challans.pdf', app(DocumentPdfRenderer::class)->challanData($draft))->render();
        $this->assertChallanSerial($draftHtml);

        $this->actingAs($sales)->post(route('challans.issue', $draft))->assertRedirect();
        $issuedHtml = view('challans.pdf', app(DocumentPdfRenderer::class)->challanData($draft->fresh() ?? $draft))->render();
        $this->assertChallanSerial($issuedHtml);
    }

    /**
     * @return array{0: User, 1: User, 2: Party}
     */
    public function test_an_issued_document_keeps_the_logo_from_issue_and_a_draft_uses_the_live_file(): void
    {
        Storage::fake('local');
        [$sales, $manager, $customer] = $this->team();
        $first = $this->png(20, 80, 40);
        $second = $this->png(200, 40, 40);
        $third = $this->png(20, 20, 180);
        Storage::disk('local')->put('company-logo/first.png', $first);
        CompanyProfile::query()->create([
            'legal_name' => 'Logo Letterhead Ltd.',
            'phone' => '01710000000',
            'email' => 'office@logo.example',
            'financial_year_starts_on' => '2025-07-01',
            'financial_year_ends_on' => '2026-06-30',
            'currency_code' => 'BDT',
            'logo_path' => 'company-logo/first.png',
        ]);
        $quotation = $this->acceptedQuotation($sales, $manager, $customer);
        $challan = $this->issueChallan($sales, $quotation, '1');
        $snapshot = $challan->company_snapshot;
        $this->assertIsArray($snapshot);
        $this->assertIsArray($snapshot['logo']);
        $this->assertNotSame('company-logo/first.png', $snapshot['logo']['path']);
        $this->assertSame($first, Storage::disk('local')->get($snapshot['logo']['path']));

        Storage::disk('local')->put('company-logo/first.png', $second);
        $issued = view('challans.pdf', app(DocumentPdfRenderer::class)->challanData($challan->fresh() ?? $challan))->render();
        $this->assertStringContainsString(base64_encode($first), $issued);
        $this->assertStringNotContainsString(base64_encode($second), $issued);
        $this->assertStringContainsString('Logo Letterhead Ltd.', $issued);
        $this->assertStringContainsString('margin: 10mm', $issued);
        $this->assertStringContainsString('letterhead-meta', $issued);
        $this->assertStringContainsString('height: 28px; width: auto', $issued);
        $this->assertStringContainsString('font-size: 28px', $issued);
        $this->assertStringContainsString('line-height: 28px', $issued);
        $this->assertLessThan(strpos($issued, '<p class="letterhead-meta">'), (int) strpos($issued, 'height: 28px; width: auto'));

        $this->actingAs($sales)->post('/challans', $this->challanPayload($quotation, '1'))->assertRedirect();
        $draft = DeliveryChallan::query()->orderByDesc('id')->firstOrFail();
        $draftHtml = view('challans.pdf', app(DocumentPdfRenderer::class)->challanData($draft))->render();
        $this->assertStringContainsString(base64_encode($second), $draftHtml);
        $this->assertStringNotContainsString(base64_encode($first), $draftHtml);

        $this->actingAs($sales)->post('/invoices', $this->invoiceFromChallan($quotation, $challan, '1'))->assertRedirect();
        $invoice = CommercialInvoice::query()->firstOrFail();
        $this->actingAs($sales)->post(route('invoices.issue', $invoice))->assertRedirect();
        $invoice->refresh();
        $invoiceSnapshot = $invoice->company_snapshot;
        $this->assertIsArray($invoiceSnapshot);
        $this->assertSame($second, Storage::disk('local')->get($invoiceSnapshot['logo']['path']));
        Storage::disk('local')->put('company-logo/first.png', $third);
        $invoiceHtml = view('invoices.pdf', app(DocumentPdfRenderer::class)->invoiceData($invoice))->render();
        $this->assertStringContainsString(base64_encode($second), $invoiceHtml);
        $this->assertStringNotContainsString(base64_encode($third), $invoiceHtml);

        $withoutLogo = $challan->fresh() ?? $challan;
        $stored = $withoutLogo->company_snapshot;
        $this->assertIsArray($stored);
        unset($stored['logo']);
        $withoutLogo->company_snapshot = $stored;
        $legacy = view('challans.pdf', app(DocumentPdfRenderer::class)->challanData($withoutLogo))->render();
        $this->assertStringContainsString('<p class="letterhead-name">Logo Letterhead Ltd.</p>', $legacy);
        $this->assertStringNotContainsString('height: 28px; width: auto', $legacy);
        $this->assertSame(1, substr_count($legacy, '<img'));
    }

    private function assertChallanSerial(string $html): void
    {
        $this->assertMatchesRegularExpression(
            '/<th[^>]*>#<\/th>\s*<th[^>]*>Description<\/th>\s*<th[^>]*>Unit<\/th>\s*<th[^>]*>Quantity<\/th>/',
            $html,
        );
        $this->assertMatchesRegularExpression('/<td>1<\/td>\s*<td[^>]*>Cable pull<\/td>\s*<td[^>]*>metre<\/td>/', $html);
        $this->assertMatchesRegularExpression('/<td>2<\/td>\s*<td[^>]*>Switch<\/td>\s*<td[^>]*>pcs<\/td>/', $html);
        $this->assertMatchesRegularExpression('/<td>3<\/td>\s*<td[^>]*>Labour<\/td>\s*<td[^>]*>job<\/td>/', $html);
        $this->assertLessThan((int) strpos($html, '<td>2</td>'), (int) strpos($html, '<td>1</td>'));
        $this->assertLessThan((int) strpos($html, '<td>3</td>'), (int) strpos($html, '<td>2</td>'));
    }

    private function png(int $red, int $green, int $blue): string
    {
        $image = imagecreatetruecolor(2, 2);
        $this->assertNotFalse($image);
        $color = imagecolorallocate($image, $red, $green, $blue);
        $this->assertNotFalse($color);
        imagefill($image, 0, 0, $color);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        $this->assertIsString($bytes);

        return $bytes;
    }

    private function team(): array
    {
        return [
            $this->userWithRole('sales-executive'),
            $this->userWithRole('sales-manager'),
            $this->party(),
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
     * @return array<string, mixed>
     */
    private function invoicePayload(Quotation $quotation, int $challanLineId): array
    {
        return [
            'quotation_id' => $quotation->id,
            'invoice_date' => '2026-11-04',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => [[
                'delivery_challan_line_id' => $challanLineId,
                'quantity' => '1',
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceFromChallan(Quotation $quotation, DeliveryChallan $challan, string $quantity): array
    {
        return [
            'quotation_id' => $quotation->id,
            'invoice_date' => '2026-11-04',
            'internal_notes' => 'SECRET-NOTE',
            'lines' => [[
                'delivery_challan_line_id' => $challan->lines()->firstOrFail()->id,
                'quantity' => $quantity,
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
