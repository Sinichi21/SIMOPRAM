<?php

use App\Livewire\Journals\Manage;
use App\Models\Activity;
use App\Models\Journal;
use App\Models\School;
use App\Models\User;
use App\Support\AutosaveChanges;
use App\Support\SchoolContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;

function journalUploadActivity(): Activity
{
    $school = School::factory()->create();
    app(SchoolContext::class)->set($school);
    test()->actingAs(User::factory()->create(['system_role' => 'super_admin']))
        ->withSession(['active_school_id' => $school->id]);

    return Activity::factory()->for($school)->create();
}

test('journal autosave creates a draft and rejects conflicting or published edits', function () {
    $activity = journalUploadActivity();
    $scope = AutosaveChanges::scope('journal', $activity->id);
    $description = ['activity_description' => ['base' => '', 'value' => 'Latihan membaca peta.']];
    $component = Livewire::test(Manage::class, ['activityId' => $activity->id]);

    $component->call('autosave', $scope, $activity->id, $description)->assertHasNoErrors()
        ->call('autosave', $scope, $activity->id, $description)->assertHasNoErrors();
    $journal = Journal::query()->sole();
    expect($journal->status)->toBe('draft');
    expect($journal->activity_description)->toBe('Latihan membaca peta.');

    $component->call('autosave', $scope, $activity->id, ['activity_description' => ['base' => '', 'value' => 'Perubahan lama']])
        ->assertReturned(['conflicts' => ['activity_description' => 'Latihan membaca peta.']]);

    $journal->update(['status' => 'published']);
    $component->call('autosave', $scope, $activity->id, ['notes' => ['base' => '', 'value' => 'Catatan']])
        ->assertReturned(['error' => 'Jurnal harus berstatus draft agar dapat disimpan otomatis.']);
    expect($journal->fresh()->notes)->toBeNull();
});

test('journal saves confirmed images and documents once even with a repeated temporary reference', function () {
    Storage::fake('local');
    $activity = journalUploadActivity();

    $component = Livewire::test(Manage::class, ['activityId' => $activity->id])
        ->set('activity_description', 'Latihan membaca peta.')
        ->set('attachments', [UploadedFile::fake()->image('latihan.jpg')]);
    $photo = $component->get('attachments')[0];
    $component->call('_finishUpload', 'attachments', [TemporaryUploadedFile::signPath($photo->getFilename())], false)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('attachments', []);

    $journal = Journal::query()->sole();
    $photo = $journal->attachments()->sole();
    expect($photo->original_name)->toBe('latihan.jpg');
    Storage::disk('local')->assertExists($photo->path);

    Livewire::test(Manage::class, ['activityId' => $activity->id])
        ->set('attachments', [UploadedFile::fake()->create('daftar-hadir.pdf', 20, 'application/pdf')])
        ->call('save')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Lampiran tersimpan');

    expect($journal->attachments()->pluck('original_name')->all())->toEqualCanonicalizing(['latihan.jpg', 'daftar-hadir.pdf']);
    Storage::disk('local')->assertExists($journal->attachments()->pluck('path')->all());
});

test('journal keeps its saved files when a new attachment fails validation', function (string $name, int $size, string $mime, string $rule) {
    Storage::fake('local');
    $activity = journalUploadActivity();
    $component = Livewire::test(Manage::class, ['activityId' => $activity->id])
        ->set('activity_description', 'Latihan membaca peta.')
        ->set('attachments', [UploadedFile::fake()->image('lama.jpg')])
        ->call('save');
    $old = Journal::query()->sole()->attachments()->sole();

    $component->set('attachments', [UploadedFile::fake()->create($name, $size, $mime)])
        ->call('save')
        ->assertHasErrors(['attachments.0' => $rule]);

    expect(Journal::query()->sole()->attachments()->sole()->id)->toBe($old->id);
    Storage::disk('local')->assertExists($old->path);
})->with([
    'unsupported MIME' => ['surat.pdf', 20, 'text/html', 'mimes'],
    'above journal limit' => ['surat.pdf', 8193, 'application/pdf', 'max'],
]);

test('journal can remove a temporary file and delete a saved file independently', function () {
    Storage::fake('local');
    $activity = journalUploadActivity();
    $component = Livewire::test(Manage::class, ['activityId' => $activity->id])
        ->set('activity_description', 'Latihan membaca peta.')
        ->set('attachments', [UploadedFile::fake()->image('simpan.jpg'), UploadedFile::fake()->image('hapus.jpg')]);
    $temporary = $component->get('attachments')[1];

    $component->call('_removeUpload', 'attachments', $temporary->getFilename())
        ->call('save')
        ->assertHasNoErrors();
    $saved = Journal::query()->sole()->attachments()->sole();
    expect($saved->original_name)->toBe('simpan.jpg');

    $component->call('deleteAttachment', $saved->id);
    $this->assertModelMissing($saved);
    Storage::disk('local')->assertMissing($saved->path);
});

test('journal rejects a temporary upload which has expired', function () {
    Storage::fake('local');
    $activity = journalUploadActivity();

    $component = Livewire::test(Manage::class, ['activityId' => $activity->id])
        ->set('activity_description', 'Latihan membaca peta.')
        ->set('attachments', [UploadedFile::fake()->image('kedaluwarsa.jpg')]);
    $component->get('attachments')[0]->delete();

    expect(fn () => $component->instance()->save())->toThrow(ValidationException::class, 'File sementara tidak tersedia.');
    $this->assertDatabaseCount('journals', 0);
});

test('saved journal attachments require school scope and view permission', function () {
    Storage::fake('local');
    $activity = journalUploadActivity();
    Livewire::test(Manage::class, ['activityId' => $activity->id])
        ->set('activity_description', 'Latihan membaca peta.')
        ->set('attachments', [UploadedFile::fake()->image('latihan.jpg')])
        ->call('save');
    $file = Journal::query()->sole()->attachments()->sole();
    $url = route('journals.attachments.show', $file);

    $this->get($url)->assertOk();

    $other = School::factory()->create();
    $this->withSession(['active_school_id' => $other->id])->get($url)->assertNotFound();

    $student = User::factory()->create(['system_role' => 'student']);
    $student->schoolMemberships()->create(['school_id' => $activity->school_id, 'is_active' => true, 'joined_at' => today()]);
    $this->actingAs($student)->withSession(['active_school_id' => $activity->school_id])->get($url)->assertForbidden();
});
