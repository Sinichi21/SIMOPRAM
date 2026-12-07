<?php

use App\Livewire\Assessments\Scores;
use App\Livewire\Attendances\Manage;
use App\Livewire\Reports\Attendance as AttendanceReport;
use App\Livewire\Reports\AttendanceDetail;
use App\Models\AcademicYear;
use App\Models\Activity;
use App\Models\AssessmentConfig;
use App\Models\AssessmentFactor;
use App\Models\Attendance;
use App\Models\AttendanceSession;
use App\Models\Classroom;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\AssessmentService;
use App\Services\AttendanceCalculation;
use App\Services\AttendanceService;
use App\Support\SchoolContext;
use Livewire\Livewire;

function integrityFixture(): array
{
    $school = School::factory()->create();
    app(SchoolContext::class)->set($school);
    session(['active_school_id' => $school->id]);
    $year = AcademicYear::factory()->create(['school_id' => $school->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    $student = Student::factory()->create(['school_id' => $school->id, 'status' => 'active']);
    $class = Classroom::query()->create(['name' => 'Kelas A', 'grade' => 1, 'is_active' => true]);
    $student->enrollments()->create(['academic_year_id' => $year->id, 'classroom_id' => $class->id, 'status' => 'active']);
    $config = AssessmentConfig::query()->create(['academic_year_id' => $year->id, 'name' => 'Presensi', 'is_active' => true]);
    $factor = AssessmentFactor::factory()->create(['school_id' => $school->id, 'source_type' => 'attendance']);
    $config->items()->create(['assessment_factor_id' => $factor->id, 'weight' => 100, 'sort_order' => 1]);
    $activity = Activity::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id,
        'created_by' => auth()->id(), 'start_at' => '2026-06-01 09:00:00', 'end_at' => '2026-06-01 11:00:00']);

    return compact('school', 'year', 'student', 'config', 'factor', 'activity', 'class');
}

function integritySession(array $data, string $state, string $date, ?string $mark = null, bool $active = false): AttendanceSession
{
    $session = AttendanceSession::query()->create(['activity_id' => $data['activity']->id, 'name' => 'Rekonsiliasi',
        'open_at' => $date.' 09:00', 'close_at' => $date.' 11:00', 'created_by' => auth()->id(), 'allow_manual' => true,
        'is_active' => $active, 'execution_status' => $state, 'actual_at' => $state === 'scheduled' ? null : $date.' 10:00']);
    $session->participants()->create(['student_id' => $data['student']->id]);
    if ($mark) {
        $session->attendances()->create(['activity_id' => $data['activity']->id, 'student_id' => $data['student']->id,
            'status' => $mark, 'source' => 'manual']);
    }

    return $session;
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 7, 1)->startOfDay());
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']));
    config(['attendance.verified_scoring' => true]);
});

test('closed verified practice counts while scheduled future and cancelled sessions are excluded', function () {
    $data = integrityFixture();
    integritySession($data, 'verified', '2026-06-01', 'present');
    integritySession($data, 'scheduled', '2026-08-01', null, true);
    integritySession($data, 'cancelled', '2026-06-05', 'absent');

    $result = app(AttendanceCalculation::class)->semester($data['config'], [$data['student']->id], true)[$data['student']->id];
    expect($result['official'])->toBe(100.0);
    expect($result['required'])->toBe(1);
    expect($result['cancelled'])->toBe(1);
    expect($result['scheduled'])->toBe(1);
    expect($result['sessions'])->toHaveCount(3);
    Livewire::test(Scores::class)->call('explainAttendance', $data['student']->id)->assertSee('Detail Perhitungan Kehadiran')
        ->assertSee('Resmi 100');
});

test('incomplete attendance is provisional and absent is a verified zero', function () {
    $data = integrityFixture();
    $service = app(AssessmentService::class);
    expect($service->attendanceScore($data['config'], $data['student']))->toBeNull();

    $zero = integritySession($data, 'verified', '2026-06-01', 'absent');
    expect($service->attendanceScore($data['config'], $data['student']))->toBe(0.0);
    integritySession($data, 'completed', '2026-06-02');
    $result = app(AttendanceCalculation::class)->semester($data['config'], [$data['student']->id])[$data['student']->id];
    expect($result)->toMatchArray(['official' => null, 'provisional' => 0.0, 'missing' => 1, 'completeness' => 50.0]);
    expect($zero->attendances()->count())->toBe(1);
});

test('attendance fingerprints detect changed marks and deletions and preserve manual overrides', function () {
    $data = integrityFixture();
    $session = integritySession($data, 'verified', '2026-06-01', 'present');
    $config = $data['config'];
    $service = app(AssessmentService::class);

    expect($service->syncAttendanceScores($config))->toBe(1);
    expect($service->attendanceSyncStatus($config)['is_stale'])->toBeFalse();
    $session->attendances()->update(['status' => 'late']);
    expect($service->attendanceSyncStatus($config)['is_stale'])->toBeTrue();
    $service->syncAutomaticScores($config, $data['student']);
    expect($config->scores()->sole()->score)->toBe(75.0);
    $session->attendances()->delete();
    expect($service->attendanceSyncStatus($config)['incomplete_count'])->toBe(1);
    $service->syncAutomaticScores($config, $data['student']);
    expect($config->scores()->exists())->toBeFalse();

    $config->scores()->create(['student_id' => $data['student']->id, 'assessment_factor_id' => $data['factor']->id,
        'score' => 93, 'source' => 'manual']);
    $service->syncAutomaticScores($config, $data['student']);
    expect($config->scores()->sole()->score)->toBe(93.0);
});

