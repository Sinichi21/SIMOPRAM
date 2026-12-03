<?php

use App\Livewire\Administration\GudepRkag;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\GudepCashEntry;
use App\Models\GudepProgramSheet;
use App\Models\GudepRkag as Plan;
use App\Models\ReportVerification;
use App\Models\School;
use App\Models\ScoutGroup;
use App\Models\User;
use App\Services\GudepRkagService;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

function rkagContext(): array
{
    $school = School::factory()->create();
    app(SchoolContext::class)->set($school);
    setPermissionsTeamId($school->id);
    $gudep = ScoutGroup::query()->create(['school_id' => $school->id, 'name' => 'Gudep Anggaran']);
    $year = AcademicYear::factory()->create([
        'school_id' => $school->id, 'name' => '2026/2027', 'start_date' => '2026-07-01', 'end_date' => '2027-06-30',
    ]);

    return [$school, $gudep, $year];
}

test('planned subactivity shares divide a parent budget without increasing its approval total', function () {
    [$school, $gudep, $year] = rkagContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    $attributes = ['school_id' => $school->id, 'academic_year_id' => $year->id, 'activity_type' => 'camp', 'routine_session_no' => null];
    $parent = Activity::factory()->create($attributes);
    $child = Activity::factory()->create($attributes + ['parent_activity_id' => $parent->id, 'title' => 'Pos RKAG']);
    $unrelated = Activity::factory()->create($attributes);
    $plan = Plan::factory()->create(['school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id]);
    $plan->revisions()->create(['version' => 1, 'entries' => []]);

    $screen = Livewire::test(GudepRkag::class)->call('openPlan', $plan->id)->call('addEntry')
        ->set('entries.0.description', 'Biaya kegiatan induk')->set('entries.0.activity_id', $parent->id)->call('addComponent', 0)
        ->set('entries.0.components.0.description', 'Perlengkapan')->set('entries.0.components.0.unit_price', 100000)
        ->set('entries.0.subactivity_allocations', [$unrelated->id => 40000])->call('save')->assertHasErrors('entries.0.subactivity_allocations')
        ->set('entries.0.subactivity_allocations', [$child->id => 120000])->call('save')->assertHasErrors('entries.0.subactivity_allocations')
        ->set('entries.0.subactivity_allocations', [$child->id => 40000])->call('save')->assertHasNoErrors()
        ->call('changeStatus', 'submit')->assertHasNoErrors()->call('changeStatus', 'approve')->assertHasNoErrors();

    $revision = $plan->revisions()->firstOrFail();
    expect($revision->planned_expense)->toBe(100000)
        ->and($revision->entries[0]['subactivity_labels'][$child->id])->toBe('Pos RKAG')
        ->and(GudepRkagService::budgetForScope($revision->entries[0], [$child->id]))->toBe(40000)
        ->and(GudepRkagService::budgetForScope($revision->entries[0], [$parent->id]))->toBe(60000)
        ->and(GudepRkagService::budgetForScope($revision->entries[0], [$parent->id, $child->id]))->toBe(100000);
});

test('rkag imports a selected program item and keeps approved budget history through revision and publication', function () {
    [$school, $gudep, $year] = rkagContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))
        ->withSession(['active_school_id' => $school->id]);
    Storage::fake('local');
    $program = GudepProgramSheet::query()->create([
        'school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id,
        'kind' => 'annual', 'title' => 'Agenda Tahunan', 'entries' => [[
            'key' => 'persami', 'description' => 'Persami', 'finance_type' => 'expense',
            'rkag_lines' => [['description' => 'Konsumsi', 'volume' => 10, 'unit' => 'orang', 'unit_price' => 20000]],
        ]],
    ]);

    $screen = Livewire::test(GudepRkag::class)
        ->set('creating', true)->set('title', 'RKAG Persami')
        ->set('scoutGroupId', $gudep->id)->set('budgetYear', 2026)
        ->call('createPlan')->assertHasNoErrors()
        ->set('programId', $program->id)->set('programEntryIndex', 0)
        ->call('importProgram')->assertSet('entries.0.description', 'Persami')
        ->call('importProgram')->assertHasErrors('programEntryIndex')
        ->set('entries.0.components.0.frequency', 2)
        ->set('entries.0.amount', 99)
        ->call('save')->assertHasNoErrors();
    $plan = Plan::query()->firstOrFail();

    expect($plan->latestRevision->planned_expense)->toBe(400000)
        ->and($plan->latestRevision->entries[0]['program_id'])->toBe($program->id);
    $screen->call('preview', 1)->assertFileDownloaded('pratinjau-rkag.pdf')
        ->call('exportExcel', 1)->assertFileDownloaded("rkag-{$plan->id}-v1.xlsx")
        ->call('changeStatus', 'submit')->assertHasNoErrors()
        ->call('changeStatus', 'approve')->assertHasNoErrors();
    $screen->call('publish', 1)->assertRedirect();
    $archive = ReportVerification::query()->where('document_type', 'gudep_rkag')->firstOrFail();

    Livewire::test(GudepRkag::class)->call('openPlan', $plan->id)
        ->set('reason', 'Penyesuaian jumlah peserta')
        ->call('changeStatus', 'revise')->assertHasNoErrors()
        ->set('entries.0.components.0.volume', 12)
        ->call('save')->assertHasNoErrors();

    expect($plan->revisions()->where('version', 1)->first()->planned_expense)->toBe(400000)
        ->and($plan->fresh()->latestRevision->planned_expense)->toBe(480000)
        ->and($plan->fresh()->approvedRevision->officialDocument->id)->toBe($archive->id);
    $this->assertDatabaseCount('gudep_cash_entries', 0);
    $this->get(route('finance.rkag'))->assertOk()->assertSee('RKAG Persami');
});

