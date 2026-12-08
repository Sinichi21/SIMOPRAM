<?php

namespace App\Livewire\Assessments;

use App\Models\AssessmentConfig;
use App\Models\Classroom;
use App\Models\FinalGrade;
use App\Models\ScoutLevel;
use App\Models\SemesterClosure;
use App\Models\SemesterGradeSnapshot;
use App\Models\Student;
use App\Models\StudentScore;
use App\Services\AssessmentAuditService;
use App\Services\AssessmentService;
use App\Services\AttendanceCalculation;
use App\Services\SemesterClosureService;
use App\Services\StudentScoreWriter;
use App\Support\AutosaveChanges;
use App\Support\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class Scores extends Component
{
    private const WORKSPACE_BLOCK_SIZE = 50;

    #[Locked]
    public bool $workspace = false;

    public ?int $configId = null;

    public string $search = '';

    public string $scoutLevelId = '';

    public array $scores = [];

    #[Locked]
    public ?int $descriptionGradeId = null;

    public bool $showDescriptionEditor = false;

    public string $descriptionText = '';

    public string $suggestedDescription = '';

    #[Locked]
    public array $attendanceDetail = [];

    public bool $showAttendanceDetail = false;

    public function explainAttendance(int $studentId, AttendanceCalculation $calculation): void
    {
        abort_unless(app(SchoolContext::class)->id() && auth()->user()?->can('assessments.scores.view'), 403);
        $config = AssessmentConfig::query()->findOrFail($this->configId);
        $student = Student::query()->whereHas('enrollments', fn ($query) => $query->where('academic_year_id', $config->academic_year_id))
            ->findOrFail($studentId);
        $stored = $config->scores()->where('student_id', $student->id)
            ->whereHas('factor', fn ($query) => $query->where('source_type', 'attendance'))->get();
        $this->attendanceDetail = $calculation->semester($config, [$student->id], true)[$student->id] + [
            'student' => $student->name,
            'stored' => $stored->map(fn (StudentScore $score): array => [
                'score' => $score->score, 'source' => $score->source, 'version' => $score->source_version,
                'synced_at' => $score->source_synced_at?->toDateTimeString(), 'fingerprint' => $score->attendance_fingerprint,
            ])->all(),
        ];
        $this->showAttendanceDetail = true;
    }

    public function editDescription(int $studentId): void
    {
        abort_unless(auth()->user()?->can('assessments.scores.manage'), 403);
        $grade = FinalGrade::query()->where('assessment_config_id', $this->configId)->where('student_id', $studentId)->first();
        abort_unless($grade, 404);
        abort_if($grade->finalized_at, 409, 'Nilai anggota telah difinalisasi.');
        $this->descriptionGradeId = $grade->id;
        $this->descriptionText = $grade->description ?? '';
        $this->suggestedDescription = $grade->getRawOriginal('description') ?? '';
        $this->resetValidation();
        $this->showDescriptionEditor = true;
    }

    public function saveDescription(bool $useSuggestion = false): void
    {
        abort_unless(auth()->user()?->can('assessments.scores.manage'), 403);
        $grade = FinalGrade::query()->where('assessment_config_id', $this->configId)->find($this->descriptionGradeId);
        abort_unless($grade, 404);
        app(SemesterClosureService::class)->assertOpen($grade->config->academic_year_id, $grade->config->semester_id);
        if (! $useSuggestion) {
            $this->descriptionText = trim($this->descriptionText);
            $this->validate(['descriptionText' => ['required', 'string', 'max:2000']]);
        }
        DB::transaction(function () use ($grade, $useSuggestion): void {
            app(StudentScoreWriter::class)->assertMemberOpen($grade->assessment_config_id, $grade->student_id);
            app(SemesterClosureService::class)->assertOpen($grade->config->academic_year_id, $grade->config->semester_id);
            $grade->update(['manual_description' => $useSuggestion ? null : $this->descriptionText]);
        }, 3);
        $this->showDescriptionEditor = false;
        session()->flash('success', $useSuggestion ? 'Deskripsi kembali mengikuti predikat.' : 'Deskripsi khusus siswa berhasil disimpan.');
        if ($this->workspace) {
            $this->dispatch('workspace-description-saved');
        }
    }

    public function mount(): void
    {
        $this->workspace = request()->boolean('workspace');
        if ($this->workspace) {
            abort_unless(app(SchoolContext::class)->id() && auth()->user()?->can('assessments.scores.view'), 403);
        }

        $config =
            AssessmentConfig::query()
                ->where(
                    'is_active',
                    true
                )
                ->latest()
                ->first();

        $this->configId =
            $config?->id;

        $this->loadScores();
    }

    public function updatedConfigId(): void
    {
        $this->loadScores();
    }

    protected function loadScores(): void
    {
        $this->scores = [];

        if ($this->workspace || ! $this->configId) {
            return;
        }

        $existingScores =
            StudentScore::query()
                ->where(
                    'assessment_config_id',
                    $this->configId
                )
                ->get();

        foreach (
            $existingScores as $score
        ) {
            $this->scores[
                $score->student_id
            ][
                $score->assessment_factor_id
            ] =
                (float)
                $score->score;
        }
    }

    public function refreshAttendanceScores(
        AssessmentService $service
    ): void {
        abort_unless(
            auth()->user()->can(
                'assessments.calculate'
            ),
            403
        );

        $config =
            AssessmentConfig::query()
                ->with('items.factor')
                ->findOrFail(
                    $this->configId
                );

        $students =
            Student::query()
                ->where(
                    'status',
                    'active'
                )
                ->get();

        foreach ($students as $student) {
            $service
                ->syncAutomaticScores(
                    $config,
                    $student
                );
        }

        $this->loadScores();

        session()->flash(
            'success',
            'Nilai kehadiran berhasil diperbarui dari data absensi.'
        );
    }

    #[Renderless]
    public function workspaceRows(int $offset, string $search, string $sort, ?int $classroomId, ?int $scoutLevelId): array
    {
        $config = $this->workspaceConfig();
        validator(compact('offset', 'search', 'sort'), [
            'offset' => 'integer|min:0|max:1000000',
            'search' => 'nullable|string|max:100',
            'sort' => 'required|in:name,nis',
        ])->validate();

        $closure = $this->workspaceClosure($config);
        if ($this->canReadWorkspaceSnapshot($config, $closure)) {
            $query = $this->workspaceSnapshots($closure, $search, $classroomId);

            return [
                'total' => (clone $query)->count(),
                'rows' => $query->orderBy($sort === 'nis' ? 'student_nis' : 'student_name')->orderBy('id')
                    ->offset($offset)->limit(self::WORKSPACE_BLOCK_SIZE)->get()
                    ->map(fn (SemesterGradeSnapshot $row): array => [
                        'id' => -$row->id,
                        'editable' => [],
                        'values' => [
                            'name' => $row->student_name,
                            'nis' => $row->student_nis,
                            'classroom' => $row->classroom_name,
                            'result' => $row->final_score,
                            'grade' => $row->letter_grade,
                            'description' => $row->description,
                            'complete' => 'Lengkap',
                        ] + collect($row->factor_scores)->pluck('score', 'assessment_factor_id')->all(),
                    ])->all(),
            ];
        }

        $query = $this->workspaceStudents($config, $search, $classroomId, $scoutLevelId);

        $total = $query->count();
        $students = $query
            ->with(['enrollments' => fn ($query) => $query->where('academic_year_id', $config->academic_year_id)
                ->when($classroomId, fn ($query) => $query->where('classroom_id', $classroomId))
                ->with('classroom:id,name')])
            ->orderBy($sort)->orderBy('id')->offset($offset)->limit(self::WORKSPACE_BLOCK_SIZE)
            ->get(['id', 'name', 'nis']);
        $scores = $config->scores()->whereIn('student_id', $students->modelKeys())
            ->whereIn('assessment_factor_id', $config->items->pluck('assessment_factor_id'))
            ->get(['student_id', 'assessment_factor_id', 'score', 'source'])->groupBy('student_id');
        $grades = $config->finalGrades()->whereIn('student_id', $students->modelKeys())->get()->keyBy('student_id');
        $editable = auth()->user()->can('assessments.scores.manage') && ! $closure;

        return [
            'total' => $total,
            'rows' => $students->map(function (Student $student) use ($config, $scores, $grades, $editable): array {
                $studentScores = $scores->get($student->id, collect())->keyBy('assessment_factor_id');
                $grade = $grades->get($student->id);

                return [
                    'id' => $student->id,
                    'values' => [
                        'name' => $student->name,
                        'nis' => $student->nis,
                        'classroom' => $student->enrollments->first()?->classroom?->name,
                        'result' => $grade?->calculated_at ? $grade->final_score : null,
                        'grade' => $grade?->letter_grade,
                        'description' => $grade?->description,
                        'complete' => $grade?->finalized_at ? 'Final' : ($grade?->calculated_at ? 'Lengkap' : 'Belum Lengkap'),
                    ] + $studentScores->map->score->all(),
                    'editable' => $editable && ! $grade?->finalized_at ? $config->items->filter(fn ($item) => $item->factor->source_type === 'manual'
                        && (int) $config->participation_factor_id !== (int) $item->assessment_factor_id
                        && ($studentScores->get($item->assessment_factor_id)?->source ?? 'manual') === 'manual')
                        ->pluck('assessment_factor_id')->values()->all() : [],
                ];
            })->all(),
        ];
    }

    #[Renderless]
    public function workspaceAnalysis(string $search, ?int $classroomId, ?int $scoutLevelId): array
    {
        $config = $this->workspaceConfig();
        validator(compact('search'), ['search' => 'nullable|string|max:100'])->validate();
        $closure = $this->workspaceClosure($config);
        if ($this->canReadWorkspaceSnapshot($config, $closure)) {
            $distribution = $this->workspaceSnapshots($closure, $search, $classroomId)
                ->selectRaw('letter_grade, COUNT(*) as total')->groupBy('letter_grade')->orderBy('letter_grade')
                ->get()->map(fn (SemesterGradeSnapshot $row): array => ['label' => $row->letter_grade, 'count' => (int) $row->total]);
            $total = $distribution->sum('count');

            return ['total' => $total, 'complete' => $total, 'incomplete' => 0, 'distribution' => $distribution->all()];
        }

        $students = $this->workspaceStudents($config, $search, $classroomId, $scoutLevelId);
        $distribution = $config->finalGrades()->whereNotNull('calculated_at')
            ->whereIn('student_id', (clone $students)->select('students.id'))
            ->selectRaw('letter_grade, COUNT(*) as total')->groupBy('letter_grade')->orderBy('letter_grade')
            ->get()->map(fn (FinalGrade $grade): array => ['label' => $grade->letter_grade, 'count' => (int) $grade->total]);
        $total = $students->count();
        $complete = $distribution->sum('count');

        return ['total' => $total, 'complete' => $complete, 'incomplete' => $total - $complete, 'distribution' => $distribution->all()];
    }

    /** @return Builder<SemesterGradeSnapshot> */
    private function workspaceSnapshots(SemesterClosure $closure, string $search, ?int $classroomId): Builder
    {
        return $closure->snapshots()->getQuery()
            ->when($classroomId, fn ($query) => $query->where('classroom_id', $classroomId))
            ->when(trim($search) !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('student_name', 'like', '%'.trim($search).'%')
                ->orWhere('student_nis', 'like', '%'.trim($search).'%')));
    }

    private function workspaceConfig(): AssessmentConfig
    {
        abort_unless($this->workspace && app(SchoolContext::class)->id()
            && auth()->user()?->can('assessments.scores.view'), 403);

        $config = AssessmentConfig::query()->with('items.factor')->find($this->configId);
        abort_unless($config, 404);

        return $config;
    }

    /** @return Builder<Student> */
    private function workspaceStudents(AssessmentConfig $config, string $search, ?int $classroomId, ?int $scoutLevelId): Builder
    {
        return Student::query()->where('status', 'active')
            ->whereHas('enrollments', fn ($query) => $query
                ->where('academic_year_id', $config->academic_year_id)
                ->when($classroomId, fn ($query) => $query->where('classroom_id', $classroomId)))
            ->when($scoutLevelId, fn ($query) => $query->whereHas('scoutLevelHistories', fn ($history) => $history
                ->where('academic_year_id', $config->academic_year_id)
                ->where('scout_level_id', $scoutLevelId)
                ->where('is_active', true)))
            ->when(trim($search) !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', '%'.trim($search).'%')
                ->orWhere('nis', 'like', '%'.trim($search).'%')));
    }

    #[Renderless]
    public function workspaceSave(string $scope, array $rows, AssessmentService $service): array
    {
        abort_unless($this->workspace && auth()->user()?->can('assessments.scores.view')
            && auth()->user()?->can('assessments.scores.manage'), 403);
        abort_unless(app(SchoolContext::class)->id() && $this->configId
            && $scope === AutosaveChanges::scope('semester', $this->configId), 409);
        abort_unless(RateLimiter::attempt('semester-workspace:'.app(SchoolContext::class)->id().':'.auth()->id(), 120, fn () => true), 429);
        validator(['rows' => $rows], [
            'rows' => 'required|array|list|max:20',
            'rows.*' => 'required|array:id,changes',
            'rows.*.id' => 'required|integer|min:1|distinct',
            'rows.*.changes' => 'required|array|max:100',
        ])->validate();

        $results = [];
        foreach ($rows as $row) {
            try {
                $results[$row['id']] = $this->saveScoreChanges($row['id'], $row['changes'], $service);
            } catch (ModelNotFoundException) {
                $results[$row['id']] = ['error' => 'Siswa atau konfigurasi tidak tersedia.'];
            } catch (HttpExceptionInterface $exception) {
                $results[$row['id']] = ['error' => match ($exception->getStatusCode()) {
                    403 => 'Anda tidak memiliki izin untuk menyimpan nilai.',
                    422 => 'Kolom nilai tidak dapat diedit.',
                    default => throw $exception,
                }];
            }
        }

        return $results;
    }

    #[Renderless]
    public function autosave(string $scope, int $studentId, array $changes, AssessmentService $service): array
    {
        abort_if($this->workspace, 403);
        abort_unless(auth()->user()?->can('assessments.scores.manage'), 403);
        abort_unless(app(SchoolContext::class)->id() && $this->configId
            && $scope === AutosaveChanges::scope('semester', $this->configId), 409);

        return $this->saveScoreChanges($studentId, $changes, $service);
    }

    private function saveScoreChanges(int $studentId, array $changes, AssessmentService $service): array
    {
        try {
            return DB::transaction(function () use ($studentId, $changes, $service): array {
                $config = AssessmentConfig::query()->with('items.factor')->lockForUpdate()->findOrFail($this->configId);
                app(SemesterClosureService::class)->assertOpen($config->academic_year_id, $config->semester_id);
                $student = Student::query()->where('status', 'active')
                    ->whereHas('enrollments', fn ($query) => $query->where('academic_year_id', $config->academic_year_id))
                    ->findOrFail($studentId);
                app(StudentScoreWriter::class)->assertMemberOpen($config->id, $student->id);
                $scores = StudentScore::query()->where('assessment_config_id', $config->id)
                    ->where('student_id', $student->id)->lockForUpdate()->get()->keyBy('assessment_factor_id');
                $rules = $config->items
                    ->filter(fn ($item): bool => $item->factor->source_type === 'manual'
                        && (int) $config->participation_factor_id !== (int) $item->assessment_factor_id
                        && ($scores->get($item->assessment_factor_id)?->source ?? 'manual') === 'manual')
                    ->mapWithKeys(fn ($item): array => [$item->assessment_factor_id => 'nullable|numeric|min:0|max:100'])->all();
                $current = $scores->pluck('score', 'assessment_factor_id')->all();
                ['values' => $values, 'conflicts' => $conflicts] = AutosaveChanges::compare($changes, $current, $rules);

                if ($conflicts !== []) {
                    return ['conflicts' => $conflicts];
                }

                foreach ($values as $factorId => $value) {
                    if ($value === null) {
                        $scores->get($factorId)?->delete();
                    } else {
                        $service->saveManualScore($config, $student, $factorId, $value, $scores->get($factorId)?->notes);
                    }
                    if (! $this->workspace) {
                        $this->scores[$studentId][$factorId] = $value;
                    }
                }

                $grade = FinalGrade::query()->where('assessment_config_id', $config->id)
                    ->where('student_id', $studentId)->first();

                if ($values !== []) {
                    $grade = $service->recalculateIfComplete($config, $student);

                    app(AssessmentAuditService::class)->record('semester_score.updated', $student,
                        oldValues: array_replace(array_fill_keys(array_keys($values), null), array_intersect_key($current, $values)),
                        newValues: $values, metadata: ['assessment_config_id' => $config->id], module: 'semester_score');
                }

                $result = [
                    'savedAt' => now()->toIso8601String(),
                    'result' => $grade?->calculated_at ? number_format($grade->final_score, 2) : 'Belum Lengkap',
                    'grade' => $grade?->calculated_at ? $grade->letter_grade : null,
                    'description' => $grade?->calculated_at ? $grade->description : null,
                    'complete' => $grade?->calculated_at !== null,
                    'values' => array_intersect_key(array_replace($current, $values), $changes),
                ];

                if ($this->workspace) {
                    $official = $config->scores()->where('student_id', $student->id)
                        ->whereIn('assessment_factor_id', $config->items->pluck('assessment_factor_id'))
                        ->get(['assessment_factor_id', 'score', 'source'])->keyBy('assessment_factor_id');
                    $result['scores'] = array_replace(
                        array_fill_keys($config->items->pluck('assessment_factor_id')->all(), null),
                        $official->map->score->all(),
                    );
                    $result['editable'] = array_values(array_filter(array_keys($rules),
                        fn ($factorId): bool => ($official->get($factorId)?->source ?? 'manual') === 'manual'));
                }

                return $result;
            }, 3);
        } catch (ValidationException $exception) {
            return ['error' => $exception->validator->errors()->first()];
        }
    }

    public function saveStudent(
        int $studentId,
        AssessmentService $service
    ): void {
        abort_if($this->workspace, 403);
        abort_unless(
            auth()->user()->can(
                'assessments.scores.manage'
            ),
            403
        );

        $config =
            AssessmentConfig::query()
                ->with('items.factor')
                ->findOrFail(
                    $this->configId
                );

        $student =
            Student::query()
                ->findOrFail(
                    $studentId
                );

        $automaticFactorIds = StudentScore::query()
            ->where('assessment_config_id', $config->id)
            ->where('student_id', $student->id)
            ->where('source', '!=', 'manual')
            ->pluck('assessment_factor_id');

        foreach (
            $config->items as $item
        ) {

            if ($automaticFactorIds->contains($item->assessment_factor_id)) {
                continue;
            }

            if ((int) $config->participation_factor_id === (int) $item->assessment_factor_id) {
                continue;
            }

            if (
                $item->factor
                    ->source_type !==
                'manual'
            ) {
                continue;
            }

            $value =
                $this->scores[
                    $student->id
                ][
                    $item
                        ->assessment_factor_id
                ]
                ?? null;

            if (
                $value === null
                ||
                $value === ''
            ) {
                $this->addError(
                    "scores.{$student->id}.{$item->assessment_factor_id}",
                    'Nilai wajib diisi.'
                );

                return;
            }

            $service->saveManualScore(
                $config,
                $student,
                $item
                    ->assessment_factor_id,
                (float) $value
            );
        }

        $service->syncAutomaticScores(
            $config,
            $student
        );

        session()->flash(
            'success',
            "Nilai {$student->name} berhasil disimpan."
        );

        $this->loadScores();
    }

    public function calculateStudent(
        int $studentId,
        AssessmentService $service
    ): void {
        abort_unless(
            auth()->user()->can(
                'assessments.calculate'
            ),
            403
        );

        $config =
            AssessmentConfig::query()
                ->with('items.factor')
                ->findOrFail(
                    $this->configId
                );

        $student =
            Student::query()
                ->findOrFail(
                    $studentId
                );

        $service->calculateFinalGrade(
            $config,
            $student
        );

        session()->flash(
            'success',
            "Nilai akhir {$student->name} berhasil dihitung."
        );
    }

    public function calculateAll(
        AssessmentService $service
    ): void {
        abort_unless(
            auth()->user()->can(
                'assessments.calculate'
            ),
            403
        );

        $config =
            AssessmentConfig::query()
                ->with('items.factor')
                ->findOrFail(
                    $this->configId
                );

        $students =
            Student::query()
                ->where(
                    'status',
                    'active'
                )
                ->get();

        $success = 0;
        $failed = 0;

        foreach ($students as $student) {
            try {
                $service
                    ->calculateFinalGrade(
                        $config,
                        $student
                    );

                $success++;
            } catch (\Throwable) {
                $failed++;
            }
        }

        session()->flash(
            'success',
            "Perhitungan selesai. Berhasil: {$success}, belum lengkap: {$failed}."
        );
    }

    private function workspaceClosure(AssessmentConfig $config): ?SemesterClosure
    {
        $closure = $config->semester_id ? app(SemesterClosureService::class)
            ->currentClosure($config->academic_year_id, $config->semester_id) : null;

        return $closure?->isLocked() ? $closure : null;
    }

    private function canReadWorkspaceSnapshot(AssessmentConfig $config, ?SemesterClosure $closure): bool
    {
        return $closure && (int) $closure->assessment_config_id === $config->id
            && auth()->user()->can('reports.grades.view');
    }

    public function render(): View
    {
        $configs =
            AssessmentConfig::query()
                ->with([
                    'academicYear',
                    'semester',
                ])
                ->orderByDesc(
                    'is_active'
                )
                ->latest()
                ->get();

        $selectedConfig =
            $this->configId
                ? AssessmentConfig::query()
                    ->with([
                        'items.factor',
                    ])
                    ->find(
                        $this->configId
                    )
                : null;

        if ($this->workspace) {
            abort_unless(app(SchoolContext::class)->id() && auth()->user()?->can('assessments.scores.view'), 403);
            $closure = $selectedConfig ? $this->workspaceClosure($selectedConfig) : null;
            $snapshot = $selectedConfig && $this->canReadWorkspaceSnapshot($selectedConfig, $closure) ? $closure : null;
            $factors = $snapshot?->metadata['factors'] ?? [];
            if ($snapshot && ! $factors) {
                $factors = $snapshot->snapshots()->orderBy('id')->value('factor_scores') ?? [];
            }

            return view('livewire.assessments.scores-workspace', [
                'configs' => $configs,
                'selectedConfig' => $selectedConfig,
                'classrooms' => Classroom::query()->orderBy('name')->get(['id', 'name']),
                'scoutLevels' => ScoutLevel::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
                'blockSize' => self::WORKSPACE_BLOCK_SIZE,
                'semesterLocked' => $closure !== null,
                'snapshot' => $snapshot,
                'workspaceFactors' => $snapshot ? $factors : $selectedConfig?->items->map(fn ($item): array => [
                    'assessment_factor_id' => $item->assessment_factor_id,
                    'name' => $item->factor->name,
                    'weight' => $item->weight,
                ])->all() ?? [],
            ]);
        }

        $students =
            Student::query()
                ->where(
                    'status',
                    'active'
                )
                ->when(
                    $selectedConfig,
                    fn ($query) => $query->whereHas(
                        'enrollments',
                        fn ($enrollment) => $enrollment->where(
                            'academic_year_id',
                            $selectedConfig
                                ->academic_year_id
                        )
                    )
                )
                ->when(
                    $this->search,
                    function ($query): void {
                        $search =
                            '%'
                            .trim($this->search)
                            .'%';

                        $query->where(
                            function ($query) use ($search): void {
                                $query
                                    ->where(
                                        'name',
                                        'like',
                                        $search
                                    )
                                    ->orWhere(
                                        'nis',
                                        'like',
                                        $search
                                    );
                            }
                        );
                    }
                )
                ->when(
                    $this->scoutLevelId && $selectedConfig,
                    fn ($query) => $query->whereHas(
                        'scoutLevelHistories',
                        fn ($query) => $query
                            ->where(
                                'academic_year_id',
                                $selectedConfig->academic_year_id
                            )
                            ->where(
                                'scout_level_id',
                                (int) $this->scoutLevelId
                            )
                            ->where('is_active', true)
                    )
                )
                ->orderBy('name')
                ->get();

        $scoutLevels = ScoutLevel::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $finalGrades =
            $this->configId
                ? FinalGrade::query()
                    ->where(
                        'assessment_config_id',
                        $this->configId
                    )
                    ->get()
                    ->keyBy(
                        'student_id'
                    )
                : collect();

        $automaticScores = StudentScore::query()
            ->where('assessment_config_id', $this->configId)
            ->whereIn('student_id', $students->modelKeys())
            ->where('source', '!=', 'manual')
            ->get()
            ->groupBy('student_id')
            ->map(fn (Collection $scores): Collection => $scores->keyBy('assessment_factor_id'));

        $semesterLocked = $selectedConfig?->semester_id && app(SemesterClosureService::class)
            ->isLocked($selectedConfig->academic_year_id, $selectedConfig->semester_id);

        return view(
            'livewire.assessments.scores',
            compact(
                'configs',
                'selectedConfig',
                'students',
                'finalGrades', 'scoutLevels', 'automaticScores', 'semesterLocked'
            )
        );
    }
}
