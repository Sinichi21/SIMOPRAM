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
        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->string('execution_status', 16)->default('scheduled');
            $table->dateTime('planned_at')->nullable();
            $table->dateTime('actual_at')->nullable();
        });
        Schema::table('student_scores', function (Blueprint $table): void {
            $table->string('attendance_fingerprint', 64)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('student_scores', function (Blueprint $table): void {
            $table->dropColumn('attendance_fingerprint');
        });
        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->dropColumn(['execution_status', 'planned_at', 'actual_at']);
        });
    }
};
