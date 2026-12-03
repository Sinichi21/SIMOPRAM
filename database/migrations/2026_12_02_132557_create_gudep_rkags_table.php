<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gudep_rkags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('scout_group_id')->constrained()->restrictOnDelete();
            $table->foreignId('academic_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('semester_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('scout_level_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('gudep_formation_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('budget_year');
            $table->unsignedSmallInteger('warning_percent')->nullable();
            $table->string('title', 200);
            $table->timestamps();
            $table->index(['school_id', 'budget_year', 'scout_group_id']);
        });

        Schema::create('gudep_rkag_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gudep_rkag_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('draft');
            $table->json('entries');
            $table->unsignedBigInteger('planned_income')->default(0);
            $table->unsignedBigInteger('planned_expense')->default(0);
            $table->text('notes')->nullable();
            $table->text('reason')->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approved_name')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('report_verification_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['gudep_rkag_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gudep_rkag_revisions');
        Schema::dropIfExists('gudep_rkags');
    }
};
