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
        Schema::table('gudep_financial_reports', function (Blueprint $table): void {
            $table->boolean('include_parent_activity')->default(true);
        });

        foreach (['gudep_financial_reports', 'gudep_activity_reports'] as $reportTable) {
            Schema::table($reportTable, function (Blueprint $table): void {
                $table->json('subactivity_ids')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['gudep_financial_reports', 'gudep_activity_reports'] as $reportTable) {
            Schema::table($reportTable, function (Blueprint $table): void {
                $table->dropColumn('subactivity_ids');
            });
        }
        Schema::table('gudep_financial_reports', function (Blueprint $table): void {
            $table->dropColumn('include_parent_activity');
        });
    }
};
