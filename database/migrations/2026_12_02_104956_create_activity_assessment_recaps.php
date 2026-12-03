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
        Schema::create('activity_assessment_recaps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 200);
            $table->text('description')->nullable();
            $table->json('configuration');
            $table->json('snapshot')->nullable();
            $table->json('history')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
        Schema::table('activity_assessment_targets', function (Blueprint $table): void {
            $table->unsignedBigInteger('participant_source_id')->nullable();
            $table->foreignId('activity_entry_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::table('activity_assessments', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('activity_assessment_recaps');
        Schema::table('activity_assessment_targets', fn (Blueprint $table) => $table->dropConstrainedForeignId('activity_entry_id'));
        Schema::table('activity_assessment_targets', fn (Blueprint $table) => $table->dropColumn('participant_source_id'));
        Schema::table('activity_assessments', fn (Blueprint $table) => $table->dropColumn('archived_at'));
    }
};
