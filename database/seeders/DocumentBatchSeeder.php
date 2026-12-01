<?php

namespace Database\Seeders;

use App\Models\DocumentBatch;
use Illuminate\Database\Seeder;

class DocumentBatchSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (app()->environment('local')) {
            DocumentBatch::factory()->create(['title' => 'Contoh Batch Draft']);
        }
    }
}
