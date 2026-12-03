<?php

use App\Livewire\Assessments\Activities\Workspace;
use App\Models\Activity;
use App\Models\ActivityAssessment;
use App\Models\ActivityAssessmentRecap;
use App\Models\ActivityJudge;
use App\Models\School;
use App\Models\User;
use App\Services\ActivityAssessmentWorkspace;
use App\Services\PublicAssessmentService;
use App\Support\SchoolContext;
use Livewire\Livewire;

test('form visibility, partial publication and legacy detail routes are preserved independently', function () {
    [$school, $activity] = publicationActivity();
    $legacy = publicationForm($activity, 'Form Lama');
    $legacy->update(['results_published_at' => now()]);
    $protected = publicationForm($activity, 'Form Tertentu');
    $draft = ActivityAssessment::factory()->special()->create(['school_id' => $school->id, 'activity_id' => $activity->id, 'title' => 'Form Privat']);
    $privateUrl = route('schools.activities.results', [$school, $activity->id, $protected->id]);
    $this->get($privateUrl)->assertNotFound();
    $this->get(route('schools.activities.results', [$school, $activity->id, $legacy->id]))->assertOk()->assertSee('91.00')->assertSee('Kriteria Istimewa');

    $key = 'form:'.$protected->id;
    $screen = Livewire::test(Workspace::class, ['activityId' => $activity->id])
        ->set('tab', 'publication')->assertSee('Pengaturan Publikasi Hasil');
    $screen->set('selectedPublications', [$key, 'form:'.$draft->id])->call('bulkPublication', true)->assertHasErrors('publication');
    expect($protected->fresh()->results_published_at)->toBeNull();
    $screen->set('publicationSettings.'.$key, ['level' => 'rank', 'limit' => 1, 'members' => false])
        ->set('selectedPublications', [$key])->call('bulkPublication', true)->assertHasNoErrors();
    $this->get($privateUrl)->assertOk()->assertSee('Peringkat')->assertSee('Peserta Utama')
        ->assertDontSee('Peserta Kedua')->assertDontSee('91.00')->assertDontSee('Kriteria Istimewa')->assertDontSee('Juri Privat');
    $this->get(route('schools.activities.show', [$school, $activity->id]))->assertSee('Form Lama')->assertSee('Form Tertentu')->assertDontSee('Form Privat');
    $screen->set('selectedPublications', [$key])->call('bulkPublication', false)->assertHasNoErrors();
    $this->get($privateUrl)->assertNotFound();
    expect($legacy->fresh()->results_published_at)->not->toBeNull();
});

test('recap and awards use independently projected snapshots and disappear during correction', function () {
    [$school, $activity] = publicationActivity();
    $form = publicationForm($activity, 'Sumber Privat');
    $recap = publicationRecap($activity, $form);
    $service = app(PublicAssessmentService::class);
    $workspace = app(ActivityAssessmentWorkspace::class);
    $detail = route('schools.activities.show', [$school, $activity->id]);
    $url = route('schools.activities.recap', [$school, $activity->id, $recap->id]);
    $service->setRecapPublished($activity, $recap, 'awards', true, ['level' => 'winners', 'limit' => null, 'members' => false]);
    $this->get($detail)->assertSee('Piala Juara')->assertSee('Peserta Utama')->assertDontSee('91.00')->assertDontSee('Sumber Privat')->assertDontSee('Anggota Privat');
    $this->get($url)->assertNotFound();

    $service->setRecapPublished($activity, $recap, 'recap', true, ['level' => 'criteria', 'limit' => null, 'members' => true]);
    $this->get($url)->assertOk()->assertSee('91.00')->assertSee('Sumber Privat')->assertSee('Kriteria Istimewa')->assertSee('Anggota Privat')->assertDontSee('SENSITIVE-NISN');
    $this->get(route('schools.activities.results', [$school, $activity->id, $form->id]))->assertNotFound();
    $service->setRecapPublished($activity, $recap, 'awards', false);
    $this->get($detail)->assertDontSee('Piala Juara')->assertSee('Juara Umum');
    expect($recap->fresh()->snapshot['awards'])->toHaveCount(1);

    $workspace->reopen($activity, $recap->id, 'Koreksi nilai sumber resmi');
    $this->get($url)->assertNotFound();
    $this->get($detail)->assertSee('sedang dikoreksi')->assertDontSee('Koreksi nilai sumber resmi');
    expect($recap->fresh()->history[0]['snapshot']['rows'][0]['score'])->toBe(91);
    $workspace->finalize($activity, $recap->id);
    expect($recap->fresh()->published_at)->toBeNull()->and($recap->fresh()->awards_published_at)->toBeNull();
});

