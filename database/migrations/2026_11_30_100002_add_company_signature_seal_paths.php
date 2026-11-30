<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_profiles', function (Blueprint $table) {
            $table->string('signature_path', 255)->nullable()->after('logo_path');
            $table->string('seal_path', 255)->nullable()->after('signature_path');
        });
    }

    public function down(): void
    {
        Schema::table('company_profiles', function (Blueprint $table) {
            $table->dropColumn([
                'signature_path',
                'seal_path',
            ]);
        });
    }
};
