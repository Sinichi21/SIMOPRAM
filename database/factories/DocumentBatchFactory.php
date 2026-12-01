<?php

namespace Database\Factories;

use App\Models\DocumentBatch;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentBatch>
 */
class DocumentBatchFactory extends Factory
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
            'code' => bin2hex(random_bytes(24)),
            'title' => fake()->sentence(3),
            'mode' => 'individual',
            'status' => 'draft',
        ];
    }
}
