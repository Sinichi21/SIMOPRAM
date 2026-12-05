<?php

namespace App\Services;

use App\Models\ActivityAssessment;
use App\Models\ActivityAssessmentTarget;
use App\Models\ActivityAssessmentTargetMember;
use App\Models\AssessmentConfig;
use App\Models\ScoutUnit;
use App\Models\Student;
use App\Models\StudentScore;
use App\Support\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ActivityAssessmentService
{
    public function syncTeamMembers(ActivityAssessmentTarget $target): int
    {
        abort_unless(app(SchoolContext::class)->hasSchool(), 409, 'Pilih sekolah aktif terlebih dahulu.');

        return DB::transaction(function () use ($target): int {
            $target = ActivityAssessmentTarget::query()->lockForUpdate()->findOrFail($target->id);
            $assessment = ActivityAssessment::query()->with('activity')->findOrFail($target->activity_assessment_id);

            $this->assertPeriodOpen($assessment);

            if (! $assessment->isPublished() || $assessment->mode !== 'team' || ! $target->scout_unit_id) {
                throw ValidationException::withMessages([
                    'members' => 'Pembaruan anggota hanya tersedia untuk penilaian regu yang sudah dipublikasikan.',
                ]);
            }

            $unit = ScoutUnit::query()
                ->where('academic_year_id', $assessment->activity->academic_year_id)
                ->where('is_active', true)
                ->findOrFail($target->scout_unit_id);

            if (! $this->resolveAssessmentConfig($assessment)) {
                throw ValidationException::withMessages([
                    'members' => 'Siapkan konfigurasi penilaian aktif dengan faktor kegiatan ini sebelum memperbarui anggota.',
                ]);
            }

            $memberIds = $unit->memberships()
                ->whereNull('left_at')
                ->whereHas('student')
                ->pluck('student_id')
                ->unique();

            if ($memberIds->isEmpty()) {
                throw ValidationException::withMessages([
                    'members' => 'Lengkapi anggota aktif regu di Master Regu / Barung terlebih dahulu.',
                ]);
            }

            $previousIds = $target->members()->pluck('student_id');
            $addedIds = $memberIds->diff($previousIds)->values();

            foreach ($addedIds as $studentId) {
                $target->members()->create(['student_id' => $studentId]);
            }

            $this->syncToStudentScores($assessment);

            if ($addedIds->isNotEmpty()) {
                app(AssessmentAuditService::class)->record(
                    action: 'activity_assessment.members_synced',
                    subject: $target,
                    description: 'Anggota regu ditambahkan ke penerima nilai kegiatan.',
                    oldValues: ['student_ids' => $previousIds->all()],
                    newValues: ['student_ids' => $previousIds->merge($addedIds)->all()],
                    metadata: ['activity_assessment_id' => $assessment->id, 'added_student_ids' => $addedIds->all()],
                    module: 'activity_assessment',
                );
            }

            return $addedIds->count();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Validasi Publish
    |--------------------------------------------------------------------------
    */

    public function validateForPublish(
        ActivityAssessment $assessment
    ): void {
        $assessment->loadMissing([
            'criteria',
            'activity',
            'factor',
        ]);

        if (! $assessment->activity) {
            throw ValidationException::withMessages([
                'assessment' => 'Kegiatan pada form penilaian tidak ditemukan.',
            ]);
        }

        if (! $assessment->is_special && ! $assessment->factor) {
            throw ValidationException::withMessages([
                'assessment_factor_id' => 'Faktor penilaian tidak ditemukan.',
            ]);
        }

        if (
            ! in_array(
                $assessment->mode,
                [
                    'individual',
                    'team',
                ],
                true
            )
        ) {
            throw ValidationException::withMessages([
                'mode' => 'Mode penilaian tidak valid.',
            ]);
        }

        if (
            $assessment->criteria->isEmpty()
        ) {
            throw ValidationException::withMessages([
                'criteria' => 'Form penilaian harus memiliki minimal satu kriteria.',
            ]);
        }

        $totalWeight =
            (float) $assessment
                ->criteria
                ->sum('weight');

        if (
            abs(
                $totalWeight - 100
            ) > 0.01
        ) {
            throw ValidationException::withMessages([
                'criteria' => 'Total bobot seluruh kriteria harus tepat 100%. '
                    .'Total saat ini '
                    .number_format(
                        $totalWeight,
                        2
                    )
                    .'%.',
            ]);
        }

        foreach (
            $assessment->criteria as $criterion
        ) {
            if (
                (float) $criterion->max_score
                <= 0
            ) {
                throw ValidationException::withMessages([
                    'criteria' => "Nilai maksimum kriteria {$criterion->name} "
                        .'harus lebih besar dari 0.',
                ]);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Generate Target
    |--------------------------------------------------------------------------
    */

    public function prepareTargets(
        ActivityAssessment $assessment
    ): int {
        $this->assertPeriodOpen(
            $assessment
        );

        $assessment->loadMissing(
            'activity.scoutLevels'
        );

        if (! $assessment->activity) {
            throw ValidationException::withMessages([
                'activity' => 'Kegiatan tidak ditemukan.',
            ]);
        }

        return $assessment->mode === 'team'
            ? $this->prepareTeamTargets(
                $assessment
            )
            : $this->prepareIndividualTargets(
                $assessment
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Target Individu
    |--------------------------------------------------------------------------
    */

    protected function prepareIndividualTargets(
        ActivityAssessment $assessment
    ): int {
        $activity =
            $assessment->activity;

        $students =
            Student::query()
                ->where(
                    'status',
                    'active'
                )
                ->whereHas(
                    'enrollments',
                    function ($query) use (
                        $activity
                    ): void {
                        $query->where(
                            'academic_year_id',
                            $activity
                                ->academic_year_id
                        );
                    }
                )
                ->when(
                    $activity->scoutLevels->isNotEmpty(),
                    fn ($query) => $query->whereHas(
                        'scoutLevelHistories',
                        fn ($query) => $query
                            ->where(
                                'academic_year_id',
                                $activity->academic_year_id
                            )
                            ->whereIn(
                                'scout_level_id',
                                $activity->scoutLevels->modelKeys()
                            )
                            ->where('is_active', true)
                    )
                )
                ->orderBy(
                    'name'
                )
                ->get([
                    'id',
                ]);

        $studentIds =
            $students
                ->pluck('id')
                ->map(
                    fn ($id): int => (int) $id
                )
                ->all();

        /*
        |--------------------------------------------------------------------------
        | Hapus target lama yang belum pernah dinilai dan tidak lagi eligible.
        |--------------------------------------------------------------------------
        */

        $obsoleteQuery =
            $assessment
                ->targets()
                ->whereNull(
                    'assessed_at'
                )
                ->whereNotNull(
                    'student_id'
                );

        if (
            count($studentIds) > 0
        ) {
            $obsoleteQuery
                ->whereNotIn(
                    'student_id',
                    $studentIds
                );
        }

        $obsoleteQuery->lazyById()->each(fn ($target) => $target->delete());

        $created = 0;

        foreach (
            $studentIds as $studentId
        ) {
            $target =
                $assessment
                    ->targets()
                    ->firstOrCreate(
                        [
                            'student_id' => $studentId,
                        ],
                        [
                            'scout_unit_id' => null,

                            'total_score' => 0,

                            'normalized_score' => 0,
                        ]
                    );

            if (
                $target->wasRecentlyCreated
            ) {
                $created++;
            }
        }

        return $created;
    }

    /*
    |--------------------------------------------------------------------------
    | Target Regu
    |--------------------------------------------------------------------------
    */

    protected function prepareTeamTargets(
        ActivityAssessment $assessment
    ): int {
        $activity =
            $assessment->activity;

        $schoolId =
            app(
                SchoolContext::class
            )->id();

        abort_unless(
            $schoolId,
            409,
            'Pilih sekolah aktif terlebih dahulu.'
        );

        /*
        |--------------------------------------------------------------------------
        | Scout Unit
        |--------------------------------------------------------------------------
        */

        $unitQuery =
            ScoutUnit::query();

        if ($activity->scoutLevels->isNotEmpty()) {
            $unitQuery->whereIn(
                'scout_level_id',
                $activity->scoutLevels->modelKeys()
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Beberapa implementasi scout_units menyimpan academic_year_id,
        | beberapa tidak. Filter hanya jika kolom tersedia.
        |--------------------------------------------------------------------------
        */

        if (
            Schema::hasColumn(
                'scout_units',
                'academic_year_id'
            )
        ) {
            $unitQuery->where(
                'academic_year_id',
                $activity
                    ->academic_year_id
            );
        }

        if (
            Schema::hasColumn(
                'scout_units',
                'is_active'
            )
        ) {
            $unitQuery->where(
                'is_active',
                true
            );
        }

        $units =
            $unitQuery
                ->orderBy(
                    'name'
                )
                ->get();

        $unitIds =
            $units
                ->pluck('id')
                ->map(
                    fn ($id): int => (int) $id
                )
                ->all();

        /*
        |--------------------------------------------------------------------------
        | Hapus target kosong lama yang tidak lagi eligible.
        |--------------------------------------------------------------------------
        */

        $obsoleteQuery =
            $assessment
                ->targets()
                ->whereNull(
                    'assessed_at'
                )
                ->whereNotNull(
                    'scout_unit_id'
                );

        if (
            count($unitIds) > 0
        ) {
            $obsoleteQuery
                ->whereNotIn(
                    'scout_unit_id',
                    $unitIds
                );
        }

        $obsoleteQuery->lazyById()->each(fn ($target) => $target->delete());

        $created = 0;

        foreach (
            $units as $unit
        ) {
            $target =
                $assessment
                    ->targets()
                    ->firstOrCreate(
                        [
                            'scout_unit_id' => $unit->id,
                        ],
                        [
                            'student_id' => null,

                            'total_score' => 0,

                            'normalized_score' => 0,
                        ]
                    );

            if (
                $target->wasRecentlyCreated
            ) {
                $created++;
            }

            /*
            |--------------------------------------------------------------------------
            | Jika target sudah pernah dinilai, snapshot anggota tidak diubah.
            |--------------------------------------------------------------------------
            */

            if (
                $target->assessed_at
            ) {
                continue;
            }

            /*
            |--------------------------------------------------------------------------
            | Ambil anggota regu dari master.
            |--------------------------------------------------------------------------
            */

            $memberQuery =
                DB::table(
                    'scout_unit_members'
                )
                    ->where(
                        'scout_unit_id',
                        $unit->id
                    );

            if (
                Schema::hasColumn(
                    'scout_unit_members',
                    'school_id'
                )
            ) {
                $memberQuery->where(
                    'school_id',
                    $schoolId
                );
            }

            if (
                Schema::hasColumn(
                    'scout_unit_members',
                    'academic_year_id'
                )
            ) {
                $memberQuery->where(
                    'academic_year_id',
                    $activity
                        ->academic_year_id
                );
            }

            if (
                Schema::hasColumn(
                    'scout_unit_members',
                    'is_active'
                )
            ) {
                $memberQuery->where(
                    'is_active',
                    true
                );
            }

            if (
                Schema::hasColumn(
                    'scout_unit_members',
                    'left_at'
                )
            ) {
                $memberQuery->whereNull(
                    'left_at'
                );
            }

            $memberIds =
                $memberQuery
                    ->pluck(
                        'student_id'
                    )
                    ->unique()
                    ->filter()
                    ->map(
                        fn ($id): int => (int) $id
                    );

            /*
            |--------------------------------------------------------------------------
            | Reset snapshot hanya selama target belum dinilai.
            |--------------------------------------------------------------------------
            */

            $target
                ->members()
                ->lazyById()->each(fn ($member) => $member->delete());

            foreach (
                $memberIds as $studentId
            ) {
                ActivityAssessmentTargetMember::query()
                    ->create([
                        'activity_assessment_target_id' => $target->id,

                        'student_id' => $studentId,
                    ]);
            }
        }

        return $created;
    }

    /*
    |--------------------------------------------------------------------------
    | Publish Form
    |--------------------------------------------------------------------------
    */

    public function publish(
        ActivityAssessment $assessment
    ): void {
        $this->assertPeriodOpen(
            $assessment
        );

        DB::transaction(
            function () use (
                $assessment
            ): void {
                $this->validateForPublish(
                    $assessment
                );

                $this->prepareTargets(
                    $assessment
                );

                $assessment->update([
                    'status' => 'published',

                    'published_by' => auth()->id(),

                    'published_at' => now(),
                ]);
            }
        );

        app(
            AssessmentAuditService::class
        )
            ->record(
                action: 'activity_assessment.published',

                subject: $assessment,

                description: "Form penilaian {$assessment->title} dipublikasikan.",

                oldValues: [
                    'status' => 'draft',
                ],

                newValues: [
                    'status' => 'published',

                    'published_at' => $assessment
                        ->fresh()
                        ->published_at
                        ?->toISOString(),
                ],

                metadata: [
                    'activity_id' => $assessment
                        ->activity_id,

                    'assessment_factor_id' => $assessment
                        ->assessment_factor_id,

                    'mode' => $assessment
                        ->mode,
                ],

                module: 'activity_assessment'
            );

        $this->syncToStudentScores(
            $assessment->fresh()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Buka Kembali Draft
    |--------------------------------------------------------------------------
    */

    public function reopen(
        ActivityAssessment $assessment
    ): void {

        $this->assertPeriodOpen(
            $assessment
        );

        $assessment->update([
            'status' => 'draft',

            'results_published_at' => null,

            'published_by' => null,

            'published_at' => null,
        ]);

        $this->syncToStudentScores(
            $assessment->fresh()
        );

        app(
            AssessmentAuditService::class
        )
            ->record(
                action: 'activity_assessment.reopened',

                subject: $assessment,

                description: "Form penilaian {$assessment->title} dibuka kembali.",

                oldValues: [
                    'status' => 'published',

                    'published_at' => $assessment
                        ->fresh()
                        ->published_at
                        ?->toISOString(),
                ],

                newValues: [
                    'status' => 'draft',
                ],

                metadata: [
                    'activity_id' => $assessment
                        ->activity_id,

                    'assessment_factor_id' => $assessment
                        ->assessment_factor_id,

                    'mode' => $assessment
                        ->mode,
                ],

                module: 'activity_assessment'
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Simpan Nilai
    |--------------------------------------------------------------------------
    */

    public function saveTargetScores(
        ActivityAssessmentTarget $target,
        array $scores,
        ?string $notes = null,
        bool $allowIncomplete = false,
    ): ActivityAssessmentTarget {
        $target->loadMissing([
            'assessment.criteria',
        ]);

        $target->loadMissing(
            'scores'
        );

        $oldTargetValues = [
            'total_score' => (float) $target
                ->total_score,

            'normalized_score' => (float) $target
                ->normalized_score,

            'notes' => $target
                ->notes,

            'scores' => $target
                ->scores
                ->mapWithKeys(
                    fn ($score): array => [
                        $score
                            ->activity_assessment_criterion_id => (float) $score
                            ->score,
                    ]
                )
                ->all(),
        ];

        $assessment =
            $target->assessment;

        if (! $assessment) {
            throw ValidationException::withMessages([
                'scores' => 'Form penilaian tidak ditemukan.',
            ]);
        }

        $this->assertPeriodOpen(
            $assessment
        );

        if (
            ! $assessment->isPublished()
        ) {
            throw ValidationException::withMessages([
                'scores' => 'Form harus dipublikasikan sebelum melakukan penilaian.',
            ]);
        }

        $criteria =
            $assessment->criteria;

        if (
            $criteria->isEmpty()
        ) {
            throw ValidationException::withMessages([
                'scores' => 'Form belum memiliki kriteria penilaian.',
            ]);
        }

        $totalScore =
            0.0;

        $normalizedScore =
            0.0;

        $complete = $criteria->every(fn ($criterion): bool => isset($scores[$criterion->id]));

        DB::transaction(
            function () use (
                $target,
                $criteria,
                $scores,
                $notes,
                &$totalScore,
                &$normalizedScore,
                $allowIncomplete,
                $complete,
            ): void {
                foreach (
                    $criteria as $criterion
                ) {
                    $criterionId =
                        (int) $criterion->id;

                    if ($allowIncomplete && ! isset($scores[$criterionId])) {
                        $target->scores->firstWhere('activity_assessment_criterion_id', $criterionId)?->delete();

                        continue;
                    }

                    if (
                        ! array_key_exists(
                            $criterionId,
                            $scores
                        )
                        &&
                        ! array_key_exists(
                            (string) $criterionId,
                            $scores
                        )
                    ) {
                        throw ValidationException::withMessages([
                            "scores.{$criterionId}" => "Nilai {$criterion->name} belum diisi.",
                        ]);
                    }

                    $score =
                        (float) (
                            $scores[
                                $criterionId
                            ]
                            ??
                            $scores[
                                (string) $criterionId
                            ]
                        );

                    $maxScore =
                        (float) $criterion
                            ->max_score;

                    if (
                        $score < 0
                        ||
                        $score > $maxScore
                    ) {
                        throw ValidationException::withMessages([
                            "scores.{$criterionId}" => "Nilai {$criterion->name} harus antara 0 sampai "
                                .number_format(
                                    $maxScore,
                                    2
                                )
                                .'.',
                        ]);
                    }

                    $weightedScore =
                        $maxScore > 0
                            ? (
                                $score
                                /
                                $maxScore
                            )
                            *
                            (float) $criterion
                                ->weight
                            : 0;

                    $target
                        ->scores()
                        ->updateOrCreate(
                            [
                                'activity_assessment_criterion_id' => $criterionId,
                            ],
                            [
                                'score' => round(
                                    $score,
                                    2
                                ),

                                'weighted_score' => round(
                                    $weightedScore,
                                    4
                                ),
                            ]
                        );

                    $totalScore +=
                        $score;

                    $normalizedScore +=
                        $weightedScore;
                }

                $target->update([
                    'total_score' => round(
                        $totalScore,
                        2
                    ),

                    'normalized_score' => round(
                        min(
                            100,
                            max(
                                0,
                                $normalizedScore
                            )
                        ),
                        2
                    ),

                    'notes' => trim(
                        (string) $notes
                    ) ?: null,

                    'assessed_by' => $complete ? auth()->id() : null,

                    'assessed_at' => $complete ? now() : null,
                ]);
            }
        );

        if ($assessment->isPublished()) {
            $recipients = $allowIncomplete
                ? ($assessment->mode === 'individual' ? array_filter([$target->student_id]) : $target->members()->pluck('student_id')->all())
                : null;
            $this->syncToStudentScores($assessment, $recipients);
        }

        $freshTarget =
            $target->fresh([
                'scores',
                'student',
                'scoutUnit',
                'members.student',
            ]);

        $newTargetValues = [
            'total_score' => (float) $freshTarget
                ->total_score,

            'normalized_score' => (float) $freshTarget
                ->normalized_score,

            'notes' => $freshTarget
                ->notes,

            'scores' => $freshTarget
                ->scores
                ->mapWithKeys(
                    fn ($score): array => [
                        $score
                            ->activity_assessment_criterion_id => (float) $score
                            ->score,
                    ]
                )
                ->all(),
        ];

        $targetName =
            $assessment->mode
                === 'individual'
                    ? (
                        $freshTarget
                            ->student
                            ?->name
                        ?? 'Siswa'
                    )
                    : (
                        $freshTarget
                            ->scoutUnit
                            ?->name
                        ?? 'Regu'
                    );

        app(
            AssessmentAuditService::class
        )
            ->record(
                action: 'activity_score.updated',

                subject: $freshTarget,

                description: "Nilai {$targetName} pada {$assessment->title} diperbarui.",

                oldValues: $oldTargetValues,

                newValues: $newTargetValues,

                metadata: [
                    'activity_assessment_id' => $assessment->id,

                    'activity_id' => $assessment
                        ->activity_id,

                    'assessment_factor_id' => $assessment
                        ->assessment_factor_id,

                    'mode' => $assessment
                        ->mode,

                    'student_id' => $freshTarget
                        ->student_id,

                    'scout_unit_id' => $freshTarget
                        ->scout_unit_id,
                ],

                module: 'activity_score'
            );

        return $freshTarget;
    }

    /*
    |--------------------------------------------------------------------------
    | Assessment Config Tujuan
    |--------------------------------------------------------------------------
    */

    public function resolveAssessmentConfig(
        ActivityAssessment $assessment
    ): ?AssessmentConfig {
        if ($assessment->is_special) {
            return null;
        }
        $assessment->loadMissing(
            'activity'
        );

        $activity =
            $assessment->activity;

        if (! $activity) {
            return null;
        }

        return AssessmentConfig::query()
            ->where(fn ($query) => $query->whereNull('participation_factor_id')
                ->orWhere('participation_factor_id', '!=', $assessment->assessment_factor_id))
            ->where(
                'academic_year_id',
                $activity
                    ->academic_year_id
            )
            ->when(
                $activity->semester_id,
                fn ($query) => $query->where(
                    'semester_id',
                    $activity
                        ->semester_id
                )
            )
            ->where(
                'is_active',
                true
            )
            ->whereHas(
                'items',
                fn ($query) => $query->where(
                    'assessment_factor_id',
                    $assessment
                        ->assessment_factor_id
                )
            )
            ->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Rekap Seluruh Form Published → StudentScore
    |--------------------------------------------------------------------------
    */

    public function syncToStudentScores(
        ActivityAssessment $assessment,
        ?array $recipientIds = null,
    ): int {
        if ($recipientIds === []) {
            return 0;
        }

        $config =
            $this->resolveAssessmentConfig(
                $assessment
            );

        if (! $config) {
            return 0;
        }

        $assessment->loadMissing(
            'activity'
        );

        $activity =
            $assessment->activity;

        /*
        |--------------------------------------------------------------------------
        | Semua form published pada faktor dan periode yang sama
        |--------------------------------------------------------------------------
        */

        $forms =
            ActivityAssessment::query()
                ->where('is_special', false)
                ->where(
                    'assessment_factor_id',
                    $assessment
                        ->assessment_factor_id
                )
                ->where(
                    'status',
                    'published'
                )
                ->whereHas(
                    'activity',
                    function ($query) use (
                        $activity
                    ): void {
                        $query->where(
                            'academic_year_id',
                            $activity
                                ->academic_year_id
                        );

                        if (
                            $activity
                                ->semester_id
                        ) {
                            $query->where(
                                'semester_id',
                                $activity
                                    ->semester_id
                            );
                        }
                    }
                )
                ->with(['targets' => fn ($query) => $query->whereNotNull('assessed_at')
                    ->when($recipientIds !== null, fn ($targets) => $targets->where(fn ($target) => $target
                        ->whereIn('student_id', $recipientIds)
                        ->orWhereHas('members', fn ($members) => $members->whereIn('student_id', $recipientIds))))
                    ->with(['members' => fn ($members) => $members->when($recipientIds !== null,
                        fn ($query) => $query->whereIn('student_id', $recipientIds))])])
                ->get();

        /*
        |--------------------------------------------------------------------------
        | Rekap nilai per siswa
        |--------------------------------------------------------------------------
        */

        $studentScores = [];

        foreach (
            $forms as $form
        ) {
            foreach (
                $form->targets as $target
            ) {
                if (
                    ! $target
                        ->assessed_at
                ) {
                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Individu
                |--------------------------------------------------------------------------
                */

                if (
                    $form->mode
                        === 'individual'
                    &&
                    $target->student_id
                ) {
                    $studentScores[
                        $target->student_id
                    ][] =
                        (float) $target
                            ->normalized_score;

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Regu
                |--------------------------------------------------------------------------
                */

                if (
                    $form->mode
                    === 'team'
                ) {
                    foreach (
                        $target->members as $member
                    ) {
                        $studentScores[
                            $member->student_id
                        ][] =
                            (float) $target
                                ->normalized_score;
                    }
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Siswa yang sebelumnya mempunyai rekap
        |--------------------------------------------------------------------------
        */

        $existingScores = StudentScore::query()
            ->where('assessment_config_id', $config->id)
            ->where('assessment_factor_id', $assessment->assessment_factor_id)
            ->when($recipientIds !== null, fn ($query) => $query->whereIn('student_id', $recipientIds));
        $previousStudentIds = (clone $existingScores)
            ->where(fn ($query) => $query
                ->where('source', StudentScoreWriter::SOURCE_ACTIVITY_ASSESSMENT)
                ->orWhere(fn ($legacy) => $legacy->where('source', 'system')->where('notes', 'like', 'Rekap otomatis penilaian kegiatan%')))
            ->pluck('student_id');

        /*
        |--------------------------------------------------------------------------
        | Siswa hasil rekap baru
        |--------------------------------------------------------------------------
        */

        $newStudentIds =
            collect(
                array_keys(
                    $studentScores
                )
            );

        /*
        |--------------------------------------------------------------------------
        | Seluruh siswa terdampak
        |--------------------------------------------------------------------------
        */

        $affectedStudentIds =
            $previousStudentIds
                ->merge(
                    $newStudentIds
                )
                ->map(
                    fn ($id): int => (int) $id
                )
                ->unique()
                ->values();

        $updated =
            0;

        DB::transaction(
            function () use (
                $config,
                $assessment,
                $studentScores,
                $affectedStudentIds,
                $existingScores,
                $newStudentIds,
                $recipientIds,
                &$updated
            ): void {

                /*
                |--------------------------------------------------------------------------
                | Hapus rekap lama
                |--------------------------------------------------------------------------
                */

                (clone $existingScores)
                    ->where(
                        'source',
                        'system'
                    )
                    ->where(
                        'notes',
                        'like',
                        'Rekap otomatis penilaian kegiatan%'
                    )
                    ->lazyById()->each(fn (StudentScore $score) => $score->delete());

                $existingScores->where('source', StudentScoreWriter::SOURCE_ACTIVITY_ASSESSMENT)
                    ->whereNotIn('student_id', $newStudentIds)
                    ->lazyById()->each(fn (StudentScore $score) => $score->delete());

                /*
                |--------------------------------------------------------------------------
                | Simpan rekap terbaru
                |--------------------------------------------------------------------------
                */

                foreach (
                    $studentScores as $studentId => $scores
                ) {
                    if (
                        count(
                            $scores
                        ) === 0
                    ) {
                        continue;
                    }

                    $average =
                        array_sum(
                            $scores
                        )
                        /
                        count(
                            $scores
                        );

                    // StudentScore::query()
                    //     ->updateOrCreate(
                    //         [
                    //             'assessment_config_id' => $config->id,

                    //             'student_id' => (int) $studentId,

                    //             'assessment_factor_id' => $assessment
                    //                 ->assessment_factor_id,
                    //         ],
                    //         [
                    //             'score' => round(
                    //                 $average,
                    //                 2
                    //             ),

                    //             'source' => 'system',

                    //             'source_version' => null,

                    //             'source_synced_at' => now(),

                    //             'entered_by' => auth()->id(),

                    //             'notes' => 'Rekap otomatis penilaian kegiatan.',
                    //         ]
                    //     );

                    $result =
                        app(
                            StudentScoreWriter::class
                        )->writeAutomatic(
                            assessmentConfigId: $config->id,

                            studentId: $studentId,

                            assessmentFactorId: $assessment->assessment_factor_id,

                            score: $average,

                            source: StudentScoreWriter::SOURCE_ACTIVITY_ASSESSMENT,

                            sourceVersion: null,

                            notes: 'Rekap otomatis dari Penilaian Kegiatan'
                        );

                    if (
                        $result[
                            'skipped_manual'
                        ]
                    ) {
                        continue;
                    }

                    $updated++;
                }

                /*
                |--------------------------------------------------------------------------
                | Invalidasi nilai akhir siswa yang terdampak
                |--------------------------------------------------------------------------
                */

                app(
                    AssessmentService::class
                )
                    ->invalidateFinalGrades(
                        $config,
                        $affectedStudentIds
                    );

                if ($recipientIds !== null) {
                    $service = app(AssessmentService::class);
                    foreach (Student::query()->whereKey($affectedStudentIds->all())->get() as $student) {
                        $service->recalculateIfComplete($config, $student);
                    }
                }
            }
        );

        return $updated;
    }

    /*
    |--------------------------------------------------------------------------
    | Pastikan Periode Belum Dikunci
    |--------------------------------------------------------------------------
    */

    protected function assertPeriodOpen(
        ActivityAssessment $assessment
    ): void {
        if ($assessment->is_special) {
            if ($assessment->judges()->exists()) {
                throw ValidationException::withMessages(['assessment' => 'Form dan peserta dikunci setelah link juri diterbitkan.']);
            }

            return;
        }
        $assessment->loadMissing(
            'activity'
        );

        $activity =
            $assessment->activity;

        if (
            ! $activity
            ||
            ! $activity->academic_year_id
            ||
            ! $activity->semester_id
        ) {
            return;
        }

        app(
            SemesterClosureService::class
        )
            ->assertOpen(
                (int) $activity
                    ->academic_year_id,

                (int) $activity
                    ->semester_id
            );
    }
}
