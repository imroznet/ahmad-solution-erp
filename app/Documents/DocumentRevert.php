<?php

namespace App\Documents;

use App\Accounting\DocumentPosting;
use App\Accounting\ReceiptStatus;
use App\Models\AitRecord;
use App\Models\CommercialInvoice;
use App\Models\CommercialInvoiceEvent;
use App\Models\CommercialInvoiceLine;
use App\Models\DeliveryChallan;
use App\Models\DeliveryChallanEvent;
use App\Models\MushakInvoice;
use App\Models\Quotation;
use App\Models\QuotationApproval;
use App\Models\QuotationRevision;
use App\Models\ReceiptAllocation;
use App\Models\User;
use App\Models\VdsRecord;
use App\Quotations\QuotationLock;
use App\Quotations\QuotationRuleException;
use App\Quotations\QuotationStatus;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Super-administrator-only "bring them back" actions.
 *
 * A reverted challan or invoice goes back to draft and keeps its number so it
 * can be edited and re-issued. A reverted quotation goes back to draft with
 * its acceptance removed. A draft document can then be deleted outright.
 *
 * Physical deletes use the query builder only: the Eloquent deleting guards
 * stay in place, so delete() keeps returning false on the models.
 */
final class DocumentRevert
{
    public function __construct(
        private readonly DocumentLock $locks,
        private readonly DocumentTransaction $transactions,
        private readonly DocumentPosting $posting,
        private readonly AuditLogger $audit,
        private readonly QuotationLock $quotationLock,
    ) {}

