<?php

use App\Livewire\Reports\Grades;
use App\Models\AcademicYear;
use App\Models\AssessmentConfig;
use App\Models\AssessmentFactor;
use App\Models\Classroom;
use App\Models\ReportVerification;
use App\Models\School;
use App\Models\Semester;
use App\Models\SemesterClosure;
use App\Models\Student;
use App\Models\User;
use App\Services\AssessmentService;
use App\Services\FilePreviewContent;
use App\Services\GradeReportService;
use App\Support\SchoolContext;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;

function gradeExportFixture(): array
{
    $school = School::factory()->create();
    app(SchoolContext::class)->set($school);
    test()->actingAs(User::factory()->create(['system_role' => 'super_admin']))
        ->withSession(['active_school_id' => $school->id]);
    $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $semester = Semester::query()->create([
        'academic_year_id' => $year->id, 'name' => 'Ganjil', 'semester_number' => 1, 'is_active' => true,
        'start_date' => $year->start_date, 'end_date' => $year->end_date,
    ]);
    $config = AssessmentConfig::query()->create([
        'academic_year_id' => $year->id, 'semester_id' => $semester->id, 'name' => 'Semester', 'is_active' => true,
    ]);
    $factor = AssessmentFactor::factory()->create(['school_id' => $school->id, 'name' => 'Praktik']);
    $config->items()->create(['assessment_factor_id' => $factor->id, 'weight' => 100, 'sort_order' => 1]);

    return compact('school', 'year', 'semester', 'config', 'factor');
}

function gradeExportStudent(array $fixture, string $nis, string $name, int $score): Student
{
    $classroom = Classroom::query()->create(['name' => 'Kelas '.$nis, 'grade' => 1, 'is_active' => true]);
    $student = Student::factory()->create(['school_id' => $fixture['school']->id, 'nis' => $nis, 'name' => $name, 'status' => 'active']);
    $student->enrollments()->create(['academic_year_id' => $fixture['year']->id, 'classroom_id' => $classroom->id, 'status' => 'active']);
    app(AssessmentService::class)->saveManualScore($fixture['config'], $student, $fixture['factor']->id, $score);

    return $student;
}

test('grade report route mounts livewire with available filter properties', function (bool $hasYear) {
    $school = School::factory()->create();
    if ($hasYear) {
        AcademicYear::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    }
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))
        ->withSession(['active_school_id' => $school->id])
        ->get(route('reports.grades'))
        ->assertOk()
        ->assertSeeLivewire(Grades::class)
        ->assertSee('Rekap Nilai')
        ->assertSee('Export PDF');
})->with([true, false]);

test('an empty grade report can generate a file with a retired factor', function (string $action) {
    gradeExportFixture()['factor']->delete();

    $file = Livewire::test(Grades::class)->call($action)->assertHasNoErrors()->effects['download'];
    $table = app(FilePreviewContent::class)->content(base64_decode($file['content']), $file['name']);
    expect($table['rows'])->not->toBeEmpty();
})->with(['exportCsv', 'exportExcel']);

