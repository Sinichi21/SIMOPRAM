<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\GudepCashAllocation;
use App\Models\GudepCashEntry;
use App\Models\ScoutGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GudepCashAllocation>
 */
class GudepCashAllocationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'activity_id' => Activity::factory(),
            'gudep_cash_entry_id' => function (array $attributes): int {
                $activity = Activity::withoutGlobalScope('school')->findOrFail($attributes['activity_id']);
                $gudep = ScoutGroup::query()->create(['school_id' => $activity->school_id, 'name' => fake()->company()]);

                return GudepCashEntry::query()->create([
                    'school_id' => $activity->school_id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $activity->academic_year_id,
                    'activity_id' => $activity->id, 'occurred_at' => $activity->academicYear->start_date, 'category' => 'Kegiatan',
                    'direction' => 'expense', 'description' => 'Contoh transaksi kegiatan', 'amount' => 1, 'status' => 'draft',
                ])->id;
            },
            'amount' => 1,
        ];
    }
}
