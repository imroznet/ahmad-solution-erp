<?php

namespace App\Quotations;

use App\Support\Decimal;
use App\Support\Money;
use App\Tax\TaxRuleException;
use App\Tax\VatLineCalculator;
use App\Tax\VatRounding;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * VAT and a generic tax on one quotation revision.
 *
 * Excluding stores no tax. The total stays the sum of the line totals.
 * Including calculates from percentages the user typed. A blank percentage
 * is not zero and does not calculate. The browser is not the calculator.
 *
 * Including grosses the line sum up by the Tax % first, so a customer who
 * deducts that Tax % (TDS) at payment still leaves the line sum: the
 * grossed-up base G is the line sum divided by (1 - Tax %). VAT and Tax
 * are then calculated on G, not on the line sum. G is rounded to the
 * nearest taka before the rates are applied. The total is G plus VAT plus
 * the adjustment. Tax is not added to the total; it is deducted from it,
 * and the net payable is the total less that Tax.
 *
 * Quotation money columns are 2 decimal places, so this uses precision 2
 * and half up (ties away from zero), the same rule as a line total.
 * Tax % is a generic percentage. It is not VAT, supplementary duty, VDS, or AIT.
 */
final class QuotationTax
{
    public const EXCLUDED = 'excluded';

    public const INCLUDED = 'included';

    public const INCLUDED_NOTICE = 'VAT is calculated on the grossed-up base only where a percentage was typed. The generic tax is calculated on the same grossed-up base and is deducted from the total when the customer pays; the net payable is the total less that tax. Tax % is a generic tax, not VAT, supplementary duty, VDS, or AIT. This document is not a tax invoice or a Mushak form.';

    public function __construct(private readonly VatLineCalculator $calculator) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(array $input, QuotationCalculator $lines): array
    {
        $normalized = $lines->normalizeLines($this->lineRows($input));

        return $this->present($this->price(array_column($normalized, 'line_total'), $input, $lines));
    }

