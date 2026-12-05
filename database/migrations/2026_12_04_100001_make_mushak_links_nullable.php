<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A reverted (archived) Mushak 6.3 keeps its snapshot amounts but is unlinked
 * from the commercial invoice, challan, and quotation lines, so the invoice
 * can be reverted and deleted on its own. The foreign keys stay in place
 * and still restrict deletes; only the nullability changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The CI schema proof runs this migration in a fresh schema where the
        // tax-module tables do not exist yet (they are imported later), so
        // skip it when its tables are absent instead of failing.
        if (Schema::hasTable('mushak_invoices')) {
            Schema::table('mushak_invoices', function (Blueprint $table): void {
                $table->foreignId('commercial_invoice_id')->nullable()->change();
            });
        }

        if (Schema::hasTable('mushak_invoice_lines')) {
            Schema::table('mushak_invoice_lines', function (Blueprint $table): void {
                $table->foreignId('commercial_invoice_line_id')->nullable()->change();
                $table->foreignId('delivery_challan_line_id')->nullable()->change();
                $table->foreignId('quotation_line_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('mushak_invoice_lines')) {
            Schema::table('mushak_invoice_lines', function (Blueprint $table): void {
                $table->foreignId('commercial_invoice_line_id')->nullable(false)->change();
                $table->foreignId('delivery_challan_line_id')->nullable(false)->change();
                $table->foreignId('quotation_line_id')->nullable(false)->change();
            });
        }

        if (Schema::hasTable('mushak_invoices')) {
            Schema::table('mushak_invoices', function (Blueprint $table): void {
                $table->foreignId('commercial_invoice_id')->nullable(false)->change();
            });
        }
    }
};
