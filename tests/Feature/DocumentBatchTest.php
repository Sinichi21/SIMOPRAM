<?php

use App\Livewire\Letters\DocumentTypes;
use App\Livewire\Reports\PublishedDocuments\Index;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\ActivityEntry;
use App\Models\ActivityRegistration;
use App\Models\Classroom;
use App\Models\Coach;
use App\Models\DocumentBatch;
use App\Models\LetterField;
use App\Models\LetterType;
use App\Models\Person;
use App\Models\ReportVerification;
use App\Models\School;
use App\Models\SchoolDocumentSetting;
use App\Models\ScoutGroup;
use App\Models\ScoutLevel;
use App\Models\ScoutUnit;
use App\Models\Semester;
use App\Models\Student;
use App\Models\User;
use App\Services\BulkDocumentRegistry;
use App\Services\LetterAdministrationBootstrapService;
use App\Support\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $school = School::factory()->create();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))
        ->withSession(['active_school_id' => $school->id]);
    app(SchoolContext::class)->set($school);
    app(LetterAdministrationBootstrapService::class)->ensureForSchool($school->id);
});

test('the wizard reserves and issues one collective document from a mixed roster', function () {
    $person = Person::query()->create(['name' => 'Siswa Barung']);
    $schoolId = app(SchoolContext::class)->id();
    $recipient = User::factory()->create();
    $recipient->schoolMemberships()->create(['school_id' => $schoolId]);
    Student::factory()->create(['school_id' => $schoolId, 'person_id' => $person->id, 'user_id' => $recipient->id, 'name' => 'Siswa Barung']);
    $activity = Activity::factory()->create(['school_id' => $schoolId, 'title' => 'Pesta Barung']);
    $semester = Semester::query()->create([
        'academic_year_id' => $activity->academic_year_id,
        'name' => 'Ganjil',
        'semester_number' => 1,
        'start_date' => now()->startOfYear(),
        'end_date' => now()->endOfYear(),
        'is_active' => true,
    ]);
    $activity->update(['semester_id' => $semester->id]);

    Livewire::test(Index::class)
        ->assertSee('Terbitkan massal')
        ->call('openBulkRegistry')
        ->set('registry.title', 'Barung Terkompak')
        ->set('registry.type_id', LetterType::query()->where('code', '03')->sole()->id)
        ->set('registry.field_id', LetterField::query()->where('code', 'C')->sole()->id)
        ->set('registry.activity_id', $activity->id)
        ->set('bulkMode', 'collective')
        ->set('bulkGroupName', 'Barung Merah')
        ->set('signatories.0.name', 'Pembina Panitia')
        ->set('signatories.0.position', 'Pembina Siaga')
        ->call('editSignatory', 'add')
        ->set('signatories.1.name', 'Ketua Panitia')
        ->set('signatories.1.position', 'Ketua Kegiatan')
        ->call('nextBulkStep')
        ->call('toggleRecipient', 'person:'.$person->id)
        ->set('bulkExternalNames', "Tamu Kegiatan\ntamu kegiatan")
        ->call('nextBulkStep')
        ->assertSee('2 penerima')
        ->assertSee('Ketua Kegiatan')
        ->assertSee('Kegiatan Pesta Barung')
        ->call('saveBulk', 'reserved')
        ->assertHasNoErrors()
        ->assertSee('Daftar Batch');

    $batch = DocumentBatch::query()->sole();
    $document = $batch->documents()->sole();
    $number = $document->document_number;
    expect($document->metadata['recipients'])->toHaveCount(2);
    expect($document->metadata['activity_id'])->toBe($activity->id)
        ->and($document->metadata['event_name'])->toBe('Pesta Barung');
    $verificationUrl = route('reports.verify', $document->code);
    expect($recipient->notifications()->count())->toBe(0);
    $this->get($verificationUrl)->assertSee('Nomor dokumen telah dialokasikan, tetapi dokumen belum resmi diterbitkan.');
    $person->update(['name' => 'Nama baru']);

    Livewire::test(Index::class)->call('processBatch', $batch->id, 'issued')->assertHasNoErrors();
    app(BulkDocumentRegistry::class)->transition($batch->id, 'issued', null);
    expect($recipient->notifications()->sole()->data)->toBe([
        'title' => 'Dokumen telah diterbitkan untuk Anda',
        'school_id' => $schoolId,
    ]);
    expect($document->fresh()->document_number)->toBe($number);
    expect($batch->fresh()->status)->toBe('issued');
    $this->get(route('reports.published-documents.show', $document->code))->assertSee('Siswa Barung')->assertDontSee('Nama baru');
    $this->get($verificationUrl)->assertSee('Dokumen Telah Terbit')->assertSee('Pesta Barung')->assertDontSee('Siswa Barung')->assertDontSee('Tamu Kegiatan');
    $exports = Livewire::test(Index::class)
        ->call('exportBatch', $batch->id, 'csv')->assertFileDownloaded('batch-'.$batch->id.'.csv');
    $csv = base64_decode(data_get($exports->effects, 'download.content'));
    expect($csv)->toContain('document_type', 'signatory_2_name', 'Ketua Panitia', 'SK / Piagam / Sertifikat', 'Pesta Barung');
    $exports
        ->call('exportBatch', $batch->id, 'xlsx')->assertFileDownloaded('batch-'.$batch->id.'.xlsx')
        ->call('exportBatch', $batch->id, 'zip')->assertFileDownloaded('batch-'.$batch->id.'.zip');
});

