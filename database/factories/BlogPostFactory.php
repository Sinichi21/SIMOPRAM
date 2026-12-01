<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class BlogPostFactory extends Factory
{
    public function definition(): array
    {
        return ['title' => fake()->sentence(4), 'slug' => fake()->unique()->slug(), 'content' => '<p>Informasi kepramukaan.</p>', 'status' => 'draft'];
    }

    public function published(): static
    {
        return $this->state(['status' => 'published', 'published_at' => now()]);
    }
}
