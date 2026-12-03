<?php

namespace Database\Seeders;

use App\Models\Activity;
use App\Models\GudepActivityReport;
use App\Models\ScoutGroup;
use App\Services\GudepActivityReportService;
use App\Support\SchoolContext;
use Illuminate\Database\Seeder;

class GudepActivityReportSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(GudepActivityReportService $service): void
    {
        $schoolId = app(SchoolContext::class)->id();
        if (! app()->environment(['local', 'testing']) || $schoolId === null) {
            return;
        }
        $gudep = ScoutGroup::query()->where('school_id', $schoolId)->first();
        $activity = Activity::query()->where('school_id', $schoolId)->where('activity_type', 'camp')->first();
        if ($gudep && $activity) {
            $report = GudepActivityReport::query()->firstOrNew([
                'school_id' => $schoolId, 'scout_group_id' => $gudep->id, 'activity_id' => $activity->id, 'version' => 1,
            ]);
            if (! $report->exists) {
                $report->fill(['template' => 'camp', 'role' => 'organizer', 'status' => 'draft', 'sections' => $service->sections('camp')]);
                $report->fill(['source_data' => $service->project($activity, $report), 'synced_at' => now()])->save();
            }
        }
    }
}
