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
        Schema::table('report_verifications', function (Blueprint $table) {
            $table->foreignId('revision_root_id')->nullable()->constrained('report_verifications');
            $table->string('revision_state', 20)->nullable();
            $table->string('revision_validity', 12)->nullable();
            $table->json('revision_exclusions')->nullable();
            $table->text('revision_reason')->nullable();
            $table->text('revision_summary')->nullable();
            $table->foreignId('revision_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['revision_root_id', 'revision'], 'rv_administrative_revision_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('report_verifications', function (Blueprint $table) {
            $table->dropUnique('rv_administrative_revision_unique');
            $table->dropConstrainedForeignId('revision_root_id');
            $table->dropConstrainedForeignId('revision_requested_by');
            $table->dropColumn(['revision_state', 'revision_validity', 'revision_exclusions', 'revision_reason', 'revision_summary']);
        });
    }
};