test('global publications and tenant URLs cannot read a recap from another activity', function () {
    [$school, $schoolActivity] = publicationActivity();
    app(SchoolContext::class)->clear();
    $global = Activity::factory()->publicRegistration()->create();
    $form = publicationForm($global, 'Form Umum');
    $recap = publicationRecap($global, $form);
    app(PublicAssessmentService::class)->setRecapPublished($global, $recap, 'recap', true, ['level' => 'winners', 'limit' => null, 'members' => false]);
    $this->get(route('public.activities.recap', [$global->id, $recap->id]))->assertOk()->assertSee('Peserta Utama')->assertDontSee('91.00');
    $this->get(route('schools.activities.recap', [$school, $schoolActivity->id, $recap->id]))->assertNotFound();
});

test('parent recap respects independent child visibility and scheduled public access', function () {
    [$school, $parent] = publicationActivity();
    $child = Activity::factory()->create(['school_id' => $school->id, 'parent_activity_id' => $parent->id,
        'activity_type' => 'competition', 'is_public' => true, 'status' => 'published']);
    $form = publicationForm($child, 'Rincian Lomba Anak');
    $recap = publicationRecap($parent, $form);
    $service = app(PublicAssessmentService::class);
    $service->setRecapPublished($parent, $recap, 'recap', true, ['level' => 'criteria', 'limit' => null, 'members' => true]);
    $url = route('schools.activities.recap', [$school, $parent->id, $recap->id]);
    $childUrl = route('schools.activities.results', [$school, $child->id, $form->id]);
    $this->get($url)->assertOk()->assertSee('Peserta Utama')->assertDontSee('Rincian Lomba Anak')->assertDontSee('91.00');
    $this->get($childUrl)->assertNotFound();

    $service->setPublished($form, true, ['level' => 'score', 'limit' => null, 'members' => false]);
    $this->get($childUrl)->assertOk()->assertSee('91.00');
    $this->get($url)->assertSee('Rincian Lomba Anak')->assertSee('91.00')->assertDontSee('Kriteria Istimewa')->assertDontSee('Anggota Privat');
    $child->update(['published_at' => now()->addDay()]);
    $this->get($url)->assertOk()->assertDontSee('Rincian Lomba Anak')->assertDontSee('91.00');
    $this->get($childUrl)->assertNotFound();
});

function publicationActivity(): array
{
    $school = School::factory()->create();
    test()->actingAs(User::factory()->create(['system_role' => 'super_admin']))->withSession(['active_school_id' => $school->id]);
    app(SchoolContext::class)->set($school);
    $activity = Activity::factory()->create(['school_id' => $school->id, 'is_public' => true, 'status' => 'published']);

    return [$school, $activity];
}

function publicationForm(Activity $activity, string $title): ActivityAssessment
{
    $form = ActivityAssessment::factory()->special()->published()->create(['school_id' => $activity->school_id, 'activity_id' => $activity->id, 'title' => $title, 'mode' => 'team']);
    $criterion = $form->criteria()->create(['name' => 'Kriteria Istimewa', 'max_score' => 100, 'weight' => 100, 'sort_order' => 1]);
    $first = $form->targets()->create(['participant_name' => 'Peserta Utama']);
    $last = $form->targets()->create(['participant_name' => 'Peserta Kedua']);
    ActivityJudge::factory()->create(['name' => 'Juri Privat', 'school_id' => $activity->school_id, 'activity_assessment_id' => $form->id,
        'scores' => [$first->id => [$criterion->id => 91], $last->id => [$criterion->id => 73]], 'finalized_at' => now()]);

    return $form;
}

function publicationRecap(Activity $activity, ActivityAssessment $form): ActivityAssessmentRecap
{
    $service = app(ActivityAssessmentWorkspace::class);
    $recap = $service->recaps($activity)->create(['school_id' => $activity->school_id, 'activity_id' => $activity->id, 'name' => 'Juara Umum',
        'configuration' => ['forms' => [$form->id => 100], 'method' => 'mean', 'missing' => 'complete',
            'awards' => [['name' => 'Piala Juara', 'count' => 1, 'form' => '', 'criterion' => '', 'recipients' => []]]]]);
    $service->finalize($activity, $recap->id);
    $recap->refresh();
    $snapshot = $recap->snapshot;
    $snapshot['rows'][0]['members'] = [['name' => 'Anggota Privat', 'nisn' => 'SENSITIVE-NISN']];
    $recap->update(['snapshot' => $snapshot]);

    return $recap;
}
