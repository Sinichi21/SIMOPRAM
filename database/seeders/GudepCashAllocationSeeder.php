<?php

namespace Database\Seeders;

use App\Models\GudepCashEntry;
use App\Support\SchoolContext;
use Illuminate\Database\Seeder;

class GudepCashAllocationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $schoolId = app(SchoolContext::class)->id();
        if (! app()->environment(['local', 'testing']) || $schoolId === null) {
            return;
        }
        $entry = GudepCashEntry::query()->where('school_id', $schoolId)->where('status', 'draft')
            ->where('description', 'Contoh alokasi kas')->whereNotNull('activity_id')->first();
        if ($entry) {
            $entry->allocations()->firstOrCreate(['activity_id' => $entry->activity_id], ['amount' => $entry->amount]);
        }
    }
}
