<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\GudepRkag;
use App\Models\School;
use App\Models\ScoutGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GudepRkag>
 */
class GudepRkagFactory extends Factory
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
                'school_id' => $attributes['school_id'],
            ])->id,
            'title' => 'RKAG '.fake()->unique()->numerify('####'),
            'budget_year' => 2026,
        ];
    }
}