    /**
     * @param  list<string>  $lineTotals
     * @param  array<string, mixed>  $input
     * @return array{
     *     tax_treatment: string,
     *     subtotal: string,
     *     grossed_base: ?string,
     *     total: string,
     *     net_payable: ?string,
     *     vat_rate_percent: ?string,
     *     tax_rate_percent: ?string,
     *     vat_amount: ?string,
     *     tax_amount: ?string,
     *     adjustment_amount: string,
     *     adjustment_reason: ?string,
     *     tax_notice: string
     * }
     */
    public function price(array $lineTotals, array $input, QuotationCalculator $lines): array
    {
        $base = $lines->sum($lineTotals);
        $treatment = $this->treatment($input['tax_treatment'] ?? null);

        if ($treatment === self::EXCLUDED) {
            return [
                'tax_treatment' => self::EXCLUDED,
                'subtotal' => $base,
                'grossed_base' => null,
                'total' => $base,
                'net_payable' => null,
                'vat_rate_percent' => null,
                'tax_rate_percent' => null,
                'vat_amount' => null,
                'tax_amount' => null,
                'adjustment_amount' => '0.00',
                'adjustment_reason' => null,
                'tax_notice' => QuotationCalculator::taxNotice(),
            ];
        }

        $vatRate = $this->blankableRate($input['vat_rate_percent'] ?? null, 'vat_rate_percent');
        $taxRate = $this->blankableRate($input['tax_rate_percent'] ?? null, 'tax_rate_percent');
        $adjustment = $this->adjustment($input['adjustment_amount'] ?? null);
        $reason = $this->reason($input['adjustment_reason'] ?? null);
        $grossedBase = $this->grossedBase($base, $taxRate);

        try {
            $vat = $this->calculator->calculate($grossedBase, $vatRate, '0', null, 'forward', QuotationCalculator::MONEY_SCALE, VatRounding::HALF_UP, 'vat_rate_percent');
            $tax = $this->calculator->calculate($grossedBase, $taxRate, '0', null, 'forward', QuotationCalculator::MONEY_SCALE, VatRounding::HALF_UP, 'tax_rate_percent');
        } catch (TaxRuleException $exception) {
            throw new QuotationRuleException($exception->field, $exception->getMessage());
        }

        if (Decimal::of($adjustment)->isZero()) {
            $reason = null;
        } elseif ($reason === null) {
            throw new QuotationRuleException('adjustment_reason', 'Enter a reason for an adjustment that is not zero.');
        }

        $total = Decimal::of($grossedBase);

        if (is_string($vat->vat)) {
            $total = $total->plus(Decimal::of($vat->vat));
        }

        $total = $total->plus(Decimal::of($adjustment));

        if ($total->isNegative()) {
            throw new QuotationRuleException('adjustment_amount', 'The total cannot be negative. Reduce the adjustment or increase the lines.');
        }

        if ($total->compare(Decimal::of(QuotationCalculator::TOTAL_MAX)) > 0) {
            throw new QuotationRuleException('lines', 'The quotation total is '.(string) $total.' BDT, which is above '.QuotationCalculator::TOTAL_MAX.' BDT. Reduce the lines before saving.');
        }

        $netPayable = $total;

        if (is_string($tax->vat)) {
            $netPayable = $netPayable->minus(Decimal::of($tax->vat));
        }

        return [
            'tax_treatment' => self::INCLUDED,
            'subtotal' => $base,
            'grossed_base' => $grossedBase,
            'total' => (string) $total->toScale(QuotationCalculator::MONEY_SCALE, RoundingMode::Unnecessary),
            'net_payable' => (string) $netPayable->toScale(QuotationCalculator::MONEY_SCALE, RoundingMode::Unnecessary),
            'vat_rate_percent' => $this->storedRate($vat->rate),
            'tax_rate_percent' => $this->storedRate($tax->rate),
            'vat_amount' => $vat->vat,
            'tax_amount' => $tax->vat,
            'adjustment_amount' => $adjustment,
            'adjustment_reason' => $reason,
            'tax_notice' => self::INCLUDED_NOTICE,
        ];
    }

    /**
     * @param  array{
     *     tax_treatment: string,
     *     subtotal: string,
     *     grossed_base: ?string,
     *     total: string,
     *     net_payable: ?string,
     *     vat_amount: ?string,
     *     tax_amount: ?string,
     *     adjustment_amount: string,
     *     tax_notice: string
     * }  $priced
     * @return array<string, mixed>
     */
    public function present(array $priced): array
    {
        $included = $priced['tax_treatment'] === self::INCLUDED;

        return [
            'tax_treatment' => $priced['tax_treatment'],
            'subtotal' => $priced['subtotal'],
            'grossed_base' => $priced['grossed_base'],
            'vat_amount' => $priced['vat_amount'],
            'tax_amount' => $priced['tax_amount'],
            'adjustment_amount' => $priced['adjustment_amount'],
            'total' => $priced['total'],
            'net_payable' => $priced['net_payable'],
            'base_display' => Money::of($priced['subtotal'])->format(),
            'grossed_base_display' => $priced['grossed_base'] === null ? null : Money::of($priced['grossed_base'])->format(),
            'vat_display' => $priced['vat_amount'] === null ? 'Not calculated' : Money::of($priced['vat_amount'])->format(),
            'tax_display' => $priced['tax_amount'] === null ? 'Not calculated' : Money::of($priced['tax_amount'])->format(),
            'adjustment_display' => $included ? Money::of($priced['adjustment_amount'])->format() : 'None',
            'total_display' => Money::of($priced['total'])->format(),
            'net_payable_display' => $priced['net_payable'] === null ? null : Money::of($priced['net_payable'])->format(),
            'notice' => $priced['tax_notice'],
        ];
    }

