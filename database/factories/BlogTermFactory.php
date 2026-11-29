<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class BlogTermFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->word(), 'slug' => fake()->unique()->slug(), 'kind' => 'category', 'is_active' => true];
    }
}