test('an individual batch produces unique numbers and repeated requests reuse the same batch', function () {
    $service = app(BulkDocumentRegistry::class);
    $data = [
        'title' => 'Piagam Panitia',
        'type_id' => LetterType::query()->where('code', '03')->sole()->id,
        'field_id' => LetterField::query()->where('code', 'C')->sole()->id,
        'administration_type' => 'mabigus',
        'document_date' => '2026-12-01',
        'security_classification' => 'Biasa',
    ];
    $token = str_repeat('a', 48);

    $names = implode("\n", array_map(fn (int $index): string => 'Panitia '.$index, range(1, 100)));
    $batch = $service->create($data, 'individual', null, [], $names, $token, 'draft');
    $retry = $service->create($data, 'individual', null, [], $names, $token, 'draft');
    $service->transition($batch->id, 'issued', null);
    $service->transition($batch->id, 'issued', null);

    expect($retry->id)->toBe($batch->id);
    expect($batch->documents()->whereNotNull('issued_at')->distinct()->pluck('document_number'))->toHaveCount(100);
    expect($batch->documents()->distinct()->pluck('code'))->toHaveCount(100);
    $this->assertDatabaseCount('document_batches', 1);
    $this->assertDatabaseCount('report_verifications', 100);

    DB::table('document_issuance_settings')->insert([
        'id' => 1, 'collective' => 100, 'individual' => 101, 'chunk_size' => 50,
    ]);
    $newRecipient = Student::factory()->create(['school_id' => app(SchoolContext::class)->id()]);
    $source = $batch->documents()->firstOrFail();
    $added = $service->addIssuedRecipient($source->code, 'student:'.$newRecipient->id);
    $retryAddition = $service->addIssuedRecipient($source->code, 'student:'.$newRecipient->id);
    expect($retryAddition->id)->toBe($added->id);
    expect($added->document_number)->not->toBe($source->document_number);
    expect($batch->documents()->count())->toBe(101);
    $overLimit = Student::factory()->create(['school_id' => app(SchoolContext::class)->id()]);
    expect(fn () => $service->addIssuedRecipient($source->code, 'student:'.$overLimit->id))->toThrow(ValidationException::class);
    expect($batch->documents()->count())->toBe(101);
});

