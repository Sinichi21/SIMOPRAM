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
        Schema::create('document_print_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_verification_id')->constrained()->cascadeOnDelete();
            $table->string('recipient_identity', 48);
            $table->char('lookup_digest', 64);
            $table->text('encrypted_code');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['report_verification_id', 'lookup_digest'], 'print_credentials_scoped_digest');
            $table->index(['report_verification_id', 'recipient_identity'], 'print_credentials_recipient');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_print_credentials');
    }
};
