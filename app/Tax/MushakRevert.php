<?php

namespace App\Tax;

use App\Accounting\DocumentPosting;
use App\Models\MushakInvoice;
use App\Models\MushakInvoiceEvent;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Super-administrator-only revert of an issued Mushak 6.3.
 *
 * Reverting archives the Mushak instead of deleting it: the record, its
 * snapshot amounts, and its events are kept, the posted VAT journal is
 * reversed, and the links to the commercial invoice, challan, and quotation
 * lines are removed so the invoice can be reverted and deleted on its own.
 *
 * The link columns are nulled with the query builder, not Eloquent: the
 * post-issue freeze guard only allows status and void columns through
 * Eloquent, and the line guard forbids any change on an issued Mushak.
 */
final class MushakRevert
{
    public function __construct(
        private readonly DocumentPosting $posting,
        private readonly AuditLogger $audit,
    ) {}

    public function revert(MushakInvoice $mushak, User $actor, string $reason): MushakInvoice
    {
        if (! $actor->isSuperAdministrator()) {
            throw new TaxRuleException('mushak', 'Only a super administrator can revert a Mushak 6.3.');
        }

        $reason = trim(strip_tags($reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000) {
            throw new TaxRuleException('revert_reason', 'Enter a revert reason of 3 to 1000 characters.');
        }

        if ($mushak->stringAttribute('status') !== 'issued') {
            throw new TaxRuleException('mushak', 'Only an issued Mushak 6.3 can be reverted.');
        }

        return DB::transaction(function () use ($mushak, $actor, $reason): MushakInvoice {
            $locked = MushakInvoice::query()->whereKey($mushak->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->stringAttribute('status') !== 'issued') {
                throw new TaxRuleException('mushak', 'Only an issued Mushak 6.3 can be reverted.');
            }

            $invoiceId = $locked->getAttribute('commercial_invoice_id');
            $payload = [
                'number' => $locked->displayNumber(),
                'commercial_invoice_id' => $invoiceId,
                'quotation_id' => $locked->getAttribute('quotation_id'),
                'status' => $locked->stringAttribute('status'),
                'total_final' => $locked->decimalAttribute('total_final'),
            ];

            $locked->status = 'archived';
            $locked->save();

            DB::table('mushak_invoices')
                ->where('id', $locked->getKey())
                ->update(['commercial_invoice_id' => null]);
            DB::table('mushak_invoice_lines')
                ->where('mushak_invoice_id', $locked->getKey())
                ->update([
                    'commercial_invoice_line_id' => null,
                    'delivery_challan_line_id' => null,
                    'quotation_line_id' => null,
                ]);

            MushakInvoiceEvent::query()->create([
                'mushak_invoice_id' => $locked->getKey(),
                'event' => MushakInvoiceEvent::REVERTED,
                'actor_id' => $actor->getKey(),
                'remarks' => $reason,
                'created_at' => now(),
            ]);
            $this->audit->record('mushak_archived', $locked, newValues: [
                ...$payload,
                'revert_reason' => $reason,
                'unlinked_commercial_invoice_id' => $invoiceId,
            ], actor: $actor);
            $this->posting->reverseMushak($locked, $actor);

            return $locked->refresh();
        });
    }
}