    /**
     * The base VAT and Tax are calculated on: the line sum divided by
     * (1 - Tax %), rounded to the nearest taka. A blank Tax % means no
     * gross-up and the line sum is the base. A Tax % of 100 has no
     * grossed-up base, so it is rejected here before any rate is applied.
     */
    private function grossedBase(string $base, ?string $taxRate): string
    {
        if ($taxRate === null) {
            return $base;
        }

        $trimmed = trim($taxRate);

        if (preg_match('/^(?:100(?:\.0{1,4})?|\d{1,2}(?:\.\d{1,4})?)$/', $trimmed) !== 1) {
            throw new QuotationRuleException('tax_rate_percent', 'Enter a percentage from 0 to 100, with at most 4 decimal places. Leave it blank if you are not entering one. A blank percentage is not zero.');
        }

        $rate = Decimal::of($trimmed);

        if ($rate->compare(Decimal::of(100)) === 0) {
            throw new QuotationRuleException('tax_rate_percent', 'The Tax percentage must be below 100. The grossed-up base divides by (100 - Tax %).');
        }

        $divisor = Decimal::of(100)->minus($rate);

        return (string) Decimal::of($base)
            ->multipliedBy(100)
            ->dividedBy($divisor, 0, RoundingMode::HalfUp)
            ->toScale(QuotationCalculator::MONEY_SCALE, RoundingMode::Unnecessary);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    private function lineRows(array $input): array
    {
        $lines = $input['lines'] ?? null;

        if (! is_array($lines)) {
            throw new QuotationRuleException('lines', 'Add at least one line.');
        }

        $rows = [];

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $description = trim((string) ($line['description'] ?? ''));
            $unit = trim((string) ($line['unit'] ?? ''));
            $quantity = trim((string) ($line['quantity'] ?? ''));
            $price = trim((string) ($line['unit_price'] ?? ''));

            if ($description === '' && $unit === '' && $quantity === '' && $price === '') {
                continue;
            }

            $rows[] = [
                'description' => $description,
                'unit' => $unit,
                'quantity' => $quantity,
                'unit_price' => $price,
            ];
        }

        return $rows;
    }

    private function treatment(mixed $value): string
    {
        if ($value === null || $value === '') {
            return self::EXCLUDED;
        }

        if ($value === self::EXCLUDED || $value === self::INCLUDED) {
            return $value;
        }

        throw new QuotationRuleException('tax_treatment', 'Choose VAT excluding or VAT including.');
    }

    private function blankableRate(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new QuotationRuleException($field, 'Enter a percentage or leave it blank.');
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function adjustment(mixed $value): string
    {
        if ($value === null) {
            return '0.00';
        }

        if (! is_string($value)) {
            throw new QuotationRuleException('adjustment_amount', 'Enter a plain decimal adjustment, or leave it blank.');
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return '0.00';
        }

        try {
            $decimal = Decimal::of($trimmed);
        } catch (InvalidArgumentException) {
            throw new QuotationRuleException('adjustment_amount', 'Enter a plain decimal adjustment, or leave it blank.');
        }

        try {
            $scaled = $decimal->toScale(QuotationCalculator::MONEY_SCALE, RoundingMode::Unnecessary);
        } catch (RoundingNecessaryException) {
            throw new QuotationRuleException('adjustment_amount', 'Use at most 2 decimal places for the adjustment.');
        }

        $limit = Decimal::of(QuotationCalculator::TOTAL_MAX);

        if ($scaled->compare($limit) > 0 || $limit->multipliedBy(-1)->compare($scaled) > 0) {
            throw new QuotationRuleException('adjustment_amount', 'The adjustment is outside the stored range.');
        }

        return (string) $scaled;
    }

    private function reason(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > 2000) {
            throw new QuotationRuleException('adjustment_reason', 'The adjustment reason is too long.');
        }

        return $trimmed;
    }

    private function storedRate(?string $rate): ?string
    {
        if ($rate === null) {
            return null;
        }

        return (string) Decimal::of($rate)->toScale(4, RoundingMode::Unnecessary);
    }
}
