<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\GudepFinancialReport;
use App\Models\School;
use App\Models\ScoutGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GudepFinancialReport>
 */
class GudepFinancialReportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'scout_group_id' => fn (array $attributes): int => ScoutGroup::query()->create([
                'school_id' => $attributes['school_id'], 'name' => fake()->company(),
            ])->id,
            'academic_year_id' => fn (array $attributes): int => AcademicYear::factory()->create([
                'school_id' => $attributes['school_id'], 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
            ])->id,
            'kind' => 'custom', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'status' => 'draft',
        ];
    }
}
