<?php

namespace App\Livewire\Assessments\Activities;

use App\Models\Activity;
use App\Models\ActivityAssessment;
use App\Models\AssessmentFactor;
use App\Models\ScoutLevel;
use App\Services\ActivityAssessmentWorkspace;
use App\Services\ActivityAssignmentFilter;
use App\Services\PublicAssessmentService;
use App\Support\SchoolContext;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Index extends Component
{
    public ?int $activityId = null;

    public ?int $assessmentFactorId = null;

    public string $title = '';

    public string $mode = 'individual';

    public bool $isSpecial = false;

    public string $description = '';

    public string $search = '';

    public string $scoutLevelId = '';

    public string $assignmentFilter = 'mine';

    public string $filterCoachId = '';

    public function mount(ActivityAssignmentFilter $assignmentFilter): void
    {
        $this->assignmentFilter = $assignmentFilter->defaultMode(auth()->user());
        if ($id = request()->integer('activity')) {
            $this->activityId = app(ActivityAssessmentWorkspace::class)->activity($id, false)->id;
        }
    }

    public function updatedAssignmentFilter(): void
    {
        $this->filterCoachId = '';
    }

    public function publishResults(int $id, bool $published, PublicAssessmentService $service): void
    {
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 409);
        $assessment = ActivityAssessment::query()->where('school_id', $schoolId)->findOrFail($id);
        app(ActivityAssessmentWorkspace::class)->activity($assessment->activity_id, false, 'publish');
        $service->setPublished($assessment, $published);
        $this->resetValidation('publication');
        session()->flash('status', $published ? 'Hasil penilaian ditampilkan pada detail kegiatan publik.' : 'Hasil penilaian disembunyikan dari publik.');
    }

    public function create(): void
    {
        abort_unless(
            auth()
                ->user()
                ->can(
                    'activity_assessments.create'
                ),
            403
        );

        $validated =
            $this->validate([
                'activityId' => [
                    'required',
                    'integer',
                ],

                'assessmentFactorId' => [
                    Rule::requiredIf(! $this->isSpecial),
                    'nullable',
                    'integer',
                ],

                'title' => [
                    'required',
                    'string',
                    'max:200',
                ],

                'mode' => [
                    'required',
                    Rule::in([
                        'individual',
                        'team',
                    ]),
                ],

                'description' => [
                    'nullable',
                    'string',
                    'max:5000',
                ],
            ]);

        /*
        |--------------------------------------------------------------------------
        | Tenant validation
        |--------------------------------------------------------------------------
        */

        app(ActivityAssessmentWorkspace::class)->activity((int) $validated['activityId'], false, 'create');

        if (! $this->isSpecial) {
            AssessmentFactor::query()
                ->where(
                    'source_type',
                    '!=',
                    'attendance'
                )
                ->findOrFail(
                    $validated[
                        'assessmentFactorId'
                    ]
                );
        }

        $assessment =
            ActivityAssessment::query()
                ->create([
                    'activity_id' => $validated[
                            'activityId'
                        ],

                    'is_special' => $this->isSpecial,
                    'assessment_factor_id' => $this->isSpecial ? null : $validated[
                            'assessmentFactorId'
                        ],

                    'title' => trim(
                        $validated[
                            'title'
                        ]
                    ),

                    'mode' => $validated[
                            'mode'
                        ],

                    'status' => 'draft',

                    'description' => trim(
                        $validated[
                            'description'
                        ] ?? ''
                    ) ?: null,

                    'created_by' => auth()->id(),
                ]);

        $this->reset([
            'activityId',
            'assessmentFactorId',
            'title',
            'description',
        ]);

        $this->mode =
            'individual';

        session()->flash(
            'status',
            'Form penilaian kegiatan berhasil dibuat.'
        );

        $this->redirectRoute(
            'activity-assessments.edit',
            [
                'assessment' => $assessment->id,
            ],
            navigate: true
        );
    }

    public function render()
    {
        $schoolId = app(SchoolContext::class)->id();
        abort_unless($schoolId, 409, 'Pilih sekolah aktif terlebih dahulu.');
        $assignmentFilter = app(ActivityAssignmentFilter::class);
        $assignmentCoaches = $assignmentFilter->coaches($schoolId);
        $selectedCoachId = $this->filterCoachId !== '' ? (int) $this->filterCoachId : null;

        $activities =
            $assignmentFilter->apply(
                Activity::query(),
                auth()->user(),
                $schoolId,
                $this->assignmentFilter,
                $selectedCoachId,
            )
                ->with('scoutLevels')
                ->when(
                    $this->scoutLevelId,
                    function ($query): void {
                        $query->where(
                            function ($query): void {
                                $query
                                    ->whereDoesntHave('scoutLevels')
                                    ->orWhereHas(
                                        'scoutLevels',
                                        fn ($query) => $query->whereKey(
                                            (int) $this->scoutLevelId
                                        )
                                    );
                            }
                        );
                    }
                )
                ->orderByDesc(
                    'start_at'
                )
                ->get([
                    'id',
                    'title',
                    'start_at',
                ]);

        $factors =
            AssessmentFactor::query()
                ->where(
                    'source_type',
                    '!=',
                    'attendance'
                )
                ->orderBy(
                    'name'
                )
                ->get();

        $assessments =
            ActivityAssessment::query()
                ->with([
                    'activity',
                    'factor',
                    'activity.scoutLevels',
                ])
                ->whereHas(
                    'activity',
                    fn ($activityQuery) => $assignmentFilter->apply(
                        $activityQuery,
                        auth()->user(),
                        $schoolId,
                        $this->assignmentFilter,
                        $selectedCoachId,
                    )
                )
                ->when(
                    $this->scoutLevelId,
                    fn ($query) => $query->whereHas(
                        'activity',
                        function ($query): void {
                            $query->where(
                                function ($query): void {
                                    $query
                                        ->whereDoesntHave('scoutLevels')
                                        ->orWhereHas(
                                            'scoutLevels',
                                            fn ($query) => $query->whereKey(
                                                (int) $this->scoutLevelId
                                            )
                                        );
                                }
                            );
                        }
                    )
                )
                ->when(
                    trim(
                        $this->search
                    ) !== '',
                    function ($query): void {
                        $search =
                            '%'
                            .trim(
                                $this->search
                            )
                            .'%';

                        $query->where(
                            function ($query) use (
                                $search
                            ): void {
                                $query
                                    ->where(
                                        'title',
                                        'like',
                                        $search
                                    )
                                    ->orWhereHas(
                                        'activity',
                                        fn ($query) => $query->where(
                                            'title',
                                            'like',
                                            $search
                                        )
                                    );
                            }
                        );
                    }
                )
                ->latest()
                ->get();

        $scoutLevels = ScoutLevel::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return view(
            'livewire.assessments.activities.index',
            [
                'activities' => $activities,

                'factors' => $factors,

                'assessments' => $assessments,

                'scoutLevels' => $scoutLevels,

                'assignmentCoaches' => $assignmentCoaches,
            ]
        );
    }
}