test('verification requires reviewed marks and explicit alpa reconciles closed access', function () {
    $data = integrityFixture();
    $session = integritySession($data, 'scheduled', '2026-06-01', null, true);

    Livewire::test(Manage::class, ['activityId' => $data['activity']->id])
        ->call('selectSession', $session->id)->set('actualAt', '2026-06-01T10:00')
        ->set('reconciliationReason', 'Latihan terlaksana')->call('reconcile', 'complete')->assertHasNoErrors()
        ->set('reconciliationReason', 'Periksa kelengkapan')->set('verificationSessions', [$session->id])
        ->call('reconcile', 'verify')->assertHasErrors('reconciliation')
        ->call('reconcileMissing')->call('reconcile', 'verify')->assertHasNoErrors();

    expect($session->fresh()->execution_status)->toBe('verified');
    expect($session->fresh()->is_active)->toBeFalse();
    expect($session->attendances()->sole()->status)->toBe('absent');
    $this->assertDatabaseHas('assessment_audit_logs', ['action' => 'attendance.session_reconciled', 'subject_id' => $session->id]);
});

test('audit reconciles a school without writing marks or grades', function () {
    $data = integrityFixture();
    integritySession($data, 'scheduled', '2026-08-01', null, true);
    $data['config']->scores()->create(['student_id' => $data['student']->id, 'assessment_factor_id' => $data['factor']->id,
        'score' => 0, 'source' => 'attendance']);

    $this->artisan('attendance:audit', ['--school' => $data['school']->id, '--details' => true])
        ->expectsOutputToContain('"aktivitas_mendatang_denominator_lama":1')
        ->expectsOutputToContain('"zero_without_session":1')
        ->assertSuccessful();

    expect($data['config']->scores()->sole()->score)->toBe(0.0);
    expect(Attendance::query()->count())->toBe(0);
});

test('summary and detail use recorded marks for physical presence with the same verified scope', function () {
    $data = integrityFixture();
    integritySession($data, 'verified', '2026-06-01', 'late');
    integritySession($data, 'completed', '2026-06-02');
    integritySession($data, 'scheduled', '2026-08-01', null, true);

    Livewire::test(AttendanceReport::class)->set('academicYearId', $data['year']->id)
        ->assertViewHas('rows', fn ($rows) => $rows->sole()['presence_percentage'] === 100.0
            && $rows->sole()['unrecorded'] === 1);
    Livewire::test(AttendanceDetail::class)->set('academicYearId', $data['year']->id)->set('period', 'year')
        ->call('workspaceRows', 0)->assertReturned(fn (array $block) => $block['rows'][0]['values']['summary-total-percentage'] === '100%'
            && $block['rows'][0]['values']['summary-total-completeness'] === '50%');
});

test('GPS check-in invalidates the source fingerprint without prematurely adding an official session', function () {
    $data = integrityFixture();
    integritySession($data, 'verified', '2026-06-01', 'present');
    $open = integritySession($data, 'scheduled', '2026-07-01', null, true);
    $open->update(['open_at' => now()->subMinute(), 'close_at' => now()->addMinute(),
        'allow_self_checkin' => true, 'latitude' => -5.14, 'longitude' => 119.41, 'radius_m' => 100, 'max_accuracy_m' => 50]);
    $assessment = app(AssessmentService::class);
    $assessment->syncAttendanceScores($data['config']);
    expect($assessment->attendanceSyncStatus($data['config'])['is_stale'])->toBeFalse();

    $attendance = app(AttendanceService::class)->checkInGps($open, $data['student'], -5.14, 119.41, 5);

    expect($attendance->source)->toBe('gps');
    expect($assessment->attendanceSyncStatus($data['config'])['is_stale'])->toBeTrue();
    expect($assessment->attendanceScore($data['config'], $data['student']))->toBe(100.0);
});

test('backdated roster generation excludes students enrolled after the session date', function () {
    $data = integrityFixture();
    $late = Student::factory()->create(['school_id' => $data['school']->id, 'status' => 'active']);
    $late->enrollments()->create(['academic_year_id' => $data['year']->id,
        'classroom_id' => $data['class']->id, 'status' => 'active', 'enrolled_at' => '2026-06-10']);
    $session = AttendanceSession::query()->create(['activity_id' => $data['activity']->id, 'name' => 'Sesi Juni',
        'open_at' => '2026-06-01 08:00:00', 'close_at' => '2026-06-01 10:00:00', 'participant_scope' => 'all']);

    app(AttendanceService::class)->syncParticipants($session);

    expect($session->participants()->pluck('student_id')->all())->toBe([$data['student']->id]);
});
