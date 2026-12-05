<?php

namespace App\Livewire\Assessments\Activities;

use App\Models\Activity;
use App\Models\ActivityParticipation;
use App\Models\AssessmentConfig;
use App\Models\Student;
use App\Services\ActivityParticipationService;
use App\Services\AssessmentAuditService;
use App\Services\AssessmentService;
use App\Support\AutosaveChanges;
use App\Support\SchoolContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;

class Participation extends Component
{
    #[Locked]
    public int $activityId;

    public ?int $configId = null;

    public ?int $factorId = null;

    public float $targetPoints = 100;

    public array $entries = [];

    public string $search = '';

    public string $pointsFilter = '';

    public function resetFilters(): void
    {
        $this->reset('search', 'pointsFilter');
    }

    public function mount(int $activityId): void
    {
        abort_unless(auth()->user()?->can('activity_assessments.view'), 403);
        $this->activityId = $activityId;
        $activity = Activity::query()->findOrFail($activityId);
        $this->configId = AssessmentConfig::query()->where('academic_year_id', $activity->academic_year_id)
            ->where('semester_id', $activity->semester_id)->where('is_active', true)->value('id');
        $this->updatedConfigId();
    }

    public function updatedConfigId(): void
    {
        $this->entries = [];
        $this->factorId = null;
        if (! $this->configId) {
            return;
        }
        $config = AssessmentConfig::query()->findOrFail($this->configId);
        $this->factorId = $config->participation_factor_id;
        $this->targetPoints = $config->participation_target_points ?? 100;
        $saved = ActivityParticipation::query()->where('activity_id', $this->activityId)
            ->where('assessment_config_id', $config->id)->get()->keyBy('student_id');
        foreach (app(ActivityParticipationService::class)->students(Activity::query()->findOrFail($this->activityId))->get() as $student) {
            $this->entries[$student->id] = ['points' => $saved->get($student->id)?->points ?? 0, 'notes' => $saved->get($student->id)?->notes ?? ''];
        }
    }

    #[Renderless]
    public function autosave(string $scope, int $studentId, array $changes, ActivityParticipationService $service): array
    {
        abort_unless(auth()->user()?->can('activity_assessments.score'), 403);
        abort_unless(app(SchoolContext::class)->id() && $this->configId
            && $scope === AutosaveChanges::scope('participation', $this->activityId.'-'.$this->configId), 409);
        $activity = Activity::query()->findOrFail($this->activityId);

        try {
            return DB::transaction(function () use ($activity, $studentId, $changes, $service): array {
                $config = AssessmentConfig::query()->lockForUpdate()->findOrFail($this->configId);
                if (! $config->participation_factor_id || ! $config->participation_target_points) {
                    return ['error' => 'Tetapkan faktor dan target poin terlebih dahulu.'];
                }
                $student = $service->students($activity)->findOrFail($studentId);
                $entries = ActivityParticipation::query()->where('assessment_config_id', $config->id)->where('student_id', $studentId);
                $saved = (clone $entries)->where('activity_id', $activity->id)->first();
                $current = ['points' => $saved?->points ?? 0.0, 'notes' => $saved?->notes ?? ''];
                ['values' => $values, 'conflicts' => $conflicts] = AutosaveChanges::compare($changes, $current, [
                    'points' => 'required|numeric|min:0|max:1000000',
                    'notes' => 'nullable|string|max:1000',
                ]);
                if ($conflicts !== []) {
                    return ['conflicts' => $conflicts];
                }

                $entry = array_replace($current, $values);
                if ($values !== []) {
                    $service->save($activity, $config, $config->participation_factor_id, $config->participation_target_points,
                        [$studentId => $entry], onlyChangedStudents: true);
                    $this->entries[$studentId] = $entry;
                    app(AssessmentService::class)->recalculateIfComplete($config, $student);
                    app(AssessmentAuditService::class)->record('participation.autosaved', $activity,
                        oldValues: array_intersect_key($current, $values), newValues: $values,
                        metadata: ['assessment_config_id' => $config->id, 'student_id' => $studentId], module: 'activity_assessment');
                }

                $total = $entries->whereHas('activity')->sum('points');

                return [
                    'savedAt' => now()->toIso8601String(),
                    'values' => array_intersect_key($entry, $changes),
                    'result' => number_format($total, 2).' / '.number_format(min(100, $total / $config->participation_target_points * 100), 2),
                ];
            }, 3);
        } catch (ValidationException $exception) {
            return ['error' => $exception->validator->errors()->first()];
        }
    }

    public function save(ActivityParticipationService $service): void
    {
        $this->validate(['configId' => 'required|integer', 'factorId' => 'required|integer', 'targetPoints' => 'required|numeric|min:0.01|max:1000000']);
        $service->save(Activity::query()->findOrFail($this->activityId), AssessmentConfig::query()->findOrFail($this->configId),
            $this->factorId, $this->targetPoints, $this->entries);
        session()->flash('status', 'Poin disimpan dan nilai keaktifan direkap. Nilai manual yang sudah diisi tetap dipertahankan.');
    }

    public function saveRecapSettings(ActivityParticipationService $service): void
    {
        $this->validate(['configId' => 'required|integer', 'factorId' => 'required|integer', 'targetPoints' => 'required|numeric|min:0.01|max:1000000']);
        $service->save(Activity::query()->findOrFail($this->activityId), AssessmentConfig::query()->findOrFail($this->configId),
            $this->factorId, $this->targetPoints, []);
        session()->flash('status', 'Pengaturan rekap keaktifan disimpan.');
    }

    public function render(): View
    {
        $activity = Activity::query()->findOrFail($this->activityId);
        $configs = AssessmentConfig::query()->where('academic_year_id', $activity->academic_year_id)
            ->where('semester_id', $activity->semester_id)->where('is_active', true)->with('items.factor')->get();
        $config = $configs->firstWhere('id', $this->configId);
        $students = app(ActivityParticipationService::class)->students($activity)->orderBy('name')->get();
        $studentCount = $students->count();
        $search = mb_strtolower(trim($this->search));
        $students = $students->filter(function (Student $student) use ($search): bool {
            $matchesSearch = $search === '' || str_contains(mb_strtolower($student->name), $search)
                || str_contains(mb_strtolower((string) $student->nis), $search)
                || str_contains(mb_strtolower((string) $student->nisn), $search);
            $points = (float) ($this->entries[$student->id]['points'] ?? 0);
            $matchesPoints = match ($this->pointsFilter) {
                'zero' => $points === 0.0,
                'positive' => $points > 0,
                default => true,
            };

            return $matchesSearch && $matchesPoints;
        });
        $totals = $config ? ActivityParticipation::query()->where('assessment_config_id', $config->id)
            ->whereHas('activity')->selectRaw('student_id, SUM(points) AS total_points')->groupBy('student_id')->pluck('total_points', 'student_id') : collect();

        return view('livewire.assessments.activities.participation', compact('activity', 'configs', 'config', 'students', 'studentCount', 'totals'));
    }
}