    public function revertChallan(DeliveryChallan $challan, User $actor, string $reason): void
    {
        $this->transactions->run(function () use ($challan, $actor, $reason): void {
            $this->assertSuperAdmin($actor, 'challan');
            $revertReason = $this->reason($reason);
            $this->locks->header((int) $challan->quotation_id);
            $challan = $this->locks->challan((int) $challan->getKey());

            if ($challan->stringAttribute('status') !== DocumentStatus::ISSUED) {
                throw new DocumentRuleException('challan', 'Only an issued delivery challan can be reverted to draft.');
            }

            $challan->load('lines');
            $lineIds = [];

            foreach ($challan->lines as $line) {
                $lineIds[] = (int) $line->getKey();
            }

            $invoiceIds = $lineIds === [] ? [] : CommercialInvoiceLine::query()
                ->whereIn('delivery_challan_line_id', $lineIds)
                ->orderBy('commercial_invoice_id')
                ->pluck('commercial_invoice_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            $invoices = $this->locks->invoicesInOrder($invoiceIds);

            foreach ($invoices as $invoice) {
                if ($invoice->stringAttribute('status') !== DocumentStatus::VOIDED) {
                    throw new DocumentRuleException('challan', 'Revert or void the commercial invoices that use this challan before reverting the challan.');
                }
            }

            if ($lineIds !== []) {
                $mushak = DB::table('mushak_invoice_lines as lines')
                    ->join('mushak_invoices as mushaks', 'mushaks.id', '=', 'lines.mushak_invoice_id')
                    ->whereIn('lines.delivery_challan_line_id', $lineIds)
                    ->whereIn('mushaks.status', ['draft', 'issued'])
                    ->orderBy('mushaks.id')
                    ->select('mushaks.number')
                    ->first();

                if ($mushak !== null) {
                    throw new DocumentRuleException(
                        'challan',
                        'Revert the Mushak 6.3 ('.($mushak->number ?? 'Draft').') that uses this challan before reverting the challan.',
                    );
                }
            }

            $challan->fill(['status' => DocumentStatus::DRAFT])->save();
            $this->challanEvent($challan, DeliveryChallanEvent::REVERTED, $actor, $revertReason);
            $this->audit->record('delivery_challan_reverted', $challan, newValues: [
                ...$this->challanPayload($challan),
                'revert_reason' => $revertReason,
            ], actor: $actor);
        }, 'delivery_challans');
    }

    public function revertInvoice(CommercialInvoice $invoice, User $actor, string $reason): void
    {
        $this->transactions->run(function () use ($invoice, $actor, $reason): void {
            $this->assertSuperAdmin($actor, 'invoice');
            $revertReason = $this->reason($reason);
            // Lock order: linked Mushak rows first, then the quotation header,
            // then the invoice, matching InvoiceWorkflow::void().
            $mushaks = MushakInvoice::query()
                ->where('commercial_invoice_id', (int) $invoice->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $this->locks->header((int) $invoice->quotation_id);
            $invoice = $this->locks->invoice((int) $invoice->getKey());

            if ($invoice->stringAttribute('status') !== DocumentStatus::ISSUED) {
                throw new DocumentRuleException('invoice', 'Only an issued commercial invoice can be reverted to draft.');
            }

            foreach ($mushaks as $mushak) {
                if ($mushak->stringAttribute('status') === 'issued') {
                    throw new DocumentRuleException(
                        'commercial_invoice_id',
                        'Revert the issued Mushak 6.3 ('.$mushak->displayNumber().') before reverting this commercial invoice.',
                    );
                }
            }

            $allocated = ReceiptAllocation::query()
                ->where('commercial_invoice_id', (int) $invoice->getKey())
                ->whereHas('receipt', fn ($query) => $query->where('status', ReceiptStatus::Recorded->value))
                ->exists();

            if ($allocated) {
                throw new DocumentRuleException(
                    'commercial_invoice_id',
                    'A customer receipt is allocated to this invoice. Void that receipt before reverting the invoice.',
                );
            }

            $invoice->fill(['status' => DocumentStatus::DRAFT])->save();
            $invoice->events()->create([
                'event' => CommercialInvoiceEvent::REVERTED,
                'actor_id' => $actor->getKey(),
                'remarks' => $revertReason,
                'created_at' => now(),
            ]);
            $this->audit->record('commercial_invoice_reverted', $invoice, newValues: [
                ...$this->invoicePayload($invoice),
                'revert_reason' => $revertReason,
            ], actor: $actor);
            $this->posting->reverseInvoice($invoice, $actor);
        }, 'commercial_invoices');
    }

    public function revertQuotation(Quotation $quotation, User $actor, string $reason): void
    {
        DB::transaction(function () use ($quotation, $actor, $reason): void {
            if (! $actor->isSuperAdministrator()) {
                throw new QuotationRuleException('quotation', 'Only a super administrator can revert a quotation.');
            }

            $revertReason = $this->quotationReason($reason);
            [$quotation, $revision] = $this->quotationLock->current((int) $quotation->getKey());

            if ($quotation->stringAttribute('status') !== QuotationStatus::ACCEPTED
                || $revision->stringAttribute('status') !== QuotationStatus::ACCEPTED) {
                throw new QuotationRuleException('quotation', 'Only an accepted quotation can be reverted to draft.');
            }

            $revisionId = (int) $revision->getKey();

            $challan = DeliveryChallan::query()
                ->where('quotation_revision_id', $revisionId)
                ->whereIn('status', [DocumentStatus::DRAFT, DocumentStatus::ISSUED])
                ->orderBy('id')
                ->first();

            if ($challan instanceof DeliveryChallan) {
                throw new QuotationRuleException('quotation', 'Revert or delete the delivery challan ('.$challan->displayNumber().') for this quotation before reverting it.');
            }

            $invoice = CommercialInvoice::query()
                ->where('quotation_revision_id', $revisionId)
                ->whereIn('status', [DocumentStatus::DRAFT, DocumentStatus::ISSUED])
                ->orderBy('id')
                ->first();

            if ($invoice instanceof CommercialInvoice) {
                throw new QuotationRuleException('quotation', 'Revert or delete the commercial invoice ('.$invoice->displayNumber().') for this quotation before reverting it.');
            }

            $mushak = MushakInvoice::query()
                ->where('quotation_id', (int) $quotation->getKey())
                ->whereIn('status', ['draft', 'issued'])
                ->orderBy('id')
                ->first();

            if ($mushak instanceof MushakInvoice) {
                throw new QuotationRuleException('quotation', 'Revert the Mushak 6.3 ('.$mushak->displayNumber().') for this quotation before reverting it.');
            }

            $response = DB::table('quotation_responses')
                ->where('quotation_revision_id', $revisionId)
                ->first();
            $oldResponse = $response === null ? null : (array) $response;

            DB::table('quotation_responses')
                ->where('quotation_revision_id', $revisionId)
                ->where('decision', 'accepted')
                ->delete();

            // A direct status write, not QuotationWorkflow::move(): accepted is
            // terminal and must not gain an accepted -> draft transition.
            $revision->status = QuotationStatus::DRAFT;
            $revision->save();
            $quotation->status = QuotationStatus::DRAFT;
            $quotation->save();

            QuotationApproval::query()->create([
                'quotation_revision_id' => $revisionId,
                'action' => 'reverted',
                'user_id' => $actor->getKey(),
                'remarks' => $revertReason,
                'created_at' => now(),
            ]);
            $this->audit->record('quotation_acceptance_reverted', $quotation, oldValues: [
                'response' => $oldResponse,
            ], newValues: [
                ...$this->quotationPayload($quotation, $revision),
                'revert_reason' => $revertReason,
            ], actor: $actor);
        });
    }

    public function deleteChallan(DeliveryChallan $challan, User $actor): void
    {
        $this->transactions->run(function () use ($challan, $actor): void {
            $this->assertSuperAdmin($actor, 'challan');
            $this->locks->header((int) $challan->quotation_id);
            $challan = $this->locks->challan((int) $challan->getKey());

            if ($challan->stringAttribute('status') !== DocumentStatus::DRAFT) {
                throw new DocumentRuleException('challan', 'Only a draft delivery challan can be deleted.');
            }

            $challanId = (int) $challan->getKey();

            /** @var list<int> $lineIds */
            $lineIds = DB::table('delivery_challan_lines')
                ->where('delivery_challan_id', $challanId)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            if ($lineIds !== []) {
                if (DB::table('commercial_invoice_lines')->whereIn('delivery_challan_line_id', $lineIds)->exists()) {
                    throw new DocumentRuleException('challan', 'A commercial invoice uses a line on this challan. Delete that invoice first.');
                }

                if (DB::table('mushak_invoice_lines')->whereIn('delivery_challan_line_id', $lineIds)->exists()) {
                    throw new DocumentRuleException('challan', 'A Mushak 6.3 uses a line on this challan. Revert that Mushak 6.3 first.');
                }
            }

            $payload = [
                ...$this->challanPayload($challan),
                'line_count' => count($lineIds),
            ];

            DB::table('delivery_challan_lines')->where('delivery_challan_id', $challanId)->delete();
            DB::table('delivery_challan_events')->where('delivery_challan_id', $challanId)->delete();
            DB::table('document_verifications')->where('document_type', 'delivery_challan')->where('document_id', $challanId)->delete();
            DB::table('delivery_challans')->where('id', $challanId)->delete();
            $this->audit->record('delivery_challan_deleted', $challan, oldValues: $payload, actor: $actor);
        }, 'delivery_challans');
    }

    public function deleteInvoice(CommercialInvoice $invoice, User $actor): void
    {
        $this->transactions->run(function () use ($invoice, $actor): void {
            $this->assertSuperAdmin($actor, 'invoice');
            // Lock order matches InvoiceWorkflow::void().
            $mushaks = MushakInvoice::query()
                ->where('commercial_invoice_id', (int) $invoice->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $this->locks->header((int) $invoice->quotation_id);
            $invoice = $this->locks->invoice((int) $invoice->getKey());

            if ($invoice->stringAttribute('status') !== DocumentStatus::DRAFT) {
                throw new DocumentRuleException('invoice', 'Only a draft commercial invoice can be deleted.');
            }

            $invoiceId = (int) $invoice->getKey();
            $draftMushaks = [];

            foreach ($mushaks as $mushak) {
                if ($mushak->stringAttribute('status') !== 'draft') {
                    throw new DocumentRuleException(
                        'commercial_invoice_id',
                        'A Mushak 6.3 ('.$mushak->displayNumber().') still references this commercial invoice. Revert it first.',
                    );
                }

                $draftMushaks[] = $mushak;
            }

            if (ReceiptAllocation::query()->where('commercial_invoice_id', $invoiceId)->exists()) {
                throw new DocumentRuleException('commercial_invoice_id', 'A customer receipt is allocated to this invoice. Void that receipt before deleting the invoice.');
            }

            if (VdsRecord::query()->where('commercial_invoice_id', $invoiceId)->exists()
                || AitRecord::query()->where('commercial_invoice_id', $invoiceId)->exists()) {
                throw new DocumentRuleException('commercial_invoice_id', 'A VDS or AIT record references this invoice. Void that record before deleting the invoice.');
            }

            // A draft Mushak is deleted with the invoice, mirroring the manual
            // cascade, but only when nothing of its own references it.
            foreach ($draftMushaks as $mushak) {
                $mushakId = (int) $mushak->getKey();

                if (VdsRecord::query()->where('mushak_invoice_id', $mushakId)->exists()
                    || AitRecord::query()->where('mushak_invoice_id', $mushakId)->exists()) {
                    throw new DocumentRuleException('commercial_invoice_id', 'A VDS or AIT record references the draft Mushak 6.3 for this invoice. Void that record first.');
                }
            }

            $payload = [
                ...$this->invoicePayload($invoice),
                'deleted_draft_mushaks' => array_map(
                    fn (MushakInvoice $mushak): string => $mushak->displayNumber(),
                    $draftMushaks,
                ),
            ];

            foreach ($draftMushaks as $mushak) {
                $mushakId = (int) $mushak->getKey();
                DB::table('mushak_invoice_lines')->where('mushak_invoice_id', $mushakId)->delete();
                DB::table('mushak_invoice_events')->where('mushak_invoice_id', $mushakId)->delete();
                DB::table('document_verifications')->where('document_type', 'mushak_invoice')->where('document_id', $mushakId)->delete();
                DB::table('mushak_invoices')->where('id', $mushakId)->delete();
            }

            DB::table('commercial_invoice_lines')->where('commercial_invoice_id', $invoiceId)->delete();
            DB::table('commercial_invoice_events')->where('commercial_invoice_id', $invoiceId)->delete();
            DB::table('document_verifications')->where('document_type', 'commercial_invoice')->where('document_id', $invoiceId)->delete();
            DB::table('commercial_invoices')->where('id', $invoiceId)->delete();
            $this->audit->record('commercial_invoice_deleted', $invoice, oldValues: $payload, actor: $actor);
        }, 'commercial_invoices');
    }

    public function deleteQuotation(Quotation $quotation, User $actor): void
    {
        DB::transaction(function () use ($quotation, $actor): void {
            if (! $actor->isSuperAdministrator()) {
                throw new QuotationRuleException('quotation', 'Only a super administrator can delete a quotation.');
            }

            [$quotation, $revision] = $this->quotationLock->current((int) $quotation->getKey());

            if ($quotation->stringAttribute('status') !== QuotationStatus::DRAFT
                || $revision->stringAttribute('status') !== QuotationStatus::DRAFT) {
                throw new QuotationRuleException('quotation', 'Only a draft quotation can be deleted.');
            }

            $quotationId = (int) $quotation->getKey();

            if (DeliveryChallan::query()->where('quotation_id', $quotationId)->exists()
                || CommercialInvoice::query()->where('quotation_id', $quotationId)->exists()
                || MushakInvoice::query()->where('quotation_id', $quotationId)->exists()) {
                throw new QuotationRuleException('quotation', 'A delivery challan, commercial invoice, or Mushak 6.3 still references this quotation. Delete those documents first.');
            }

            /** @var list<int> $revisionIds */
            $revisionIds = DB::table('quotation_revisions')
                ->where('quotation_id', $quotationId)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            $payload = [
                'number' => $quotation->stringAttribute('number'),
                'status' => $quotation->stringAttribute('status'),
                'revision_count' => count($revisionIds),
            ];

            DB::table('quotation_lines')->whereIn('quotation_revision_id', $revisionIds)->delete();
            DB::table('quotation_approvals')->whereIn('quotation_revision_id', $revisionIds)->delete();
            DB::table('quotation_sends')->whereIn('quotation_revision_id', $revisionIds)->delete();
            DB::table('quotation_share_tokens')->whereIn('quotation_revision_id', $revisionIds)->delete();
            DB::table('quotation_responses')->whereIn('quotation_revision_id', $revisionIds)->delete();
            DB::table('document_verifications')->where('document_type', 'quotation_revision')->whereIn('document_id', $revisionIds)->delete();
            DB::table('quotation_revisions')->where('quotation_id', $quotationId)->delete();
            DB::table('quotations')->where('id', $quotationId)->delete();
            $this->audit->record('quotation_deleted', $quotation, oldValues: $payload, actor: $actor);
        });
    }

    private function assertSuperAdmin(User $actor, string $field): void
    {
        if (! $actor->isSuperAdministrator()) {
            throw new DocumentRuleException($field, 'Only a super administrator can revert or delete this document.');
        }
    }

    private function reason(string $reason): string
    {
        $text = trim(strip_tags($reason));

        if (mb_strlen($text) < 3 || mb_strlen($text) > 1000) {
            throw new DocumentRuleException('revert_reason', 'Enter a revert reason of 3 to 1000 characters.');
        }

        return $text;
    }

    private function quotationReason(string $reason): string
    {
        $text = trim(strip_tags($reason));

        if (mb_strlen($text) < 3 || mb_strlen($text) > 1000) {
            throw new QuotationRuleException('revert_reason', 'Enter a revert reason of 3 to 1000 characters.');
        }

        return $text;
    }

    private function challanEvent(DeliveryChallan $challan, string $event, User $actor, ?string $remarks): void
    {
        $challan->events()->create([
            'event' => $event,
            'actor_id' => $actor->getKey(),
            'recipient_name' => null,
            'remarks' => $remarks,
            'created_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function challanPayload(DeliveryChallan $challan): array
    {
        return [
            'number' => $challan->displayNumber(),
            'quotation_id' => $challan->quotation_id,
            'quotation_revision_id' => $challan->quotation_revision_id,
            'status' => $challan->stringAttribute('status'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoicePayload(CommercialInvoice $invoice): array
    {
        return [
            'number' => $invoice->displayNumber(),
            'quotation_id' => $invoice->quotation_id,
            'quotation_revision_id' => $invoice->quotation_revision_id,
            'status' => $invoice->stringAttribute('status'),
            'total' => $invoice->decimalAttribute('total'),
            'currency_code' => $invoice->stringAttribute('currency_code'),
            'tax_treatment' => $invoice->stringAttribute('tax_treatment'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quotationPayload(Quotation $quotation, QuotationRevision $revision): array
    {
        return [
            'number' => $quotation->stringAttribute('number'),
            'revision_number' => $revision->revision_number,
            'revision_id' => $revision->getKey(),
            'status' => $revision->stringAttribute('status'),
            'party_id' => $quotation->party_id,
            'party_role' => $quotation->stringAttribute('party_role'),
        ];
    }
}
