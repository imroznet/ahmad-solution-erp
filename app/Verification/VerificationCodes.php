<?php

namespace App\Verification;

use App\Models\AitRecord;
use App\Models\CommercialInvoice;
use App\Models\DeliveryChallan;
use App\Models\DocumentVerification;
use App\Models\MushakInvoice;
use App\Models\QuotationRevision;
use App\Models\VdsRecord;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * One random code per document. A second call returns the same code.
 * The code is stored beside the document, not inside its company snapshot.
 */
final class VerificationCodes
{
    /**
     * @var array<class-string<Model>, string>
     */
    private const TYPES = [
        QuotationRevision::class => 'quotation_revision',
        DeliveryChallan::class => 'delivery_challan',
        CommercialInvoice::class => 'commercial_invoice',
        MushakInvoice::class => 'mushak_invoice',
        VdsRecord::class => 'vds_record',
        AitRecord::class => 'ait_record',
    ];

    public function assign(Model $document): string
    {
        $type = $this->typeFor($document);
        $id = (int) $document->getKey();
        $existing = $this->existing($type, $id);

        if ($existing !== null) {
            return $existing;
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $created = DocumentVerification::query()->create([
                    'code' => bin2hex(random_bytes(16)),
                    'document_type' => $type,
                    'document_id' => $id,
                ]);

                return $created->stringCode();
            } catch (UniqueConstraintViolationException) {
                $existing = $this->existing($type, $id);

                if ($existing !== null) {
                    return $existing;
                }
            }
        }

