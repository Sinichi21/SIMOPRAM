<?php

use App\Jobs\SendActivityAssessmentNotice;
use App\Livewire\Assessments\Activities\Workspace;
use App\Livewire\Reports\PublishedDocuments\Index as PublishedDocuments;
use App\Models\Activity;
use App\Models\ActivityAssessment;
use App\Models\ActivityEntry;
use App\Models\ActivityJudge;
use App\Models\LetterField;
use App\Models\LetterType;
use App\Models\ReportVerification;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Notifications\ActivityAssessmentNotice;
use App\Services\ActivityAssessmentNotices;
use App\Services\ActivityAssessmentWorkspace;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

test('five forms isolate scores and duplication copies the roster and criteria only', function () {
    $activity = workspaceActivity();
    $student = Student::factory()->create(['school_id' => $activity->school_id]);
    $forms = ActivityAssessment::factory()->count(5)->special()->published()->create(['activity_id' => $activity->id, 'school_id' => $activity->school_id]);
    foreach ($forms as $index => $form) {
        workspaceScore($form, $student, $index * 20);
    }

    Livewire::test(Workspace::class, ['activityId' => $activity->id])
        ->assertSee('Daftar form')->assertSee('5/5 form selesai')
        ->set('duplicateId', $forms[0]->id)->set('duplicateTitle', 'Form salinan')->call('duplicate')->assertHasNoErrors();
    $copy = ActivityAssessment::query()->where('title', 'Form salinan')->sole();
    expect($copy->status)->toBe('draft')
        ->and($copy->criteria()->count())->toBe(1)
        ->and($copy->targets()->sole()->student_id)->toBe($student->id)
        ->and($copy->targets()->sole()->scores()->count())->toBe(0)
        ->and($copy->judges()->count())->toBe(0)
        ->and($copy->results_published_at)->toBeNull();
});

