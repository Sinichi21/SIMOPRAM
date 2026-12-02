<?php

use App\Livewire\Student\MyDocuments;
use App\Models\Person;
use App\Models\ReportVerification;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\StudentDocumentAccessService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

test('students see their issued registry documents without an archive and cannot download collective archives', function (): void {
    $this->seed(RolePermissionSeeder::class);
    $school = School::factory()->create();
    setPermissionsTeamId($school->id);
    $user = User::factory()->create();
    $user->assignRole('student');
    $person = Person::query()->create(['name' => 'Penerima']);
    $student = Student::factory()->create(['school_id' => $school->id, 'user_id' => $user->id, 'person_id' => $person->id]);
    $otherStudent = Student::factory()->create(['school_id' => $school->id]);
    $otherSchool = School::factory()->create();

    foreach ([
        ['a', 'issued', 'Piagam kolektif', 'person', $person->id, $school->id],
        ['b', 'reserved', 'Piagam reservasi', 'student', $student->id, $school->id],
        ['c', 'issued', 'Piagam siswa lain', 'student', $otherStudent->id, $school->id],
        ['e', 'issued', 'Piagam sekolah lain', 'person', $person->id, $otherSchool->id],
        ['d', 'issued', 'Piagam arsip kolektif', 'student', $student->id, $school->id],
    ] as [$code, $status, $title, $identityType, $identityId, $schoolId]) {
        $document = new ReportVerification;
        $document->forceFill([
            'school_id' => $schoolId,
            'code' => str_repeat($code, 48),
            'document_type' => 'external',
            'title' => $title,
            'registry_status' => $status,
            'issued_at' => $status === 'issued' ? now() : null,
            'archived_at' => $code === 'd' ? now() : null,
            'file_path' => $code === 'd' ? 'test/collective.pdf' : null,
            'file_sha256' => $code === 'd' ? hash('sha256', 'collective') : null,
            'metadata' => [
                'security_classification' => 'Biasa',
                'type_name' => $code === 'a' ? 'Sertifikat Latihan' : null,
                'award_category' => $code === 'd' ? 'Piagam Kegiatan' : null,
                'recipients' => [['type' => 'registered'], ['type' => 'external']],
            ],
        ])->save();
        DB::table('document_recipient_links')->insert([
            'report_verification_id' => $document->id,
            'identity_type' => $identityType,
            'identity_id' => $identityId,
        ]);
    }

    Livewire::actingAs($user)->test(MyDocuments::class)
        ->assertSee('Piagam kolektif')
        ->assertSee('Piagam arsip kolektif')
        ->assertDontSee('Piagam reservasi')
        ->assertDontSee('Piagam siswa lain')
        ->assertDontSee('Piagam sekolah lain')
        ->assertDontSee('Unduh')
        ->set('search', 'Sertifikat Latihan')
        ->assertSee('Piagam kolektif')
        ->assertDontSee('Piagam arsip kolektif')
        ->set('search', '')
        ->set('documentType', 'external:Piagam Kegiatan')
        ->assertSee('Piagam arsip kolektif')
        ->assertDontSee('Piagam kolektif');
    expect(app(StudentDocumentAccessService::class)->mayDownloadArchive($document))->toBeFalse();
});

test(
    'student only sees documents assigned to them',
    function (): void {
        /*
        |--------------------------------------------------------------------------
        | Bootstrap role & permission
        |--------------------------------------------------------------------------
        |
        | Database test menggunakan RefreshDatabase sehingga tabel roles dan
        | permissions kosong pada awal test.
        |
        */

        $this->seed(
            RolePermissionSeeder::class
        );

        $school =
            School::factory()->create();

        /*
        |--------------------------------------------------------------------------
        | Aktifkan Spatie Team
        |--------------------------------------------------------------------------
        |
        | model_has_roles menggunakan school_id sebagai team key.
        |
        */

        setPermissionsTeamId(
            $school->id
        );

        $userOne =
            User::factory()->create();

        $userTwo =
            User::factory()->create();

        $userOne->assignRole(
            'student'
        );

        $userTwo->assignRole(
            'student'
        );

        $studentOne =
            Student::factory()->create([
                'school_id' => $school->id,

                'user_id' => $userOne->id,
            ]);

        $studentTwo =
            Student::factory()->create([
                'school_id' => $school->id,

                'user_id' => $userTwo->id,
            ]);

        $ownDocument =
            ReportVerification::query()
                ->create([
                    'school_id' => $school->id,

                    'code' => str_repeat(
                        'a',
                        48
                    ),

                    'document_type' => 'certificate',

                    'snapshot_checksum' => hash(
                        'sha256',
                        'own'
                    ),

                    'metadata' => [
                        'student_id' => $studentOne->id,
                    ],

                    'file_disk' => 'local',

                    'file_path' => 'test/own.pdf',

                    'archived_at' => now(),

                    'issued_at' => now(),

                    'verification_count' => 0,
                ]);

        ReportVerification::query()
            ->create([
                'school_id' => $school->id,

                'code' => str_repeat(
                    'b',
                    48
                ),

                'document_type' => 'certificate',

                'snapshot_checksum' => hash(
                    'sha256',
                    'other'
                ),

                'metadata' => [
                    'student_id' => $studentTwo->id,
                ],

                'file_disk' => 'local',

                'file_path' => 'test/other.pdf',

                'archived_at' => now(),

                'issued_at' => now(),

                'verification_count' => 0,
            ]);

        $documents =
            app(
                StudentDocumentAccessService::class
            )
                ->queryFor(
                    $userOne
                )
                ->get();

        expect($documents)
            ->toHaveCount(1)
            ->and(
                $documents->first()->id
            )
            ->toBe(
                $ownDocument->id
            );
    }
);
