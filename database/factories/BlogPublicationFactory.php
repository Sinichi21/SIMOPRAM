<?php

namespace Database\Factories;

use App\Models\BlogPost;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

class BlogPublicationFactory extends Factory
{
    public function definition(): array
    {
        return ['blog_post_id' => BlogPost::factory()->for(School::factory())->published(),
            'kind' => 'tenant_request', 'status' => 'pending', 'revision' => 1, 'active_slot' => 1];
    }
}
