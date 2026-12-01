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
        Schema::create('document_recipient_links', function (Blueprint $table): void {
            $table->foreignId('report_verification_id')->constrained()->cascadeOnDelete();
            $table->string('identity_type', 16);
            $table->unsignedBigInteger('identity_id');
            $table->primary(['report_verification_id', 'identity_type', 'identity_id'], 'document_recipient_links_pk');
            $table->index(['identity_type', 'identity_id'], 'document_recipient_links_identity_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_recipient_links');
    }
};
