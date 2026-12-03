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
        Schema::table('gudep_cash_entries', function (Blueprint $table) {
            $table->string('funding_source', 100)->nullable();
        });

        Schema::create('gudep_cash_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gudep_cash_entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('activity_id')->constrained()->restrictOnDelete();
            $table->foreignId('gudep_rkag_id')->nullable()->constrained()->restrictOnDelete();
            $table->uuid('rkag_entry_key')->nullable();
            $table->unsignedBigInteger('amount');
            $table->timestamps();
            $table->index(['gudep_rkag_id', 'rkag_entry_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gudep_cash_allocations');
        Schema::table('gudep_cash_entries', function (Blueprint $table) {
            $table->dropColumn('funding_source');
        });
    }
};
