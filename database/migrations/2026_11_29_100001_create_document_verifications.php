<?php

use App\Verification\VerificationCodes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_verifications', function (Blueprint $table) {
            $table->id();
            $table->char('code', 32);
            $table->string('document_type', 40);
            $table->unsignedBigInteger('document_id');
            $table->timestamp('created_at')->useCurrent();
            $table->unique('code');
            $table->unique(['document_type', 'document_id']);
        });

        app(VerificationCodes::class)->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('document_verifications');
    }
};