test('weighted recap distinguishes zero and drafts, keeps shared ranks and freezes corrections', function () {
    $activity = workspaceActivity();
    $activity->update(['is_public' => true, 'status' => 'published']);
    $schoolId = $activity->school_id;
    $forms = ActivityAssessment::factory()->count(2)->special()->published()->create(['activity_id' => $activity->id, 'school_id' => $schoolId]);
    $students = Student::factory()->count(3)->create(['school_id' => $schoolId]);
    workspaceScore($forms[0], $students[0], 0);
    workspaceScore($forms[0], $students[1], 50);
    workspaceScore($forms[0], $students[2], 50);
    workspaceScore($forms[1], $students[1], 100);
    workspaceScore($forms[1], $students[2], 100);
    $draft = ActivityJudge::factory()->create(['school_id' => $schoolId, 'activity_assessment_id' => $forms[1]->id]);
    $service = app(ActivityAssessmentWorkspace::class);
    $configuration = [
        'forms' => [$forms[0]->id => 25, $forms[1]->id => 75], 'method' => 'weighted', 'missing' => 'complete',
        'awards' => [['name' => 'Juara', 'count' => 2, 'form' => '', 'criterion' => '', 'recipients' => []]],
    ];
    $preview = $service->calculate($activity, $configuration);
    expect(collect($preview['rows'])->firstWhere('student_id', $students[0]->id)['scores'][$forms[0]->id])->toEqual(0);
    expect(collect($preview['rows'])->pluck('rank')->filter())->toBeEmpty();
    expect(fn () => $service->calculate($activity, $configuration, true))->toThrow(ValidationException::class);
    $draft->update(['revoked_at' => now()]);
    $recap = $service->recaps($activity)->create(['activity_id' => $activity->id, 'school_id' => $schoolId, 'name' => 'Juara Umum', 'configuration' => $configuration]);
    $service->finalize($activity, $recap->id);
    $snapshot = $recap->fresh()->snapshot;
    expect(array_column($snapshot['rows'], 'rank'))->toBe([1, 1, null])
        ->and($snapshot['rows'][0]['score'])->toEqual(87.5)
        ->and($snapshot['awards'][0]['winners'])->toHaveCount(2);

    $wizard = Livewire::withQueryParams(['assessmentRecap' => $recap->id, 'award' => 0, 'winner' => $snapshot['rows'][0]['key']])->test(PublishedDocuments::class)
        ->assertSet('bulkStep', 1)->assertSet('registry.title', 'Juara')->assertSet('assessmentSource.id', $recap->id);
    Livewire::withQueryParams(['assessmentRecap' => $recap->id, 'award' => 0, 'winner' => 'all'])->test(PublishedDocuments::class)
        ->assertSet('bulkStep', 1)->assertSet('assessmentSource.winner', '2 penerima')->assertSet('bulkMode', 'individual');
    expect(ReportVerification::query()->count())->toBe(0);
    $wizard->set('registry.type_id', LetterType::query()->where('code', '03')->sole()->id)
        ->set('registry.field_id', LetterField::query()->where('code', 'C')->sole()->id)
        ->set('signatories.0.name', 'Pembina Kegiatan')->set('signatories.0.position', 'Ketua')
        ->call('nextBulkStep')->call('nextBulkStep')->assertSet('bulkStep', 3)
        ->call('saveBulk', 'issued')->assertHasNoErrors();
    $document = ReportVerification::query()->sole();
    $checksum = $document->snapshot_checksum;
    expect($document->metadata['assessment_recap']['id'])->toBe($recap->id);

    $public = route('schools.activities.recap', [$activity->school, $activity->id, $recap->id]);
    $this->get($public)->assertNotFound();
    Livewire::test(Workspace::class, ['activityId' => $activity->id])->call('selectRecap', $recap->id)->call('publishRecap', true)->assertHasNoErrors();
    $this->get($public)->assertOk()->assertSee('Juara Umum')->assertSee('87.50')->assertDontSee($snapshot['rows'][0]['key']);

    $service->reopen($activity, $recap->id, 'Perbaikan data hasil');
    expect($recap->fresh()->snapshot)->toBeNull()
        ->and($recap->fresh()->history[0]['snapshot'])->toBe($snapshot);
    expect($document->fresh()->snapshot_checksum)->toBe($checksum);
    $this->get(route('reports.verify', $document->code))->assertOk();
    $this->get($public)->assertNotFound();
    Livewire::test(Workspace::class, ['activityId' => $activity->id])->set('tab', 'recaps')
        ->call('selectRecap', $recap->id)->assertSee('Riwayat finalisasi')->assertSee('Juara Umum');
});

test('validated imports use entry identities and reject entries from another activity', function () {
    $activity = workspaceActivity();
    $form = ActivityAssessment::factory()->special()->create(['activity_id' => $activity->id, 'school_id' => $activity->school_id, 'mode' => 'individual']);
    $entry = ActivityEntry::factory()->create(['activity_id' => $activity->id, 'validation_status' => 'validated', 'name' => 'Peserta Pendaftaran']);
    $other = ActivityEntry::factory()->create(['validation_status' => 'validated']);
    $screen = Livewire::test(Workspace::class, ['activityId' => $activity->id])->call('selectImportForm', $form->id)
        ->assertSee('Peserta Pendaftaran')->set('entryIds', [$other->id])->call('importParticipants')->assertHasErrors('workspace')
        ->set('entryIds', [$entry->id])->call('importParticipants')->assertHasNoErrors();
    $target = $form->targets()->sole();
    expect(app(ActivityAssessmentWorkspace::class)->identity($target))->toBe('entry:'.$entry->id);
    $screen->call('selectImportForm', $form->id)->set('entryIds', [$entry->id])->call('importParticipants')->assertHasNoErrors();
    expect($form->targets()->count())->toBe(1);
});