test('recipient search matches canonical names without expanding wildcards or including another school', function () {
    $person = Person::query()->create(['name' => 'Komang Putri']);
    Student::factory()->create(['school_id' => app(SchoolContext::class)->id(), 'person_id' => $person->id, 'name' => 'Nama Profil Lokal']);
    $foreignPerson = Person::query()->create(['name' => 'Komang Putri Luar']);
    Student::factory()->create(['school_id' => School::factory()->create()->id, 'person_id' => $foreignPerson->id, 'name' => 'Nama Profil Luar']);

    Livewire::test(Index::class)->call('openRegistry')
        ->set('bulkSearch', 'komang put')
        ->assertSee('1 anggota ditemukan')->assertSee('Nama Profil Lokal')->assertDontSee('Nama Profil Luar')
        ->call('toggleRecipient', 'person:'.$person->id)
        ->set('bulkSearch', '%')
        ->assertSee('Tidak ada anggota yang sesuai dengan filter.')
        ->assertSee('Penerima terpilih (1)');
});

test('recipient resolution and batch actions enforce the active school', function () {
    $otherSchool = School::factory()->create();
    $person = Person::query()->create(['name' => 'Penerima Sekolah Lain']);
    Student::factory()->create(['school_id' => $otherSchool->id, 'person_id' => $person->id]);
    $foreignBatch = DocumentBatch::factory()->create(['school_id' => $otherSchool->id]);

    expect(fn () => app(BulkDocumentRegistry::class)->recipients([$person->id], ''))->toThrow(ValidationException::class);
    Livewire::test(Index::class)->call('processBatch', $foreignBatch->id, 'issued')->assertNotFound();
});

test('active class level unit and group filters select the same registered person only once', function () {
    $schoolId = app(SchoolContext::class)->id();
    $person = Person::query()->create(['name' => 'Peserta Filter']);
    $student = Student::factory()->create(['school_id' => $schoolId, 'person_id' => $person->id]);
    $otherPerson = Person::query()->create(['name' => 'Peserta Lain']);
    Student::factory()->create(['school_id' => $schoolId, 'person_id' => $otherPerson->id]);
    $year = AcademicYear::factory()->create(['school_id' => $schoolId]);
    $classroom = Classroom::query()->create(['name' => 'Kelas 4', 'grade' => 4, 'is_active' => true]);
    $level = ScoutLevel::query()->create(['code' => 'test-siaga', 'name' => 'Siaga']);
    $group = ScoutGroup::query()->create(['name' => 'Gudep Uji']);
    $unit = ScoutUnit::query()->create([
        'name' => 'Barung Merah', 'unit_type' => 'barung', 'scout_group_id' => $group->id,
        'scout_level_id' => $level->id, 'academic_year_id' => $year->id, 'is_active' => true,
    ]);
    $student->enrollments()->create(['academic_year_id' => $year->id, 'classroom_id' => $classroom->id, 'status' => 'active']);
    $student->scoutLevelHistories()->create(['academic_year_id' => $year->id, 'scout_level_id' => $level->id, 'is_active' => true]);
    $membership = $student->scoutUnitMembers()->create(['scout_unit_id' => $unit->id]);
    $service = app(BulkDocumentRegistry::class);

    expect($service->recipientCandidates(classroomId: $classroom->id)->pluck('identity_id')->all())->toBe([$person->id]);
    expect($service->recipientCandidates(levelId: $level->id)->pluck('identity_id')->all())->toBe([$person->id]);
    expect($service->recipientCandidates(unitId: $unit->id)->pluck('identity_id')->all())->toBe([$person->id]);
    expect($service->recipientCandidates(groupId: $group->id)->pluck('identity_id')->all())->toBe([$person->id]);
    expect($service->recipients([$person->id, $person->id], ''))->toHaveCount(1);
    Livewire::test(Index::class)->call('openRegistry')
        ->set('bulkClassroom', $classroom->id)
        ->set('bulkLevel', $level->id)
        ->set('bulkUnit', $unit->id)
        ->set('bulkGroup', $group->id)
        ->assertSee('1 anggota ditemukan')
        ->assertSee('Kelas 4')
        ->assertSee('Barung Merah')
        ->call('addFilteredBulkRecipients')
        ->set('bulkClassroom', '')
        ->call('resetRecipientFilters')
        ->assertSee('Penerima terpilih (1)');

    $membership->update(['left_at' => now()]);
    expect($service->recipientCandidates(unitId: $unit->id)->exists())->toBeFalse();
});

