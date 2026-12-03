<?php

namespace Database\Seeders;

use App\Models\AcademicYear;
use App\Models\GudepRkag;
use App\Models\ScoutGroup;
use App\Support\SchoolContext;
use Illuminate\Database\Seeder;

class GudepRkagSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $schoolId = app(SchoolContext::class)->id();
        if (! app()->environment(['local', 'testing']) || $schoolId === null) {
            return;
        }

        $gudep = ScoutGroup::query()->where('school_id', $schoolId)->first();
        $year = AcademicYear::query()->where('school_id', $schoolId)->where('is_active', true)->first();
        if ($gudep && $year) {
            $plan = GudepRkag::query()->firstOrCreate([
                'school_id' => $schoolId, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id,
                'title' => 'Contoh RKAG', 'budget_year' => now()->year,
            ]);
            $this->callWith(GudepRkagRevisionSeeder::class, ['plan' => $plan]);
        }
    }
}
