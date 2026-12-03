<?php

namespace Database\Seeders;

use App\Models\GudepRkag;
use App\Support\SchoolContext;
use Illuminate\Database\Seeder;

class GudepRkagRevisionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(?GudepRkag $plan = null): void
    {
        if (app()->environment(['local', 'testing']) && $plan && $plan->school_id === app(SchoolContext::class)->id()) {
            $plan->revisions()->firstOrCreate(['version' => 1], ['status' => 'draft', 'entries' => []]);
        }
    }
}