test('select all filtered recipients includes matches beyond the current page', function () {
    Student::factory()->count(11)->create(['school_id' => app(SchoolContext::class)->id(), 'name' => 'Siswa Halaman']);
    Student::factory()->create(['school_id' => app(SchoolContext::class)->id(), 'name' => 'Siswa Halaman Nonaktif', 'status' => 'inactive']);

    Livewire::test(Index::class)->call('openRegistry')
        ->set('bulkSearch', 'halaman')
        ->assertSee('11 anggota ditemukan')
        ->call('addVisibleRecipients')->assertSee('Penerima terpilih (10)')
        ->call('addFilteredBulkRecipients')->assertSee('Penerima terpilih (11)')
        ->set('bulkMembershipStatus', 'inactive')
        ->assertSee('1 anggota ditemukan')
        ->assertSee('Penerima terpilih (11)');
});

test('both recipient selectors open unfiltered with compact pagination', function (string $flow) {
    Student::factory()->count(122)->create(['school_id' => app(SchoolContext::class)->id(), 'name' => 'Peserta Pagination']);
    $selector = Livewire::test(Index::class);

    if ($flow === 'bulk') {
        $selector->call('openBulkRegistry')
            ->set('registry.title', 'Piagam Kegiatan')
            ->set('registry.type_id', LetterType::query()->where('code', '03')->sole()->id)
            ->set('registry.field_id', LetterField::query()->where('code', 'C')->sole()->id)
            ->call('nextBulkStep');
    } else {
        $selector->call('openRegistry');
    }

    $selector->assertSee('122 anggota ditemukan')
        ->assertSee('Halaman 1 dari 13')
        ->call('nextPage', 'recipientsPage')->assertSee('Halaman 2 dari 13')
        ->call('previousPage', 'recipientsPage')->assertSee('Halaman 1 dari 13');
})->with(['external', 'bulk']);

test('registry activity options default to the active semester and allow a past school year', function (string $flow) {
    $schoolId = app(SchoolContext::class)->id();
    $year = AcademicYear::factory()->create(['school_id' => $schoolId]);
    $active = Semester::query()->create([
        'academic_year_id' => $year->id, 'name' => 'Ganjil', 'semester_number' => 1,
        'start_date' => now()->startOfYear(), 'end_date' => now()->endOfYear(), 'is_active' => true,
    ]);
    $previousYear = AcademicYear::factory()->create(['school_id' => $schoolId, 'is_active' => false]);
    $inactive = Semester::query()->create([
        'academic_year_id' => $previousYear->id, 'name' => 'Genap', 'semester_number' => 2,
        'start_date' => now()->startOfYear(), 'end_date' => now()->endOfYear(), 'is_active' => false,
    ]);
    $current = Activity::factory()->create(['school_id' => $schoolId, 'academic_year_id' => $year->id, 'semester_id' => $active->id, 'title' => 'Latihan Semester Aktif']);
    $old = Activity::factory()->create(['school_id' => $schoolId, 'academic_year_id' => $previousYear->id, 'semester_id' => $inactive->id, 'title' => 'Latihan Semester Lama']);
    $foreign = Activity::factory()->create(['semester_id' => $active->id, 'title' => 'Latihan Sekolah Luar']);

    $form = Livewire::test(Index::class)->call($flow === 'bulk' ? 'openBulkRegistry' : 'openRegistry')
        ->assertSee('Latihan Semester Aktif')
        ->assertDontSee('Latihan Semester Lama')->assertDontSee('Latihan Sekolah Luar')
        ->assertSee('Tanpa kegiatan')
        ->set('registry.title', 'Surat Kegiatan')
        ->set('registry.type_id', LetterType::query()->where('code', '02')->sole()->id)
        ->set('registry.field_id', LetterField::query()->where('code', 'C')->sole()->id)
        ->set('registry.activity_id', $current->id)
        ->set('registrySemester', (string) $inactive->id)->assertSet('registry.activity_id', null)
        ->assertSee($previousYear->name)->assertSee('Latihan Semester Lama')->assertDontSee('Latihan Semester Aktif')
        ->set('registry.activity_id', $foreign->id)
        ->call($flow === 'bulk' ? 'nextBulkStep' : 'registerExternal', ...($flow === 'bulk' ? [] : ['draft']))
        ->assertHasErrors('registry.activity_id')
        ->set('registry.activity_id', $old->id);

    if ($flow === 'bulk') {
        $form->call('nextBulkStep')->set('bulkExternalNames', 'Panitia')->call('nextBulkStep')
            ->assertSee('Latihan Semester Lama')->call('saveBulk', 'draft')->assertHasNoErrors();
    } else {
        $form->set('registry.recipient', 'Panitia')->call('registerExternal', 'draft')->assertHasNoErrors();
    }

    expect(ReportVerification::query()->sole()->metadata)
        ->toMatchArray(['activity_id' => $old->id, 'event_name' => 'Latihan Semester Lama']);
})->with(['single', 'bulk']);

