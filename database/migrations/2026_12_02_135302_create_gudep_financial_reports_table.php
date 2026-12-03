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
        if (! Schema::hasTable('gudep_financial_reports')) {
            Schema::create('gudep_financial_reports', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('school_id')->constrained()->restrictOnDelete();
                $table->foreignId('scout_group_id')->constrained()->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained()->restrictOnDelete();
                $table->foreignId('semester_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('activity_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('root_id')->nullable()->constrained('gudep_financial_reports')->restrictOnDelete();
                $table->foreignId('supersedes_id')->nullable()->constrained('gudep_financial_reports')->restrictOnDelete();
                $table->unsignedInteger('version')->default(1);
                $table->string('kind', 16);
                $table->date('starts_on');
                $table->date('ends_on');
                $table->string('category', 100)->nullable();
                $table->string('funding_source', 100)->nullable();
                $table->string('status', 16)->default('draft');
                $table->text('notes')->nullable();
                $table->text('review_notes')->nullable();
                $table->text('revision_reason')->nullable();
                $table->json('snapshot')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('report_verification_id')->nullable()->constrained()->restrictOnDelete();
                $table->timestamps();
            });
        }

        // MySQL may retain the table if adding an index fails.
        Schema::whenTableDoesntHaveIndex('gudep_financial_reports', ['school_id', 'activity_id', 'status'], function (Blueprint $table): void {
            $table->index(['school_id', 'activity_id', 'status'], 'gudep_lpj_activity_status_idx');
        });

        Schema::whenTableDoesntHaveIndex('gudep_financial_reports', ['school_id', 'scout_group_id', 'academic_year_id'], function (Blueprint $table): void {
            $table->index(['school_id', 'scout_group_id', 'academic_year_id'], 'gudep_lpj_school_group_year_idx');
        });

        Schema::whenTableDoesntHaveIndex('gudep_financial_reports', ['supersedes_id'], function (Blueprint $table): void {
            $table->unique('supersedes_id', 'gudep_lpj_supersedes_unique');
        }, 'unique');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gudep_financial_reports');
    }
};
