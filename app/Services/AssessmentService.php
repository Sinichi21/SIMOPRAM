<?php

namespace App\Services;

use App\Models\ActivityAssessment;
use App\Models\AssessmentConfig;
use App\Models\FinalGrade;
use App\Models\GradeScaleConfig;
use App\Models\Student;
use App\Models\StudentScore;
use App\Support\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssessmentService
{
    /*
    |--------------------------------------------------------------------------
    | Bobot status kehadiran
    |--------------------------------------------------------------------------
    */

    public function attendanceScore(
        AssessmentConfig $config,
        Student $student
    ): ?float {
        if (config('attendance.verified_scoring')) {
            return app(AttendanceCalculation::class)->semester($config, [$student->id])[$student->id]['official'];
        }

        return $this->legacyAttendanceScore($config, $student);
    }

    public function legacyAttendanceScore(AssessmentConfig $config, Student $student): float
    {
        /*
        |--------------------------------------------------------------------------
        | Denominator menggunakan sesi tempat siswa benar-benar menjadi peserta.
        |--------------------------------------------------------------------------
        */

        $participations =
            $student
                ->attendanceParticipations()
                ->whereHas(
                    'session',
                    fn ($query) => $query->active()
                )
                ->whereHas(
                    'session.activity',
                    function ($query) use (
                        $config
                    ): void {
                        $query->where('activity_type', 'regular');
                        $query->where(
                            'academic_year_id',
                            $config
                                ->academic_year_id
                        );

                        if (
                            $config
                                ->semester_id
                        ) {
                            $query->where(
                                'semester_id',
                                $config
                                    ->semester_id
                            );
                        }
                    }
                )
                ->with([
                    'session.attendances' => fn ($query) => $query->where(
                        'student_id',
                        $student->id
                    ),
                ])
                ->get();

        $totalSessions =
            $participations->count();

        if ($totalSessions === 0) {
            return 0;
        }

        $points = 0.0;
        $weights = app(AttendanceWeightService::class)->factors();

        foreach ($participations as $participation) {

            $attendance =
                $participation
                    ->session
                    ?->attendances
                    ?->first();

            if (! $attendance) {
                /*
                |--------------------------------------------------------------------------
                | Belum tercatat dianggap 0.
                |--------------------------------------------------------------------------
                */

                continue;
            }

            $points +=
                $weights[
                    $attendance->status
                ] ?? 0;
        }

        return round(
            ($points / $totalSessions)
            * 100,
            2
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Sinkronkan faktor otomatis
    |--------------------------------------------------------------------------
    */

    public function syncAutomaticScores(
        AssessmentConfig $config,
        Student $student
    ): void {
        $config->loadMissing(
            'items.factor'
        );

        $items = $config->items->filter(fn ($item) => $item->factor->source_type === 'attendance');
        if ($items->isEmpty()) {
            return;
        }
        app(SemesterClosureService::class)->assertOpen($config->academic_year_id, $config->semester_id);
        $calculation = config('attendance.verified_scoring')
            ? app(AttendanceCalculation::class)->semester($config, [$student->id])[$student->id] : null;
        $score = $calculation ? $calculation['official'] : $this->legacyAttendanceScore($config, $student);
        foreach ($items as $item) {

            $this->writeAttendanceScore($config, $student, $item->assessment_factor_id, $score, $calculation);
        }
    }

    private function writeAttendanceScore(AssessmentConfig $config, Student $student, int $factorId, ?float $score, ?array $calculation): bool
    {
        $writer = app(StudentScoreWriter::class);
        if ($score === null) {
            if ($writer->deleteAutomatic($config->id, $student->id, $factorId, StudentScoreWriter::SOURCE_ATTENDANCE)) {
                $this->invalidateFinalGrades($config, [$student->id]);
            }

            return false;
        }

        return $writer->writeAutomatic(
            assessmentConfigId: $config->id, studentId: $student->id, assessmentFactorId: $factorId,
            score: $score, source: StudentScoreWriter::SOURCE_ATTENDANCE,
            sourceVersion: $calculation['weight_version'] ?? app(AttendanceWeightService::class)->version(),
            notes: 'Sinkronisasi otomatis nilai kehadiran', attendanceFingerprint: $calculation['fingerprint'] ?? null,
        )['written'];
    }

    /*
    |--------------------------------------------------------------------------
    | Nilai manual
    |--------------------------------------------------------------------------
    */

    public function saveManualScore(
        AssessmentConfig $config,
        Student $student,
        int $factorId,
        float $score,
        ?string $notes = null
    ): StudentScore {
        return DB::transaction(function () use ($config, $student, $factorId, $score, $notes): StudentScore {
            app(StudentScoreWriter::class)->assertMemberOpen($config->id, $student->id);

            return $this->saveOpenManualScore($config, $student, $factorId, $score, $notes);
        }, 3);
    }

    private function saveOpenManualScore(
        AssessmentConfig $config,
        Student $student,
        int $factorId,
        float $score,
        ?string $notes
    ): StudentScore {
        if (StudentScore::query()
            ->where('assessment_config_id', $config->id)
            ->where('student_id', $student->id)
            ->where('assessment_factor_id', $factorId)
            ->where('source', '!=', 'manual')
            ->exists()) {
            throw ValidationException::withMessages([
                'scores' => 'Nilai otomatis terkunci. Ubah nilai melalui form atau rekap sumbernya.',
            ]);
        }

        if ((int) $config->participation_factor_id === $factorId) {
            throw ValidationException::withMessages(['scores' => 'Nilai keaktifan dihitung dari poin kegiatan.']);
        }
        if (
            $score < 0
            ||
            $score > 100
        ) {
            throw ValidationException::withMessages([
                'scores' => 'Nilai harus antara 0 sampai 100.',
            ]);
        }

        $item =
            $config
                ->items()
                ->with('factor')
                ->where(
                    'assessment_factor_id',
                    $factorId
                )
                ->firstOrFail();

        if (
            $item->factor
                ->source_type !==
            'manual'
        ) {
            throw ValidationException::withMessages([
                'scores' => 'Faktor otomatis tidak dapat diisi manual.',
            ]);
        }

        return StudentScore::query()
            ->updateOrCreate(
                [
                    'assessment_config_id' => $config->id,

                    'student_id' => $student->id,

                    'assessment_factor_id' => $factorId,
                ],
                [
                    'score' => round(
                        $score,
                        2
                    ),

                    'source' => 'manual',

                    'entered_by' => auth()->id(),

                    'notes' => $notes,
                ]
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Hitung nilai akhir
    |--------------------------------------------------------------------------
    */

    public function recalculateIfComplete(AssessmentConfig $config, Student $student): ?FinalGrade
    {
        if ($config->items->isEmpty()) {
            return null;
        }

        try {
            return $this->calculateFinalGrade($config, $student);
        } catch (ValidationException) {
            $this->invalidateFinalGrades($config, [$student->id]);

            return null;
        }
    }

    public function calculateFinalGrade(
        AssessmentConfig $config,
        Student $student
    ): FinalGrade {
        return DB::transaction(function () use ($config, $student): FinalGrade {
            $grade = app(StudentScoreWriter::class)->lockMemberGrade($config->id, $student->id);

            return $grade?->finalized_at ? $grade : $this->recalculateGrade($config, $student);
        }, 3);
    }

    private function recalculateGrade(AssessmentConfig $config, Student $student): FinalGrade
    {
        $config->loadMissing(
            'items.factor'
        );

        $this->syncAutomaticScores(
            $config,
            $student
        );

        $scores =
            StudentScore::query()
                ->where(
                    'assessment_config_id',
                    $config->id
                )
                ->where(
                    'student_id',
                    $student->id
                )
                ->get()
                ->keyBy(
                    'assessment_factor_id'
                );

        $summary = $this->summarizeStoredScores($config, $student, $scores);

        return DB::transaction(
            fn () => FinalGrade::query()->updateOrCreate(
                ['assessment_config_id' => $config->id, 'student_id' => $student->id],
                [
                    'final_score' => $summary->final_score,
                    'letter_grade' => $summary->letter_grade,
                    'description' => $summary->description,
                    'attendance_source_version' => app(AttendanceWeightService::class)->version(),
                    'assessment_config_signature' => $this->configurationSignature($config),
                    'calculated_at' => now(),
                    'calculated_by' => auth()->id(),
                ],
            )
        );
    }

    public function summarizeStoredScores(AssessmentConfig $config, Student $student, Collection $scores, ?string $manualDescription = null, ?Collection $gradeScales = null): FinalGrade
    {
        $finalScore = 0.0;

        foreach ($config->items as $item) {

            $score =
                $scores->get(
                    $item
                        ->assessment_factor_id
                );

            if ($score?->score === null) {
                throw ValidationException::withMessages([
                    'scores' => 'Nilai '
                        .$item->factor->name
                        .' untuk '
                        .$student->name
                        .' belum diisi.',
                ]);
            }

            $finalScore +=
                (float) $score->score
                *
                (
                    (float)
                    $item->weight
                    /
                    100
                );
        }

        $finalScore =
            round(
                $finalScore,
                2
            );

        $scoutLevelId = $student->relationLoaded('scoutLevelHistories')
            ? $student->scoutLevelHistories->firstWhere('is_active', true)?->scout_level_id
            : $student->scoutLevelHistories()->where('academic_year_id', $config->academic_year_id)
                ->where('is_active', true)->latest('id')->value('scout_level_id');
        $grade = $gradeScales === null
            ? $this->resolveGrade($finalScore, $scoutLevelId)
            : $this->gradeFromScale($finalScore, $gradeScales->get($scoutLevelId ?? 0) ?? $gradeScales->get(0));

        return new FinalGrade([
            'final_score' => $finalScore,
            'letter_grade' => $grade['letter_grade'] ?? null,
            'description' => $grade['description'] ?? null,
            'manual_description' => $manualDescription,
        ]);
    }

    protected function resolveGrade(
        float $score,
        ?int $scoutLevelId = null
    ): array {
        $schoolId =
            app(SchoolContext::class)
                ->id();

        $config =
            GradeScaleConfig::query()
                ->where(
                    'is_active',
                    true
                )
                ->with('scales')
                ->where(function ($query) use ($scoutLevelId): void {
                    $query->whereNull('scout_level_id');
                    if ($scoutLevelId !== null) {
                        $query->orWhere('scout_level_id', $scoutLevelId);
                    }
                })
                ->orderByRaw('CASE WHEN scout_level_id IS NULL THEN 1 ELSE 0 END')
                ->latest('id')
                ->first();

        return $this->gradeFromScale($score, $config);
    }

    public function activeGradeScales(): Collection
    {
        return GradeScaleConfig::query()->where('is_active', true)->with('scales')->latest('id')->get()
            ->unique(fn (GradeScaleConfig $config): int => $config->scout_level_id ?? 0)
            ->keyBy(fn (GradeScaleConfig $config): int => $config->scout_level_id ?? 0);
    }

    private function gradeFromScale(float $score, ?GradeScaleConfig $config): array
    {
        if (! $config) {
            return [
                'letter_grade' => null,

                'description' => null,
            ];
        }

        $scale =
            $config
                ->scales
                ->first(
                    fn ($scale) => $score >=
                            (float)
                            $scale
                                ->min_score
                        &&
                        $score <=
                            (float)
                            $scale
                                ->max_score
                );

        return [
            'letter_grade' => $scale
                ?->letter_grade,

            'description' => $scale
                ?->description,
        ];
    }

    public function syncAttendanceScores(
        AssessmentConfig $config
    ): int {
        $config->loadMissing([
            'items.factor',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Cari faktor yang bersumber dari absensi
        |--------------------------------------------------------------------------
        */

        $attendanceItems =
            $config
                ->items
                ->filter(
                    fn ($item): bool => $item->factor
                        &&
                        $item->factor
                            ->source_type
                        === 'attendance'
                );

        if (
            $attendanceItems
                ->isEmpty()
        ) {
            return 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Siswa pada tahun ajaran konfigurasi
        |--------------------------------------------------------------------------
        */

        app(SemesterClosureService::class)->assertOpen($config->academic_year_id, $config->semester_id);
        $updated = 0;
        $calculator = app(AttendanceCalculation::class);
        $verifiedScoring = config('attendance.verified_scoring');

        Student::query()->where('status', 'active')
            ->whereHas('enrollments', fn ($query) => $query->where('academic_year_id', $config->academic_year_id))
            ->chunkById(100, function ($students) use ($config, $attendanceItems, $calculator, $verifiedScoring, &$updated): void {
                $calculations = $verifiedScoring ? $calculator->semester($config, $students->modelKeys()) : [];
                foreach ($students as $student) {
                    $calculation = $calculations[$student->id] ?? null;
                    $score = $calculation ? $calculation['official'] : $this->legacyAttendanceScore($config, $student);
                    foreach ($attendanceItems as $item) {
                        $updated += (int) $this->writeAttendanceScore($config, $student, $item->assessment_factor_id, $score, $calculation);
                    }
                }
            });

        return $updated;
    }

    public function attendanceSyncStatus(
        AssessmentConfig $config,
        bool $includeStudents = false,
        ?Collection $selectedStudents = null,
    ): array {
        $config->loadMissing([
            'items.factor',
        ]);

        $factorIds =
            $config
                ->items
                ->filter(
                    fn ($item): bool => $item->factor
                        &&
                        $item->factor
                            ->source_type
                        === 'attendance'
                )
                ->pluck(
                    'assessment_factor_id'
                )
                ->values();

        if (
            $factorIds
                ->isEmpty()
        ) {
            return [
                'version' => app(
                    AttendanceWeightService::class
                )->version(),

                'expected_count' => 0,

                'current_count' => 0,

                'stale_count' => 0,

                'is_stale' => false,
            ];
        }

        $studentIds =
            ($selectedStudents ?? Student::query()
                ->where(
                    'status',
                    'active'
                )
                ->whereHas(
                    'enrollments',
                    fn ($query) => $query->where(
                        'academic_year_id',
                        $config
                            ->academic_year_id
                    )
                )
                ->pluck('id'))
                ->diff($config->finalGrades()->whereNotNull('finalized_at')->pluck('student_id'));

        $version =
            app(
                AttendanceWeightService::class
            )->version();

        $expectedCount =
            $studentIds->count()
            *
            $factorIds->count();

        if (config('attendance.verified_scoring')) {
            $currentCount = 0;
            $incomplete = 0;
            $staleStudents = [];
            foreach ($studentIds->chunk(100) as $ids) {
                $calculations = app(AttendanceCalculation::class)->semester($config, $ids->values()->all());
                $stored = $config->scores()->whereIn('student_id', $ids)->whereIn('assessment_factor_id', $factorIds)
                    ->get()->keyBy(fn (StudentScore $score): string => $score->student_id.':'.$score->assessment_factor_id);
                foreach ($calculations as $studentId => $result) {
                    foreach ($factorIds as $factorId) {
                        $score = $stored->get($studentId.':'.$factorId);
                        if ($score?->source === StudentScoreWriter::SOURCE_MANUAL
                            || ($result['official'] !== null && $score?->source === StudentScoreWriter::SOURCE_ATTENDANCE
                                && $score->source_version === $result['weight_version']
                                && $score->attendance_fingerprint === $result['fingerprint']
                                && $score->score === $result['official'])) {
                            $currentCount++;
                        } else {
                            $incomplete += (int) ($result['official'] === null);
                            $staleStudents[$studentId] = true;
                        }
                    }
                }
            }

            return [
                'version' => $version, 'expected_count' => $expectedCount, 'current_count' => $currentCount,
                'stale_count' => $expectedCount - $currentCount, 'incomplete_count' => $incomplete,
                'is_stale' => $currentCount !== $expectedCount,
            ] + ($includeStudents ? ['stale_students' => $staleStudents] : []);
        }

        /*
        |--------------------------------------------------------------------------
        | Score yang sudah menggunakan version terbaru
        |--------------------------------------------------------------------------
        */

        $currentCount =
            StudentScore::query()
                ->where(
                    'assessment_config_id',
                    $config->id
                )
                ->whereIn(
                    'student_id',
                    $studentIds
                )
                ->whereIn(
                    'assessment_factor_id',
                    $factorIds
                )
                ->where(
                    'source',
                    'attendance'
                )
                ->where(
                    'source_version',
                    $version
                )
                ->count();

        $staleCount =
            max(
                0,
                $expectedCount
                - $currentCount
            );

        return [
            'version' => $version,

            'expected_count' => $expectedCount,

            'current_count' => $currentCount,

            'stale_count' => $staleCount,

            'is_stale' => $staleCount > 0,
        ];
    }

    public function finalGradeSyncStatus(
        AssessmentConfig $config
    ): array {
        $config->loadMissing([
            'items.factor',
        ]);

        $currentConfigSignature =
            $this->configurationSignature(
                $config
            );

        /*
        |--------------------------------------------------------------------------
        | Siswa yang termasuk periode konfigurasi
        |--------------------------------------------------------------------------
        */

        $studentIds =
            Student::query()
                ->where(
                    'status',
                    'active'
                )
                ->whereHas(
                    'enrollments',
                    fn ($query) => $query->where(
                        'academic_year_id',
                        $config->academic_year_id
                    )
                )
                ->pluck('id');

        $expectedCount =
            $studentIds->count();

        /*
        |--------------------------------------------------------------------------
        | Apakah konfigurasi menggunakan faktor absensi?
        |--------------------------------------------------------------------------
        */

        $usesAttendance =
            $config
                ->items
                ->contains(
                    fn ($item): bool => $item->factor
                        &&
                        $item->factor->source_type
                            === 'attendance'
                );

        $attendanceVersion =
            app(
                AttendanceWeightService::class
            )->version();

        if ($expectedCount === 0) {
            return [
                'version' => $attendanceVersion,

                'uses_attendance' => $usesAttendance,

                'expected_count' => 0,

                'current_count' => 0,

                'stale_count' => 0,

                'missing_final_count' => 0,

                'attendance_version_stale_count' => 0,

                'score_changed_count' => 0,

                'configuration_signature' => $currentConfigSignature,

                'configuration_changed_count' => 0,

                'is_stale' => false,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Final Grade
        |--------------------------------------------------------------------------
        */

        $finalGrades =
            FinalGrade::query()
                ->where(
                    'assessment_config_id',
                    $config->id
                )
                ->whereIn(
                    'student_id',
                    $studentIds
                )
                ->get()
                ->keyBy(
                    'student_id'
                );

        /*
        |--------------------------------------------------------------------------
        | Perubahan terakhir StudentScore per siswa
        |--------------------------------------------------------------------------
        |
        | Ini membuat perubahan dari sumber mana pun terdeteksi:
        |
        | - attendance
        | - manual
        | - system
        | - activity assessment
        |
        |--------------------------------------------------------------------------
        */

        $latestScoreUpdates =
            StudentScore::query()
                ->where(
                    'assessment_config_id',
                    $config->id
                )
                ->whereIn(
                    'student_id',
                    $studentIds
                )
                ->selectRaw(
                    'student_id, MAX(updated_at) AS latest_score_at'
                )
                ->groupBy(
                    'student_id'
                )
                ->pluck(
                    'latest_score_at',
                    'student_id'
                );

        /*
        |--------------------------------------------------------------------------
        | Hitung status
        |--------------------------------------------------------------------------
        */

        $staleCount = 0;

        $missingFinalCount = 0;

        $attendanceVersionStaleCount = 0;

        $scoreChangedCount = 0;

        $configurationChangedCount = 0;
        $staleAttendanceStudents = $usesAttendance && config('attendance.verified_scoring')
            ? ($this->attendanceSyncStatus($config, includeStudents: true)['stale_students'] ?? [])
            : [];

        foreach (
            $studentIds as $studentId
        ) {
            $finalGrade =
                $finalGrades->get(
                    $studentId
                );

            /*
            |--------------------------------------------------------------------------
            | Belum punya FinalGrade
            |--------------------------------------------------------------------------
            */

            if (! $finalGrade) {
                $staleCount++;

                $missingFinalCount++;

                continue;
            }

            if ($finalGrade->finalized_at) {
                continue;
            }

            $studentIsStale = isset($staleAttendanceStudents[$studentId]);

            /*
            |--------------------------------------------------------------------------
            | Konfigurasi Penilaian Berubah
            |--------------------------------------------------------------------------
            */

            if (
                ! $finalGrade
                    ->assessment_config_signature
                ||
                ! hash_equals(
                    $currentConfigSignature,
                    (string) $finalGrade
                        ->assessment_config_signature
                )
            ) {
                $studentIsStale =
                    true;

                $configurationChangedCount++;
            }

            /*
            |--------------------------------------------------------------------------
            | Versi absensi berubah
            |--------------------------------------------------------------------------
            |
            | Hanya diperiksa jika konfigurasi memang mempunyai faktor attendance.
            |--------------------------------------------------------------------------
            */

            if (
                $usesAttendance
                &&
                (
                    $finalGrade
                        ->attendance_source_version
                    === null
                    ||
                    (int) $finalGrade
                        ->attendance_source_version
                        !== $attendanceVersion
                )
            ) {
                $studentIsStale =
                    true;

                $attendanceVersionStaleCount++;
            }

            /*
            |--------------------------------------------------------------------------
            | StudentScore berubah setelah FinalGrade dihitung
            |--------------------------------------------------------------------------
            */

            $latestScoreAt =
                $latestScoreUpdates->get(
                    $studentId
                );

            if ($latestScoreAt) {
                $scoreChanged =
                    ! $finalGrade
                        ->calculated_at
                    ||
                    $finalGrade
                        ->calculated_at
                        ->lt(
                            Carbon::parse(
                                $latestScoreAt
                            )
                        );

                if ($scoreChanged) {
                    $studentIsStale =
                        true;

                    $scoreChangedCount++;
                }
            }

            /*
            |--------------------------------------------------------------------------
            | FinalGrade legacy tanpa calculated_at
            |--------------------------------------------------------------------------
            */

            if (
                ! $latestScoreAt
                &&
                ! $finalGrade
                    ->calculated_at
            ) {
                $studentIsStale =
                    true;

                $scoreChangedCount++;
            }

            if ($studentIsStale) {
                $staleCount++;
            }
        }

        return [
            'version' => $attendanceVersion,

            'uses_attendance' => $usesAttendance,

            'expected_count' => $expectedCount,

            'current_count' => max(
                0,
                $expectedCount
                - $staleCount
            ),

            'stale_count' => $staleCount,

            'missing_final_count' => $missingFinalCount,

            'attendance_version_stale_count' => $attendanceVersionStaleCount,

            'score_changed_count' => $scoreChangedCount,

            'configuration_changed_count' => $configurationChangedCount,

            'configuration_signature' => $currentConfigSignature,

            'is_stale' => $staleCount > 0,
        ];
    }

    public function syncFinalGrades(
        AssessmentConfig $config
    ): int {
        $students =
            Student::query()
                ->where(
                    'status',
                    'active'
                )
                ->whereHas(
                    'enrollments',
                    fn ($query) => $query->where(
                        'academic_year_id',
                        $config->academic_year_id
                    )
                )
                ->get();

        $updated = 0;

        foreach ($students as $student) {
            try {
                $this->calculateFinalGrade(
                    $config,
                    $student
                );

                $updated++;
            } catch (ValidationException) {
                /*
                |--------------------------------------------------------------------------
                | Nilai faktor yang belum lengkap tetap ditandai belum sinkron.
                |--------------------------------------------------------------------------
                */
            }
        }

        return $updated;
    }

    public function syncAllScores(
        AssessmentConfig $config
    ): array {

        app(
            SemesterClosureService::class
        )
            ->assertOpen(
                $config->academic_year_id,
                $config->semester_id
            );

        $beforeAttendance =
            $this->attendanceSyncStatus(
                $config
            );

        $beforeFinal =
            $this->finalGradeSyncStatus(
                $config
            );

        $result =
            DB::transaction(
                function () use (
                    $config
                ): array {
                    $activityService = app(ActivityAssessmentService::class);
                    $assessments = ActivityAssessment::query()
                        ->where('status', 'published')
                        ->whereIn('assessment_factor_id', $config->items()->pluck('assessment_factor_id'))
                        ->whereHas('activity', fn ($query) => $query
                            ->where('academic_year_id', $config->academic_year_id)
                            ->when($config->semester_id, fn ($query) => $query->where('semester_id', $config->semester_id)))
                        ->with('activity')
                        ->get()
                        ->unique(fn ($assessment) => $assessment->assessment_factor_id.':'.$assessment->activity->semester_id);

                    foreach ($assessments as $assessment) {
                        if ($activityService->resolveAssessmentConfig($assessment)?->id === $config->id) {
                            $activityService->syncToStudentScores($assessment);
                        }
                    }

                    $attendanceUpdated =
                        $this->syncAttendanceScores(
                            $config
                        );

                    app(ActivityParticipationService::class)->sync($config);

                    $finalGradesUpdated =
                        $this->syncFinalGrades(
                            $config
                        );

                    return [
                        'attendance_scores' => $attendanceUpdated,

                        'final_grades' => $finalGradesUpdated,
                    ];
                }
            );

        $afterAttendance =
            $this->attendanceSyncStatus(
                $config
            );

        $afterFinal =
            $this->finalGradeSyncStatus(
                $config
            );

        app(
            AssessmentAuditService::class
        )
            ->record(
                action: 'assessment.synchronized',

                subject: $config,

                description: 'Data penilaian disinkronkan.',

                oldValues: [
                    'attendance_stale' => $beforeAttendance[
                            'stale_count'
                        ]
                        ?? 0,

                    'final_stale' => $beforeFinal[
                            'stale_count'
                        ]
                        ?? 0,
                ],

                newValues: [
                    'attendance_stale' => $afterAttendance[
                            'stale_count'
                        ]
                        ?? 0,

                    'final_stale' => $afterFinal[
                            'stale_count'
                        ]
                        ?? 0,
                ],

                metadata: [
                    'attendance_scores_updated' => $result[
                            'attendance_scores'
                        ],

                    'final_grades_updated' => $result[
                            'final_grades'
                        ],

                    'academic_year_id' => $config
                        ->academic_year_id,

                    'semester_id' => $config
                        ->semester_id,
                ],

                module: 'synchronization'
            );

        return $result;
    }

    public function invalidateFinalGrades(
        AssessmentConfig $config,
        ?iterable $studentIds = null
    ): int {
        $query =
            FinalGrade::query()
                ->whereNull('finalized_at')
                ->where(
                    'assessment_config_id',
                    $config->id
                );

        if ($studentIds !== null) {
            $ids =
                collect(
                    $studentIds
                )
                    ->map(
                        fn ($id): int => (int) $id
                    )
                    ->filter()
                    ->unique()
                    ->values();

            if ($ids->isEmpty()) {
                return 0;
            }

            $query->whereIn(
                'student_id',
                $ids
            );
        }

        /*
        |--------------------------------------------------------------------------
        | calculated_at = null berarti nilai akhir wajib dihitung ulang.
        |--------------------------------------------------------------------------
        */

        return $query->update([
            'calculated_at' => null,

            'calculated_by' => null,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Assessment Configuration Signature
    |--------------------------------------------------------------------------
    |
    | Signature digunakan untuk mendeteksi perubahan struktur konfigurasi
    | penilaian tanpa bergantung pada version counter manual.
    |
    */

    public function configurationSignature(
        AssessmentConfig $config
    ): string {
        $config->loadMissing([
            'items.factor',
        ]);

        /*
        |--------------------------------------------------------------------------
        | Urutkan berdasarkan assessment_factor_id agar signature deterministik.
        |--------------------------------------------------------------------------
        */

        $items =
            $config
                ->items
                ->sortBy(
                    fn ($item): int => (int) $item
                        ->assessment_factor_id
                )
                ->values()
                ->map(
                    function ($item): array {
                        return [
                            'assessment_factor_id' => (int) $item
                                ->assessment_factor_id,

                            /*
                            |--------------------------------------------------------------------------
                            | Normalisasi menjadi string agar:
                            |
                            | 20
                            | 20.0
                            | 20.00
                            |
                            | menghasilkan representasi yang konsisten.
                            |--------------------------------------------------------------------------
                            */

                            'weight' => number_format(
                                (float) $item
                                    ->weight,
                                4,
                                '.',
                                ''
                            ),

                            'source_type' => $item
                                ->factor
                                ?->source_type,
                        ];
                    }
                )
                ->all();

        /*
        |--------------------------------------------------------------------------
        | Hanya field yang berpengaruh terhadap perhitungan.
        |--------------------------------------------------------------------------
        */

        $payload = [
            'attendance_activity_type' => 'regular',
            'assessment_config_id' => (int) $config->id,

            'academic_year_id' => (int) $config
                ->academic_year_id,

            'semester_id' => (int) $config
                ->semester_id,

            'items' => $items,
            'grade_ranges' => GradeScaleConfig::where('is_active', true)->with('scales')->orderBy('id')->get()
                ->map(fn ($scaleConfig): array => [
                    'id' => $scaleConfig->id,
                    'scout_level_id' => $scaleConfig->scout_level_id,
                    'scales' => $scaleConfig->scales->map(fn ($scale): array => $scale->only(['letter_grade', 'min_score', 'max_score', 'description']))->all(),
                ])->all(),
        ];

        return hash(
            'sha256',
            json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE
                |
                JSON_UNESCAPED_SLASHES
                |
                JSON_PRESERVE_ZERO_FRACTION
            )
        );
    }
}
