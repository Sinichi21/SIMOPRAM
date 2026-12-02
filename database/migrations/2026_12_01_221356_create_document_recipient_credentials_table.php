<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('document_recipient_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_verification_id')->constrained()->cascadeOnDelete();
            $table->string('recipient_identity', 48);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['report_verification_id', 'recipient_identity'], 'document_credentials_recipient_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_recipient_credentials');
    }
};