        throw new RuntimeException('A verification code could not be assigned.');
    }

    public function find(string $code): ?VerifiedDocument
    {
        $normalized = strtolower($code);

        if (preg_match('/^[a-f0-9]{32}$/', $normalized) !== 1) {
            return null;
        }

        $row = DocumentVerification::query()->where('code', $normalized)->first();

        if (! $row instanceof DocumentVerification) {
            return null;
        }

        $model = $this->modelFor($row->stringAttribute('document_type'), (int) $row->getAttribute('document_id'));

        return $model instanceof Model ? $this->present($model) : null;
    }

    public function backfill(): void
    {
        foreach (array_keys(self::TYPES) as $class) {
            if (! Schema::hasTable((new $class)->getTable())) {
                continue;
            }

            $class::query()->orderBy('id')->each(function (Model $model): void {
                $this->assign($model);
            });
        }
    }

    private function modelFor(string $type, int $id): ?Model
    {
        $model = match ($type) {
            'quotation_revision' => QuotationRevision::query()->find($id),
            'delivery_challan' => DeliveryChallan::query()->find($id),
            'commercial_invoice' => CommercialInvoice::query()->find($id),
            'mushak_invoice' => MushakInvoice::query()->find($id),
            'vds_record' => VdsRecord::query()->find($id),
            'ait_record' => AitRecord::query()->find($id),
            default => null,
        };

        return $model instanceof Model ? $model : null;
    }

    private function existing(string $type, int $id): ?string
    {
        $row = DocumentVerification::query()
            ->where('document_type', $type)
            ->where('document_id', $id)
            ->first();

        return $row instanceof DocumentVerification ? $row->stringCode() : null;
    }

    private function typeFor(Model $document): string
    {
        $type = self::TYPES[$document::class] ?? null;

        if (! is_string($type)) {
            throw new RuntimeException('This document does not carry a verification code.');
        }

        return $type;
    }

    private function present(Model $model): VerifiedDocument
    {
        return match (true) {
            $model instanceof QuotationRevision => $this->quotation($model),
            $model instanceof DeliveryChallan => $this->challan($model),
            $model instanceof CommercialInvoice => $this->invoice($model),
            $model instanceof MushakInvoice => $this->mushak($model),
            $model instanceof VdsRecord => $this->deduction($model, 'VDS record', 'VDS'),
            $model instanceof AitRecord => $this->deduction($model, 'AIT record', 'AIT'),
            default => throw new RuntimeException('This document does not carry a verification code.'),
        };
    }

    private function quotation(QuotationRevision $revision): VerifiedDocument
    {
        $revision->loadMissing('quotation');
        $totals = [['label' => 'Total', 'value' => $revision->totalMoney()->format()]];
        $vat = $revision->getAttribute('vat_amount');
        $tax = $revision->getAttribute('tax_amount');

        $currency = $revision->totalMoney()->currency();

        if (is_string($vat) && $vat !== '') {
            $totals[] = ['label' => 'VAT', 'value' => Money::of($vat, $currency)->format()];
        }

        if (is_string($tax) && $tax !== '') {
            $totals[] = ['label' => 'Tax', 'value' => Money::of($tax, $currency)->format()];
        }

        return new VerifiedDocument(
            model: $revision,
            typeLabel: 'Quotation',
            number: $revision->reference(),
            date: $this->date($revision->getAttribute('quotation_date')),
            party: $this->party($revision->stringAttribute('party_legal_name')),
            status: $this->status($revision),
            totals: $totals,
        );
    }

    private function challan(DeliveryChallan $challan): VerifiedDocument
    {
        return new VerifiedDocument(
            model: $challan,
            typeLabel: 'Delivery challan',
            number: $this->number($challan->stringAttribute('number')),
            date: $this->date($challan->getAttribute('challan_date')),
            party: $this->party($challan->stringAttribute('party_legal_name')),
            status: $this->status($challan),
            totals: [],
        );
    }

    private function invoice(CommercialInvoice $invoice): VerifiedDocument
    {
        return new VerifiedDocument(
            model: $invoice,
            typeLabel: 'Commercial invoice',
            number: $this->number($invoice->stringAttribute('number')),
            date: $this->date($invoice->getAttribute('invoice_date')),
            party: $this->party($invoice->stringAttribute('party_legal_name')),
            status: $this->status($invoice),
            totals: [['label' => 'Total', 'value' => $invoice->totalMoney()->format()]],
        );
    }

    private function mushak(MushakInvoice $invoice): VerifiedDocument
    {
        $totals = [];

        foreach (['subtotal_base' => 'Base', 'total_vat' => 'VAT', 'total_final' => 'Final'] as $attribute => $label) {
            $value = $invoice->getAttribute($attribute);

            if (is_string($value) && $value !== '') {
                $totals[] = ['label' => $label, 'value' => Money::of($value)->format()];
            }
        }

        return new VerifiedDocument(
            model: $invoice,
            typeLabel: 'Mushak 6.3',
            number: $this->number($invoice->stringAttribute('number')),
            date: $this->date($invoice->getAttribute('document_date')),
            party: $this->party($invoice->stringAttribute('buyer_name')),
            status: $this->status($invoice),
            totals: $totals,
        );
    }

    private function deduction(VdsRecord|AitRecord $record, string $typeLabel, string $prefix): VerifiedDocument
    {
        $totals = [];
        $basis = $record->getAttribute('taxable_basis');
        $deducted = $record->getAttribute('deducted_amount');

        if (is_string($basis) && $basis !== '') {
            $totals[] = ['label' => 'Taxable basis', 'value' => Money::of($basis)->format()];
        }

        if (is_string($deducted) && $deducted !== '') {
            $totals[] = ['label' => 'Deducted amount', 'value' => Money::of($deducted)->format()];
        }

        return new VerifiedDocument(
            model: $record,
            typeLabel: $typeLabel,
            number: $prefix.'-'.$record->getKey(),
            date: $this->date($record->getAttribute('record_date')),
            party: $this->party($record->stringAttribute('counterparty_name')),
            status: $this->status($record),
            totals: $totals,
        );
    }

    private function status(Model $model): string
    {
        $raw = $model->getAttribute('status');
        $status = is_string($raw) ? $raw : '';

        if (in_array($status, ['void', 'voided'], true)) {
            return 'Void';
        }

        if (method_exists($model, 'statusLabel')) {
            $label = $model->statusLabel();

            return is_string($label) && $label !== '' ? $label : $status;
        }

        return match ($status) {
            'draft' => 'Draft',
            'recorded' => 'Recorded',
            default => $status !== '' ? $status : 'Not recorded',
        };
    }

    private function number(string $number): string
    {
        return $number !== '' ? $number : 'Not assigned';
    }

    private function party(string $name): string
    {
        return $name !== '' ? $name : 'Not recorded';
    }

    private function date(mixed $value): string
    {
        if ($value instanceof Carbon) {
            return $value->timezone('Asia/Dhaka')->format('d M Y');
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value, 'Asia/Dhaka')->format('d M Y');
        }

        return 'Not recorded';
    }
}