test('rkag requires approval permission and hides plans belonging to another tenant', function () {
    [$school, $gudep, $year] = rkagContext();
    $operator = User::factory()->create();
    foreach (['gudep.finance.view', 'gudep.finance.manage'] as $permission) {
        $operator->givePermissionTo(Permission::findOrCreate($permission));
    }
    $this->actingAs($operator)->withSession(['active_school_id' => $school->id]);
    $plan = Plan::factory()->create(['school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id]);
    $plan->revisions()->create(['version' => 1, 'status' => 'submitted', 'entries' => []]);
    $foreignSchool = School::factory()->create();
    $foreignPlan = Plan::factory()->create(['school_id' => $foreignSchool->id]);

    expect(fn () => Livewire::test(GudepRkag::class)->call('openPlan', $foreignPlan->id))
        ->toThrow(ModelNotFoundException::class);
    Livewire::test(GudepRkag::class)->call('openPlan', $plan->id)->call('changeStatus', 'approve')->assertForbidden();
    expect($plan->latestRevision->status)->toBe('submitted');
});

test('rkag deducts posted reversals and blocks a revision reducing budget below posted realization', function () {
    [$school, $gudep, $year] = rkagContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))
        ->withSession(['active_school_id' => $school->id]);
    $plan = Plan::factory()->create(['school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id]);
    $activity = Activity::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
    $line = ['description' => 'Transportasi', 'volume' => 1, 'unit' => 'paket', 'unit_price' => 150000, 'subtotal' => 150000];
    $entries = [[
        'direction' => 'expense', 'description' => 'Transportasi', 'activity_id' => $activity->id,
        'funding_source' => null, 'category' => null, 'amount' => 150000, 'components' => [$line],
    ]];
    $plan->revisions()->create(['version' => 1, 'status' => 'approved', 'entries' => $entries, 'planned_expense' => 150000]);
    $cashAttributes = [
        'school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id,
        'activity_id' => $activity->id, 'occurred_at' => '2026-10-01', 'category' => 'Transportasi', 'description' => 'Bukti transportasi',
    ];
    GudepCashEntry::query()->create($cashAttributes + ['direction' => 'expense', 'amount' => 100000, 'status' => 'posted']);
    $reversed = GudepCashEntry::query()->create($cashAttributes + ['direction' => 'expense', 'amount' => 25000, 'status' => 'posted']);
    GudepCashEntry::query()->create($cashAttributes + ['direction' => 'income', 'amount' => 25000, 'status' => 'posted', 'reversal_of_id' => $reversed->id]);
    GudepCashEntry::query()->create($cashAttributes + ['direction' => 'expense', 'amount' => 40000, 'status' => 'draft']);

    Livewire::test(GudepRkag::class)->call('openPlan', $plan->id)->assertSee('Rp100.000')->assertSee('Rp50.000')
        ->set('reason', 'Kurangi biaya transportasi')->call('changeStatus', 'revise')
        ->set('entries.0.components.0.unit_price', 90000)->call('save')
        ->call('changeStatus', 'submit')->call('changeStatus', 'approve')->assertHasErrors('entries');
    expect($plan->latestRevision->status)->toBe('submitted')
        ->and($plan->approvedRevision->version)->toBe(1);
});
