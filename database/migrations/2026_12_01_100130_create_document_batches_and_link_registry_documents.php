<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('document_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('code', 48)->unique();
            $table->string('title');
            $table->string('mode', 16);
            $table->string('status', 16)->default('draft');
            $table->timestamps();
        });

        Schema::table('report_verifications', function (Blueprint $table): void {
            $table->foreignId('document_batch_id')->nullable()->constrained()->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('report_verifications')->whereNotNull('document_batch_id')->exists()) {
            throw new RuntimeException('Batch sudah berisi dokumen. Pembatalan migrasi akan menghilangkan relasi batch.');
        }

        Schema::table('report_verifications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('document_batch_id');
        });
        Schema::dropIfExists('document_batches');
    }
};
