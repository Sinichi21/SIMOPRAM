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
        Schema::table('report_verifications', function (Blueprint $table): void {
            $table->timestamp('issued_at')->nullable()->change();
            $table->string('registry_status', 16)->nullable();
            $table->string('external_number', 180)->nullable();
            $table->unique(['school_id', 'external_number'], 'rv_external_number_uq');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('report_verifications')->whereNotNull('registry_status')->exists()) {
            throw new RuntimeException('Registri eksternal sudah berisi dokumen. Pembatalan migrasi akan menghilangkan status dokumen.');
        }

        Schema::table('report_verifications', function (Blueprint $table): void {
            $table->dropUnique('rv_external_number_uq');
            $table->dropColumn(['registry_status', 'external_number']);
            $table->timestamp('issued_at')->nullable(false)->change();
        });
    }
};
