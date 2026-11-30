<?php

namespace Tests\Unit;

use App\Quotations\QuotationCalculator;
use App\Quotations\QuotationRuleException;
use App\Quotations\QuotationTax;
use App\Tax\VatLineCalculator;
use Tests\TestCase;

class QuotationTaxTest extends TestCase
{
    public function test_excluding_keeps_the_line_sum_and_stores_no_tax(): void
    {
        $priced = $this->tax()->price(['10.00', '5.50'], [], new QuotationCalculator);

        $this->assertSame('excluded', $priced['tax_treatment']);
        $this->assertSame('15.50', $priced['subtotal']);
        $this->assertNull($priced['grossed_base']);
        $this->assertSame('15.50', $priced['total']);
        $this->assertNull($priced['net_payable']);
        $this->assertNull($priced['vat_rate_percent']);
        $this->assertNull($priced['tax_rate_percent']);
        $this->assertNull($priced['vat_amount']);
        $this->assertNull($priced['tax_amount']);
        $this->assertSame('0.00', $priced['adjustment_amount']);
        $this->assertNull($priced['adjustment_reason']);
        $this->assertStringContainsString('Tax is excluded', $priced['tax_notice']);
    }

    public function test_including_adds_typed_vat_and_generic_tax_and_a_reasoned_adjustment(): void
    {
        $priced = $this->tax()->price(['1000.00'], [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '15',
            'tax_rate_percent' => '5',
            'adjustment_amount' => '1.25',
            'adjustment_reason' => 'Poisha',
        ], new QuotationCalculator);

        $this->assertSame('included', $priced['tax_treatment']);
        $this->assertSame('1000.00', $priced['subtotal']);
        $this->assertSame('1053.00', $priced['grossed_base']);
        $this->assertSame('15.0000', $priced['vat_rate_percent']);
        $this->assertSame('5.0000', $priced['tax_rate_percent']);
        $this->assertSame('157.95', $priced['vat_amount']);
        $this->assertSame('52.65', $priced['tax_amount']);
        $this->assertSame('1.25', $priced['adjustment_amount']);
        $this->assertSame('1212.20', $priced['total']);
        $this->assertSame('1159.55', $priced['net_payable']);
    }

    public function test_the_nicca_gross_up_reproduces_the_customer_figures(): void
    {
        $priced = $this->tax()->price(['157980.00'], [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '10',
            'tax_rate_percent' => '5',
        ], new QuotationCalculator);

        $this->assertSame('157980.00', $priced['subtotal']);
        $this->assertSame('166295.00', $priced['grossed_base']);
        $this->assertSame('16629.50', $priced['vat_amount']);
        $this->assertSame('8314.75', $priced['tax_amount']);
        $this->assertSame('182924.50', $priced['total']);
        $this->assertSame('174609.75', $priced['net_payable']);
        // The customer rounds to whole taka: VAT 16,630, TDS 8,315,
        // total 182,925, payable 174,610. The system keeps poisha.
    }

    public function test_a_net_fee_grosses_up_to_the_vat_inclusive_total(): void
    {
        $priced = $this->tax()->price(['58900.00'], [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '10',
            'tax_rate_percent' => '5',
        ], new QuotationCalculator);

        $this->assertSame('62000.00', $priced['grossed_base']);
        $this->assertSame('6200.00', $priced['vat_amount']);
        $this->assertSame('3100.00', $priced['tax_amount']);
        $this->assertSame('68200.00', $priced['total']);
        $this->assertSame('65100.00', $priced['net_payable']);
    }

    public function test_a_tax_rate_of_100_has_no_grossed_up_base(): void
    {
        try {
            $this->tax()->price(['100.00'], [
                'tax_treatment' => 'included',
                'vat_rate_percent' => '10',
                'tax_rate_percent' => '100',
            ], new QuotationCalculator);
            $this->fail('A Tax % of 100 was accepted.');
        } catch (QuotationRuleException $exception) {
            $this->assertSame('tax_rate_percent', $exception->field);
        }
    }

    public function test_a_blank_rate_is_not_zero_and_an_explicit_zero_is_stored(): void
    {
        $blank = $this->tax()->price(['80.00'], [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '   ',
            'tax_rate_percent' => '',
        ], new QuotationCalculator);
        $this->assertNull($blank['vat_amount']);
        $this->assertNull($blank['tax_amount']);
        $this->assertSame('80.00', $blank['grossed_base']);
        $this->assertSame('80.00', $blank['total']);
        $this->assertSame('80.00', $blank['net_payable']);

        $zero = $this->tax()->price(['80.00'], [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '0',
            'tax_rate_percent' => '0.0000',
        ], new QuotationCalculator);
        $this->assertSame('0.00', $zero['vat_amount']);
        $this->assertSame('0.00', $zero['tax_amount']);
        $this->assertSame('0.0000', $zero['vat_rate_percent']);
        $this->assertSame('80.00', $zero['grossed_base']);
        $this->assertSame('80.00', $zero['total']);
        $this->assertSame('80.00', $zero['net_payable']);
    }

    public function test_half_up_rounds_a_tie_away_from_zero(): void
    {
        $priced = $this->tax()->price(['10.05'], [
            'tax_treatment' => 'included',
            'vat_rate_percent' => '10',
        ], new QuotationCalculator);

        $this->assertSame('1.01', $priced['vat_amount']);
        $this->assertSame('10.05', $priced['grossed_base']);
        $this->assertSame('11.06', $priced['total']);
        $this->assertSame('11.06', $priced['net_payable']);
    }

    public function test_a_non_zero_adjustment_requires_a_reason_and_cannot_make_the_total_negative(): void
    {
        try {
            $this->tax()->price(['10.00'], [
                'tax_treatment' => 'included',
                'adjustment_amount' => '1.00',
            ], new QuotationCalculator);
            $this->fail('A non-zero adjustment was saved without a reason.');
        } catch (QuotationRuleException $exception) {
            $this->assertSame('adjustment_reason', $exception->field);
        }

        try {
            $this->tax()->price(['10.00'], [
                'tax_treatment' => 'included',
                'adjustment_amount' => '-10.01',
                'adjustment_reason' => 'Too large',
            ], new QuotationCalculator);
            $this->fail('A negative total was accepted.');
        } catch (QuotationRuleException $exception) {
            $this->assertSame('adjustment_amount', $exception->field);
        }
    }

    private function tax(): QuotationTax
    {
        return new QuotationTax(new VatLineCalculator);
    }
}
