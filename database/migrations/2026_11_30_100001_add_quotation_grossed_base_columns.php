<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotation_revisions', function (Blueprint $table) {
            $table->decimal('grossed_base', 18, 2)->nullable()->after('tax_amount');
            $table->decimal('net_payable', 18, 2)->nullable()->after('grossed_base');
        });
    }

    public function down(): void
    {
        Schema::table('quotation_revisions', function (Blueprint $table) {
            $table->dropColumn([
                'grossed_base',
                'net_payable',
            ]);
        });
    }
};