test('grade exports recalculate stale live values and preserve filtered zeroes and identifiers', function (string $action) {
    $fixture = gradeExportFixture();
    $student = gradeExportStudent($fixture, '00123', '=2+3', 0);
    gradeExportStudent($fixture, '00987', 'Di luar filter', 81);
    $component = Livewire::test(Grades::class)->set('search', '00123')->call($action)->assertHasNoErrors();
    $file = $component->effects['download'];
    $binary = base64_decode($file['content']);
    $table = app(FilePreviewContent::class)->content($binary, $file['name']);
    $rows = collect($table['rows']);

    $this->assertDatabaseHas('final_grades', ['student_id' => $student->id, 'final_score' => 0]);
    expect($rows->flatten()->all())->not->toContain('Di luar filter');
    if ($action === 'exportCsv') {
        expect($binary)->toStartWith("\xEF\xBB\xBF");
        expect($rows->first(fn (array $row): bool => $row[0] === "'00123"))->toMatchArray([
            1 => "'=2+3", 3 => '0.00', 4 => '0.00',
        ]);
    } else {
        expect($binary)->toStartWith('PK');
        $row = $rows->first(fn (array $row): bool => $row[1] === '00123');
        expect($row)->toMatchArray([2 => '=2+3', 4 => '0', 5 => '0']);
        $path = tempnam(sys_get_temp_dir(), 'grade-xlsx-test-');
        try {
            file_put_contents($path, $binary);
            $workbook = IOFactory::createReader('Xlsx')->load($path);
            $index = $rows->search(fn (array $row): bool => $row[1] === '00123') + 1;
            expect($workbook->getActiveSheet()->getCell('C'.$index)->getDataType())->toBe('s');
            $workbook->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }
})->with(['exportCsv', 'exportExcel']);

test('missing configuration returns a validation error for both file actions', function (string $action) {
    gradeExportFixture()['config']->delete();

    Livewire::test(Grades::class)->call($action)->assertHasErrors('export');
})->with(['exportCsv', 'exportExcel']);

test('export-only users cannot recalculate a stale live grade', function () {
    $fixture = gradeExportFixture();
    $student = gradeExportStudent($fixture, '00123', 'Siswa', 10);
    $user = User::factory()->create(['system_role' => 'user']);
    setPermissionsTeamId($fixture['school']->id);
    $user->givePermissionTo(Permission::findOrCreate('reports.export', 'web'));
    $this->actingAs($user);

    Livewire::test(Grades::class)->call('exportCsv')->assertHasErrors('export');
    $this->assertDatabaseMissing('final_grades', ['student_id' => $student->id]);
});

test('locked snapshots export their frozen values without recalculating live grades', function () {
    Storage::fake('local');
    ['year' => $year, 'semester' => $semester, 'config' => $config, 'factor' => $factor] = $fixture = gradeExportFixture();
    $student = gradeExportStudent($fixture, '00123', 'Nama sekarang', 10);
    $closure = SemesterClosure::query()->create([
        'academic_year_id' => $year->id, 'semester_id' => $semester->id, 'assessment_config_id' => $config->id,
        'version' => 2, 'status' => 'locked', 'locked_at' => now(), 'snapshot_count' => 1, 'snapshot_checksum' => str_repeat('a', 64),
        'metadata' => ['factors' => [['assessment_factor_id' => $factor->id, 'name' => 'Praktik lama', 'weight' => 100]]],
    ]);
    $closure->snapshots()->create([
        'student_id' => $student->id, 'student_nis' => '00123', 'student_name' => 'Nama snapshot',
        'final_score' => 92, 'factor_scores' => [['assessment_factor_id' => $factor->id, 'score' => 92]],
        'created_at' => now(), 'record_hash' => str_repeat('b', 64),
    ]);

    $file = Livewire::test(Grades::class)->call('exportCsv')->assertHasNoErrors()->effects['download'];
    $binary = base64_decode($file['content']);
    expect($binary)->toContain('Nama snapshot', '92.00', str_repeat('a', 64))->not->toContain('Nama sekarang');
    $this->assertDatabaseMissing('final_grades', ['student_id' => $student->id]);

    $response = $this->get(route('reports.grades.pdf', [
        'academic_year_id' => $year->id, 'semester_id' => $semester->id, 'review' => 1,
    ]))->assertStatus(303);
    $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
    $review = $this->get($response->headers->get('Location'))->assertOk()->assertSee('Snapshot Resmi v2');
    $pdf = $this->get($review->viewData('inlineUrl'))->assertOk()->baseResponse->getFile()->getContent();
    $this->assertDatabaseCount('report_verifications', 0);
    expect($closure->fresh()->snapshot_checksum)->toBe(str_repeat('a', 64));
    if (getenv('GRADE_PDF_QA')) {
        $directory = storage_path('framework/grade-pdf-qa');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/snapshot.pdf', $pdf);
    }
});

test('PDF review streams the archived export without generating a second official document', function () {
    Storage::fake('local');
    $fixture = gradeExportFixture();
    gradeExportStudent($fixture, '00123', 'Siswa PDF', 80);
    $response = $this->get(route('reports.grades.pdf', [
        'academic_year_id' => $fixture['year']->id, 'semester_id' => $fixture['semester']->id, 'review' => 1, 'issue' => 1,
    ]))->assertStatus(303);
    $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
    $review = $this->get($response->headers->get('Location'))->assertOk()->assertSee('Buka PDF untuk cetak');
    $download = $review->viewData('downloadUrl');
    $inline = $review->viewData('inlineUrl');
    $original = $this->get($inline)->assertOk()->getContent();
    $downloaded = $this->get($download)->assertDownload()->getContent();

    expect($original)->toStartWith('%PDF-')->toBe($downloaded);
    $this->assertDatabaseCount('report_verifications', 1);
    expect(Storage::disk('local')->allFiles('temporary-file-reviews'))->toHaveCount(1);
    if (getenv('GRADE_PDF_QA')) {
        $directory = storage_path('framework/grade-pdf-qa');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/resmi.pdf', $original);
    }
    ReportVerification::query()->sole()->update(['revoked_at' => now()]);
    $this->get($download)->assertConflict();
});

test('grade PDF renders variable column groups on landscape paper without issuing an archive', function (int $columns, string $paper, bool $hideColumns, int $studentsCount, bool $shortNames = false) {
    Storage::fake('local');
    ['config' => $config, 'year' => $year, 'semester' => $semester] = gradeExportFixture();
    $factors = collect(range(1, $columns))->map(fn (int $id): object => (object) [
        'assessment_factor_id' => $id,
        'weight' => $id === 1 ? 20 : round(80 / max(1, $columns - 1), 2),
        'factor' => (object) ['name' => $shortNames
            ? (['Presensi', 'Teori', 'Praktik', 'Sikap', 'SKU'][$id - 1] ?? 'Praktik '.$id)
            : 'Keterampilan Kepramukaan dan Pengetahuan Lingkungan '.$id],
    ]);
    $config->setRelation('items', $factors);
    $students = collect($studentsCount ? range(1, $studentsCount) : [])->map(fn (int $id): object => (object) [
        'id' => $id,
        'nis' => $shortNames ? (string) (1200 + $id) : '000012345678'.sprintf('%02d', $id),
        'name' => ($shortNames ? 'Nama Peserta Didik ' : 'Nama panjang peserta didik dengan beberapa kata ').$id,
        'enrollments' => collect([(object) ['classroom' => (object) ['name' => $shortNames ? 'V' : 'Kelas VI-A']]]),
    ]);
    $scores = $students->mapWithKeys(fn (object $student): array => [
        $student->id => $factors->mapWithKeys(fn (object $factor): array => [
            $factor->assessment_factor_id => (object) ['score' => match ($student->id) {
                1 => 0, 2 => null, default => 88.25
            }],
        ]),
    ]);
    $finals = $students->keyBy('id')->map(fn (object $student): object => (object) [
        'final_score' => $student->id === 1 ? 0 : 91.25,
        'letter_grade' => 'A',
        'description' => $shortNames ? 'Aktif dan terampil dalam Pramuka.'
            : 'Aktif berpartisipasi dalam kegiatan Pramuka dan menjaga ketertiban regu. Terampil melaksanakan latihan lapangan dan membantu anggota regu menyelesaikan tugas.',
    ]);
    $this->mock(GradeReportService::class)->shouldReceive('exportData')->once()->andReturn([
        'selectedConfig' => $config, 'students' => $students, 'scores' => $scores, 'finalGrades' => $finals,
        'reportSource' => 'live', 'selectedClosure' => null, 'isOfficialSnapshot' => false,
    ]);

    $response = $this->get(route('reports.grades.pdf', [
        'academic_year_id' => $year->id, 'semester_id' => $semester->id, 'review' => 1, 'paper' => $paper,
        'hide_nis' => (int) $hideColumns, 'hide_classroom' => (int) $hideColumns,
        'hide_description' => (int) $hideColumns, 'hide_weights' => (int) $hideColumns, 'hide_signatures' => (int) $hideColumns,
    ]))->assertStatus(303);
    $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
    $review = $this->get($response->headers->get('Location'))->assertOk();
    $pdf = $this->get($review->viewData('inlineUrl'))->assertOk()->baseResponse->getFile()->getContent();
    $download = $this->get($review->viewData('downloadUrl'))->assertDownload()->baseResponse->getFile()->getContent();

    expect($pdf)->toStartWith('%PDF-')->toBe($download);
    expect(preg_match('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([0-9.]+)\s+([0-9.]+)/', $pdf, $box))->toBe(1);
    expect((float) $box[1])->toBeGreaterThan((float) $box[2])->toBeGreaterThan($paper === 'a3' ? 1100 : 830);
    if ($studentsCount >= 40 || $columns > 10 && $paper === 'a4') {
        expect(preg_match_all('/\/Type\s*\/Page\b/', $pdf))->toBeGreaterThan(1);
    }
    $this->assertDatabaseCount('report_verifications', 0);

    if (getenv('GRADE_PDF_QA')) {
        $directory = storage_path('framework/grade-pdf-qa');
        File::ensureDirectoryExists($directory);
        $variant = $hideColumns ? 'minimal' : ($shortNames ? 'label-singkat' : 'lengkap');
        File::put($directory."/{$paper}-{$columns}-{$studentsCount}-{$variant}.pdf", $pdf);
    }
})->with([
    'one' => [1, 'a4', false, 5],
    'three' => [3, 'a4', false, 5],
    'five many students' => [5, 'a4', false, 42],
    'layout reference' => [5, 'a4', false, 10, true],
    'eight' => [8, 'a4', false, 5],
    'ten' => [10, 'a4', false, 5],
    'fifteen on A4' => [15, 'a4', false, 5],
    'fifteen on A3' => [15, 'a3', false, 5],
    'fifteen short labels on A3' => [15, 'a3', false, 5, true],
    'hidden columns' => [5, 'a4', true, 5],
    'empty roster' => [3, 'a4', false, 0],
]);

test('the Livewire update endpoint returns a review link instead of file bytes', function () {
    Storage::fake('local');
    gradeExportStudent(gradeExportFixture(), '00123', 'Siswa Preview HTTP', 85);
    $snapshot = Livewire::test(Grades::class)->snapshot;
    $response = $this->withHeader('X-Livewire', 'true')->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'exportCsv', 'params' => []]],
        ]],
    ])->assertOk();
    $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());

    $effects = $response->json('components.0.effects');
    expect($effects)->not->toHaveKey('download');
    $file = collect($effects['dispatches'])->firstWhere('name', 'file-preview')['params'];
    expect($file)->not->toHaveKey('content');
    $this->get($file['reviewUrl'])->assertOk()->assertSee('Siswa Preview HTTP')->assertSee('Rekap Nilai Semester')->assertSee('Data Berjalan');
});
