<?php

namespace App\Models;

use App\Models\Concerns\ReadsStoredValues;
use App\Support\Decimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'mushak_invoice_id',
    'commercial_invoice_line_id',
    'quotation_line_id',
    'delivery_challan_line_id',
    'position',
    'description',
    'source_description',
    'unit',
    'quantity',
    'source_unit_price',
    'source_line_total',
    'base_amount',
    'vat_rate_percent',
    'vat_amount',
    'forward_vat_amount',
    'residual_applied',
    'adjustment_amount',
    'adjustment_reason',
    'adjustment_by',
    'adjustment_at',
    'supplementary_duty_amount',
    'final_amount',
    'calculation_snapshot',
    'rate_entered_by',
    'rate_entered_at',
])]
class MushakInvoiceLine extends Model
{
    use ReadsStoredValues;

    protected static function booted(): void
    {
        static::updating(function (MushakInvoiceLine $line): void {
            $status = $line->mushakInvoice()->value('status');

            if ($status !== null && $status !== 'draft') {
                throw new LogicException('A line on an issued Mushak 6.3 cannot be changed.');
            }
        });

        static::deleting(function (): bool {
            return false;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'decimal:4',
            'source_unit_price' => 'decimal:2',
            'source_line_total' => 'decimal:2',
            'base_amount' => 'decimal:4',
            'vat_rate_percent' => 'decimal:4',
            'vat_amount' => 'decimal:4',
            'forward_vat_amount' => 'decimal:4',
            'residual_applied' => 'boolean',
            'adjustment_amount' => 'decimal:4',
            'adjustment_at' => 'datetime',
            'supplementary_duty_amount' => 'decimal:4',
            'final_amount' => 'decimal:4',
            'calculation_snapshot' => 'array',
            'rate_entered_at' => 'datetime',
        ];
    }

    /**
     * The unit value shown on the Mushak 6.3 PDF: the grossed-up base
     * divided by the quantity, so unit × qty equals the total value.
     * source_unit_price is the audit snapshot of the source document's
     * unit price and is not used here; the gross-up changes the base,
     * never the snapshot. Returns null when the quantity is zero or
     * missing, so the PDF leaves the cell blank instead of dividing
     * by zero. A multi-quantity line may differ from the base by a
     * poisha when multiplied back, because the unit value is shown
     * to poisha (2dp, half-up), as the PDF shows every amount.
     */
    public function grossedUnitValue(): ?string
    {
        $quantity = $this->decimalAttribute('quantity');

        if (Decimal::of($quantity)->isZero()) {
            return null;
        }

        return (string) Decimal::of($this->decimalAttribute('base_amount'))
            ->dividedBy($quantity, 2, RoundingMode::HalfUp);
    }

    /**
     * @return BelongsTo<MushakInvoice, $this>
     */
    public function mushakInvoice(): BelongsTo
    {
        return $this->belongsTo(MushakInvoice::class);
    }
}
