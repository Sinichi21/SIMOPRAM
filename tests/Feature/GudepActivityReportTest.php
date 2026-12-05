<?php

use App\Livewire\Activities\GudepActivityReportEditor;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\ActivityEntry;
use App\Models\ActivityRegistration;
use App\Models\GudepActivityReport;
use App\Models\GudepCashEntry;
use App\Models\GudepFinancialReport;
use App\Models\School;
use App\Models\ScoutGroup;
use App\Models\User;
use App\Support\AutosaveChanges;
use App\Support\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function specialLpjContext(): array
{
    $school = School::factory()->create();
    app(SchoolContext::class)->set($school);
    setPermissionsTeamId($school->id);
    $gudep = ScoutGroup::query()->create(['school_id' => $school->id, 'name' => 'Gudep Pesta Siaga']);
    $year = AcademicYear::factory()->create(['school_id' => $school->id]);
    $activity = Activity::factory()->create([
        'school_id' => $school->id, 'academic_year_id' => $year->id, 'activity_type' => 'camp',
        'routine_session_no' => null, 'title' => 'Pesta Siaga',
    ]);

    return [$school, $gudep, $year, $activity];
}

test('activity report autosaves sanitized section narrative while keeping draft and section status', function () {
    [$school, , , $activity] = specialLpjContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    $screen = Livewire::test(GudepActivityReportEditor::class, ['activity' => $activity->id])
        ->call('createReport')->assertHasNoErrors();
    $report = GudepActivityReport::query()->sole();
    $scope = AutosaveChanges::scope('activity-lpj', $report->id);

    $screen->call('autosave', $scope, 0, ['narrative' => ['base' => '', 'value' => '<p>Narasi</p><script>alert(1)</script>']])
        ->assertSet('narrative', '<p>Narasi</p>');

    expect($report->fresh()->sections[0]['narrative'])->toBe('<p>Narasi</p>');
    expect($report->fresh()->sections[0]['status'])->toBe($report->sections[0]['status']);
    expect($report->fresh()->status)->toBe('draft');
});

test('special activity report preserves manual text through source sync and approves activities without spending', function () {
    [$school, $gudep, $year, $activity] = specialLpjContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    Storage::fake('local');
    $screen = Livewire::test(GudepActivityReportEditor::class, ['activity' => $activity->id])
        ->set('template', 'scout_party')->call('createReport')->assertHasNoErrors()
        ->assertSee('Barung, permainan, dan tantangan taman')
        ->call('changeStatus', 'submit')->assertHasErrors('report')
        ->call('selectSection', 2)->set('narrative', '<p>Tujuan <strong>manual</strong></p><script>alert(2)</script>')
        ->set('sectionStatus', 'complete')->call('saveSection')->assertHasNoErrors();
    $activity->update(['title' => 'Pesta Siaga Diperbarui']);
    $screen->call('syncSources')->assertSee('Pesta Siaga Diperbarui')->assertSet('narrative', '<p>Tujuan <strong>manual</strong></p>');

    foreach ([0, 1, 3, 4, 5, 6, 7] as $section) {
        $screen->call('selectSection', $section)->set('narrative', 'Catatan kegiatan.')
            ->set('sectionStatus', 'complete')->call('saveSection')->assertHasNoErrors();
    }
    $screen->call('changeStatus', 'submit')->assertHasNoErrors()
        ->call('changeStatus', 'approve')->assertHasNoErrors()->call('exportPreview')->assertFileDownloaded('pratinjau-lpj-kegiatan.pdf')
        ->call('publish')->assertRedirect();
    $report = GudepActivityReport::query()->firstOrFail();
    expect($report->status)->toBe('approved')->and($report->officialDocument->hasArchivedPdf())->toBeTrue();
    $activity->update(['title' => 'Judul setelah terbit']);
    expect($report->fresh()->snapshot['data']['identity']['title'])->toBe('Pesta Siaga Diperbarui')
        ->and($report->snapshot['finance'])->toBeNull();
    $this->assertDatabaseCount('gudep_cash_entries', 0);
});

test('delegation report scopes participants and uses only an approved financial report from the same activity', function () {
    [$school, $gudep, $year, $activity] = specialLpjContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    $foreignSchool = School::factory()->create();
    $entry = ActivityEntry::factory()->create(['activity_id' => $activity->id, 'validation_status' => 'validated', 'status' => 'active']);
    ActivityRegistration::factory()->create(['activity_id' => $activity->id, 'entry_id' => $entry->id, 'origin_school_id' => $school->id, 'name' => 'Delegasi Gudep']);
    ActivityRegistration::factory()->create(['activity_id' => $activity->id, 'entry_id' => $entry->id, 'origin_school_id' => $foreignSchool->id, 'name' => 'Peserta luar']);
    $screen = Livewire::test(GudepActivityReportEditor::class, ['activity' => $activity->id])
        ->set('role', 'delegate')->call('createReport')->assertHasNoErrors()->assertSee('Delegasi atau Keikutsertaan Lomba');
    $report = GudepActivityReport::query()->firstOrFail();
    expect(array_column($report->source_data['execution']['participants'], 'name'))->toBe(['Delegasi Gudep']);
    $financialReport = GudepFinancialReport::factory()->create([
        'school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id,
        'activity_id' => $activity->id, 'kind' => 'activity', 'status' => 'approved', 'snapshot' => ['totals' => ['income' => 100000, 'expense' => 90000]],
    ]);
    GudepCashEntry::query()->create([
        'school_id' => $school->id, 'scout_group_id' => $gudep->id, 'academic_year_id' => $year->id, 'activity_id' => $activity->id,
        'occurred_at' => $year->start_date, 'category' => 'Transportasi', 'description' => 'Biaya delegasi', 'direction' => 'expense', 'amount' => 90000, 'status' => 'posted',
    ]);
    $sections = array_map(fn ($section) => array_replace($section, ['status' => 'complete']), $report->sections);
    $report->update(['sections' => $sections]);
    $screen->call('changeStatus', 'submit')->assertHasErrors('report')
        ->set('financialReportId', $financialReport->id)->call('saveFinance')->assertHasNoErrors()
        ->call('changeStatus', 'submit')->assertHasNoErrors();
    expect($report->fresh()->snapshot['finance']['totals']['expense'])->toBe(90000);
});