test('manual roster mapping uses target identity and notice retries are idempotent', function () {
    $activity = workspaceActivity();
    $activity->update(['created_by' => auth()->id()]);
    auth()->user()->schoolMemberships()->create(['school_id' => $activity->school_id, 'is_active' => true]);
    $forms = ActivityAssessment::factory()->count(2)->special()->published()->create(['activity_id' => $activity->id, 'school_id' => $activity->school_id]);
    $targets = $forms->map(fn (ActivityAssessment $form) => $form->targets()->create(['participant_name' => 'Nama Sama']));
    $service = app(ActivityAssessmentWorkspace::class);
    $configuration = ['forms' => [$forms[0]->id => 25, $forms[1]->id => 75], 'method' => 'weighted', 'missing' => 'complete'];
    expect($service->calculate($activity, $configuration)['rows'])->toHaveCount(2);
    $configuration['mapping'] = [$targets[1]->id => $targets[0]->id];
    expect($service->calculate($activity, $configuration)['rows'])->toHaveCount(1);

    $judge = ActivityJudge::factory()->create(['school_id' => $activity->school_id, 'activity_assessment_id' => $forms[0]->id]);
    $job = new SendActivityAssessmentNotice('activity_judge.invited', ActivityJudge::class, $judge->id, $activity->school_id, null);
    $job->handle(app(SchoolContext::class), app(ActivityAssessmentNotices::class));
    $job->handle(app(SchoolContext::class), app(ActivityAssessmentNotices::class));
    expect(auth()->user()->notifications()->where('type', ActivityAssessmentNotice::class)->count())->toBe(1);
});

test('forms and rekap cannot be loaded from a different activity or tenant', function () {
    $activity = workspaceActivity();
    $foreign = Activity::factory()->create();
    $form = ActivityAssessment::factory()->special()->create(['school_id' => $foreign->school_id, 'activity_id' => $foreign->id]);
    $service = app(ActivityAssessmentWorkspace::class);
    expect(fn () => $service->calculate($activity, ['forms' => [$form->id => 100], 'method' => 'mean', 'missing' => 'complete']))
        ->toThrow(ValidationException::class);
    $this->get(route('activity-assessments.workspace', $foreign->id))->assertNotFound();
});

test('parent recap uses original child forms once and combines only stable participant identities', function () {
    $parent = workspaceActivity();
    $child = Activity::factory()->create(['school_id' => $parent->school_id, 'parent_activity_id' => $parent->id, 'activity_type' => 'competition', 'title' => 'Subkegiatan Teknik']);
    $secondChild = Activity::factory()->create(['school_id' => $parent->school_id, 'parent_activity_id' => $parent->id, 'activity_type' => 'competition', 'title' => 'Subkegiatan Ketangkasan']);
    [$own, $first, $second] = collect([$parent, $child, $secondChild])->map(fn ($activity) => ActivityAssessment::factory()->special()->published()->create([
        'school_id' => $parent->school_id, 'activity_id' => $activity->id,
    ]))->all();
    [$shared, $partial, $excluded] = Student::factory()->count(3)->create(['school_id' => $parent->school_id, 'name' => 'Nama Sama'])->all();
    workspaceScore($own, $shared, 0);
    workspaceScore($first, $shared, 80);
    workspaceScore($second, $shared, 100);
    workspaceScore($first, $partial, 70);
    workspaceScore($second, $excluded, 100);

    $screen = Livewire::test(Workspace::class, ['activityId' => $parent->id])->assertSee('Subkegiatan Teknik')->assertSee('Subkegiatan Ketangkasan');
    $screen->set('formScope', (string) $child->id)->assertSee($first->title)->assertDontSee($second->title);
    $screen->call('newRecap')->set('name', 'Juara Master')->set('missing', 'available')
        ->set('selectedForms', [$own->id, $first->id, $first->id])->call('saveRecap')->assertHasErrors('selectedForms.1')
        ->set('selectedForms', [$own->id, $first->id, $second->id])->set('disqualified', ['student:'.$excluded->id])
        ->call('saveRecap')->assertHasNoErrors()->call('finalize')->assertHasNoErrors();

    $snapshot = app(ActivityAssessmentWorkspace::class)->recaps($parent)->firstOrFail()->snapshot;
    $rows = collect($snapshot['rows'])->keyBy('student_id');
    expect($snapshot['forms'][$first->id]['activity_id'])->toBe($child->id)
        ->and($first->fresh()->activity_id)->toBe($child->id)
        ->and($rows->count())->toBe(3)
        ->and($rows[$shared->id]['scores'][$own->id])->toEqual(0)
        ->and($rows[$shared->id]['score'])->toEqual(60)
        ->and($rows[$partial->id]['source_status'][$own->id])->toBe('absent')
        ->and($rows[$partial->id]['score'])->toEqual(70)
        ->and($rows[$excluded->id]['rank'])->toBeNull();
    $this->assertDatabaseCount('activity_assessments', 3);
});

