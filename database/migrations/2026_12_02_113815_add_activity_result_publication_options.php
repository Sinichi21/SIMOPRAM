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
        Schema::table('activity_assessments', function (Blueprint $table): void {
            $table->json('public_visibility')->nullable();
            $table->foreignId('results_published_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('activity_assessment_recaps', function (Blueprint $table): void {
            $table->json('public_visibility')->nullable();
            $table->json('awards_visibility')->nullable();
            $table->foreignId('results_published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('awards_published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('awards_published_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('activity_assessment_recaps', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('results_published_by');
            $table->dropConstrainedForeignId('awards_published_by');
            $table->dropColumn('public_visibility', 'awards_visibility', 'awards_published_at');
        });
        Schema::table('activity_assessments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('results_published_by');
            $table->dropColumn('public_visibility');
        });
    }
};
