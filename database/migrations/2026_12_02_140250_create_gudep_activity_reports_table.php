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
        Schema::create('gudep_activity_report_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('name_key', 120);
            $table->json('sections');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['school_id', 'name_key']);
        });

        Schema::create('gudep_activity_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('scout_group_id')->constrained()->restrictOnDelete();
            $table->foreignId('activity_id')->constrained()->restrictOnDelete();
            $table->foreignId('financial_report_id')->nullable()->constrained('gudep_financial_reports')->restrictOnDelete();
            $table->foreignId('supersedes_id')->nullable()->unique()->constrained('gudep_activity_reports')->restrictOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('template', 24);
            $table->string('template_name', 120)->nullable();
            $table->string('role', 16);
            $table->string('status', 16)->default('draft');
            $table->json('sections');
            $table->json('source_data')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->json('snapshot')->nullable();
            $table->text('finance_exception')->nullable();
            $table->text('revision_reason')->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('report_verification_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['school_id', 'activity_id', 'scout_group_id', 'version'], 'gudep_activity_report_version');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gudep_activity_reports');
        Schema::dropIfExists('gudep_activity_report_templates');
    }
};