test('special activity report route excludes routine practice and activities from another school', function () {
    [$school, $gudep, $year, $activity] = specialLpjContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    $regular = Activity::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
    $foreign = Activity::factory()->create(['school_id' => School::factory()->create()->id, 'activity_type' => 'camp']);
    $this->get(route('activities.special-reports', $activity))->assertOk();
    $this->get(route('activities.special-reports', $regular))->assertNotFound();
    $this->get(route('activities.special-reports', $foreign))->assertNotFound();
});

test('parent activity LPJ deduplicates participants and snapshots child report references', function () {
    [$school, $gudep, $year, $parent] = specialLpjContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    $child = Activity::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'parent_activity_id' => $parent->id,
        'activity_type' => 'camp', 'routine_session_no' => null, 'title' => 'Pos Pilihan']);
    $user = User::factory()->create();
    foreach ([$parent, $child] as $source) {
        $entry = ActivityEntry::factory()->create(['activity_id' => $source->id, 'validation_status' => 'validated', 'status' => 'active']);
        ActivityRegistration::factory()->create(['activity_id' => $source->id, 'entry_id' => $entry->id, 'user_id' => $user->id, 'name' => 'Peserta Bersama']);
    }
    $related = GudepActivityReport::factory()->create(['school_id' => $school->id, 'scout_group_id' => $gudep->id, 'activity_id' => $child->id, 'version' => 2, 'status' => 'approved']);
    $screen = Livewire::test(GudepActivityReportEditor::class, ['activity' => $parent->id])->call('createReport')
        ->set('activityScope', 'all')->call('syncSources')->assertHasNoErrors();
    $report = GudepActivityReport::query()->where('activity_id', $parent->id)->firstOrFail();
    expect($report->subactivity_ids)->toBe([$child->id])
        ->and(array_column($report->source_data['execution']['participants'], 'name'))->toBe(['Peserta Bersama'])
        ->and($report->source_data['related_reports'][0])->toMatchArray(['id' => $related->id, 'activity_id' => $child->id, 'version' => 2]);
    $report->update(['sections' => array_map(fn (array $section) => array_replace($section, ['status' => 'complete']), $report->sections)]);
    $screen->call('changeStatus', 'submit')->assertHasNoErrors()->call('changeStatus', 'approve')->assertHasNoErrors();
    $related->update(['version' => 3]);
    expect($report->fresh()->snapshot['data']['related_reports'][0]['version'])->toBe(2);
});

test('tenant activity templates copy structure without prior narratives and can be deactivated', function () {
    [$school, $gudep, $year, $activity] = specialLpjContext();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    $editor = Livewire::test(GudepActivityReportEditor::class, ['activity' => $activity->id])
        ->call('createReport')->assertHasNoErrors()
        ->set('customTitle', 'Logistik tambahan')->set('customRequired', true)->call('addSection')
        ->set('narrative', 'Narasi rahasia milik kegiatan sumber')->set('sectionStatus', 'complete')->call('saveSection')
        ->set('templateName', 'Format Sekolah')->call('saveTemplate')->assertHasNoErrors();
    $template = DB::table('gudep_activity_report_templates')->first();
    $sections = json_decode($template->sections, true);
    expect(collect($sections)->last())->toMatchArray(['title' => 'Logistik tambahan', 'required' => true, 'narrative' => '', 'status' => 'empty']);

    $otherActivity = Activity::factory()->create([
        'school_id' => $school->id, 'academic_year_id' => $year->id, 'activity_type' => 'camp', 'routine_session_no' => null,
    ]);
    Livewire::test(GudepActivityReportEditor::class, ['activity' => $otherActivity->id])
        ->set('template', 'school:'.$template->id)->call('createReport')->assertHasNoErrors()
        ->assertSee('Logistik tambahan')->assertDontSee('Narasi rahasia milik kegiatan sumber');
    $editor->call('close')->call('toggleTemplate', $template->id)->assertHasNoErrors()->assertSee('Aktifkan');
    expect((bool) DB::table('gudep_activity_report_templates')->value('is_active'))->toBeFalse();
});
