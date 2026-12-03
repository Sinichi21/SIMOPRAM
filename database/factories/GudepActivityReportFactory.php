<?php

namespace Database\Factories;

use App\Models\Activity;
use App\Models\GudepActivityReport;
use App\Models\School;
use App\Models\ScoutGroup;
use App\Services\GudepActivityReportService;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GudepActivityReport>
 */
class GudepActivityReportFactory extends Factory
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
            'activity_id' => fn (array $attributes): int => Activity::factory()->create([
                'school_id' => $attributes['school_id'], 'activity_type' => 'camp', 'routine_session_no' => null,
            ])->id,
            'template' => 'camp', 'role' => 'organizer', 'status' => 'draft', 'version' => 1,
            'sections' => app(GudepActivityReportService::class)->sections('camp'),
        ];
    }
}