test('the registry dropdown and settings share the school document type catalog', function () {
    $form = Livewire::test(Index::class)->call('openBulkRegistry')
        ->assertSeeHtml('data-select-search-create')
        ->call('addDocumentType', ' ')->assertHasErrors('newDocumentType')
        ->call('addDocumentType', 'Piagam Partisipasi')->assertHasNoErrors()
        ->assertSee('Piagam Partisipasi');
    $type = LetterType::query()->where('name', 'Piagam Partisipasi')->sole();
    $form->assertSet('registry.type_id', $type->id);

    Livewire::test(DocumentTypes::class)->assertSee('Piagam Partisipasi')
        ->set('newDocumentType', '  piagam   partisipasi  ')->call('save')->assertHasNoErrors()
        ->set('newDocumentType', 'Sertifikat Pelatihan')->call('save')->assertHasNoErrors();

    expect(LetterType::query()->count())->toBe(6);
    expect($type->code)->toBe('05');
    Livewire::test(Index::class)->call('openRegistry')->assertSee('Sertifikat Pelatihan');
});

test('the activity filter includes only active registrations from the selected school activity', function () {
    $schoolId = app(SchoolContext::class)->id();
    $student = Student::factory()->create(['school_id' => $schoolId, 'name' => 'Peserta Terdaftar']);
    Student::factory()->create(['school_id' => $schoolId, 'name' => 'Peserta Tidak Terdaftar']);
    $activity = Activity::factory()->create(['school_id' => $schoolId, 'title' => 'Pesta Siaga']);
    $entry = ActivityEntry::factory()->create(['activity_id' => $activity->id, 'status' => 'validated']);
    ActivityRegistration::factory()->create(['entry_id' => $entry->id, 'student_id' => $student->id]);

    Livewire::test(Index::class)->call('openRegistry')->set('bulkActivity', $activity->id)
        ->assertSee('1 anggota ditemukan')->assertSee('Peserta Terdaftar')->assertDontSee('Peserta Tidak Terdaftar');
});

