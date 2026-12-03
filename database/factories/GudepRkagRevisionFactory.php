<?php

namespace Database\Factories;

use App\Models\GudepRkag;
use App\Models\GudepRkagRevision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GudepRkagRevision>
 */
class GudepRkagRevisionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'gudep_rkag_id' => GudepRkag::factory(),
            'version' => 1,
            'status' => 'draft',
            'entries' => [],
        ];
    }
}