test('a delegate on the global parent sees only children assigned independently', function () {
    $user = User::factory()->create(['is_active' => true]);
    $this->actingAs($user);
    app(SchoolContext::class)->clear();
    $parent = Activity::factory()->publicRegistration()->create();
    $child = Activity::factory()->publicRegistration()->create(['parent_activity_id' => $parent->id, 'title' => 'Subkegiatan Diberi Akses']);
    $private = Activity::factory()->publicRegistration()->create(['parent_activity_id' => $parent->id, 'title' => 'Subkegiatan Tanpa Akses']);
    foreach ([$parent, $child] as $source) {
        $source->delegates()->create(['user_id' => $user->id, 'requested_by' => $user->id, 'status' => 'approved']);
    }
    foreach ([$child, $private] as $source) {
        ActivityAssessment::factory()->special()->create(['school_id' => null, 'activity_id' => $source->id, 'title' => $source->title]);
    }

    Livewire::test(Workspace::class, ['activityId' => $parent->id, 'global' => true])
        ->assertSee('Subkegiatan Diberi Akses')->assertDontSee('Subkegiatan Tanpa Akses');
});

test('global results can only enter the document workspace of the organizer school', function () {
    $schoolActivity = workspaceActivity();
    $school = app(SchoolContext::class)->school();
    app(SchoolContext::class)->clear();
    $activity = Activity::factory()->publicRegistration()->create(['organizer_school_id' => $schoolActivity->school_id]);
    app(SchoolContext::class)->set($school);
    $service = app(ActivityAssessmentWorkspace::class);
    $recap = $service->recaps($activity)->create(['school_id' => null, 'activity_id' => $activity->id, 'name' => 'Rekap Umum', 'configuration' => []]);
    expect($service->issuanceRecap($recap->id, $schoolActivity->school_id)->id)->toBe($recap->id);

    $otherSchool = School::factory()->create();
    app(SchoolContext::class)->set($otherSchool);
    expect(fn () => $service->issuanceRecap($recap->id, $otherSchool->id))->toThrow(ModelNotFoundException::class);
});

function workspaceActivity(): Activity
{
    $school = School::factory()->create();
    test()->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    app(SchoolContext::class)->set($school);

    return Activity::factory()->create(['school_id' => $school->id]);
}

function workspaceScore(ActivityAssessment $form, Student $student, int $score): void
{
    $criterion = $form->criteria()->first() ?? $form->criteria()->create(['name' => 'Teknik', 'weight' => 100, 'max_score' => 100, 'sort_order' => 1]);
    $target = $form->targets()->create(['student_id' => $student->id]);
    $judge = $form->judges()->first() ?? ActivityJudge::factory()->create([
        'school_id' => $form->school_id, 'activity_assessment_id' => $form->id,
    ]);
    $judge->update(['scores' => ($judge->scores ?? []) + [$target->id => [$criterion->id => $score]], 'finalized_at' => now()]);
}