test('single external registration combines a legacy student, a coach and an organization into one document', function () {
    $schoolId = app(SchoolContext::class)->id();
    $student = Student::factory()->create(['school_id' => $schoolId, 'name' => 'Komang Davie']);
    $coach = Coach::query()->create(['name' => 'Pembina Putu', 'position' => 'Pembina Siaga', 'is_active' => true]);
    $foreignCoach = new Coach(['name' => 'Pembina Luar', 'is_active' => true]);
    $foreignCoach->forceFill(['school_id' => School::factory()->create()->id])->save();
    SchoolDocumentSetting::query()->create(['manual_signatories' => [
        'principal' => ['name' => 'Kepala Sekolah Lama', 'position' => 'Kepala Sekolah'],
    ]]);

    Livewire::test(Index::class)->call('openRegistry')
        ->set('bulkSearch', 'kOmAng dav')
        ->assertSee('Komang Davie')->assertDontSee('Pembina Putu')
        ->call('toggleRecipient', 'student:'.$student->id)
        ->set('bulkMembership', 'coach')
        ->set('bulkSearch', 'pembina')
        ->assertSee('Pembina Putu')->assertDontSee('Pembina Luar')
        ->call('addFilteredBulkRecipients')
        ->call('resetRecipientFilters')->assertSee('Penerima terpilih (2)')
        ->call('toggleRecipient', 'coach:'.$foreignCoach->id)->assertHasErrors('bulkPersonIds')
        ->set('recipientTab', 'external')->set('externalInput', 'Tamu Undangan')->call('addExternalRecipients')
        ->set('recipientTab', 'organization')->set('registry.organization', 'Kwartir Ranting')
        ->set('registry.title', 'Surat Undangan')
        ->set('registry.type_id', LetterType::query()->where('code', '03')->sole()->id)
        ->set('registry.field_id', LetterField::query()->where('code', 'C')->sole()->id)
        ->set('signatories.0.source', 'configured')->set('signatories.0.reference', 'principal')
        ->call('editSignatory', 'add')
        ->set('signatories.1.source', 'member')->set('signatories.1.reference', 'coach:'.$coach->id)
        ->call('editSignatory', 'add')
        ->set('signatories.2.name', 'Ketua Tamu')->set('signatories.2.position', 'Ketua Panitia')
        ->call('editSignatory', 'up', 2)
        ->call('registerExternal', 'issued')->assertHasNoErrors();

    $document = ReportVerification::query()->sole();
    expect(array_column($document->metadata['recipients'], 'name'))->toEqualCanonicalizing(['Komang Davie', 'Pembina Putu', 'Tamu Undangan', 'Kwartir Ranting']);
    expect(array_column($document->metadata['signatories'], 'name'))->toBe(['Kepala Sekolah Lama', 'Ketua Tamu', 'Pembina Putu']);
    expect(array_column($document->metadata['signatories'], 'position'))->toBe(['Kepala Sekolah', 'Ketua Panitia', 'Pembina Siaga']);
    $this->assertDatabaseHas('document_recipient_links', [
        'report_verification_id' => $document->id, 'identity_type' => 'student', 'identity_id' => $student->id,
    ]);
    $this->assertDatabaseCount('document_recipient_links', 2);
    $coach->update(['name' => 'Pembina Baru']);
    $this->get(route('reports.published-documents.show', $document->code))->assertSee('Pembina Putu')->assertDontSee('Pembina Baru');
});

test('one document cannot record a signatory from another school', function () {
    $foreignCoach = new Coach(['name' => 'Pembina Luar', 'is_active' => true]);
    $foreignCoach->forceFill(['school_id' => School::factory()->create()->id])->save();

    Livewire::test(Index::class)->call('openRegistry')
        ->set('registry.title', 'Surat Undangan')
        ->set('registry.recipient', 'Panitia')
        ->set('registry.type_id', LetterType::query()->where('code', '03')->sole()->id)
        ->set('registry.field_id', LetterField::query()->where('code', 'C')->sole()->id)
        ->set('signatories.0.source', 'member')->set('signatories.0.reference', 'coach:'.$foreignCoach->id)
        ->call('registerExternal', 'issued')->assertHasErrors('signatories.0.reference');
    $this->assertDatabaseCount('report_verifications', 0);
});
