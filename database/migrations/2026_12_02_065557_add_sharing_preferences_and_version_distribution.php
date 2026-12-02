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
        Schema::table('document_recipient_credentials', function (Blueprint $table): void {
            $table->string('disclosure', 20)->default('named');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('purpose', 20)->nullable();
        });
        Schema::table('report_verifications', function (Blueprint $table): void {
            $table->timestamp('distributed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('report_verifications', function (Blueprint $table): void {
            $table->dropColumn('distributed_at');
        });
        Schema::table('document_recipient_credentials', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['disclosure', 'purpose']);
        });
    }
};
